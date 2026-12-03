<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Cairo\App;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Http\Server;
use Cairo\World;
use Illuminate\Foundation\Application;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Worker;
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
 * that no other route of $http takes, each in a world on that one app.
 */
final class Runtime
{
    private function __construct(
        private readonly Worker $worker,
        private readonly Client $client,
        public readonly Settings $settings,
    ) {
    }

    /** Boots the Laravel app of $basePath on this thread and reads its config/cairo.php. */
    public static function boot(string $basePath): self
    {
        if (!method_exists(World::class, 'keep')) {
            throw new RuntimeException('cairophp/laravel needs a Cairo with Cairo\\World::keep(): a release after 0.11.0.');
        }
        // What Octane's own servers give their workers: packages ask for it to know that the app lives on.
        $_SERVER['LARAVEL_OCTANE'] = $_ENV['LARAVEL_OCTANE'] = 1;
        $_ENV['APP_RUNNING_IN_CONSOLE'] = false;
        $client = new Client();
        $worker = new Worker(new ApplicationFactory($basePath), $client);
        $worker->boot();
        $laravel = $worker->application();
        // An app that Composer did not tell of this package gets its provider here.
        if ($laravel->getProvider(CairoServiceProvider::class) === null) {
            $laravel->register(CairoServiceProvider::class);
        }
        $settings = Settings::from((array) $laravel->make('config')->get('cairo', []), getenv());
        // Connections come from pools of the thread: no world owns one, so an idle world holds none.
        if ($settings->pool !== 'off') {
            Pools::install($laravel, $settings->pool, $settings->poolMax);
        }
        Concurrency\CairoDriver::install($laravel);
        return new self($worker, $client, $settings);
    }

    /** Where the HTTP server listens: host and port of config/cairo.php, or of `cairo:serve`. */
    public function address(): string
    {
        return $this->settings->address();
    }

    public function laravel(): Application
    {
        return $this->worker->application();
    }

    /**
     * Declares on $app how the threads run (how many, the requests each has
     * in flight, when it is replaced) and on $http the app's public
     * directory and the fallback route that Laravel answers.
     */
    public function serve(App $app, Server $http): void
    {
        $settings = $this->settings;
        $app->threads($settings->threads ?: 'auto');
        $app->concurrency('fibers');
        $app->maxInFlight($settings->inFlight);
        $app->maxRequests($settings->maxRequests * $settings->inFlight);
        $http->publicDir($this->laravel()->publicPath());

        // octane: Octane's worker, unchanged, in a world that is used again. kernel: a
        // new world for each request, through Laravel's HTTP kernel, so every request
        // starts with the app as boot left it. router: as kernel, straight to the
        // router, to measure what the kernel costs.
        $octane = $settings->serve === 'octane';
        // Before the app's objects are kept: what is done here every world starts with.
        Warm::app($this->laravel());
        foreach (Warm::paths($this->laravel(), $settings->warm) as $line) {
            error_log("warm: $line");
        }
        $shared = new SharedApp($this->worker, reuse: $octane, watch: $settings->leaks);
        if (getenv('CAIRO_LARAVEL_VERBOSE')) {
            error_log("one app for the thread ({$settings->serve}): {$shared->objects} objects found, {$shared->slots} values in a world");
            foreach ($shared->shared as $what => $count) {
                error_log("one for all requests: $what ($count)");
            }
        }
        $client = $this->client;
        $resolver = new Resolver(kernel: $settings->serve === 'kernel');
        $leaks = $shared->leaks;
        $http->fallback(static function (Request $req) use ($shared, $client, $resolver, $octane, $leaks): Response {
            try {
                return $shared->with(static function (Worker $worker) use ($client, $resolver, $octane, $req): Response {
                    try {
                        return $octane ? $client->handle($worker, $req) : $resolver->handle($worker->application(), $req);
                    } catch (Throwable $e) {
                        report($e);
                        return Client::serverError('Internal Server Error');
                    } finally {
                        $octane && $worker->operationReleased();
                    }
                });
            } finally {
                // Outside every world again: what the requests share is looked at from here.
                foreach ($leaks?->check() ?? [] as $line) {
                    error_log("leak watch: $line");
                }
            }
        });
    }
}
