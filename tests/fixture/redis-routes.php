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

config([
    'database.redis.client' => 'predis',
    'database.redis.pooled' => [
        'host' => getenv('CAIRO_LARAVEL_TEST_REDIS_HOST'),
        'port' => getenv('CAIRO_LARAVEL_TEST_REDIS_PORT') ?: '6379',
        'database' => getenv('CAIRO_LARAVEL_TEST_REDIS_DB') ?: '15',
    ],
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
Route::get('/cairo-test/redis/tx', function () use ($redis) {
    $redis()->multi();
    $redis()->set('cairo:tx-ran', 'yes');
    return ['aborted' => $redis()->exec() === null];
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
Route::get('/cairo-test/redis/kept/class', fn () => ['class' => $kept::class]);

// Its own value, set and read back over a pause: from which client, and is it its own?
Route::get('/cairo-test/redis/kept/ids/{i}/{ms}', function (int $i, int $ms) use ($kept) {
    $kept->set("cairo:kept:{$i}", $i);
    $first = (int) $kept->executeRaw(['CLIENT', 'ID']);
    usleep($ms * 1000);
    return ['first' => $first, 'value' => (int) $kept->get("cairo:kept:{$i}")];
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
        $first = (int) $phpredis->client('id');
        usleep($ms * 1000);
        return ['class' => $phpredis::class, 'first' => $first, 'value' => (int) $phpredis->get("cairo:phpredis:{$i}")];
    });
}
