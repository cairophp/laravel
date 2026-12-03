<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Starts `php artisan cairo:shared` on a real Laravel app
 * (CAIRO_LARAVEL_TEST_APP, made by tests/fixture/setup.sh) with the cairo
 * binary of CAIRO_BINARY, and talks to it over HTTP.
 */
final class ServerTest extends TestCase
{
    private static ?Process $server = null;
    private static string $base = '';

    public function testServesTheApp(): void
    {
        $this->start();
        self::assertSame([200, 'hello'], $this->get('/cairo-test/hello'));
        self::assertSame(404, $this->get('/cairo-test/nothing')[0]);
    }

    /** @return array<string, array{0: string}> */
    public static function serves(): array
    {
        return ['octane' => ['octane'], 'kernel' => ['kernel'], 'router' => ['router'], 'copies' => ['copies'], 'copy' => ['copy']];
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
     * What a closure captured with `use`: on worlds it is the request's as
     * every object of the app is. On copies it stays the booted app's, which
     * the requests of a thread share: the limit of doing without worlds.
     */
    #[DataProvider('serves')]
    public function testWhatAClosureCapturedIsTheRequestsOwnOnWorldsOnly(string $serve): void
    {
        $this->start('--concurrency=8', "--serve={$serve}");
        $answers = array_map(
            static fn (string $answer): array => json_decode($answer, true),
            $this->atOnce(array_map(static fn (int $i): string => "/cairo-test/captured/{$i}", range(1, 8)))
        );
        $own = array_map(static fn (int $i): array => ['captured' => $i, 'app' => $i], range(1, 8));
        if ($serve === 'copies' || $serve === 'copy') {
            // One object for all: most of the eight read what the last of them wrote.
            self::assertLessThan(8, count(array_unique(array_column($answers, 'captured'))));
        } else {
            self::assertSame($own, $answers);
        }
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

    protected function tearDown(): void
    {
        self::$server?->stop(10);
        self::$server = null;
    }

    private function start(string ...$options): void
    {
        $app = getenv('CAIRO_LARAVEL_TEST_APP');
        $binary = getenv('CAIRO_BINARY');
        if (!$app || !$binary) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        $port = self::freePort();
        self::$base = "http://127.0.0.1:{$port}";
        self::$server = new Process([PHP_BINARY, 'artisan', 'cairo:shared', "--port={$port}", '--workers=1', "--binary={$binary}", ...$options], $app);
        self::$server->start();
        $deadline = microtime(true) + 30;
        while (@file_get_contents(self::$base . '/cairo-test/hello') !== 'hello') {
            if (microtime(true) > $deadline || !self::$server->isRunning()) {
                self::fail("the server did not start:\n" . self::$server->getOutput() . self::$server->getErrorOutput());
            }
            usleep(100_000);
        }
    }

    /** @return array{0: int, 1: string} status and body */
    private function get(string $path): array
    {
        $h = curl_init(self::$base . $path);
        curl_setopt($h, CURLOPT_RETURNTRANSFER, true);
        $body = (string) curl_exec($h);
        return [(int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), $body];
    }

    /** @return array<string, mixed> */
    private function json(string $path): array
    {
        [$status, $body] = $this->get($path);
        self::assertSame(200, $status, $body);
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $paths
     * @return list<string> the bodies, in the order of $paths
     */
    private function atOnce(array $paths): array
    {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($paths as $path) {
            $handles[] = $h = curl_init(self::$base . $path);
            curl_setopt($h, CURLOPT_RETURNTRANSFER, true);
            curl_multi_add_handle($multi, $h);
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);
        return array_map(static fn ($h): string => (string) curl_multi_getcontent($h), $handles);
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $port;
    }
}
