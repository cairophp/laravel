<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use Symfony\Component\Process\Process;

/** The artisan commands around a server: install, status, reload, stop. */
final class CommandsTest extends ServerCase
{
    public function testInstallPublishesTheDeclarationAndTheConfiguration(): void
    {
        $app = $this->app();
        [$exit, $output] = $this->artisan('cairo:install');
        self::assertSame(0, $exit, $output);
        self::assertFileEquals(dirname(__DIR__) . '/stubs/server.php', "{$app}/server.php");
        self::assertFileEquals(dirname(__DIR__) . '/config/cairo.php', "{$app}/config/cairo.php");
        self::assertStringContainsString('CAIRO_WARM', $output, 'what only the app can say: its pages');
    }

    public function testStatusReloadAndStopFindTheServerThatServeStarted(): void
    {
        [$exit, $output] = $this->artisan('cairo:status');
        self::assertSame(1, $exit, $output);
        self::assertSame(1, $this->artisan('cairo:reload')[0]);
        self::assertSame(1, $this->artisan('cairo:stop')[0]);

        $this->start();
        [$exit, $output] = $this->artisan('cairo:status');
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString(substr(self::$base, 7), $output);

        // A second server for the same app is refused while this one runs.
        [$exit, $output] = $this->artisan('cairo:serve', '--port=' . self::freePort());
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('running already', $output);

        // Reload: new threads boot the app again, and no request is refused meanwhile.
        $before = $this->json('/cairo-test/booted')['booted'];
        self::assertSame(0, $this->artisan('cairo:reload')[0]);
        $deadline = microtime(true) + 30;
        do {
            usleep(50_000);
            $now = $this->json('/cairo-test/booted')['booted'];
        } while ($now === $before && microtime(true) < $deadline);
        self::assertNotSame($before, $now, 'the reload did not boot the app again');

        self::assertSame(0, $this->artisan('cairo:stop')[0]);
        self::assertSame(0, self::$server?->wait(), 'the server did not end cleanly');
        self::assertSame(1, $this->artisan('cairo:status')[0]);
    }

    public function testServeRefusesASettingItDoesNotKnow(): void
    {
        [$exit, $output] = $this->artisan('cairo:serve', '--pool=sometimes', '--binary=' . getenv('CAIRO_BINARY'));
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('request, statement or off', $output);
    }

    /** Laravel runs a server.php in the app's root as the router of PHP's own server. */
    public function testLaravelsOwnServeCommandServesTheAppBesideOurServerFile(): void
    {
        $app = $this->app();
        [$exit, $output] = $this->artisan('cairo:install', '--force');
        self::assertSame(0, $exit, $output);
        $port = self::freePort();
        $server = new Process([PHP_BINARY, 'artisan', 'serve', "--port={$port}", '--no-reload'], $app);
        $server->start();
        try {
            $deadline = microtime(true) + 20;
            do {
                usleep(50_000);
                $page = @file_get_contents("http://127.0.0.1:{$port}/up");
            } while ($page === false && $server->isRunning() && microtime(true) < $deadline);
            self::assertIsString($page, $server->getOutput() . $server->getErrorOutput());
            self::assertStringContainsString('Application up', $page);
            // A file of public/ is answered as it is, with no PHP.
            self::assertStringEqualsFile("{$app}/public/robots.txt", (string) @file_get_contents("http://127.0.0.1:{$port}/robots.txt"));
        } finally {
            $server->stop();
        }
    }

    /** @return array{0: int, 1: string} exit code and output */
    private function artisan(string ...$arguments): array
    {
        $process = new Process([PHP_BINARY, 'artisan', ...$arguments], $this->app());
        $process->setTimeout(60);
        $exit = $process->run();
        return [$exit, $process->getOutput() . $process->getErrorOutput()];
    }

    private function app(): string
    {
        $app = getenv('CAIRO_LARAVEL_TEST_APP');
        if (!$app || !getenv('CAIRO_BINARY')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        return $app;
    }
}
