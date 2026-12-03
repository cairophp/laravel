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

require __DIR__ . '/vendor/autoload.php';

// Boots this thread's Laravel app and reads config/cairo.php.
$runtime = Runtime::boot(__DIR__);

$app = new App();
$http = $app->http($runtime->address());

// Threads, requests in flight and recycling as configured; Laravel on $http.
$runtime->serve($app, $http);

return $app;
