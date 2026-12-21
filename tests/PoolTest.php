<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Database connections from pools of the thread (Cairo\Laravel\Database).
 * Needs a MySQL, MariaDB or PostgreSQL database: CAIRO_LARAVEL_TEST_DB_DATABASE,
 * with _DRIVER (mysql), _HOST, _PORT, _USERNAME and _PASSWORD beside it.
 */
final class PoolTest extends ServerCase
{
    /** @return array<string, array{0: string}> how long a request keeps its connection */
    public static function holds(): array
    {
        return ['request' => ['request'], 'statement' => ['statement']];
    }

    /**
     * The warm request makes both connections before the thread's app is
     * kept, which is when each is disconnected: Laravel 12's transactions
     * manager failed for the second one once it had been told of the first.
     */
    public function testAnAppWithTwoPooledConnectionsBoots(): void
    {
        $this->env['CAIRO_WARM'] = '/cairo-test/pool/two';
        $this->serve('request', 8);
        [$status, $body] = $this->get('/cairo-test/pool/two');
        self::assertSame(200, $status, $body);
        self::assertSame(['pooled' => 1, 'pooled_too' => 2], json_decode($body, true));
    }

    public function testRequestsAtOnceEachHaveTheirOwnConnection(): void
    {
        $this->serve('request', 8);
        $answers = $this->all(array_fill(0, 8, '/cairo-test/pool/ids/100'));
        foreach ($answers as $answer) {
            self::assertSame($answer['first'], $answer['second'], 'a request changed connections between two statements');
        }
        self::assertCount(8, array_unique(array_column($answers, 'first')), 'two requests at once had one connection');
        $this->assertAllBack(8);
    }

    public function testMoreRequestsThanConnectionsTakeTurns(): void
    {
        $this->serve('request', 2);
        $start = microtime(true);
        $answers = $this->all(array_fill(0, 8, '/cairo-test/pool/ids/100'));
        $took = microtime(true) - $start;
        self::assertLessThanOrEqual(2, count(array_unique(array_column($answers, 'first'))));
        // 8 requests that each keep a connection for 100 ms, 2 at a time.
        self::assertGreaterThan(0.35, $took, sprintf('took %.2fs: more than 2 connections were in use', $took));
        $this->assertAllBack(2);
    }

    public function testAStatementGivesItsConnectionBack(): void
    {
        $this->serve('statement', 2);
        $this->json('/cairo-test/pool/ids/0');
        $start = microtime(true);
        $answers = $this->all(array_fill(0, 8, '/cairo-test/pool/ids/300'));
        $took = microtime(true) - $start;
        self::assertLessThanOrEqual(2, count(array_unique([...array_column($answers, 'first'), ...array_column($answers, 'second')])));
        // The pause of a request holds no connection: 8 of them overlap on 2 connections.
        self::assertLessThan(0.9, $took, sprintf('took %.2fs: requests waited for a connection during their pause', $took));
        $this->assertAllBack(2);
    }

    #[DataProvider('holds')]
    public function testATransactionKeepsItsConnectionAndItsRows(string $hold): void
    {
        $this->serve($hold, 8);
        $this->json('/cairo-test/pool/reset');
        foreach ($this->all(array_map(static fn (int $i): string => "/cairo-test/pool/tx/{$i}", range(1, 8))) as $n => $answer) {
            self::assertSame(['same' => true, 'seen' => 2, 'inner' => 2, 'after' => 0], $answer, 'request ' . ($n + 1));
        }
        // The odd ones rolled back, with their nested transaction.
        self::assertSame([2, 4, 6, 8, 1002, 1004, 1006, 1008], $this->json('/cairo-test/pool/rows'));
        $this->assertAllBack(8);
    }

    #[DataProvider('holds')]
    public function testATransactionLeftOpenEndsWithItsRequest(string $hold): void
    {
        $this->serve($hold, 1, '--in-flight=1');
        $this->json('/cairo-test/pool/reset');
        self::assertSame(['level' => 1], $this->json('/cairo-test/pool/left-open/1'));
        // The same app and the same connection serve the next request.
        self::assertSame(['before' => 0, 'after' => 0], $this->json('/cairo-test/pool/insert/2'));
        self::assertSame([2], $this->json('/cairo-test/pool/rows'));
    }

    public function testConcurrentTasksQueryOnConnectionsOfTheirOwn(): void
    {
        $this->serve('request', 4);
        $answer = $this->json('/cairo-test/pool/concurrency');
        self::assertLessThan(500, $answer['ms'], 'three queries of 200 ms did not overlap');
        self::assertCount(3, array_unique($answer['tasks']), 'two tasks at once had one connection');
        self::assertNotContains($answer['mine'], $answer['tasks'], "a task ran on the request's connection");
        self::assertSame($answer['mine'], $answer['still'], 'the request lost its connection to a task');
        $this->assertAllBack(4);
    }

    public function testTheTasksOfRequestsThatEachKeepAConnectionGetTheirs(): void
    {
        if (!getenv('CAIRO_LARAVEL_TEST_DB_DATABASE')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_DB_DATABASE (a MySQL, MariaDB or PostgreSQL database)');
        }
        // As many requests as the thread takes, with the pool it has when nobody names a number.
        $this->start('--in-flight=8', '--pool=request');
        $start = microtime(true);
        $answers = $this->all(array_fill(0, 8, '/cairo-test/pool/tasks/100'));
        $took = microtime(true) - $start;
        $connections = [];
        foreach ($answers as $answer) {
            self::assertCount(2, $answer['tasks']);
            array_push($connections, $answer['mine'], ...$answer['tasks']);
        }
        // Each request has its connection for all of its 100 ms, so its tasks ran on others.
        self::assertGreaterThan(8, count(array_unique($connections)));
        self::assertLessThan(5.0, $took, sprintf('took %.2fs: tasks waited for the connections of requests that waited for them', $took));
        $this->assertAllBack(16);
    }

    /**
     * A connection that boot resolved, or ran a query on, in either way of holding: requests at
     * once each run on a connection of their own, and the pool is the thread's, reused from one
     * request to the next.
     */
    #[DataProvider('bootTimeUses')]
    public function testAConnectionThatBootUsedIsTheThreadsPool(string $boot, string $hold): void
    {
        $this->env['CAIRO_LARAVEL_TEST_BOOT_DB'] = $boot;
        $this->serve($hold, 4);
        $held = array_column($this->all(array_fill(0, 4, '/cairo-test/pool/held/300')), 'on');
        self::assertCount(4, array_unique($held), 'requests at once ran on one connection: ' . implode(', ', $held));
        $ids = [];
        for ($i = 0; $i < 40; $i++) {
            $ids[] = $this->json('/cairo-test/pool/ids/0')['first'];
        }
        self::assertLessThanOrEqual(4, count(array_unique($ids)), sprintf('40 requests one after another ran on %d connections', count(array_unique($ids))));
    }

    /** @return iterable<string, array{string, string}> */
    public static function bootTimeUses(): iterable
    {
        foreach (['resolve', 'query'] as $boot) {
            foreach (['request', 'statement'] as $hold) {
                yield "{$boot} at boot, hold {$hold}" => [$boot, $hold];
            }
        }
    }

    private function serve(string $hold, int $max, string $concurrency = '--in-flight=8'): void
    {
        if (!getenv('CAIRO_LARAVEL_TEST_DB_DATABASE')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_DB_DATABASE (a MySQL, MariaDB or PostgreSQL database)');
        }
        $this->start($concurrency, "--pool={$hold}", "--pool-max={$max}");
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

    /** No request holds a connection any more, and the pool never opened more than $max. */
    private function assertAllBack(int $max): void
    {
        // The request that asks holds one itself where a request keeps its connection.
        $pools = $this->madeWith($max, $this->json('/cairo-test/pool/stats'));
        self::assertNotEmpty($pools, 'the connection came from no pool');
        foreach ($pools as $pool) {
            self::assertLessThanOrEqual($max, $pool['open']);
            self::assertGreaterThanOrEqual($pool['open'] - 1, $pool['idle']);
            self::assertSame(0, $pool['waiting']);
        }
    }
}
