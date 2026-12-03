<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/** Laravel's Concurrency::run() as fibers of the request's thread, each task in a world of its own. */
final class ConcurrencyTest extends ServerCase
{
    /** @return array<string, array{0: string}> */
    public static function serves(): array
    {
        return ['octane' => ['octane'], 'kernel' => ['kernel']];
    }

    #[DataProvider('serves')]
    public function testTasksOverlapAndEachHasItsOwnState(string $serve): void
    {
        $this->start('--in-flight=8', "--serve={$serve}");
        $answers = array_map(
            static fn (string $body): array => json_decode($body, true, 512, JSON_THROW_ON_ERROR),
            $this->atOnce(array_map(static fn (int $i): string => "/cairo-test/concurrency/{$i}", range(1, 8))),
        );
        foreach ($answers as $i => $answer) {
            $id = $i + 1;
            self::assertSame('cairo', $answer['driver']);
            self::assertLessThan(500, $answer['ms'], 'three tasks of 200 ms did not overlap');
            self::assertSame(['sets', 'looks', 'object'], $answer['keys']);
            // The task that sets: its own state, the request's Context, not the request's user.
            self::assertSame(['id' => $id, 'user' => null, 'trace' => "trace-{$id}", 'name' => "task-{$id}"], $answer['sets']);
            // The task beside it, and the request afterwards, see nothing of what it set.
            self::assertSame(['bound' => false, 'name' => 'Laravel'], $answer['looks']);
            self::assertSame($id * 2, $answer['object']);
            self::assertSame(['user' => $id, 'bound' => false, 'name' => 'Laravel'], $answer['after']);
        }
    }

    public function testAFailedTaskThrowsToTheCallerOnceTheOthersHaveEnded(): void
    {
        $this->start();
        self::assertSame(['caught' => 'the task failed', 'ended' => ['second']], $this->json('/cairo-test/concurrency-fails'));
    }

    public function testATimeoutGivesTheTasksUp(): void
    {
        $this->start();
        $answer = $this->json('/cairo-test/concurrency-timeout');
        self::assertTrue($answer['timed_out']);
        self::assertLessThan(1000, $answer['ms']);
    }
}
