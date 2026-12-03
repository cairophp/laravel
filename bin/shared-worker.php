<?php

// EXPERIMENT. The server.php that `php artisan cairo:shared` gives to
// `cairo serve`: each PHP thread boots ONE Laravel app, and every request
// it runs at once gets its own view of that app (Cairo\Laravel\SharedApp).

declare(strict_types=1);

use Cairo\App;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Laravel\Client;
use Cairo\Laravel\PooledConnections;
use Cairo\Laravel\Resolver;
use Cairo\Laravel\SharedApp;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Worker;

$basePath = getenv('APP_BASE_PATH') ?: dirname(__DIR__, 4);
require_once (getenv('COMPOSER_VENDOR_DIR') ?: $basePath . '/vendor') . '/autoload.php';

if (!method_exists(\Cairo\World::class, 'keep')) {
    throw new RuntimeException('the shared app needs a Cairo built with Cairo\\World::keep(), which no release has yet');
}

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
$serve = getenv('CAIRO_LARAVEL_SERVE') ?: 'octane';
$client = new Client();
$worker = new Worker(new ApplicationFactory($basePath), $client);
$worker->boot();
if ($serve !== 'octane') {
    PooledConnections::install($worker->application(), $concurrency);
}
$shared = new SharedApp($worker, reuse: $serve === 'octane');
if (getenv('CAIRO_LARAVEL_VERBOSE')) {
    error_log("shared app ($serve): {$shared->objects} objects found, {$shared->slots} values in a world");
    foreach ($shared->shared as $what => $count) {
        error_log("shared app: one for all requests: $what ($count)");
    }
}

$resolver = new Resolver(kernel: $serve === 'kernel');
$http->fallback(static fn (Request $req): Response => $shared->with(
    static function (Worker $worker) use ($client, $resolver, $serve, $req): Response {
        try {
            return $serve === 'octane' ? $client->handle($worker, $req) : $resolver->handle($worker->application(), $req);
        } catch (Throwable $e) {
            report($e);
            return Client::serverError('Internal Server Error');
        } finally {
            $serve === 'octane' && $worker->operationReleased();
        }
    }
));

return $app;
