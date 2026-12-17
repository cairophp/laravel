<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use Cairo\Laravel\Settings;
use Symfony\Component\Process\Process;

/**
 * More requests than the server can run (`max_queue_wait`): one that has
 * waited that long for its turn is refused, and not run for a client that
 * has most likely given up.
 */
final class OverloadTest extends ServerCase
{
    public function testARequestThatWaitedTooLongForItsTurnIsRefused(): void
    {
        $app = getenv('CAIRO_LARAVEL_TEST_APP');
        $binary = getenv('CAIRO_BINARY');
        if (!$app || !$binary) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        $has = new Process([$binary, 'php', '-r', 'exit(method_exists(Cairo\\App::class, "maxQueueWait") ? 0 : 1);']);
        if ($has->run() !== 0) {
            // A Cairo before 0.16.0 would serve without the limit and say nothing: the runtime does not start on it.
            $server = new Process([PHP_BINARY, 'artisan', 'cairo:serve', '--port=' . self::freePort(), '--threads=1', "--binary={$binary}", '--max-queue-wait=0.3'], $app);
            $server->setTimeout(30);
            self::assertNotSame(0, $server->run());
            self::assertStringContainsString('needs Cairo 0.16.0', $server->getOutput() . $server->getErrorOutput());
            return;
        }
        $this->start('--in-flight=1', '--max-queue-wait=0.3');
        $this->json('/cairo-test/forget-notes');
        $start = microtime(true);
        $multi = curl_multi_init();
        $handles = [];
        foreach (['/cairo-test/spins/1200', '/cairo-test/spins/10'] as $path) {
            $handles[] = $h = curl_init(self::$base . $path);
            curl_setopt($h, CURLOPT_RETURNTRANSFER, true);
            curl_multi_add_handle($multi, $h);
            // The request is on the wire before the next one starts, and the
            // server has had it for a while: the first holds the thread's one
            // place when the second comes. One exec only starts the connection,
            // so on a slow machine both requests could go out together.
            $sending = microtime(true) + 5;
            do {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.01);
            } while (curl_getinfo($h, CURLINFO_REQUEST_SIZE) === 0 && microtime(true) < $sending);
            usleep(100_000);
        }
        $refusedAfter = null;
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.05);
            if ($refusedAfter === null && curl_getinfo($handles[1], CURLINFO_RESPONSE_CODE) === 503) {
                $refusedAfter = microtime(true) - $start;
            }
        } while ($running > 0);
        self::assertSame(200, curl_getinfo($handles[0], CURLINFO_RESPONSE_CODE));
        self::assertSame(503, curl_getinfo($handles[1], CURLINFO_RESPONSE_CODE));
        self::assertNotNull($refusedAfter);
        self::assertLessThan(1.0, $refusedAfter, 'the request was refused when the place was free, not when it had waited its longest');
        self::assertSame(['spins: start', 'spins: end'], $this->json('/cairo-test/notes')['notes'], 'the refused request ran');
    }

    public function testTheLongestWaitComesFromTheConfigurationAndIsNoNegativeTime(): void
    {
        self::assertSame(0.0, Settings::from([])->maxQueueWait);
        self::assertSame(2.5, Settings::from(['max_queue_wait' => '2.5'])->maxQueueWait);
        self::assertSame(1.0, Settings::from([], ['CAIRO_LARAVEL_MAX_QUEUE_WAIT' => '1'])->maxQueueWait);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cairo.max_queue_wait');
        Settings::from(['max_queue_wait' => -1]);
    }
}
