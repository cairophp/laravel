<?php

// Routes of tests/RedisPoolTest.php: a Redis connection named "pooled" on
// Predis to the server of CAIRO_LARAVEL_TEST_REDIS_HOST, and a cache store on it.

use Cairo\Laravel\Pools;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;

if (!getenv('CAIRO_LARAVEL_TEST_REDIS_HOST') || !class_exists(Predis\Client::class)) {
    return;
}

$server = [
    'host' => getenv('CAIRO_LARAVEL_TEST_REDIS_HOST'),
    'port' => getenv('CAIRO_LARAVEL_TEST_REDIS_PORT') ?: '6379',
    'database' => getenv('CAIRO_LARAVEL_TEST_REDIS_DB') ?: '15',
];
config([
    'database.redis.client' => getenv('CAIRO_LARAVEL_TEST_REDIS_CLIENT') ?: 'predis',
    'database.redis.pooled' => $server,
    // Predis returns error replies instead of throwing them.
    'database.redis.quiet' => $server + ['options' => ['exceptions' => false]],
    // Laravel 13 retries every command once when its connection was lost.
    'database.redis.retried' => $server + ['command_retries' => 1],
    // A user that may do anything but UNWATCH.
    'database.redis.no-unwatch' => $server + ['username' => 'cairo-no-unwatch', 'password' => 'cairo-no-unwatch-secret'],
    'cache.stores.pooled' => ['driver' => 'redis', 'connection' => 'pooled', 'lock_connection' => 'pooled'],
]);

$redis = static fn () => Redis::connection('pooled');
// The server's own name for the client a command came from.
$on = static fn (): int => (int) $redis()->executeRaw(['CLIENT', 'ID']);

Route::get('/cairo-test/redis/reset', fn () => ['ok' => (string) $redis()->flushdb() === 'OK']);

// Two commands with a pause between them: from which clients did they come?
Route::get('/cairo-test/redis/ids/{i}/{ms}', function (int $i, int $ms) use ($redis, $on) {
    $redis()->set("cairo:value:{$i}", $i);
    $first = $on();
    usleep($ms * 1000);
    return ['first' => $first, 'second' => $on(), 'value' => (int) $redis()->get("cairo:value:{$i}")];
});

// MULTI to EXEC as separate commands, with a pause in the middle.
Route::get('/cairo-test/redis/multi/{i}', function (int $i) use ($redis) {
    $redis()->multi();
    $redis()->set("cairo:multi:{$i}", $i);
    usleep(100_000);
    $redis()->incr("cairo:multi:{$i}");
    $done = $redis()->exec();
    return ['set' => (string) $done[0], 'incr' => $done[1], 'value' => (int) $redis()->get("cairo:multi:{$i}")];
});

// A transaction and a pipeline with a callback: the client is kept for the callback.
Route::get('/cairo-test/redis/callback/{i}', function (int $i) use ($redis) {
    $transaction = $redis()->transaction(function ($tx) use ($i): void {
        $tx->set("cairo:tx:{$i}", $i);
        $tx->incrby("cairo:tx:{$i}", 10);
    });
    $pipeline = $redis()->pipeline(function ($pipe) use ($i): void {
        $pipe->incr("cairo:tx:{$i}");
        $pipe->get("cairo:tx:{$i}");
    });
    return ['transaction' => $transaction[1], 'pipeline' => (int) $pipeline[1]];
});

// A request that ends between MULTI and EXEC.
Route::get('/cairo-test/redis/left-open/{i}', function (int $i) use ($redis) {
    $redis()->multi();
    return ['queued' => (string) $redis()->set("cairo:open:{$i}", $i)];
});

Route::get('/cairo-test/redis/get/{key}', fn (string $key) => ['value' => $redis()->get("cairo:{$key}")]);

Route::get('/cairo-test/redis/cache/{i}', function (int $i) {
    $cache = Cache::store('pooled');
    $cache->put("value:{$i}", $i, 60);
    $lock = $cache->lock("lock:{$i}", 5);
    $locked = $lock->get();
    usleep(50_000);
    $again = $cache->lock("lock:{$i}", 5)->get();
    $lock->release();
    return ['value' => (int) $cache->get("value:{$i}"), 'locked' => $locked, 'again' => $again, 'added' => $cache->increment("count:{$i}", 3)];
});

Route::get('/cairo-test/redis/stats', fn () => array_values(Pools::stats()));

// A request that moves its client to another database, and writes there.
Route::get('/cairo-test/redis/moved', function () use ($redis) {
    $redis()->select(14);
    $redis()->set('cairo:moved', 'in 14');
    return ['value' => $redis()->get('cairo:moved')];
});

// The same move, sent as a raw command.
Route::get('/cairo-test/redis/moved-raw', function () use ($redis) {
    $redis()->executeRaw(['SELECT', '14']);
    $redis()->set('cairo:moved-raw', 'in 14');
    return ['value' => $redis()->get('cairo:moved-raw')];
});

// A request that names its client.
Route::get('/cairo-test/redis/named', function () use ($redis) {
    $redis()->command('client', ['SETNAME', 'cairo-test']);
    return ['name' => $redis()->command('client', ['GETNAME'])];
});

Route::get('/cairo-test/redis/name', fn () => ['name' => $redis()->command('client', ['GETNAME'])]);

// CLIENT's questions with a pause between them: they change nothing of the client.
Route::get('/cairo-test/redis/asked/{ms}', function (int $ms) use ($redis) {
    $first = (int) $redis()->command('client', ['ID']);
    $redis()->command('client', ['info']);
    usleep($ms * 1000);
    return ['first' => $first, 'second' => (int) $redis()->command('client', ['id'])];
});

// A command of a cluster's that changes the client (READONLY, READWRITE, ASKING), on the
// client of the request; a server without cluster support refuses it, after it was sent.
Route::get('/cairo-test/redis/cluster/{command}', function (string $command) use ($redis) {
    $id = (int) $redis()->command('client', ['ID']);
    try {
        $redis()->executeRaw([strtoupper($command)]);
    } catch (Throwable) {
    }
    return ['id' => $id];
});

// The same move inside the callback of a pipeline and of a transaction.
Route::get('/cairo-test/redis/moved-in/{how}', function (string $how) use ($redis) {
    $redis()->{$how}(function ($queue) use ($how): void {
        $queue->select(14);
        $queue->set("cairo:moved-in-{$how}", 'in 14');
    });
    return ['ok' => true];
});

// The same move, sent raw with the argument's name.
Route::get('/cairo-test/redis/moved-raw-named', function () use ($redis) {
    $redis()->executeRaw(arguments: ['SELECT', '14']);
    return ['value' => $redis()->set('cairo:moved-raw-named', 'in 14') !== null];
});

// The same move on the client itself, which the request has for its own.
Route::get('/cairo-test/redis/moved-bare', function () use ($redis) {
    $client = $redis()->client();
    $client->select(14);
    $client->set('cairo:moved-bare', 'in 14');
    return ['value' => $client->get('cairo:moved-bare')];
});

// A name given with arguments whose keys are not in the order they are sent in.
Route::get('/cairo-test/redis/named-out-of-order', function () use ($redis) {
    $redis()->command('client', [1 => 'SETNAME', 0 => 'LIST']);
    return ['name' => $redis()->command('client', ['GETNAME'])];
});

// A client that only listens from here on, by a raw command.
Route::get('/cairo-test/redis/listened', function () use ($redis) {
    $redis()->executeRaw(['SUBSCRIBE', 'cairo-test']);
    return ['ok' => true];
});

// A MULTI that a pipeline's callback began and did not end.
Route::get('/cairo-test/redis/left-open-in-pipeline/{i}', function (int $i) use ($redis) {
    $redis()->pipeline(function ($pipe) use ($i): void {
        $pipe->multi();
        $pipe->set("cairo:open-pipe:{$i}", $i);
    });
    return ['ok' => true];
});

// UNWATCH inside MULTI is queued: the transaction goes on, with a pause in the middle.
Route::get('/cairo-test/redis/multi-unwatch/{i}', function (int $i) use ($redis) {
    $redis()->multi();
    $redis()->unwatch();
    usleep(100_000);
    $redis()->set("cairo:multi:{$i}", $i);
    $redis()->incr("cairo:multi:{$i}");
    $done = $redis()->exec();
    return ['incr' => $done[2], 'value' => (int) $redis()->get("cairo:multi:{$i}")];
});

// A DISCARD that Redis refuses (no MULTI) after a WATCH and a write of the watched
// key: the WATCH goes on, and would abort the next transaction on that client.
Route::get('/cairo-test/redis/discard-refused', function () use ($redis) {
    $redis()->watch('cairo:watched');
    $redis()->set('cairo:watched', 'changed');
    try {
        $redis()->discard();
    } catch (Throwable) {
    }
    return ['ok' => true];
});

// A transaction on whatever client the pool gives: aborted where a WATCH was left on it.
Route::get('/cairo-test/redis/tx/{name?}', function (string $name = 'pooled') {
    $c = Redis::connection($name);
    $c->multi();
    $c->set('cairo:tx-ran', 'yes');
    return ['aborted' => $c->exec() === null];
});

// A pipeline whose EXEC comes before its WATCH, and a write of the watched key: the WATCH
// goes on after the pipeline, for the request's own transaction ("exec") too.
Route::get('/cairo-test/redis/pipeline-watch/{then?}', function (?string $then = null) use ($redis) {
    $redis()->pipeline(function ($pipe): void {
        $pipe->multi();
        $pipe->set('cairo:tx-ran', 'no');
        $pipe->exec();
        $pipe->watch('cairo:watched');
    });
    $redis()->set('cairo:watched', 'changed');
    if ($then !== 'exec') {
        return ['ok' => true];
    }
    $redis()->multi();
    $redis()->set('cairo:tx-ran', 'yes');
    return ['aborted' => $redis()->exec() === null];
});

// discard-refused on "quiet": Predis returns the refusal, and no exception tells of it. The
// WATCH goes on for the request's own transaction ("exec").
Route::get('/cairo-test/redis/discard-returned/{then?}', function (?string $then = null) {
    $quiet = Redis::connection('quiet');
    $quiet->watch('cairo:watched');
    $quiet->set('cairo:watched', 'changed');
    $refused = (string) $quiet->discard();
    if ($then !== 'exec') {
        return ['discard' => $refused];
    }
    $quiet->multi();
    $quiet->set('cairo:tx-ran', 'yes');
    return ['discard' => $refused, 'aborted' => $quiet->exec() === null];
});

// The client of "no-unwatch" a request had, after a WATCH that a pipeline's EXEC seems to end.
Route::get('/cairo-test/redis/unwatch-refused/{how}', function (string $how) {
    if ($how === 'watch') {
        $admin = new Predis\Client(['host' => getenv('CAIRO_LARAVEL_TEST_REDIS_HOST'), 'port' => getenv('CAIRO_LARAVEL_TEST_REDIS_PORT') ?: '6379']);
        $admin->executeRaw(['ACL', 'SETUSER', 'cairo-no-unwatch', 'on', '>cairo-no-unwatch-secret', '~*', '&*', '+@all', '-unwatch']);
        $admin->disconnect();
    }
    $c = Redis::connection('no-unwatch');
    $id = (int) $c->executeRaw(['CLIENT', 'ID']);
    if ($how === 'watch') {
        $c->pipeline(function ($pipe): void {
            $pipe->multi();
            $pipe->exec();
            $pipe->watch('cairo:watched');
        });
    }
    return ['id' => $id];
});

// A command that Laravel 13 retries ("retried"), whose connection is cut while it waits, as a
// task of the same request has a MULTI open on a client of its own.
Route::get('/cairo-test/redis/retried', function () {
    $c = Redis::connection('retried');
    $mine = (int) $c->executeRaw(['CLIENT', 'ID']);
    $task = Cairo\async(function () use ($c, $mine): array {
        usleep(200_000);
        $c->multi();
        $c->set('cairo:retried', 'task');
        $admin = new Predis\Client(['host' => getenv('CAIRO_LARAVEL_TEST_REDIS_HOST'), 'port' => getenv('CAIRO_LARAVEL_TEST_REDIS_PORT') ?: '6379']);
        $admin->executeRaw(['CLIENT', 'KILL', 'ID', (string) $mine]);
        $admin->disconnect();
        usleep(300_000);
        return array_map('strval', (array) $c->exec());
    });
    try {
        $got = $c->blpop(['cairo:nothing'], 1);
        $got = is_object($got) ? (string) $got : $got;
    } catch (Predis\Connection\ConnectionException) {
        $got = 'lost';   // Laravel 12, which does not retry
    }
    return ['blpop' => $got, 'task' => Cairo\await($task)];
});

// MULTI from separate commands, and a pipeline whose callback queues the EXEC and throws.
Route::get('/cairo-test/redis/pipeline-throws/{i}', function (int $i) use ($redis) {
    $redis()->multi();
    $redis()->set("cairo:pipe-throws:{$i}", $i);
    try {
        $redis()->pipeline(function ($pipe): void {
            $pipe->exec();
            throw new RuntimeException('the app\'s');
        });
    } catch (RuntimeException) {
    }
    return ['ok' => true];
});

// A fluent transaction left unexecuted, while a task of the same request runs a
// transaction of its own on its own client.
Route::get('/cairo-test/redis/two-fibers/{i}', function (int $i) use ($redis) {
    $tx = $redis()->transaction();
    $tx->set("cairo:first:{$i}", $i);
    Cairo\await(Cairo\async(function () use ($redis, $i): void {
        $redis()->multi();
        $redis()->set("cairo:second:{$i}", $i);
        $redis()->exec();
    }));
    return ['ok' => true];
});

// A command that its context's deadline cut off.
Route::get('/cairo-test/redis/cut', function () use ($redis) {
    try {
        Cairo\Context::current()->withTimeout(0.05)->run(fn () => $redis()->blpop(['cairo:nothing'], 1));
    } catch (Cairo\Context\DeadlineExceeded) {
    }
    return ['ok' => true];
});

// tests/PhpRedisTest.php, which sets CAIRO_LARAVEL_TEST_REDIS_CLIENT=phpredis: what a request
// sees on a phpredis connection that it takes itself, "pooled" or "persistent" (its config asks
// for pconnect), after a SELECT, a MULTI or a WATCH, and a pause.
if (config('database.redis.client') === 'phpredis' && extension_loaded('redis')) {
    // In its own options, which Laravel's connector reads last: a new app's shared options say 'persistent' => false.
    config(['database.redis.persistent' => config('database.redis.pooled') + ['options' => ['persistent' => true, 'persistent_id' => 'cairo-test']]]);
    // CAIRO_LARAVEL_TEST_PHPREDIS_BARE: a phpredis connection made by hand, with no connector, that an object keeps.
    if (getenv('CAIRO_LARAVEL_TEST_PHPREDIS_BARE')) {
        $bare = (new Illuminate\Redis\Connections\PhpRedisConnection(new \Redis()))->setName('bare');
        Route::get('/cairo-test/phpredis/bare', fn () => ['class' => $bare::class]);
    }
    // The clients on the tests' database that are still open, counted on a client of the route's own.
    Route::get('/cairo-test/phpredis-open', function () {
        usleep(100_000);   // the request before closes its client after its answer was sent
        $admin = new \Redis();
        $admin->connect((string) getenv('CAIRO_LARAVEL_TEST_REDIS_HOST'), (int) (getenv('CAIRO_LARAVEL_TEST_REDIS_PORT') ?: 6379));
        $mine = (int) $admin->client('id');
        $db = (int) (getenv('CAIRO_LARAVEL_TEST_REDIS_DB') ?: 15);
        $open = array_filter($admin->client('list'), static fn (array $c): bool => (int) $c['db'] === $db && (int) $c['id'] !== $mine);
        $admin->close();
        return ['open' => count($open)];
    });
    Route::get('/cairo-test/phpredis/{name}/{how}/{ms}', function (string $name, string $how, int $ms) {
        if ($how === 'late') {
            usleep(100_000);   // after the request beside it began its pause
        }
        if ($how === 'txn') {
            // The clients of the requests before go back to phpredis once PHP frees them, which
            // its cycle collector does when it runs: here, so that one would be at hand now.
            gc_collect_cycles();
        }
        // "registered": the connection that a provider's register() gave a service (tests/fixture/register.php).
        $c = $name === 'registered' ? app('cairo-test.registered') : Redis::connection($name);
        $id = (int) $c->executeRaw(['CLIENT', 'ID']);
        if ($how === 'leftwatch') {
            $c->client()->watch('cairo:phpredis:watched');   // and the request ends with it
            return ['id' => $id];
        }
        if ($how === 'touch') {
            $c->set('cairo:phpredis:watched', (string) microtime(true));
            return ['id' => $id];
        }
        if ($how === 'txn') {
            $c->client()->multi();
            $c->client()->set('cairo:phpredis:txn', 'y');
            return ['id' => $id, 'exec' => $c->client()->exec()];
        }
        if ($how === 'select') {
            $c->select(13);
        } elseif ($how === 'multi') {
            $c->client()->multi();
            $c->client()->incr('cairo:phpredis:multi');
        }
        usleep($ms * 1000);
        if ($how === 'multi') {
            $c->client()->exec();
        }
        preg_match('/\bdb=(\d+)/', (string) $c->executeRaw(['CLIENT', 'INFO']), $db);
        $c->set('cairo:phpredis:probe', 'x');
        return ['id' => $id, 'db' => (int) ($db[1] ?? -1), 'get' => $c->get('cairo:phpredis:probe')];
    });
}

// The rest is for tests/RedisKeptTest.php, which sets CAIRO_LARAVEL_TEST_REDIS_KEPT: the pool
// of a connection that boot took would be one more in what the other tests count.
if (!getenv('CAIRO_LARAVEL_TEST_REDIS_KEPT')) {
    return;
}

// A connection that boot took and an object keeps for every request, as a package's
// service does when its provider resolves it in boot(). The routes file is loaded while
// the app boots. CAIRO_LARAVEL_TEST_BOOT_MOVE has boot move it to database 14 and name
// it, CAIRO_LARAVEL_TEST_BOOT_AUTH log it in as a user of its own, and
// CAIRO_LARAVEL_TEST_BOOT_HELLO send it HELLO.
$kept = Redis::connection('pooled');
if (getenv('CAIRO_LARAVEL_TEST_BOOT_MOVE')) {
    $kept->select(14);
    // client() is Laravel's own method, which returns the Predis client: the command goes by name.
    $kept->command('client', ['SETNAME', 'cairo-boot']);
}
if (getenv('CAIRO_LARAVEL_TEST_BOOT_AUTH')) {
    $admin = new Predis\Client(['host' => getenv('CAIRO_LARAVEL_TEST_REDIS_HOST'), 'port' => getenv('CAIRO_LARAVEL_TEST_REDIS_PORT') ?: '6379']);
    $admin->executeRaw(['ACL', 'SETUSER', 'cairo-boot-user', 'on', '>cairo-boot-secret', '~*', '&*', '+@all']);
    $admin->disconnect();
    $kept->auth('cairo-boot-user', 'cairo-boot-secret');
}
if (getenv('CAIRO_LARAVEL_TEST_BOOT_HELLO')) {
    $kept->executeRaw(['HELLO', '2']);
}
// CAIRO_LARAVEL_TEST_BOOT_CLIENT: a service keeps the connection's Predis client itself.
$keptClient = getenv('CAIRO_LARAVEL_TEST_BOOT_CLIENT') ? $kept->client() : null;
// CAIRO_LARAVEL_TEST_BOOT_COMMAND: boot sends a command, so the pool has a client made at boot.
if (getenv('CAIRO_LARAVEL_TEST_BOOT_COMMAND')) {
    $kept->get('cairo:boot');
}
// CAIRO_LARAVEL_TEST_BOOT_MULTI: boot begins a transaction that it never ends (in the
// server: artisan, which starts it, loads the routes too).
if (getenv('CAIRO_LARAVEL_TEST_BOOT_MULTI') && extension_loaded('cairo')) {
    $kept->command('multi');
}
Route::get('/cairo-test/redis/kept/class', fn () => ['class' => $kept::class]);
// The pool of the kept connection alone: what it holds, with no request of its own on it.
Route::get('/cairo-test/redis/kept/pool', fn () => (fn () => $this->pool->stats())->call($kept));

// Its own value, set and read back over a pause: from which client, and is it its own?
Route::get('/cairo-test/redis/kept/ids/{i}/{ms}', function (int $i, int $ms) use ($kept) {
    $kept->set("cairo:kept:{$i}", $i);
    $first = (int) $kept->executeRaw(['CLIENT', 'ID']);
    usleep($ms * 1000);
    return ['first' => $first, 'value' => (int) $kept->get("cairo:kept:{$i}")];
});

// The same on the Predis client that boot's service keeps.
Route::get('/cairo-test/redis/kept-client/ids/{i}/{ms}', function (int $i, int $ms) use ($keptClient) {
    $keptClient->set("cairo:kept:{$i}", $i);
    $first = (int) $keptClient->executeRaw(['CLIENT', 'ID']);
    usleep($ms * 1000);
    return ['first' => $first, 'value' => (int) $keptClient->get("cairo:kept:{$i}")];
});

// A command on the connection that a request resolves, and the server closing every
// client's connection (as a restart of Redis does), from a client of its own.
Route::get('/cairo-test/redis/kept/ping', fn () => ['got' => $redis()->get('cairo:boot')]);
// The clients on the tests' database only (the server's other clients are none of the tests').
$testDb = (string) (getenv('CAIRO_LARAVEL_TEST_REDIS_DB') ?: '15');
$named = static function () use ($testDb): array {
    $admin = new Predis\Client(['host' => getenv('CAIRO_LARAVEL_TEST_REDIS_HOST'), 'port' => getenv('CAIRO_LARAVEL_TEST_REDIS_PORT') ?: '6379']);
    $clients = [];
    foreach (explode("\n", trim((string) $admin->executeRaw(['CLIENT', 'LIST']))) as $line) {
        parse_str(str_replace(' ', '&', $line), $client);
        if (($client['db'] ?? '') === $testDb && !str_contains($client['cmd'] ?? '', 'client|list')) {
            $clients[] = $client;
        }
    }
    return [$admin, $clients];
};
Route::get('/cairo-test/redis/kill-clients', function () use ($named) {
    [$admin, $clients] = $named();
    foreach ($clients as $client) {
        $admin->executeRaw(['CLIENT', 'KILL', 'ID', $client['id']]);
    }
    $admin->disconnect();
    return ['killed' => count($clients)];
});
Route::get('/cairo-test/redis/test-clients', function () use ($named) {
    [$admin, $clients] = $named();
    $admin->disconnect();
    return array_map(static fn (array $c): array => ['id' => (int) $c['id'], 'flags' => $c['flags'], 'multi' => (int) $c['multi']], $clients);
});

// The database, the name and the user of the client a request's command goes to: on
// the kept connection, and on the connection that the request resolves itself.
$where = static function ($connection): array {
    preg_match('/\bdb=(\d+)/', (string) $connection->executeRaw(['CLIENT', 'INFO']), $db);
    return ['db' => (int) ($db[1] ?? -1), 'name' => $connection->executeRaw(['CLIENT', 'GETNAME']), 'user' => $connection->executeRaw(['ACL', 'WHOAMI'])];
};
Route::get('/cairo-test/redis/kept/where', fn () => $where($kept));
Route::get('/cairo-test/redis/where', fn () => $where($redis()));

// A phpredis connection that boot took and an object keeps, when the server's PHP has
// phpredis: no pool takes it, so it is closed before the app is kept.
if (extension_loaded('redis')) {
    $phpredis = (new Illuminate\Redis\RedisManager(app(), 'phpredis', ['pooled' => config('database.redis.pooled')]))->connection('pooled');
    $phpredis->set('cairo:phpredis:boot', 'boot');
    Route::get('/cairo-test/redis/phpredis/ids/{i}/{ms}', function (int $i, int $ms) use ($phpredis) {
        $phpredis->set("cairo:phpredis:{$i}", $i);
        $first = (int) $phpredis->executeRaw(['CLIENT', 'ID']);
        usleep($ms * 1000);
        return ['class' => $phpredis::class, 'first' => $first, 'value' => (int) $phpredis->get("cairo:phpredis:{$i}")];
    });
}
