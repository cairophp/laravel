<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use Cairo\Laravel\Redis\PooledPredisConnection;
use PHPUnit\Framework\Attributes\Group;

/**
 * A Redis connection that boot took and an object keeps for every request
 * (tests/fixture/redis-routes.php, $kept). Needs a Redis server
 * (CAIRO_LARAVEL_TEST_REDIS_HOST) and predis/predis in the test app.
 */
final class RedisKeptTest extends ServerCase
{
    /** The pools are there before the providers boot: what boot takes is a pooled connection. */
    public function testAConnectionTakenAtBootIsPooled(): void
    {
        $this->serve('--pool=request', '--pool-max=2');
        self::assertSame(['class' => PooledPredisConnection::class], $this->json('/cairo-test/redis/kept/class'));
    }

    /**
     * Fifty requests at once on one thread, each with its own value over a pause, on
     * the connection that boot took, which a warm request used before the app was kept:
     * each reads its own value, from one of the pool's clients.
     */
    public function testRequestsOnAConnectionTakenAtBootReadTheirOwn(): void
    {
        $this->env['CAIRO_WARM'] = '/cairo-test/redis/kept/ids/0/0';
        $this->serve('--pool=request', '--pool-max=4', '--in-flight=50');
        $answers = $this->all(array_map(static fn (int $i): string => "/cairo-test/redis/kept/ids/{$i}/100", range(1, 50)));
        foreach ($answers as $n => $answer) {
            self::assertSame($n + 1, $answer['value'], 'a request read another request\'s value');
        }
        self::assertLessThanOrEqual(4, count(array_unique(array_column($answers, 'first'))));
    }

    /**
     * With the pools off, the connection that boot took and a warm request used is
     * closed before the app is kept: each request connects for itself.
     */
    public function testAConnectionTakenAtBootIsEachRequestsWithThePoolsOff(): void
    {
        $this->env['CAIRO_WARM'] = '/cairo-test/redis/kept/ids/0/0';
        $this->serve('--pool=off', '--in-flight=50');
        $answers = $this->all(array_map(static fn (int $i): string => "/cairo-test/redis/kept/ids/{$i}/100", range(1, 50)));
        foreach ($answers as $n => $answer) {
            self::assertSame($n + 1, $answer['value'], 'a request read another request\'s value');
        }
        self::assertCount(50, array_unique(array_column($answers, 'first')), 'requests shared a socket');
    }

    /**
     * The database and the name that boot gave the connection are those of every client
     * its requests get, fifty at once on one thread included; a connection to the same
     * server that a request resolves has its config's.
     */
    public function testABootTimeSelectAndNameAreTheConnections(): void
    {
        $this->env['CAIRO_LARAVEL_TEST_BOOT_MOVE'] = '1';
        $this->serve('--pool=request', '--pool-max=4', '--in-flight=50');
        foreach ($this->all(array_fill(0, 50, '/cairo-test/redis/kept/where')) as $where) {
            self::assertSame(['db' => 14, 'name' => 'cairo-boot', 'user' => 'default'], $where);
        }
        $own = $this->json('/cairo-test/redis/where');
        self::assertSame((int) (getenv('CAIRO_LARAVEL_TEST_REDIS_DB') ?: 15), $own['db']);
        self::assertNotSame('cairo-boot', $own['name']);
        $answers = $this->all(array_map(static fn (int $i): string => "/cairo-test/redis/kept/ids/{$i}/100", range(1, 50)));
        foreach ($answers as $n => $answer) {
            self::assertSame($n + 1, $answer['value'], 'a request read another request\'s value');
        }
    }

    /** The user that boot logged the connection in as is the user of every client its requests get. */
    public function testABootTimeAuthIsTheConnections(): void
    {
        $this->env['CAIRO_LARAVEL_TEST_BOOT_AUTH'] = '1';
        $this->serve('--pool=request', '--pool-max=2');
        self::assertSame('cairo-boot-user', $this->json('/cairo-test/redis/kept/where')['user']);
        self::assertSame('default', $this->json('/cairo-test/redis/where')['user']);
    }

    /** A change that no config can say (HELLO) is told, by the command's name alone. */
    public function testABootTimeChangeThatCannotBeCarriedIsTold(): void
    {
        $this->env['CAIRO_LARAVEL_TEST_BOOT_HELLO'] = '1';
        $this->serve('--pool=request', '--pool-max=2');
        self::assertSame(15, $this->json('/cairo-test/redis/kept/where')['db']);
        // Once for each app that booted (the warm one and the thread's), with no argument of HELLO's.
        $said = self::$server->getOutput() . self::$server->getErrorOutput();
        self::assertStringContainsString('the Redis connection \\"pooled\\" was sent HELLO while the app booted', $said);
        self::assertStringNotContainsString('HELLO 2', $said);
    }

    /**
     * A phpredis connection that boot took (no pool takes one) is closed before the app
     * is kept: fifty requests at once on one thread each connect for themselves and read
     * their own value. Needs a cairo binary whose PHP has phpredis, which a release's has not.
     */
    #[Group('phpredis')]
    public function testAPhpRedisConnectionTakenAtBootIsEachRequests(): void
    {
        $this->serve('--pool=request', '--in-flight=50');
        if ($this->get('/cairo-test/redis/phpredis/ids/0/0')[0] === 404) {
            self::markTestSkipped('the cairo binary\'s PHP has no phpredis');
        }
        $answers = $this->all(array_map(static fn (int $i): string => "/cairo-test/redis/phpredis/ids/{$i}/100", range(1, 50)));
        foreach ($answers as $n => $answer) {
            self::assertSame($n + 1, $answer['value'], 'a request read another request\'s value');
        }
        self::assertCount(50, array_unique(array_column($answers, 'first')), 'requests shared a socket');
    }

    /**
     * The Predis client that a service took from the connection at boot (client()) and
     * keeps: fifty requests at once on one thread, after a warm request used it, each
     * read their own value over a pause.
     */
    public function testAClientTakenAtBootReadsEachRequestsOwn(): void
    {
        $this->env['CAIRO_LARAVEL_TEST_BOOT_CLIENT'] = '1';
        $this->env['CAIRO_WARM'] = '/cairo-test/redis/kept-client/ids/0/0';
        $this->serve('--pool=request', '--pool-max=4', '--in-flight=50');
        $answers = $this->all(array_map(static fn (int $i): string => "/cairo-test/redis/kept-client/ids/{$i}/100", range(1, 50)));
        foreach ($answers as $n => $answer) {
            self::assertSame($n + 1, $answer['value'], 'a request read another request\'s value');
        }
    }

    /**
     * A connection that boot sent a command on, whose clients the server then closes all
     * at once: at most one request fails, and the rest are answered as before.
     */
    public function testABootTimeCommandLeavesNoClientThatStaysClosed(): void
    {
        $this->env['CAIRO_LARAVEL_TEST_BOOT_COMMAND'] = '1';
        $this->serve('--pool=request', '--pool-max=2');
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(200, $this->get('/cairo-test/redis/kept/ping')[0]);
        }
        self::assertGreaterThan(0, $this->json('/cairo-test/redis/kill-clients')['killed']);
        $failed = 0;
        for ($i = 0; $i < 10; $i++) {
            $failed += $this->get('/cairo-test/redis/kept/ping')[0] === 200 ? 0 : 1;
        }
        self::assertLessThanOrEqual(1, $failed, "{$failed} of 10 requests failed after the server closed its clients");
        self::assertSame(200, $this->get('/cairo-test/redis/kept/ping')[0]);
    }

    /**
     * A transaction that boot began and never ended: its client is no request's, and is
     * neither held for boot by the pool nor left open on the server.
     */
    public function testAClientThatBootLeftInTheMiddleIsClosed(): void
    {
        $this->env['CAIRO_LARAVEL_TEST_BOOT_MULTI'] = '1';
        $this->serve('--pool=request', '--pool-max=2');
        self::assertSame(200, $this->get('/cairo-test/redis/kept/ping')[0]);
        foreach ($this->json('/cairo-test/redis/test-clients') as $client) {
            self::assertSame(-1, $client['multi'], 'a client is left in a transaction: ' . json_encode($client));
        }
        $pool = $this->json('/cairo-test/redis/kept/pool');
        self::assertGreaterThan(0, $pool['open'], 'the kept connection\'s pool made no client: ' . json_encode($pool));
        self::assertSame($pool['open'], $pool['idle'], 'a client is held with no request: ' . json_encode($pool));
    }

    private function serve(string ...$options): void
    {
        if (!getenv('CAIRO_LARAVEL_TEST_REDIS_HOST')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_REDIS_HOST (a Redis server whose database 15 may be flushed)');
        }
        $this->env['CAIRO_LARAVEL_TEST_REDIS_KEPT'] = '1';
        $this->start(...$options);
        if ($this->get('/cairo-test/redis/reset')[0] === 404) {
            self::markTestSkipped('the test app has no predis/predis');
        }
    }

    /**
     * @param list<string> $paths
     * @return list<array<string, mixed>>
     */
    private function all(array $paths): array
    {
        return array_map(
            static fn (string $answer): array => json_decode($answer, true, 512, JSON_THROW_ON_ERROR),
            $this->atOnce($paths)
        );
    }
}
