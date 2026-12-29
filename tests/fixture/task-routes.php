<?php

// Routes of tests/TaskTransactionsTest.php: the tasks that a request starts
// itself, with Cairo\async(), each in a transaction on the connection "pooled"
// of pool-routes.php.

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

if (!getenv('CAIRO_LARAVEL_TEST_DB_DATABASE')) {
    return;
}

$db = static fn () => DB::connection('pooled');
$insert = static function (int $id, int $who) use ($db): void {
    $db()->table('cairo_pool_test')->insert(['id' => $id, 'who' => $who]);
    usleep(random_int(1_000, 15_000));
};
/** Runs $task(1), ... $task($n) at once and returns what each returned. Half of them with go(), where Cairo has it. */
$atOnce = static function (int $n, Closure $task): array {
    $done = new \Cairo\Channel($n);
    foreach (range(1, $n) as $i) {
        $start = $i % 2 === 0 && function_exists('Cairo\go') ? '\Cairo\go' : '\Cairo\async';
        $start(static function () use ($done, $task, $i): void {
            try {
                $done->send([$i, $task($i)]);
            } catch (Throwable $e) {
                $done->send([$i, $e::class . ': ' . $e->getMessage()]);
            }
        });
    }
    $results = [];
    foreach (range(1, $n) as $_) {
        [$i, $result] = $done->recv();
        $results[$i] = $result;
    }
    ksort($results);
    return array_values($results);
};

// Five tasks at once, each with a transaction and a nested one; the third rolls back.
Route::get('/cairo-test/tasks/tx/{r}', function (int $r) use ($db, $insert, $atOnce) {
    $levels = $atOnce(5, function (int $i) use ($r, $db, $insert): array {
        $id = $r * 1000 + $i * 10;
        $levels = [$db()->transactionLevel()];
        try {
            $db()->transaction(function () use ($id, $i, $r, $db, $insert, &$levels): void {
                $insert($id, $r);
                $levels[] = $db()->transactionLevel();
                $db()->transaction(function () use ($id, $r, $db, $insert, &$levels): void {
                    $insert($id + 1, $r);
                    $levels[] = $db()->transactionLevel();
                });
                $insert($id + 2, $r);
                if ($i === 3) {
                    throw new RuntimeException('task 3 gives up');
                }
            });
        } catch (RuntimeException) {
        }
        $levels[] = $db()->transactionLevel();
        return $levels;
    });
    return ['levels' => $levels, 'after' => $db()->transactionLevel()];
});

// What waits for a commit, in tasks at once while the request is in a transaction itself: the
// even tasks roll back, and the fifth is in no transaction, so nothing of its own waits.
Route::get('/cairo-test/tasks/commit/{r}', function (int $r) use ($db, $insert, $atOnce) {
    $db()->beginTransaction();
    $insert($r * 1000, $r);
    $own = 'waits';
    $db()->afterCommit(function () use (&$own): void {
        $own = 'ran';
    });
    $tasks = $atOnce(5, function (int $i) use ($r, $db, $insert): array {
        $said = [];
        // As a connection has it, and as Laravel's queue and events ask for it.
        $wait = static function (string $what) use ($db, &$said): void {
            $said += [$what => 'waits', "queued {$what}" => 'waits'];
            $db()->afterCommit(function () use (&$said, $what): void {
                $said[$what] = 'ran';
            });
            app('db.transactions')->addCallback(function () use (&$said, $what): void {
                $said["queued {$what}"] = 'ran';
            });
        };
        if ($i === 5) {
            $wait('alone');
            return [$said];
        }
        $inside = null;
        try {
            $db()->transaction(function () use ($i, $r, $insert, $wait, &$said, &$inside): void {
                $wait('one');
                $insert($r * 1000 + $i, $r);
                $inside = $said;
                if ($i % 2 === 0) {
                    throw new RuntimeException('gives up');
                }
            });
        } catch (RuntimeException) {
        }
        return [$inside, $said];
    });
    $before = $own;
    $db()->commit();
    return ['tasks' => $tasks, 'request' => [$before, $own]];
});

Route::get('/cairo-test/tasks/reset', function () use ($db) {
    $schema = $db()->getSchemaBuilder();
    $schema->dropIfExists('cairo_task_ids');
    $schema->create('cairo_task_ids', static function ($table): void {
        $table->id();
        $table->integer('who');
    });
    return ['ok' => true];
});

// The id of the row that each task inserted, while whoever listens to queries waits.
Route::get('/cairo-test/tasks/ids', function () use ($db, $atOnce) {
    $db()->listen(static fn () => usleep(random_int(1_000, 15_000)));
    return $atOnce(6, static function (int $i) use ($db): array {
        $id = $db()->table('cairo_task_ids')->insertGetId(['who' => $i]);
        return [$i, $db()->table('cairo_task_ids')->where('id', $id)->value('who')];
    });
});
