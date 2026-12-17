<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use PHPUnit\Framework\Attributes\Group;

/**
 * The app's cairo.yml (Cairo 0.18 and newer): its HTTP server is the one
 * Laravel answers on, and what it sets wins over config/cairo.php.
 */
#[Group('cairo-yml')]
final class CairoYmlTest extends ServerCase
{
    private string $file = '';

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->file !== '') {
            @unlink($this->file);
        }
    }

    public function testLaravelAnswersOnTheServerOfTheFile(): void
    {
        $port = self::freePort();
        $this->withFile(<<<YAML
            threads: 2
            limits:
              max_in_flight: 3
            http:
              - listen: "127.0.0.1:{$port}"
            YAML);
        // cairo:serve's own address is not served: the file says where the server listens.
        $this->startOn("http://127.0.0.1:{$port}", '--port=' . self::freePort());
        self::assertSame([200, 'hello'], $this->get('/cairo-test/hello'));
        self::assertStringContainsString('the address of cairo.yml', (string) self::$server?->getOutput());
    }

    public function testWhatTheFileSetsTheRuntimeLeavesAlone(): void
    {
        $port = self::freePort();
        // config/cairo.php and the options set the threads, the requests in flight, the
        // recycling and the public directory too: the App refuses a setting made twice, so
        // the server would not start if the runtime set one that the file sets.
        $this->withFile(<<<YAML
            threads: 1
            limits:
              max_in_flight: 2
              max_requests: 100
            http:
              - listen: "127.0.0.1:{$port}"
                public_dir: public
            YAML);
        $this->startOn("http://127.0.0.1:{$port}", '--threads=2', '--in-flight=4');
        self::assertSame([200, 'hello'], $this->get('/cairo-test/hello'));
    }

    private function withFile(string $yaml): void
    {
        $app = getenv('CAIRO_LARAVEL_TEST_APP');
        if (!$app) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_APP (see tests/fixture/setup.sh) and CAIRO_BINARY');
        }
        $this->file = $app . '/cairo.yml';
        file_put_contents($this->file, $yaml . "\n");
    }
}
