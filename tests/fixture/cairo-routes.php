<?php

declare(strict_types=1);

// The fixture app's routes/cairo.php requires this file (CairoRoutesTest).

use Cairo\Http\GoRoute;
use Cairo\Http\Request;
use Cairo\Http\Response;
use Cairo\Http\Server;

/** @var Server $http */
$http->get('/cairo-test/from-cairo-file', static fn (Request $req): Response => new Response(200, [], 'cairo'));

// Laravel has this route too (routes.php): with CAIRO_LARAVEL_TEST_GO_ROUTE set,
// Go answers it and Laravel's is never reached.
if (($route = getenv('CAIRO_LARAVEL_TEST_GO_ROUTE')) !== false) {
    $http->get('/cairo-test/near/{point}', new GoRoute($route));
}
