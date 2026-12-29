<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Cairo\App;
use Cairo\Context;
use Cairo\Context\Canceled;
use Cairo\Http\Adapter;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Http\Server;
use Cairo\Middleware;
use Cairo\World;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Illuminate\Http\Request as LaravelRequest;
use Laravel\Octane\Events\RequestHandled;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use ReflectionFunction;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Laravel on a Cairo PHP thread, for the app's server.php:
 *
 *     $runtime = Runtime::boot(__DIR__);
 *     $app = new App();
 *     $http = $runtime->http($app);
 *     $runtime->serve($app, $http);
 *     return $app;
 *
 * boot() boots ONE Laravel app for the thread, outside every world. serve()
 * keeps the objects the app is made of (SharedApp) and answers every request
 * that no other route of $http takes, each in a new world on that one app:
 * a request starts with the app as boot left it, and what it did to the app
 * is gone with its world.
 */
final class Runtime
{
    private function __construct(private readonly Application $laravel, public readonly Settings $settings)
    {
    }

    /** Boots the Laravel app of $basePath on this thread and reads its config/cairo.php. */
    public static function boot(string $basePath): self
    {
        if (PHP_SAPI === 'cli-server') {
            throw new RuntimeException("`php artisan serve` runs {$basePath}/server.php, which is Cairo's: publish the new one, which leaves that command to Laravel, with `php artisan vendor:publish --tag=cairo-server --force`, or serve the app with `php artisan cairo:serve`.");
        }
        if (!method_exists(World::class, 'keep')) {
            throw new RuntimeException('cairophp/laravel needs Cairo 0.12.0 or newer: this one has no Cairo\\World::keep().');
        }
        if (!is_file($file = $basePath . '/bootstrap/app.php')) {
            throw new RuntimeException("{$basePath} has no bootstrap/app.php: it is not the root of a Laravel app.");
        }
        // What Octane's servers give their workers: Laravel and packages ask for it to know that the
        // app lives on, and then follow its requests by Octane's events, which answer() fires.
        $_SERVER['LARAVEL_OCTANE'] = $_ENV['LARAVEL_OCTANE'] = 1;
        if (!class_exists(RequestReceived::class)) {
            require __DIR__ . '/Octane/events.php';
        }
        $_ENV['APP_RUNNING_IN_CONSOLE'] = false;
        $laravel = require $file;
        // Providers ask for the request while they register: the console's stands in until a request comes.
        $laravel->beforeBootstrapping(RegisterProviders::class, static function (Application $laravel): void {
            (new SetRequestForConsole())->bootstrap($laravel);
        });
        $laravel->booting(static fn () => self::withoutOctanesResets($laravel->make('config')));
        // Connections come from pools of the thread, so no world owns one: from before the
        // providers boot, so that a connection that a provider's boot() takes is a pooled one too.
        $laravel->booting(static function () use ($laravel): void {
            $settings = Settings::from((array) $laravel->make('config')->get('cairo', []), getenv());
            if ($settings->pool !== 'off') {
                Pools::install($laravel, $settings->pool, $settings->poolMax);
            }
            // A persistent phpredis socket would go from one request to the next with what it left.
            Redis\PhpRedisConnector::install($laravel);
        });
        $laravel->make(Kernel::class)->bootstrap();
        $laravel->loadDeferredProviders();
        // An app that Composer did not tell of this package gets its provider here.
        if ($laravel->getProvider(CairoServiceProvider::class) === null) {
            $laravel->register(CairoServiceProvider::class);
        }
        $settings = Settings::from((array) $laravel->make('config')->get('cairo', []), getenv());
        Concurrency\CairoDriver::install($laravel);
        return new self($laravel, $settings);
    }

    /** Where the HTTP server listens: host and port of config/cairo.php, or of `cairo:serve`. */
    public function address(): string
    {
        return $this->settings->address();
    }

    /**
     * The HTTP server that Laravel answers on: the one the app's cairo.yml
     * declares, which says where it listens, and otherwise one on address().
     */
    public function http(App $app): Server
    {
        return self::inFile($app, 'http') ? $app->http() : $app->http($this->address());
    }

    public function laravel(): Application
    {
        return $this->laravel;
    }

    /**
     * Declares on $app how the threads run (how many, the requests each has
     * in flight, when it is replaced) and on $http the app's public
     * directory, the time a request may take, the routes of the app's
     * routes/cairo.php and the fallback route that Laravel answers.
     */
    public function serve(App $app, Server $http): void
    {
        $settings = $this->settings;
        $laravel = $this->laravel;
        if (self::inFile($app, 'http') && $http !== $app->http()) {
            throw new RuntimeException('cairo.yml declares the HTTP server, and server.php another one: Laravel answers on the file\'s, $runtime->http($app).');
        }
        // What the app's cairo.yml sets is the file's: config/cairo.php sets the rest.
        if (!self::inFile($app, 'threads')) {
            $app->threads($settings->threads ?: 'auto');
        }
        if (!self::inFile($app, 'concurrency')) {
            $app->concurrency('fibers');
        }
        if (!self::inFile($app, 'maxInFlight')) {
            $app->maxInFlight($settings->inFlight);
        }
        if (!self::inFile($app, 'maxRequests')) {
            $app->maxRequests($settings->maxRequests * $settings->inFlight);
        }
        if ($settings->maxQueueWait > 0 && !self::inFile($app, 'maxQueueWait')) {
            if (!method_exists($app, 'maxQueueWait')) {
                throw new RuntimeException('cairo.max_queue_wait needs Cairo 0.16.0 or newer: this one has no Cairo\\App::maxQueueWait().');
            }
            $app->maxQueueWait($settings->maxQueueWait);
        }
        if (!self::inFile($http, 'publicDir')) {
            $http->publicDir($laravel->publicPath());
        }
        $http->use(Middleware::timeout($settings->timeout));

        // Before the app's objects are kept: what is done here every world starts with.
        if ($settings->stopWhenClientLeaves) {
            self::quietWhenClientLeaves($laravel);
        }
        foreach (Redis\PhpRedisConnector::persistent($laravel) as $name) {
            error_log("cairo: the phpredis connection \"{$name}\" asks for a persistent socket, which phpredis would hand from one request to the next with what it left on it: on Cairo each request connects for itself");
        }
        Warm::app($laravel);
        foreach (Warm::requests($laravel, $settings->warm, $settings->warmFramework) as $line) {
            error_log("warm: $line");
        }
        $shared = new SharedApp($laravel, watch: $settings->leaks);
        if (getenv('CAIRO_LARAVEL_VERBOSE')) {
            error_log("one app for the thread: {$shared->objects} objects found, {$shared->slots} values in a world");
            foreach ($shared->shared as $what => $count) {
                error_log("one for all requests: $what ($count)");
            }
        }
        CairoRoutes::load($http, $laravel);
        $timeout = $settings->timeout;
        $stop = $settings->stopWhenClientLeaves;
        $http->fallback(static function (Request $req, Context $ctx) use ($shared, $laravel, $timeout, $stop): Response {
            $answer = static function () use ($shared, $laravel, $req, $ctx): Response {
                $shared->ownClients();
                return self::answer($laravel, $req, $ctx);
            };
            // As under PHP-FPM and Octane, a client that leaves does not end its request in the
            // middle of its writes: the request runs under a context that only its deadline ends.
            // Not where the app asked for it (stop_when_client_leaves): there the request's own
            // context is the one, as under a Go server, and ends its next wait once the client is gone.
            $whole = $stop ? null : $ctx->withoutCancel(min($ctx->remaining(), $timeout));
            try {
                return (new World())->run($whole === null ? $answer : static fn (): Response => $whole->run($answer));
            } finally {
                // Outside every world again: what the requests share is looked at from here.
                foreach ($shared->leaks?->check() ?? [] as $line) {
                    error_log("leak watch: $line");
                }
            }
        });
    }

    /** Whether the app's cairo.yml sets what $setter sets on $what (a Cairo before 0.18 reads no such file). */
    private static function inFile(App|Server $what, string $setter): bool
    {
        return method_exists($what, 'configured') && $what->configured($setter);
    }

    /**
     * A request that was stopped because its client left (stop_when_client_leaves) ends with
     * Cairo\Context\Canceled, which Laravel's handler would log as an error of the app's, once for
     * every such client. It stays out of the log when the request's own context says that its
     * client is gone, and only then: a context the app canceled itself is the app's to hear of.
     */
    private static function quietWhenClientLeaves(Application $laravel): void
    {
        $handler = $laravel->make(ExceptionHandler::class);
        if (method_exists($handler, 'dontReportWhen')) {
            $handler->dontReportWhen(static fn (Throwable $e): bool => $e instanceof Canceled && Context::current()->err() instanceof Canceled);
        }
    }

    /**
     * Laravel Octane's own listeners reset the app between two requests of a worker. Here a new
     * world does that, and they would cost every request more than the world does: in an app
     * that has laravel/octane they are left out before Octane registers them, and the listeners
     * the app added to `octane.listeners` itself stay.
     */
    private static function withoutOctanesResets(Repository $config): void
    {
        $config->set('octane.listeners', array_map(
            static fn (array $listeners): array => array_values(array_filter(
                $listeners,
                static fn (mixed $listener): bool => !is_string($listener) || !str_starts_with($listener, 'Laravel\\Octane\\Listeners\\'),
            )),
            (array) $config->get('octane.listeners', []),
        ));
    }

    /**
     * A streamed response and a file are sent right here, while Laravel makes them, to the
     * request's client, which only the request's own context reaches. That context ends when the
     * client leaves, and what was writing to it stops at its next wait, as PHP stops a script that
     * writes to a client that is gone: nothing to report.
     */
    private static function send(Context $client, LaravelRequest $request, SymfonyResponse $response): Response
    {
        if ($response instanceof StreamedResponse) {
            self::runGenerator($response);
        }
        try {
            return $client->run(static fn (): Response => Adapter::fromSymfony($response, $request));
        } catch (Canceled $e) {
            if (!$client->err() instanceof Canceled) {
                throw $e;
            }
            return new Response($response->getStatusCode());
        }
    }

    /**
     * Under Octane's flag, which boot() sets, Laravel leaves a stream whose callback is a generator
     * (`response()->stream(fn () => yield ...)`) to the server, as Octane's servers take it: the
     * callback is called for its pieces, and each is sent when it is yielded. Symfony would call it
     * and send nothing.
     */
    private static function runGenerator(StreamedResponse $response): void
    {
        $pieces = $response->getCallback();
        if ($pieces === null || !(new ReflectionFunction($pieces))->isGenerator()) {
            return;
        }
        $response->setCallback(static function () use ($pieces): void {
            foreach ($pieces() as $piece) {
                echo $piece;
                flush();
            }
        });
    }

    /**
     * Laravel's whole way for a request: the HTTP kernel with its middleware, the router,
     * terminate(), and around them Octane's events, where Octane's worker fires them. The app is
     * its own sandbox: the request's world is what keeps its changes apart.
     */
    private static function answer(Application $laravel, Request $req, Context $client): Response
    {
        try {
            $request = Adapter::toSymfony($req, LaravelRequest::class);
            $events = $laravel->make('events');
            $events->dispatch(new RequestReceived($laravel, $laravel, $request));
            $kernel = $laravel->make(Kernel::class);
            $response = $kernel->handle($request);
            $events->dispatch(new RequestHandled($laravel, $request, $response));
            $out = self::send($client, $request, $response);
            $kernel->terminate($request, $response);
            $events->dispatch(new RequestTerminated($laravel, $laravel, $request, $response));
            return $out;
        } catch (Throwable $e) {
            report($e);
            return new Response(500, ['Content-Type' => ['text/plain; charset=utf-8']], 'Internal Server Error');
        }
    }
}
