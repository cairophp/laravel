<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Transactions in the tasks that a request starts itself (Cairo\async()).
 * They share the request's connection object, and each has a PDO of its own.
 */
final class TaskTransactionsTest extends ServerCase
{
    /** @return array<string, array{0: string}> how long a request keeps its connection */
    public static function holds(): array
    {
        return ['request' => ['request'], 'statement' => ['statement']];
    }

    #[DataProvider('holds')]
    public function testTasksAtOnceEachCommitTheirOwnTransaction(string $hold): void
    {
        $this->serve(["--pool={$hold}"]);
        $this->json('/cairo-test/pool/reset');
        $task = [0, 1, 2, 0];
        foreach ($this->atOnce(array_map(static fn (int $r): string => "/cairo-test/tasks/tx/{$r}", range(1, 6))) as $body) {
            self::assertSame(['levels' => array_fill(0, 5, $task), 'after' => 0], json_decode($body, true), substr($body, 0, 300));
        }
        $want = [];
        foreach (range(1, 6) as $r) {
            foreach ([1, 2, 4, 5] as $i) {   // the third rolled back
                array_push($want, $r * 1000 + $i * 10, $r * 1000 + $i * 10 + 1, $r * 1000 + $i * 10 + 2);
            }
        }
        self::assertSame($want, $this->json('/cairo-test/pool/rows'));
    }

    /** @return array<string, array{0: string}> what boot does with the connection, which all requests then share */
    public static function boots(): array
    {
        return ['no boot' => [''], 'resolved at boot' => ['resolve'], 'used at boot' => ['query']];
    }

    #[DataProvider('boots')]
    public function testWhatWaitsForACommitWaitsForTheTasksOwn(string $boot): void
    {
        $this->env['CAIRO_LARAVEL_TEST_BOOT_DB'] = $boot;
        $this->serve();
        $this->json('/cairo-test/pool/reset');
        $waits = ['one' => 'waits', 'queued one' => 'waits'];
        $ran = ['one' => 'ran', 'queued one' => 'ran'];
        $want = [
            'tasks' => [[$waits, $ran], [$waits, $waits], [$waits, $ran], [$waits, $waits], [['alone' => 'ran', 'queued alone' => 'ran']]],
            'request' => ['waits', 'ran'],
        ];
        foreach ($this->atOnce(array_map(static fn (int $r): string => "/cairo-test/tasks/commit/{$r}", range(1, 6))) as $body) {
            self::assertSame($want, json_decode($body, true), substr($body, 0, 600));
        }
        $rows = array_merge(...array_map(static fn (int $r): array => [$r * 1000, $r * 1000 + 1, $r * 1000 + 3], range(1, 6)));
        self::assertSame($rows, $this->json('/cairo-test/pool/rows'));
    }

    public function testATaskGetsTheIdOfItsOwnRow(): void
    {
        $this->serve();
        $this->json('/cairo-test/tasks/reset');
        foreach ($this->atOnce(array_fill(0, 4, '/cairo-test/tasks/ids')) as $body) {
            self::assertSame(array_map(static fn (int $i): array => [$i, $i], range(1, 6)), json_decode($body, true), substr($body, 0, 300));
        }
    }

    /** @param list<string> $options */
    private function serve(array $options = []): void
    {
        if (!getenv('CAIRO_LARAVEL_TEST_DB_DATABASE')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_DB_DATABASE (a MySQL, MariaDB or PostgreSQL database)');
        }
        $this->start('--in-flight=8', '--pool-max=64', ...$options);
    }
}
