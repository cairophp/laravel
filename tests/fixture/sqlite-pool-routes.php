<?php

// Routes of tests/SqlitePoolTest.php: the class of the app's default connection (SQLite, as
// a new Laravel app has it) and what the thread's pools hold, after a query on it.

use Cairo\Laravel\Pools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/cairo-test/sqlite-pool', static fn () => [
    'connection' => get_class(DB::connection()),
    'driver' => DB::connection()->getDriverName(),
    'answer' => DB::connection()->scalar('select 2'),
    'pools' => array_values(Pools::stats()),
]);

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
