<?php

// Routes the tests call; tests/fixture/setup.sh makes the test app's
// routes/web.php require this file.

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;

Route::get('/cairo-test/hello', fn () => 'hello');

// A user set in one request must not be seen by the next one.
Route::get('/cairo-test/login/{id}', function (int $id) {
    auth()->setUser(new GenericUser(['id' => $id]));
    return ['user' => auth()->id()];
});
Route::get('/cairo-test/whoami', fn () => ['user' => auth()->id()]);

// Requests running at once on one thread, in one booted app: each sets what
// a request sets in an app's services, waits, and must find its own.
Route::get('/cairo-test/mixed/{id}', function (int $id) {
    auth()->setUser(new GenericUser(['id' => $id]));
    config(['app.name' => "app-{$id}"]);
    App::setLocale($id % 2 === 0 ? 'en' : 'fr');
    View::share('who', $id);
    app()->instance('cairo.test.value', $id);
    DB::beginTransaction();
    usleep(100_000);
    $db = (int) DB::selectOne('select ? as id', [$id])->id;
    $level = DB::transactionLevel();
    DB::rollBack();
    return [
        'auth' => auth()->id(),
        'route' => (int) Route::current()->parameter('id'),
        'request' => (int) request()->route('id'),
        'url' => url()->current(),
        'config' => config('app.name'),
        'locale' => App::getLocale(),
        'view' => View::shared('who'),
        'instance' => app('cairo.test.value'),
        'db' => $db,
        'transactions' => $level,
    ];
});

// What a request left in the app is not there for a later one. (Data
// shared with the views stays, as it does under Octane.)
Route::get('/cairo-test/left', fn () => [
    'config' => config('app.name'),
    'instance' => app()->bound('cairo.test.value'),
]);

// The thread that answers: a function's static is the thread's.
if (!function_exists('cairo_test_thread')) {
    function cairo_test_thread(): int
    {
        static $id;
        return $id ??= hrtime(true);
    }
}
Route::get('/cairo-test/thread/{ms}', function (int $ms) {
    usleep($ms * 1000);
    return ['thread' => cairo_test_thread(), 'app' => spl_object_id(app('events'))];
});

// A closure that captured an object of the app when the routes loaded, as a
// package's service provider does with `use ($app)`.
app()->instance('cairo-test.box', $box = new Illuminate\Support\Fluent());
Route::get('/cairo-test/captured/{value}', function (int $value) use ($box) {
    $box->value = $value;
    usleep(300_000);
    return ['captured' => $box->value, 'app' => app('cairo-test.box')->value];
});

// What is no declared property is one for all the requests of a thread: what
// an ArrayObject holds, and a property that is added to an object.
app()->instance('cairo-test.bag', new ArrayObject());
app()->instance('cairo-test.thing', new stdClass());
Route::get('/cairo-test/shared/{value}', function (int $value) {
    app('cairo-test.bag')[] = $value;
    app('cairo-test.thing')->added = $value;
    return ['held' => count(app('cairo-test.bag'))];
});

require __DIR__ . '/pool-routes.php';
require __DIR__ . '/task-routes.php';
require __DIR__ . '/redis-routes.php';

// When this thread's app booted: another value after `cairo:reload`.
$booted = hrtime(true);
Route::get('/cairo-test/booted', fn () => ['booted' => $booted]);

// Concurrency::run(): three tasks that each wait 200 ms. A task has its own
// state, Laravel's Context of the request, and nothing else of the request.
Route::get('/cairo-test/concurrency/{id}', function (int $id) {
    auth()->setUser(new GenericUser(['id' => $id]));
    \Illuminate\Support\Facades\Context::add('trace', "trace-{$id}");
    $start = microtime(true);
    $results = \Illuminate\Support\Facades\Concurrency::run([
        'sets' => function () use ($id) {
            app()->instance('cairo.test.task', $id);
            config(['app.name' => "task-{$id}"]);
            usleep(200_000);
            return ['id' => $id, 'user' => auth()->id(), 'trace' => \Illuminate\Support\Facades\Context::get('trace'), 'name' => config('app.name')];
        },
        'looks' => function () {
            usleep(200_000);
            return ['bound' => app()->bound('cairo.test.task'), 'name' => config('app.name')];
        },
        'object' => function () use ($id) {
            usleep(200_000);
            return new GenericUser(['id' => $id * 2]);
        },
    ]);
    return [
        'driver' => config('concurrency.default'),
        'ms' => (int) ((microtime(true) - $start) * 1000),
        'sets' => $results['sets'], 'looks' => $results['looks'], 'object' => $results['object']->getAuthIdentifier(),
        'keys' => array_keys($results),
        'after' => ['user' => auth()->id(), 'bound' => app()->bound('cairo.test.task'), 'name' => config('app.name')],
    ];
});
// A task that throws: the caller gets its exception, after the other task has ended.
Route::get('/cairo-test/concurrency-fails', function () {
    $ended = new ArrayObject();
    try {
        \Illuminate\Support\Facades\Concurrency::run([
            fn () => throw new DomainException('the task failed'),
            function () use ($ended) {
                usleep(100_000);
                $ended[] = 'second';
            },
        ]);
    } catch (DomainException $e) {
        return ['caught' => $e->getMessage(), 'ended' => $ended->getArrayCopy()];
    }
    return ['caught' => null];
});
// Tasks that take longer than the call gives them.
Route::get('/cairo-test/concurrency-timeout', function () {
    $start = microtime(true);
    try {
        \Illuminate\Support\Facades\Concurrency::run([fn () => usleep(2_000_000)], \Carbon\CarbonInterval::milliseconds(100));
    } catch (\Cairo\Context\DeadlineExceeded $e) {
        return ['timed_out' => true, 'ms' => (int) ((microtime(true) - $start) * 1000)];
    }
    return ['timed_out' => false];
});

require __DIR__ . '/isolation-routes.php';

require __DIR__ . '/deadline-routes.php';

require __DIR__ . '/octane-routes.php';
require __DIR__ . '/stream-routes.php';
require __DIR__ . '/sqlite-pool-routes.php';
require __DIR__ . '/pgsql-reset-routes.php';

// A route that routes/cairo.php has too (cairo-routes.php): Cairo answers it
// there, and this one is never reached (CairoRoutesTest).
Route::get('/cairo-test/beside/{id}', fn () => 'laravel');

// The CSRF token of the request's session, for one that brings no cookie.
Route::get('/cairo-test/token', fn () => csrf_token());
