<?php

return [

    /*
     | Where the server listens. `php artisan cairo:serve --host= --port=` win over these.
     */
    'host' => env('CAIRO_HOST', '127.0.0.1'),
    'port' => (int) env('CAIRO_PORT', 8000),

    /*
     | PHP threads, each with one booted app: "auto" is one for each CPU
     | the process may use (on a Cairo after 0.16.0 a container's CPU limit counts,
     | rounded up, and it is 2 at least).
     */
    'threads' => env('CAIRO_THREADS', 'auto'),

    /*
     | Requests a thread runs at once. Each has a world to itself on the thread's
     | one app: what it does to the app is its own, and the app's memory is there once.
     */
    'in_flight' => (int) env('CAIRO_IN_FLIGHT', 8),

    /*
     | Requests for each of those before the thread is replaced by a new one, which
     | boots the app again. 0 for never.
     */
    'max_requests' => 500,

    /*
     | The seconds a request may take. Past them its client gets a 504 and its code
     | is stopped: what it waits for throws Cairo\Context\DeadlineExceeded, and code
     | that goes on all the same is unwound 50 ms later, as PHP ends a script at
     | max_execution_time. The other requests of the thread are not touched. A
     | client that leaves does not stop its request: it runs to its end, or to here
     | (see stop_when_client_leaves).
     */
    'timeout' => 30,

    /*
     | What a request does once its client has left. By default it runs to its end,
     | as under PHP-FPM and Octane. With true it is stopped at its next wait (a
     | query, an HTTP call, a sleep throws Cairo\Context\Canceled), as a request of
     | a Go server is: a transaction it has open is rolled back, and its place is
     | free for a client that is still there. Code that never waits runs to its
     | end either way. Turn it on when no request may stop between two writes
     | that belong together outside one transaction.
     */
    'stop_when_client_leaves' => (bool) env('CAIRO_STOP_WHEN_CLIENT_LEAVES', false),

    /*
     | Overload: the seconds a request may wait for its turn (a place of in_flight)
     | before it is refused with a 503 and Retry-After, instead of run for a client
     | that has most likely given up. 0 for no limit. Needs Cairo 0.16 or newer.
     */
    'max_queue_wait' => (float) env('CAIRO_MAX_QUEUE_WAIT', 0),

    /*
     | Database connections and Redis clients (Predis) come from pools of the thread,
     | so no request owns one while it does not use it:
     |   "request"    a request keeps its database connection until it ends,
     |   "statement"  the connection goes back after each statement, as in Go
     |                (a transaction keeps its connection until it ends),
     |   "off"        every world has connections of its own.
     | pool_max: the connections a thread opens to one server at most (null: twice
     | in_flight, one for each request and as many again for their tasks);
     | a SQLite file is no server, and its connections are not counted against it.
     */
    'pool' => env('CAIRO_POOL', 'request'),
    'pool_max' => null,

    /*
     | A request starts with the app as boot left it, so what a thread does before
     | its requests no request does again. The models of app/Models are always
     | booted then.
     |
     | warm_framework: each thread also requests a page the app does not have
     | (GET /__cairo/warm, answered 404 by the app's own handler), once, before it
     | serves, so what Laravel builds for every request is built already: the
     | global middleware, the request's services, the exception handler. An app
     | with a fallback route gets none. Turn it off when the app's 404 does
     | something a thread should not do as it boots.
     |
     | warm: each path named here is requested once as well (a GET), so what a
     | request builds on its way to that page is built too: CAIRO_WARM=/,/login
     | in .env, or a list here. Name pages that any visitor gets: what a warm
     | request left in the app is where every request starts.
     |
     | A warm request has the header X-Cairo-Warm: 1, for an app that counts its
     | requests. A client can send the same header: never let it open anything.
     */
    'warm_framework' => (bool) env('CAIRO_WARM_FRAMEWORK', true),
    'warm' => array_values(array_filter(explode(',', (string) env('CAIRO_WARM', '')), 'strlen')),

    /*
     | The leak watch: after every request, log what the requests share and one of
     | them changed (the contents of PHP's own collections, properties that were
     | added to an object). For development: it looks at every object of the app.
     */
    'leaks' => (bool) env('CAIRO_LEAKS', false),

];
