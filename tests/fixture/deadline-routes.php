<?php

// Routes of tests/DeadlineTest.php. What becomes of a request that takes
// longer than it may, or whose client left: each route notes how far it came
// in a file the test reads.

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

if (!function_exists('cairo_test_note')) {
    function cairo_test_note(string $what): void
    {
        file_put_contents(storage_path('cairo-test-notes'), $what . "\n", FILE_APPEND);
    }
}

Route::get('/cairo-test/notes', fn () => ['notes' => @file(storage_path('cairo-test-notes'), FILE_IGNORE_NEW_LINES) ?: []]);
Route::get('/cairo-test/forget-notes', fn () => ['gone' => @unlink(storage_path('cairo-test-notes'))]);

// Waits (the fiber is parked), then goes on.
Route::get('/cairo-test/waits/{ms}', function (int $ms) {
    cairo_test_note('waits: start');
    try {
        usleep($ms * 1000);
        cairo_test_note('waits: after the wait');
        DB::selectOne('select 1 as one');
        cairo_test_note('waits: after the query');
    } catch (Throwable $e) {
        cairo_test_note('waits: caught ' . $e::class);
        throw $e;
    } finally {
        cairo_test_note('waits: finally');
    }
    return ['done' => true];
});

// Never waits.
Route::get('/cairo-test/spins/{ms}', function (int $ms) {
    cairo_test_note('spins: start');
    $until = hrtime(true) + $ms * 1_000_000;
    try {
        while (hrtime(true) < $until) {
        }
        cairo_test_note('spins: end');
    } catch (Throwable $e) {
        cairo_test_note('spins: caught ' . $e::class);
        throw $e;
    }
    return ['done' => true];
});

// Never waits, and goes on after it was told to stop: what it did to the app
// before (as /cairo-test/dirty does) no finally of its own takes back.
Route::get('/cairo-test/deaf/{ms}', function (int $ms) {
    CairoTestTenant::$current = 'dirty';
    app(CairoTestTenant::class)->name = 'dirty';
    app('cairo-test.booted')->name = 'dirty';
    auth()->setUser(new GenericUser(['id' => 9]));
    config(['cairo-test.key' => 'dirty']);
    DB::beginTransaction();
    cairo_test_note('deaf: start');
    $until = hrtime(true) + $ms * 1_000_000;
    while (hrtime(true) < $until) {
        try {
            while (hrtime(true) < $until) {
            }
        } catch (Throwable $e) {
            cairo_test_note('deaf: caught ' . $e::class);
        }
    }
    cairo_test_note('deaf: end');
    return ['done' => true];
});
