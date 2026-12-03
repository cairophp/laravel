<?php

// The server.php that `php artisan cairo:shared` gives to `cairo serve`: each
// PHP thread boots ONE Laravel app, and every request it runs at once gets a
// world on that app (Cairo\Laravel\SharedApp): its own values for what the
// app's objects and statics hold.

declare(strict_types=1);

use Cairo\App;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Laravel\CairoServiceProvider;
use Cairo\Laravel\Client;
use Cairo\Laravel\Resolver;
use Cairo\Laravel\SharedApp;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Worker;

$basePath = getenv('APP_BASE_PATH') ?: dirname(__DIR__, 4);
require_once (getenv('COMPOSER_VENDOR_DIR') ?: $basePath . '/vendor') . '/autoload.php';

$_ENV['APP_RUNNING_IN_CONSOLE'] = false;
$concurrency = max(1, (int) (getenv('CAIRO_LARAVEL_CONCURRENCY') ?: 8));
$maxRequests = getenv('CAIRO_LARAVEL_MAX_REQUESTS');

$app = new App();
$app->threads((int) getenv('CAIRO_LARAVEL_WORKERS') ?: 'auto');
$app->concurrency('fibers');
$app->maxInFlight($concurrency);
$app->maxRequests(($maxRequests === false || $maxRequests === '' ? 500 : (int) $maxRequests) * $concurrency);

$http = $app->http((getenv('CAIRO_LARAVEL_HOST') ?: '127.0.0.1') . ':' . (getenv('CAIRO_LARAVEL_PORT') ?: '8000'));
if ($public = getenv('CAIRO_LARAVEL_PUBLIC_PATH')) {
    $http->publicDir($public);
}

// octane: Octane's worker, unchanged, in a world that is used again. kernel: a
// new world for each request, through Laravel's HTTP kernel, so every request
// starts with the app as boot left it. router: as kernel, straight to the
// router, to measure what the kernel costs.
$serve = getenv('CAIRO_LARAVEL_SERVE') ?: 'octane';
$octane = $serve === 'octane';
if (!method_exists(\Cairo\World::class, 'keep')) {
    throw new RuntimeException('one app for a thread needs a Cairo with Cairo\\World::keep() (cairophp/cairo#138), which no release has yet');
}
// Connections come from pools of the thread unless the app was told otherwise:
// no world owns one, so an idle world holds none.
if (!getenv('CAIRO_LARAVEL_POOL')) {
    putenv('CAIRO_LARAVEL_POOL=request');
}
$client = new Client();
$worker = new Worker(new ApplicationFactory($basePath), $client);
$worker->boot();
// An app that Composer did not tell of this package gets its provider here.
if ($worker->application()->getProvider(CairoServiceProvider::class) === null) {
    $worker->application()->register(CairoServiceProvider::class);
}
$shared = new SharedApp($worker, reuse: $octane, watch: (bool) getenv('CAIRO_LARAVEL_LEAKS'));
if (getenv('CAIRO_LARAVEL_VERBOSE')) {
    error_log("shared app ($serve): {$shared->objects} objects found, {$shared->slots} values in a world");
    foreach ($shared->shared as $what => $count) {
        error_log("shared app: one for all requests: $what ($count)");
    }
}

$resolver = new Resolver(kernel: $serve === 'kernel');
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
            error_log("shared app: $line");
        }
    }
});

return $app;
