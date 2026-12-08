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

    public function testAnInMemoryDatabaseKeepsItsOneConnection(): void
    {
        $this->start();
        $answer = $this->json('/cairo-test/sqlite-memory');
        self::assertSame(7, $answer['kept']);
    }
}
