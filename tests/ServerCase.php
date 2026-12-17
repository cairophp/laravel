<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Starts `php artisan cairo:serve` on a real Laravel app
 * (CAIRO_LARAVEL_TEST_APP, made by tests/fixture/setup.sh) with the cairo
 * binary of CAIRO_BINARY, and talks to it over HTTP.
 */
abstract class ServerCase extends TestCase
{
    protected static ?Process $server = null;
    protected static string $base = '';

    /** @var array<string, string> what the server's environment has beside the test's own */
    protected array $env = [];

    protected function tearDown(): void
    {
        self::$server?->stop(10);
        self::$server = null;
    }

    protected function start(string ...$options): void
    {
        $port = self::freePort();
        $this->startOn("http://127.0.0.1:{$port}", "--port={$port}", '--threads=1', ...$options);
    }

    /** Runs cairo:serve with $options and waits until $base answers. */
    protected function startOn(string $base, string ...$options): void
    {
        $app = getenv('CAIRO_LARAVEL_TEST_APP');
        $binary = getenv('CAIRO_BINARY');
        if (!$app || !$binary) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        self::$base = $base;
        self::$server = new Process([PHP_BINARY, 'artisan', 'cairo:serve', "--binary={$binary}", ...$options], $app, $this->env);
        self::$server->start();
        $deadline = microtime(true) + 30;
        while (@file_get_contents(self::$base . '/cairo-test/hello') !== 'hello') {
            if (microtime(true) > $deadline || !self::$server->isRunning()) {
                self::fail("the server did not start:\n" . self::$server->getOutput() . self::$server->getErrorOutput());
            }
            usleep(100_000);
        }
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: string} status and body
     */
    protected function get(string $path, array $headers = []): array
    {
        $h = curl_init(self::$base . $path);
        curl_setopt($h, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($h, CURLOPT_HTTPHEADER, $headers);
        $body = curl_exec($h);
        if ($body === false) {
            self::fail("{$path} got no answer (" . curl_error($h) . "), and the server said:\n" . self::$server?->getOutput() . self::$server?->getErrorOutput());
        }
        return [(int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), $body];
    }

    /** @return array{0: float, 1: string} the seconds until the body's first bytes, and the body */
    protected function timed(string $path): array
    {
        $start = microtime(true);
        $early = null;
        $body = '';
        $h = curl_init(self::$base . $path);
        curl_setopt($h, CURLOPT_WRITEFUNCTION, static function ($h, string $piece) use (&$early, &$body, $start): int {
            $early ??= microtime(true) - $start;
            $body .= $piece;
            return strlen($piece);
        });
        curl_exec($h);
        return [(float) $early, $body];
    }

    /** @return array<string, mixed> */
    protected function json(string $path): array
    {
        [$status, $body] = $this->get($path);
        self::assertSame(200, $status, $body);
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $paths
     * @return list<string> the bodies, in the order of $paths
     */
    protected function atOnce(array $paths): array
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

    /**
     * The pools of --pool-max=$max among a thread's: the app's own SQLite file (its sessions)
     * has a pool as well, with a limit of its own, and the request that asks holds its connection.
     *
     * @param list<array{open: int, idle: int, waiting: int, max: int}> $pools
     * @return list<array{open: int, idle: int, waiting: int, max: int}>
     */
    protected function madeWith(int $max, array $pools): array
    {
        return array_values(array_filter($pools, static fn (array $pool): bool => $pool['max'] === $max));
    }

    protected static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        return $port;
    }
}
