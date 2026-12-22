<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * phpredis connections that a request takes itself (tests/fixture/redis-routes.php),
 * on a server whose Redis client is phpredis. Needs a Redis server
 * (CAIRO_LARAVEL_TEST_REDIS_HOST) and a cairo binary built with phpredis, which a
 * release's PHP has not.
 */
#[Group('phpredis')]
final class PhpRedisTest extends ServerCase
{
    /** Two requests at once on one thread each have their own client, and a SELECT of one is not the other's. */
    public function testARequestsConnectionIsItsOwn(): void
    {
        $this->serve();
        [$selected, $beside] = $this->all(['/cairo-test/phpredis/pooled/select/300', '/cairo-test/phpredis/pooled/late/0']);
        self::assertNotSame($selected['id'], $beside['id']);
        self::assertSame(13, $selected['db']);
        self::assertSame(15, $beside['db']);
    }

    /**
     * A connection whose config asks for a persistent socket connects for each request:
     * a WATCH that a request left open is not the next one's, and the log says so at boot.
     */
    public function testAPersistentConnectionConnectsForEachRequest(): void
    {
        $this->serve();
        $left = $this->json('/cairo-test/phpredis/persistent/leftwatch/0');
        $this->json('/cairo-test/phpredis/pooled/touch/0');
        $next = $this->json('/cairo-test/phpredis/persistent/txn/0');
        self::assertSame([true], $next['exec'], 'the WATCH of the request before reached this one');
        self::assertNotSame($left['id'], $next['id']);
        [$selected, $beside] = $this->all(['/cairo-test/phpredis/persistent/multi/300', '/cairo-test/phpredis/persistent/late/0']);
        self::assertNotSame($selected['id'], $beside['id']);
        self::assertSame('x', $beside['get']);
        $said = self::$server->getOutput() . self::$server->getErrorOutput();
        self::assertStringContainsString('the phpredis connection \\"persistent\\" asks for a persistent socket', $said);
        self::assertStringNotContainsString('the phpredis connection \\"pooled\\"', $said);
    }

    /**
     * A connection that a provider's register() gave a service, whose config asks for a persistent
     * socket: each request has a client of its own, a WATCH that a request left is not the next
     * one's, and the log line that says so names it.
     */
    public function testAConnectionTakenInRegisterConnectsForEachRequest(): void
    {
        $this->env['CAIRO_LARAVEL_TEST_REDIS_REGISTER'] = '1';
        $this->serve();
        $left = $this->json('/cairo-test/phpredis/registered/leftwatch/0');
        $this->json('/cairo-test/phpredis/pooled/touch/0');
        $next = $this->json('/cairo-test/phpredis/registered/txn/0');
        self::assertSame([true], $next['exec'], 'the WATCH of the request before reached this one');
        self::assertNotSame($left['id'], $next['id']);
        self::assertNotSame($next['id'], $this->json('/cairo-test/phpredis/registered/none/0')['id']);
        $said = self::$server->getOutput() . self::$server->getErrorOutput();
        self::assertStringContainsString('the phpredis connection \\"registered\\" asks for a persistent socket', $said);
    }

    /** A request's client is closed when the request ends, not once PHP collects it. */
    public function testARequestsClientIsClosedWhenItEnds(): void
    {
        $this->serve();
        foreach (range(1, 5) as $i) {
            $this->json('/cairo-test/phpredis/pooled/none/0');
            $this->json('/cairo-test/phpredis/persistent/none/0');
        }
        self::assertSame(['open' => 0], $this->json('/cairo-test/phpredis-open'));
    }

    /** A kept phpredis connection with no connector, which nothing can give each request a client of, stops the server at boot. */
    public function testAKeptConnectionWithoutAConnectorIsRefused(): void
    {
        $app = getenv('CAIRO_LARAVEL_TEST_APP');
        $binary = getenv('CAIRO_BINARY');
        if (!$app || !$binary || !getenv('CAIRO_LARAVEL_TEST_REDIS_HOST')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_APP, CAIRO_BINARY and CAIRO_LARAVEL_TEST_REDIS_HOST');
        }
        if ((new Process([$binary, 'php', '-r', 'exit(extension_loaded("redis") ? 0 : 1);']))->run() !== 0) {
            self::markTestSkipped('the cairo binary\'s PHP has no phpredis');
        }
        $server = new Process(
            [PHP_BINARY, 'artisan', 'cairo:serve', '--port=' . self::freePort(), '--threads=1', "--binary={$binary}"],
            $app,
            ['CAIRO_LARAVEL_TEST_REDIS_CLIENT' => 'phpredis', 'CAIRO_LARAVEL_TEST_PHPREDIS_BARE' => '1']
        );
        $server->setTimeout(60);
        self::assertNotSame(0, $server->run());
        // As Laravel renders the exception: plain, or inside its HTML error page with the quotes escaped.
        self::assertMatchesRegularExpression('/The phpredis connection \S{1,8}bare\S{1,8} that the app keeps was made without a connector/', $server->getOutput() . $server->getErrorOutput());
    }

    private function serve(): void
    {
        if (!getenv('CAIRO_LARAVEL_TEST_REDIS_HOST')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_REDIS_HOST (a Redis server whose database 15 may be flushed)');
        }
        $this->env['CAIRO_LARAVEL_TEST_REDIS_CLIENT'] = 'phpredis';
        $this->start('--pool=request', '--in-flight=4');
        if ($this->get('/cairo-test/phpredis/pooled/none/0')[0] === 404) {
            self::markTestSkipped('the cairo binary\'s PHP has no phpredis');
        }
    }

    /**
     * @param list<string> $paths
     * @return list<array<string, mixed>>
     */
    private function all(array $paths): array
    {
        return array_map(
            static fn (string $answer): array => json_decode($answer, true, 512, JSON_THROW_ON_ERROR),
            $this->atOnce($paths)
        );
    }
}
