<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use Cairo\Laravel\Redis\PooledPredisConnection;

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
     * A database and a name that boot gave the connection are boot's own client's: a
     * request's command goes to a client of the pool, in the connection's configured
     * database and with the name a new client has.
     */
    public function testABootTimeSelectAndNameStayWithBoot(): void
    {
        $this->env['CAIRO_LARAVEL_TEST_BOOT_MOVE'] = '1';
        $this->serve('--pool=request', '--pool-max=2');
        $where = $this->json('/cairo-test/redis/kept/where');
        self::assertSame((int) (getenv('CAIRO_LARAVEL_TEST_REDIS_DB') ?: 15), $where['db']);
        self::assertNotSame('cairo-boot', $where['name']);
    }

    private function serve(string ...$options): void
    {
        if (!getenv('CAIRO_LARAVEL_TEST_REDIS_HOST')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_REDIS_HOST (a Redis server whose database 15 may be flushed)');
        }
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
