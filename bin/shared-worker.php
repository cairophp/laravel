<?php

// EXPERIMENT. The server.php that `php artisan cairo:shared` gives to
// `cairo serve`: each PHP thread boots ONE Laravel app, and every request
// it runs at once gets its own view of that app (Cairo\Laravel\SharedApp),
// or, with no worlds, its own copy of it (Cairo\Laravel\Copies).

declare(strict_types=1);

use Cairo\App;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Laravel\CairoServiceProvider;
use Cairo\Laravel\Client;
use Cairo\Laravel\Copies;
use Cairo\Laravel\LateClasses;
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

// octane: Octane's worker in a world that is used again. kernel, router: a new
// world for each request, through Laravel's HTTP kernel or straight to the router.
// copies, copy: no worlds. Octane's worker on a copy of the app that is used
// again, or on a new copy for each request.
$serve = getenv('CAIRO_LARAVEL_SERVE') ?: 'octane';
$copied = $serve === 'copies' || $serve === 'copy';
$octane = $serve === 'octane' || $copied;
if (!$copied && !method_exists(\Cairo\World::class, 'keep')) {
    throw new RuntimeException('the shared app needs a Cairo built with Cairo\\World::keep(), which no release has yet');
}
// A request that gets the app as boot left it has no connection of its own to keep: it takes one from a pool.
if (!getenv('CAIRO_LARAVEL_POOL') && $serve !== 'octane' && $serve !== 'copies') {
    putenv('CAIRO_LARAVEL_POOL=request');
}
$client = new Client();
$worker = new Worker(new ApplicationFactory($basePath), $client);
$worker->boot();
// An app that Composer did not tell of this package gets its provider here.
if ($worker->application()->getProvider(CairoServiceProvider::class) === null) {
    $worker->application()->register(CairoServiceProvider::class);
}
// The classes with statics that loaded late under an earlier thread are loaded now.
$learn = $copied ? (string) getenv('CAIRO_LARAVEL_LEARN') : '';
$preloaded = $learn !== '' ? LateClasses::load($learn) : 0;
$shared = $copied ? new Copies($worker, reuse: $serve === 'copies', watch: (bool) getenv('CAIRO_LARAVEL_LEAKS')) : new SharedApp($worker, reuse: $serve === 'octane');
if (getenv('CAIRO_LARAVEL_VERBOSE') && $shared instanceof Copies) {
    [$before, $start] = [memory_get_usage(), hrtime(true)];
    $trial = $shared->plan->make();
    $cost = sprintf('%d us and %d KB', (hrtime(true) - $start) / 1e3, (memory_get_usage() - $before) / 1024);
    unset($trial);
    error_log("app copies ($serve): {$shared->plan->count()} objects and {$shared->statics->count} statics in a copy, "
        . "{$shared->plan->captured} closures captured an object of the app, $preloaded classes loaded ahead, a copy costs $cost");
    foreach ($shared->plan->shared as $what => $count) {
        error_log("app copies: one for all copies: $what ($count)");
    }
    foreach ($shared->plan->capturing as $where => $count) {
        error_log("app copies: a closure captured: $where x$count");
    }
} elseif (getenv('CAIRO_LARAVEL_VERBOSE')) {
    error_log("shared app ($serve): {$shared->objects} objects found, {$shared->slots} values in a world");
    foreach ($shared->shared as $what => $count) {
        error_log("shared app: one for all requests: $what ($count)");
    }
}

$resolver = new Resolver(kernel: $serve === 'kernel');
$leaks = $shared instanceof Copies ? $shared->leaks : null;
$late = $learn !== '' ? new LateClasses($learn) : null;
$http->fallback(static function (Request $req) use ($shared, $client, $resolver, $octane, $leaks, $late): Response {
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
        $late?->learn();
        foreach ($leaks?->check() ?? [] as $line) {
            error_log("app copies: $line");
        }
    }
});

return $app;
