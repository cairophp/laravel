<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use Cairo\Laravel\Database\PooledSQLiteConnection;

/**
 * The SQLite connection of a new Laravel app comes from a pool of the thread too: without one,
 * every request opened the database file again (and ran Laravel's pragmas on it).
 */
final class SqlitePoolTest extends ServerCase
{
    public function testRequestsInTurnReuseOneSqliteConnection(): void
    {
        $this->start();
        $first = $this->json('/cairo-test/sqlite-pool');
        if ($first['driver'] !== 'sqlite') {
            self::markTestSkipped('the test app is not on SQLite');
        }
        $second = $this->json('/cairo-test/sqlite-pool');
        self::assertSame(PooledSQLiteConnection::class, $first['connection']);
        self::assertSame(2, $second['answer']);
        self::assertCount(1, $second['pools'], 'one pool, for the one database');
        // The second request holds the connection the first one gave back: one was opened, not two.
        self::assertSame(['open' => 1, 'idle' => 0, 'waiting' => 0], array_intersect_key($second['pools'][0], ['open' => 0, 'idle' => 0, 'waiting' => 0]));
        // And it is the same one: a request that left nothing on its connection gives it to the next.
        self::assertFalse($this->json('/cairo-test/sqlite-found')['reused']);
        self::assertTrue($this->json('/cairo-test/sqlite-found')['reused']);
    }

    public function testARequestStartsWithTheSettingsOfTheConfig(): void
    {
        $this->start();
        if ($this->json('/cairo-test/sqlite-pool')['driver'] !== 'sqlite') {
            self::markTestSkipped('the test app is not on SQLite');
        }
        self::assertSame(1, $this->json('/cairo-test/sqlite-keys')['keys'], 'a new app has foreign keys on');
        self::assertSame(0, $this->json('/cairo-test/sqlite-keys/off')['keys']);
        // The same connection, and Laravel's connector has set it as it sets a new one.
        self::assertSame(1, $this->json('/cairo-test/sqlite-keys')['keys']);
        self::assertSame(1, array_values($this->json('/cairo-test/sqlite-pool')['pools'])[0]['open']);
    }

    /**
     * A temporary table, an attached database, a function (by PDO's older name for adding
     * one too), a collation, a setting and an attribute of PDO are the connection's, and a
     * request that left one would show it to the next: with 'reset' => true in the
     * connection's pool entry such a connection is closed, and the next request has a new one.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('leftovers')]
    public function testWhatARequestLeftOnItsConnectionIsNobodys(string $what): void
    {
        $this->startWith('{"reset":true}');
        $new = $this->json('/cairo-test/sqlite-found');
        if ($this->json('/cairo-test/sqlite-pool')['driver'] !== 'sqlite') {
            self::markTestSkipped('the test app is not on SQLite');
        }
        self::assertSame(['left' => $what], $this->json("/cairo-test/sqlite-leave/{$what}"));
        $found = $this->json('/cairo-test/sqlite-found');
        self::assertSame(1, $found['pools'][0]['open'], 'the one that was left is closed');
        unset($new['pools'], $found['pools']);
        self::assertSame($new, $found, 'a connection as new, and not the one that was left');
    }

    /** The default, as any pool has it: the test above shows nothing unless this one finds what was left. */
    public function testAConnectionKeepsWhatARequestLeftUnlessAsked(): void
    {
        $this->start();
        if ($this->json('/cairo-test/sqlite-pool')['driver'] !== 'sqlite') {
            self::markTestSkipped('the test app is not on SQLite');
        }
        $this->json('/cairo-test/sqlite-leave/temp');
        $found = $this->json('/cairo-test/sqlite-found');
        self::assertSame(1, $found['temp']);
        self::assertSame(1, $found['pools'][0]['open']);
    }

    /** A server whose SQLite connection has this `pool` entry (JSON). */
    private function startWith(string $pool): void
    {
        $this->env = ['CAIRO_LARAVEL_TEST_SQLITE_POOL' => $pool];
        $this->start();
    }

    /** @return iterable<string, array{string}> */
    public static function leftovers(): iterable
    {
        foreach (['temp', 'attached', 'function', 'old-function', 'aggregate', 'collation', 'setting', 'attribute'] as $what) {
            yield $what => [$what];
        }
    }

    public function testNoRequestAndNoTaskWaitsForASqliteConnection(): void
    {
        // Fewer connections than requests is for a database server: a file has no such limit.
        $this->start('--pool-max=2');
        if ($this->json('/cairo-test/sqlite-pool')['driver'] !== 'sqlite') {
            self::markTestSkipped('the test app is not on SQLite');
        }
        $start = microtime(true);
        $answers = $this->atOnce(array_fill(0, 8, '/cairo-test/sqlite-tasks/300'));
        $took = microtime(true) - $start;
        foreach ($answers as $answer) {
            self::assertSame(['mine' => 1, 'tasks' => [2, 3]], json_decode($answer, true));
        }
        // 8 requests that each keep a connection for 300 ms, and their 16 tasks one each.
        self::assertLessThan(0.9, $took, sprintf('took %.2fs: requests or their tasks waited for a connection', $took));
    }

    public function testAnInMemoryDatabaseKeepsItsOneConnection(): void
    {
        $this->start();
        $answer = $this->json('/cairo-test/sqlite-memory');
        self::assertSame(7, $answer['kept']);
    }
}
