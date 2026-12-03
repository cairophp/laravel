<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/** One booted app for the requests a thread runs at once: each keeps its own state. */
final class ServerTest extends ServerCase
{
    public function testServesTheApp(): void
    {
        $this->start();
        self::assertSame([200, 'hello'], $this->get('/cairo-test/hello'));
        self::assertSame(404, $this->get('/cairo-test/nothing')[0]);
    }

    /** @return array<string, array{0: string}> */
    public static function serves(): array
    {
        return ['octane' => ['octane'], 'kernel' => ['kernel'], 'router' => ['router']];
    }

    #[DataProvider('serves')]
    public function testStateDoesNotCarryOver(string $serve): void
    {
        $this->start('--concurrency=1', "--serve={$serve}");
        self::assertSame(['user' => 7], $this->json('/cairo-test/login/7'));
        self::assertSame(['user' => null], $this->json('/cairo-test/whoami'));
        $this->json('/cairo-test/mixed/3');
        self::assertSame(['config' => 'Laravel', 'instance' => false], $this->json('/cairo-test/left'));
    }

    #[DataProvider('serves')]
    public function testRequestsAtOnceInOneAppHaveTheirOwnState(string $serve): void
    {
        $this->start('--concurrency=8', "--serve={$serve}");
        $start = microtime(true);
        $answers = $this->atOnce(array_map(static fn (int $i): string => "/cairo-test/mixed/{$i}", range(1, 40)));
        $took = microtime(true) - $start;
        foreach ($answers as $n => $answer) {
            $i = $n + 1;
            self::assertSame([
                'auth' => $i,
                'route' => $i,
                'request' => $i,
                'url' => self::$base . "/cairo-test/mixed/{$i}",
                'config' => "app-{$i}",
                'locale' => $i % 2 === 0 ? 'en' : 'fr',
                'view' => $i,
                'instance' => $i,
                'db' => $i,
                'transactions' => 1,
            ], json_decode($answer, true), "request {$i} saw another request's state: {$answer}");
        }
        // 40 requests waiting 100 ms each, 8 at a time on one thread.
        self::assertLessThan(2.0, $took, sprintf('took %.2fs: requests did not overlap', $took));
    }

    /**
     * What a closure captured with `use` is the request's own as every
     * object of the app is: the closure names the app's object, and the
     * values of that object are the world's.
     */
    #[DataProvider('serves')]
    public function testWhatAClosureCapturedIsTheRequestsOwn(string $serve): void
    {
        $this->start('--concurrency=8', "--serve={$serve}");
        $answers = array_map(
            static fn (string $answer): array => json_decode($answer, true),
            $this->atOnce(array_map(static fn (int $i): string => "/cairo-test/captured/{$i}", range(1, 8)))
        );
        self::assertSame(array_map(static fn (int $i): array => ['captured' => $i, 'app' => $i], range(1, 8)), $answers);
    }

    /**
     * What is no declared property is one for all requests, and the leak
     * watch names what a request changed of it. The requests' own state
     * leaves the booted app as it was.
     */
    public function testTheLeakWatchNamesWhatRequestsShare(): void
    {
        $this->startWith(['CAIRO_LARAVEL_LEAKS' => '1'], '--concurrency=8');
        $this->atOnce(array_map(static fn (int $i): string => "/cairo-test/mixed/{$i}", range(1, 8)));
        self::assertSame(['held' => 1], $this->json('/cairo-test/shared/5'));
        self::assertSame(['held' => 2], $this->json('/cairo-test/shared/6'));
        $deadline = microtime(true) + 5;
        do {
            usleep(50_000);
            $log = self::$server->getOutput() . self::$server->getErrorOutput();
        } while (substr_count($log, 'one for all requests, and a request changed it') < 2 && microtime(true) < $deadline);
        $log = str_replace('\\\\', '\\', $log);   // the server's log writes a backslash twice
        self::assertStringContainsString('one for all requests, and a request changed it: what the ArrayObject in Illuminate\\Foundation\\Application::$instances holds', $log);
        self::assertStringContainsString('one for all requests, and a request changed it: stdClass::$added, a property that was added to the object', $log);
        self::assertStringNotContainsString('the booted app changed outside every world', $log);
    }

    public function testEveryRequestOfAThreadIsServedByTheSameApp(): void
    {
        $this->start('--concurrency=8');
        $answers = array_map(
            static fn (string $answer): array => json_decode($answer, true),
            $this->atOnce(array_fill(0, 8, '/cairo-test/thread/200')),
        );
        self::assertCount(1, array_unique(array_column($answers, 'thread')), 'more than one thread answered');
        self::assertCount(1, array_unique(array_column($answers, 'app')), 'the requests did not share one app');
    }
}
