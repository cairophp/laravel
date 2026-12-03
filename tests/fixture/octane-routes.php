<?php

// Packages follow the requests of an app that lives on by Laravel Octane's
// events. A listener on each, registered at boot as a package's is, notes
// what it was told in a file of the app, for tests/OctaneEventsTest.php.

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\Contracts\OperationTerminated;
use Laravel\Octane\Events\RequestHandled;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;

$note = static function (string $what, object $event): void {
    if ($event->request->is('cairo-test/octane/*')) {
        $status = isset($event->response) ? ' ' . $event->response->getStatusCode() : '';
        file_put_contents(storage_path('framework/cairo-test-octane.log'), "{$what} {$event->request->path()}{$status}\n", FILE_APPEND | LOCK_EX);
    }
};
Event::listen(RequestReceived::class, static function (object $event) use ($note): void {
    // What a package does here: tell the app of the request that begins.
    $event->sandbox->instance('cairo.test.received', $event->request->path());
    $note('received', $event);
});
Event::listen(RequestHandled::class, static fn (object $event) => $note('handled', $event));
// The contract that every operation's last event implements.
Event::listen(OperationTerminated::class, static function (object $event) use ($note): void {
    if ($event instanceof RequestTerminated && $event->app() === $event->sandbox()) {
        $note('terminated', $event);
    }
});

Route::get('/cairo-test/octane/{id}', function (int $id) {
    usleep(50_000);
    return ['octane' => isset($_SERVER['LARAVEL_OCTANE']), 'received' => app('cairo.test.received')];
});
