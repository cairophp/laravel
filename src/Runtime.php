<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Cairo\App;
use Cairo\Context;
use Cairo\Http\Adapter;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Http\Server;
use Cairo\Middleware;
use Cairo\World;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Illuminate\Http\Request as LaravelRequest;
use RuntimeException;
use Throwable;

/**
 * Laravel on a Cairo PHP thread, for the app's server.php:
 *
 *     $runtime = Runtime::boot(__DIR__);
 *     $app = new App();
 *     $http = $app->http($runtime->address());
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
        if (!method_exists(World::class, 'keep')) {
            throw new RuntimeException('cairophp/laravel needs a Cairo with Cairo\\World::keep(): a release after 0.11.0.');
        }
        if (!is_file($file = $basePath . '/bootstrap/app.php')) {
            throw new RuntimeException("{$basePath} has no bootstrap/app.php: it is not the root of a Laravel app.");
        }
        // What Octane's servers give their workers: Laravel and packages ask for it to know that the app lives on.
        $_SERVER['LARAVEL_OCTANE'] = $_ENV['LARAVEL_OCTANE'] = 1;
        $_ENV['APP_RUNNING_IN_CONSOLE'] = false;
        $laravel = require $file;
        // Providers ask for the request while they register: the console's stands in until a request comes.
        $laravel->beforeBootstrapping(RegisterProviders::class, static function (Application $laravel): void {
            (new SetRequestForConsole())->bootstrap($laravel);
        });
        $laravel->make(Kernel::class)->bootstrap();
        $laravel->loadDeferredProviders();
        // An app that Composer did not tell of this package gets its provider here.
        if ($laravel->getProvider(CairoServiceProvider::class) === null) {
            $laravel->register(CairoServiceProvider::class);
        }
        $settings = Settings::from((array) $laravel->make('config')->get('cairo', []), getenv());
        // Connections come from pools of the thread: no world owns one.
        if ($settings->pool !== 'off') {
            Pools::install($laravel, $settings->pool, $settings->poolMax);
        }
        Concurrency\CairoDriver::install($laravel);
        return new self($laravel, $settings);
    }

    /** Where the HTTP server listens: host and port of config/cairo.php, or of `cairo:serve`. */
    public function address(): string
    {
        return $this->settings->address();
    }

    public function laravel(): Application
    {
        return $this->laravel;
    }

    /**
     * Declares on $app how the threads run (how many, the requests each has
     * in flight, when it is replaced) and on $http the app's public
     * directory, the time a request may take and the fallback route that
     * Laravel answers.
     */
    public function serve(App $app, Server $http): void
    {
        $settings = $this->settings;
        $laravel = $this->laravel;
        $app->threads($settings->threads ?: 'auto');
        $app->concurrency('fibers');
        $app->maxInFlight($settings->inFlight);
        $app->maxRequests($settings->maxRequests * $settings->inFlight);
        $http->publicDir($laravel->publicPath());
        $http->use(Middleware::timeout($settings->timeout));

        // Before the app's objects are kept: what is done here every world starts with.
        Warm::app($laravel);
        foreach (Warm::paths($laravel, $settings->warm) as $line) {
            error_log("warm: $line");
        }
        $shared = new SharedApp($laravel, watch: $settings->leaks);
        if (getenv('CAIRO_LARAVEL_VERBOSE')) {
            error_log("one app for the thread: {$shared->objects} objects found, {$shared->slots} values in a world");
            foreach ($shared->shared as $what => $count) {
                error_log("one for all requests: $what ($count)");
            }
        }
        $timeout = $settings->timeout;
        $http->fallback(static function (Request $req, Context $ctx) use ($shared, $laravel, $timeout): Response {
            // As under PHP-FPM and Octane, a client that leaves does not end its request in the
            // middle of its writes: the request runs under a context that only its deadline ends.
            $whole = $ctx->withoutCancel(min($ctx->remaining(), $timeout));
            try {
                return (new World())->run(static fn (): Response => $whole->run(static fn (): Response => self::answer($laravel, $req)));
            } finally {
                // Outside every world again: what the requests share is looked at from here.
                foreach ($shared->leaks?->check() ?? [] as $line) {
                    error_log("leak watch: $line");
                }
            }
        });
    }

    /** Laravel's whole way for a request: the HTTP kernel with its middleware, the router, terminate(). */
    private static function answer(Application $laravel, Request $req): Response
    {
        try {
            $request = Adapter::toSymfony($req, LaravelRequest::class);
            $kernel = $laravel->make(Kernel::class);
            $response = $kernel->handle($request);
            $out = Adapter::fromSymfony($response, $request);
            $kernel->terminate($request, $response);
            return $out;
        } catch (Throwable $e) {
            report($e);
            return new Response(500, ['Content-Type' => ['text/plain; charset=utf-8']], 'Internal Server Error');
        }
    }
}
