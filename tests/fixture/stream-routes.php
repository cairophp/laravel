<?php

// Responses that are sent while they are made, for tests/StreamTest.php:
// the client has the first part while the callback still works on the second.

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/cairo-test/stream', fn () => response()->stream(function () {
    echo "part 1\n";
    flush();
    usleep(300_000);
    echo 'part 2 for ' . (auth()->id() ?? 'nobody') . ', ' . DB::selectOne('select 2 as part')->part . "\n";
}, 200, ['Content-Type' => 'text/plain']));
Route::get('/cairo-test/events', fn () => response()->eventStream(function () {
    yield 'one';
    usleep(300_000);
    yield 'two';
}));
Route::get('/cairo-test/download', fn () => response()->download(base_path('composer.json')));

// A stream whose client may leave in the middle: what it reached is noted.
Route::get('/cairo-test/stream/slow/{id}', fn (string $id) => response()->stream(function () use ($id) {
    $note = storage_path("framework/cairo-test-stream-{$id}.log");
    for ($i = 1; $i <= 10; $i++) {
        echo "piece {$i}\n";
        flush();
        file_put_contents($note, "piece {$i}\n", FILE_APPEND);
        usleep(100_000);
    }
    file_put_contents($note, "end\n", FILE_APPEND);
}, 200, ['Content-Type' => 'text/plain']));
