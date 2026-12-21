<?php

// Routes of tests/PoolTest.php: a connection named "pooled" to the database
// of CAIRO_LARAVEL_TEST_DB_*, with the pool settings the test asks for.

use Cairo\Laravel\Pools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

if (!getenv('CAIRO_LARAVEL_TEST_DB_DATABASE')) {
    return;
}

config(['database.connections.pooled' => [
    'driver' => getenv('CAIRO_LARAVEL_TEST_DB_DRIVER') ?: 'mysql',
    'host' => getenv('CAIRO_LARAVEL_TEST_DB_HOST') ?: '127.0.0.1',
    'port' => getenv('CAIRO_LARAVEL_TEST_DB_PORT') ?: '3306',
    'database' => getenv('CAIRO_LARAVEL_TEST_DB_DATABASE'),
    'username' => getenv('CAIRO_LARAVEL_TEST_DB_USERNAME') ?: 'root',
    'password' => (string) getenv('CAIRO_LARAVEL_TEST_DB_PASSWORD'),
    'charset' => getenv('CAIRO_LARAVEL_TEST_DB_DRIVER') === 'pgsql' ? 'utf8' : 'utf8mb4',
    'prefix' => '',
    'pool' => json_decode(getenv('CAIRO_LARAVEL_TEST_POOL') ?: '[]', true),
]]);

// A second connection to the same database: an app with two has to boot.
config(['database.connections.pooled_too' => config('database.connections.pooled')]);

$db = static fn () => DB::connection('pooled');
// The server's own name for the connection a statement ran on.
$on = static fn (): int => (int) $db()->scalar(
    $db()->getDriverName() === 'pgsql' ? 'select pg_backend_pid()' : 'select connection_id()'
);

// CAIRO_LARAVEL_TEST_BOOT_DB: boot resolves the connection (resolve), or runs a query on it (query).
$boot = getenv('CAIRO_LARAVEL_TEST_BOOT_DB');
if ($boot === 'resolve' || $boot === 'query') {
    $db();
}
if ($boot === 'query') {
    $on();
}

// One statement that holds its connection for a while: on which did it run?
Route::get('/cairo-test/pool/held/{ms}', fn (int $ms) => ['on' => (int) $db()->scalar(
    $db()->getDriverName() === 'pgsql' ? "select pg_backend_pid() from pg_sleep({$ms} / 1000.0)" : "select connection_id() from (select sleep({$ms} / 1000)) as s"
)]);

Route::get('/cairo-test/pool/reset', function () use ($db) {
    $db()->statement('drop table if exists cairo_pool_test');
    $db()->statement('create table cairo_pool_test (id int primary key, who int not null)');
    return ['ok' => true];
});

// A statement on each of the two connections that boot made.
Route::get('/cairo-test/pool/two', fn () => [
    'pooled' => (int) DB::connection('pooled')->scalar('select 1'),
    'pooled_too' => (int) DB::connection('pooled_too')->scalar('select 2'),
]);

// Two statements with a pause between them: on which connections did they run?
Route::get('/cairo-test/pool/ids/{ms}', function (int $ms) use ($on) {
    $first = $on();
    usleep($ms * 1000);
    return ['first' => $first, 'second' => $on()];
});

// A transaction with a nested one, while others run theirs: odd ones roll back.
Route::get('/cairo-test/pool/tx/{i}', function (int $i) use ($db, $on) {
    $db()->beginTransaction();
    $began = $on();
    $db()->table('cairo_pool_test')->insert(['id' => $i, 'who' => $i]);
    usleep(100_000);
    $inner = $db()->transaction(function () use ($db, $i): int {
        $db()->table('cairo_pool_test')->insert(['id' => 1000 + $i, 'who' => $i]);
        return $db()->transactionLevel();
    });
    $seen = $db()->table('cairo_pool_test')->where('who', $i)->count();
    $ended = $on();
    $i % 2 === 1 ? $db()->rollBack() : $db()->commit();
    return ['same' => $began === $ended, 'seen' => $seen, 'inner' => $inner, 'after' => $db()->transactionLevel()];
});

// A request that ends with its transaction open.
Route::get('/cairo-test/pool/left-open/{i}', function (int $i) use ($db) {
    $db()->beginTransaction();
    $db()->table('cairo_pool_test')->insert(['id' => $i, 'who' => $i]);
    return ['level' => $db()->transactionLevel()];
});

// A request that is stopped at its deadline with its transaction open.
Route::get('/cairo-test/pool/stopped/{i}', function (int $i) use ($db) {
    $db()->beginTransaction();
    $db()->table('cairo_pool_test')->insert(['id' => $i, 'who' => $i]);
    usleep(5_000_000);
    $db()->commit();
    return ['committed' => true];
});

Route::get('/cairo-test/pool/insert/{i}', function (int $i) use ($db) {
    $before = $db()->transactionLevel();
    $db()->transaction(fn () => $db()->table('cairo_pool_test')->insert(['id' => $i, 'who' => $i]));
    return ['before' => $before, 'after' => $db()->transactionLevel()];
});

Route::get('/cairo-test/pool/rows', fn () => $db()->table('cairo_pool_test')->orderBy('id')->pluck('id')->all());

Route::get('/cairo-test/pool/stats', fn () => array_values(Pools::stats()));

// Concurrency::run(): each task's statements run on a connection of its own
// from the pool, at once, beside the connection the request itself has.
Route::get('/cairo-test/pool/concurrency', function () use ($db, $on) {
    $mine = $on();
    $sleep = $db()->getDriverName() === 'pgsql' ? 'select pg_sleep(0.2)' : 'select sleep(0.2)';
    $task = static function () use ($db, $on, $sleep): int {
        $id = $on();
        $db()->select($sleep);
        return $id;
    };
    $start = microtime(true);
    $ids = \Illuminate\Support\Facades\Concurrency::run([$task, $task, $task]);
    return ['mine' => $mine, 'tasks' => $ids, 'ms' => (int) ((microtime(true) - $start) * 1000), 'still' => $on()];
});

// A request that has its connection, runs two tasks that query, and pauses.
Route::get('/cairo-test/pool/tasks/{ms}', function (int $ms) use ($db, $on) {
    $start = microtime(true);
    $mine = $on();
    $tasks = \Illuminate\Support\Facades\Concurrency::run([$on, $on]);
    usleep($ms * 1000);
    return ['mine' => $mine, 'tasks' => $tasks, 'ms' => (int) ((microtime(true) - $start) * 1000)];
});
