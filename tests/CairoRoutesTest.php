<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use Symfony\Component\Process\Process;

/** The app's routes/cairo.php: routes on Cairo's server beside Laravel's. */
final class CairoRoutesTest extends ServerCase
{
    public function testCairoAnswersTheRoutesOfTheFileBesideLaravel(): void
    {
        $this->start();
        self::assertSame([200, 'cairo'], $this->get('/cairo-test/from-cairo-file'));
        self::assertSame([200, 'hello'], $this->get('/cairo-test/hello'));
        self::assertSame([200, 'laravel'], $this->get('/cairo-test/near/30.0444,31.2357'));
    }

    public function testGoAnswersTheRouteAndTheShadowedLaravelRouteIsLogged(): void
    {
        $binary = getenv('CAIRO_BINARY');
        if ($binary && !str_contains((string) (new Process([$binary, 'funcs']))->mustRun()->getOutput(), 'geo.near')) {
            self::markTestSkipped('the binary has no Go route geo.near (a build with the tag examplefuncs has it)');
        }
        $this->env = ['CAIRO_LARAVEL_TEST_GO_ROUTE' => 'geo.near'];
        $this->start();
        // geo.near has no stores in this server: its own answer, not Laravel's.
        self::assertSame([503, "{\"error\":\"not_ready\"}\n"], $this->get('/cairo-test/near/30.0444,31.2357'));
        self::assertSame([200, 'hello'], $this->get('/cairo-test/hello'));
        self::assertStringContainsString(
            'GET /cairo-test/near/{point} is answered by routes/cairo.php in Go (geo.near): the Laravel route of the same path',
            self::$server?->getOutput() . self::$server?->getErrorOutput(),
        );
    }
}
