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
    /** @return array<string, array{0: string, 1: string}> how a request is served, how long it keeps its connection */
    public static function ways(): array
    {
        $ways = [];
        foreach (['octane', 'kernel'] as $serve) {
            foreach (['request', 'statement'] as $hold) {
                $ways["{$serve}, {$hold}"] = [$serve, $hold];
            }
        }
        return $ways;
    }

    /** @return array<string, array{0: string}> */
    public static function serves(): array
    {
        return ['octane' => ['octane'], 'kernel' => ['kernel']];
    }

    #[DataProvider('serves')]
    public function testRequestsAtOnceEachHaveTheirOwnConnection(string $serve): void
    {
        $this->serve($serve, 'request', 8);
        $answers = $this->all(array_fill(0, 8, '/cairo-test/pool/ids/100'));
        foreach ($answers as $answer) {
            self::assertSame($answer['first'], $answer['second'], 'a request changed connections between two statements');
        }
        self::assertCount(8, array_unique(array_column($answers, 'first')), 'two requests at once had one connection');
        $this->assertAllBack(8);
    }

    #[DataProvider('serves')]
    public function testMoreRequestsThanConnectionsTakeTurns(string $serve): void
    {
        $this->serve($serve, 'request', 2);
        $start = microtime(true);
        $answers = $this->all(array_fill(0, 8, '/cairo-test/pool/ids/100'));
        $took = microtime(true) - $start;
        self::assertLessThanOrEqual(2, count(array_unique(array_column($answers, 'first'))));
        // 8 requests that each keep a connection for 100 ms, 2 at a time.
        self::assertGreaterThan(0.35, $took, sprintf('took %.2fs: more than 2 connections were in use', $took));
        $this->assertAllBack(2);
    }

    #[DataProvider('serves')]
    public function testAStatementGivesItsConnectionBack(string $serve): void
    {
        $this->serve($serve, 'statement', 2);
        $this->json('/cairo-test/pool/ids/0');
        $start = microtime(true);
        $answers = $this->all(array_fill(0, 8, '/cairo-test/pool/ids/300'));
        $took = microtime(true) - $start;
        self::assertLessThanOrEqual(2, count(array_unique([...array_column($answers, 'first'), ...array_column($answers, 'second')])));
        // The pause of a request holds no connection: 8 of them overlap on 2 connections.
        self::assertLessThan(0.9, $took, sprintf('took %.2fs: requests waited for a connection during their pause', $took));
        $this->assertAllBack(2);
    }

    #[DataProvider('ways')]
    public function testATransactionKeepsItsConnectionAndItsRows(string $serve, string $hold): void
    {
        $this->serve($serve, $hold, 8);
        $this->json('/cairo-test/pool/reset');
        foreach ($this->all(array_map(static fn (int $i): string => "/cairo-test/pool/tx/{$i}", range(1, 8))) as $n => $answer) {
            self::assertSame(['same' => true, 'seen' => 2, 'inner' => 2, 'after' => 0], $answer, 'request ' . ($n + 1));
        }
        // The odd ones rolled back, with their nested transaction.
        self::assertSame([2, 4, 6, 8, 1002, 1004, 1006, 1008], $this->json('/cairo-test/pool/rows'));
        $this->assertAllBack(8);
    }

    #[DataProvider('ways')]
    public function testATransactionLeftOpenEndsWithItsRequest(string $serve, string $hold): void
    {
        $this->serve($serve, $hold, 1, '--in-flight=1');
        $this->json('/cairo-test/pool/reset');
        self::assertSame(['level' => 1], $this->json('/cairo-test/pool/left-open/1'));
        // The same app and the same connection serve the next request.
        self::assertSame(['before' => 0, 'after' => 0], $this->json('/cairo-test/pool/insert/2'));
        self::assertSame([2], $this->json('/cairo-test/pool/rows'));
    }

    #[DataProvider('serves')]
    public function testConcurrentTasksQueryOnConnectionsOfTheirOwn(string $serve): void
    {
        $this->serve($serve, 'request', 4);
        $answer = $this->json('/cairo-test/pool/concurrency');
        self::assertLessThan(500, $answer['ms'], 'three queries of 200 ms did not overlap');
        self::assertCount(3, array_unique($answer['tasks']), 'two tasks at once had one connection');
        self::assertNotContains($answer['mine'], $answer['tasks'], "a task ran on the request's connection");
        self::assertSame($answer['mine'], $answer['still'], 'the request lost its connection to a task');
        $this->assertAllBack(4);
    }

    private function serve(string $serve, string $hold, int $max, string $concurrency = '--in-flight=8'): void
    {
        if (!getenv('CAIRO_LARAVEL_TEST_DB_DATABASE')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_DB_DATABASE (a MySQL, MariaDB or PostgreSQL database)');
        }
        $this->start($concurrency, "--serve={$serve}", "--pool={$hold}", "--pool-max={$max}");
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
        $pools = $this->json('/cairo-test/pool/stats');
        self::assertNotEmpty($pools, 'the connection came from no pool');
        foreach ($pools as $pool) {
            self::assertLessThanOrEqual($max, $pool['open']);
            self::assertGreaterThanOrEqual($pool['open'] - 1, $pool['idle']);
            self::assertSame(0, $pool['waiting']);
        }
    }
}
