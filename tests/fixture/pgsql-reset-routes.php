<?php

// Routes of tests/PostgresResetTest.php: two connections to the PostgreSQL
// database of CAIRO_LARAVEL_TEST_PGSQL_*, "kept" as a pool has them and
// "cleaned" with 'reset' => true. A pool of one each: a connection goes back
// after its request was answered, and the next request waits for that one.

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

if (!getenv('CAIRO_LARAVEL_TEST_PGSQL_DATABASE')) {
    return;
}

$pgsql = [
    'driver' => 'pgsql',
    'host' => getenv('CAIRO_LARAVEL_TEST_PGSQL_HOST') ?: '127.0.0.1',
    'port' => getenv('CAIRO_LARAVEL_TEST_PGSQL_PORT') ?: '5432',
    'database' => getenv('CAIRO_LARAVEL_TEST_PGSQL_DATABASE'),
    'username' => getenv('CAIRO_LARAVEL_TEST_PGSQL_USERNAME') ?: 'postgres',
    'password' => (string) getenv('CAIRO_LARAVEL_TEST_PGSQL_PASSWORD'),
    'charset' => 'utf8',
    'prefix' => '',
    'search_path' => 'public',
    'timezone' => 'UTC',
];
config([
    'database.connections.kept' => $pgsql + ['pool' => ['max' => 1]],
    'database.connections.cleaned' => $pgsql + ['pool' => ['max' => 1, 'reset' => true]],
]);

// What a request can leave on its session: settings, a temporary table, a lock.
Route::get('/cairo-test/pgsql-leave/{name}', function (string $name) {
    $db = DB::connection($name);
    $db->unprepared('set search_path to pg_catalog');
    $db->unprepared("set time zone 'Asia/Tokyo'");
    $db->unprepared('set statement_timeout = 12345');
    $db->select("select set_config('cairo.tenant', '7', false)");
    $db->unprepared('create temporary table cairo_left (id int)');
    $db->select('select pg_advisory_lock(4242)');
    return ['on' => (int) $db->scalar('select pg_backend_pid()')];
});

Route::get('/cairo-test/pgsql-found/{name}', function (string $name) {
    $db = DB::connection($name);
    return [
        'on' => (int) $db->scalar('select pg_backend_pid()'),
        'search_path' => trim((string) $db->scalar('show search_path'), '"'),
        'timezone' => $db->scalar('show time zone'),
        'statement_timeout' => $db->scalar('show statement_timeout'),
        'tenant' => (string) $db->scalar("select current_setting('cairo.tenant', true)"),
        'temporary' => (bool) $db->scalar("select to_regclass('pg_temp.cairo_left') is not null"),
        'locks' => (int) $db->scalar("select count(*) from pg_locks where locktype = 'advisory' and pid = pg_backend_pid()"),
    ];
});
