<?php

// The Cairo declaration of this app: `php artisan cairo:serve` runs
// `cairo serve server.php`, and so can a container or a service file.
//
// Each PHP thread runs this file once. Laravel answers from the fallback
// route that the runtime declares, so routes of your own on $http (a
// WebSocket endpoint, a health check) and other servers on $app (gRPC) go
// next to it here.

declare(strict_types=1);

use Cairo\App;
use Cairo\Laravel\Runtime;

// `php artisan serve` starts PHP's own development server with this file, because Laravel takes a
// server.php in the app's root for its router. Laravel's router answers there, not Cairo.
if (PHP_SAPI === 'cli-server') {
    return require __DIR__ . '/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
}

require __DIR__ . '/vendor/autoload.php';

// Boots this thread's Laravel app and reads config/cairo.php.
$runtime = Runtime::boot(__DIR__);

// The App starts from the app's cairo.yml, when it has one: its HTTP server
// is the one Laravel answers on, and what it sets is the file's.
$app = new App();
$http = $runtime->http($app);

// Threads, requests in flight and recycling as configured; Laravel on $http.
$runtime->serve($app, $http);

return $app;
