<?php

// Routes of tests/SqlitePoolTest.php: the class of the app's default connection (SQLite, as
// a new Laravel app has it) and what the thread's pools hold, after a query on it.

use Cairo\Laravel\Pools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// The `pool` entry a test asks for on that connection ('reset' => true).
if (getenv('CAIRO_LARAVEL_TEST_SQLITE_POOL')) {
    config(['database.connections.sqlite.pool' => json_decode(getenv('CAIRO_LARAVEL_TEST_SQLITE_POOL'), true)]);
}

Route::get('/cairo-test/sqlite-pool', static fn () => [
    'connection' => get_class(DB::connection()),
    'driver' => DB::connection()->getDriverName(),
    'answer' => DB::connection()->scalar('select 2'),
    'pools' => array_values(Pools::stats()),
]);

// What the thread's pools hold, asked without the app's session, which is in the database:
// this request takes no connection, so it changes nothing of what it reports.
Route::get('/cairo-test/pools', static fn () => array_values(Pools::stats()))->withoutMiddleware('web');

// An in-memory database is its connection's own, so it is not pooled: what one statement
// made, the next one of the request still finds.
Route::get('/cairo-test/sqlite-memory', static function () {
    config(['database.connections.memory' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    $db = DB::connection('memory');
    $db->statement('create table kept (n integer)');
    $db->insert('insert into kept values (7)');
    return ['connection' => get_class($db), 'kept' => $db->scalar('select n from kept'), 'pools' => count(Pools::stats())];
});

// A request that leaves the connection's foreign keys off, and what a request finds.
Route::get('/cairo-test/sqlite-keys/off', static function () {
    Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
    return ['keys' => DB::connection()->scalar('pragma foreign_keys')];
});
Route::get('/cairo-test/sqlite-keys', static fn () => ['keys' => DB::connection()->scalar('pragma foreign_keys')]);

// A request that has its connection, two tasks that query beside it, and a pause.
Route::get('/cairo-test/sqlite-tasks/{ms}', static function (int $ms) {
    $mine = DB::connection()->scalar('select 1');
    $tasks = Illuminate\Support\Facades\Concurrency::run([
        static fn () => DB::connection()->scalar('select 2'),
        static fn () => DB::connection()->scalar('select 3'),
    ]);
    usleep($ms * 1000);
    return ['mine' => $mine, 'tasks' => $tasks];
});

// A request that leaves something on its connection, and what a request finds on its own.
Route::get('/cairo-test/sqlite-leave/{what}', static function (string $what) {
    $db = DB::connection();
    $pdo = $db->getPdo();
    match ($what) {
        'temp' => $db->unprepared('create temp table left_behind (n integer); insert into left_behind values (7)'),
        'attached' => $db->unprepared("attach database ':memory:' as left_behind"),
        'function' => method_exists($pdo, 'createFunction')
            ? $pdo->createFunction('left_behind', static fn () => 7)
            : $pdo->sqliteCreateFunction('left_behind', static fn () => 7),
        'old-function' => $pdo->sqliteCreateFunction('left_behind', static fn () => 7),
        'aggregate' => method_exists($pdo, 'createAggregate')
            ? $pdo->createAggregate('left_behind', static fn () => 7, static fn () => 7)
            : $pdo->sqliteCreateAggregate('left_behind', static fn () => 7, static fn () => 7),
        'collation' => method_exists($pdo, 'createCollation')
            ? $pdo->createCollation('left_behind', strcmp(...))
            : $pdo->sqliteCreateCollation('left_behind', strcmp(...)),
        'setting' => $db->unprepared('pragma reverse_unordered_selects = 1'),
        'attribute' => $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT),
    };
    return ['left' => $what];
});
Route::get('/cairo-test/sqlite-found', static function () {
    $db = DB::connection();
    $pdo = $db->getPdo();
    $errors = $pdo->getAttribute(PDO::ATTR_ERRMODE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $function = null;
    try {
        $function = $db->scalar('select left_behind()');
    } catch (Illuminate\Database\QueryException) {
    }
    // The thread's, whichever request asks: has a request before this one had this connection?
    $seen = $GLOBALS['cairo_test_sqlite_seen'] ??= new WeakMap();
    $reused = isset($seen[$pdo]);
    $seen[$pdo] = true;
    return [
        'reused' => $reused,
        'temp' => $db->scalar('select count(*) from sqlite_temp_master'),
        'attached' => array_values(array_diff(array_column($db->select('pragma database_list'), 'name'), ['main', 'temp'])),
        'function' => $function,
        'collations' => count($db->select('pragma collation_list')),
        'setting' => $db->scalar('pragma reverse_unordered_selects'),
        'errors' => $errors,
        'pools' => array_values(Pools::stats()),
    ];
});
