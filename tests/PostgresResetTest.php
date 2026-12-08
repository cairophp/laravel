<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

/**
 * A pooled PostgreSQL connection with 'reset' => true in its pool entry
 * (Cairo\Laravel\Database\PostgresSettings). Needs a PostgreSQL database:
 * CAIRO_LARAVEL_TEST_PGSQL_DATABASE, with _HOST, _PORT, _USERNAME and
 * _PASSWORD beside it.
 */
final class PostgresResetTest extends ServerCase
{
    /** What the fixture's config names, and the server's own for the rest. */
    private const AS_NEW = [
        'search_path' => 'public',
        'timezone' => 'UTC',
        'statement_timeout' => '0',
        'tenant' => '',
        'temporary' => false,
        'locks' => 0,
    ];

    public function testACleanedConnectionHasNothingOfTheRequestBefore(): void
    {
        $this->serve();
        self::assertSame(self::AS_NEW, $this->foundAfterLeaving('cleaned'));
    }

    /** The default, as any pool has it: the test above shows nothing unless this one finds what was left. */
    public function testAConnectionKeepsWhatARequestSetUnlessAsked(): void
    {
        $this->serve();
        self::assertSame([
            'search_path' => 'pg_catalog',
            'timezone' => 'Asia/Tokyo',
            'statement_timeout' => '12345ms',
            'tenant' => '7',
            'temporary' => true,
            'locks' => 1,
        ], $this->foundAfterLeaving('kept'));
    }

    /**
     * What a request finds on the connection that the request before it left changed.
     *
     * @return array<string, mixed>
     */
    private function foundAfterLeaving(string $connection): array
    {
        $left = $this->json("/cairo-test/pgsql-leave/{$connection}");
        $found = $this->json("/cairo-test/pgsql-found/{$connection}");
        self::assertSame($left['on'], $found['on'], 'the pool did not reuse the connection: nothing was shown');
        unset($found['on']);
        return $found;
    }

    private function serve(): void
    {
        if (!getenv('CAIRO_LARAVEL_TEST_PGSQL_DATABASE')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_PGSQL_DATABASE (a PostgreSQL database)');
        }
        $this->start('--in-flight=8', '--pool=request');
    }
}
