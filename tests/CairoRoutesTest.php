<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

/** The app's routes/cairo.php: routes on Cairo's server beside Laravel's. */
final class CairoRoutesTest extends ServerCase
{
    public function testCairoAnswersTheRoutesOfTheFileBesideLaravel(): void
    {
        $this->start();
        self::assertSame([200, 'cairo'], $this->get('/cairo-test/from-cairo-file'));
        self::assertSame([200, 'hello'], $this->get('/cairo-test/hello'));
    }

    public function testALaravelRouteOfTheSamePathIsNeverReachedAndLogged(): void
    {
        $this->start();
        self::assertSame([200, 'cairo 7'], $this->get('/cairo-test/beside/7'));
        self::assertStringContainsString(
            'GET /cairo-test/beside/{id} is answered by routes/cairo.php in PHP: the Laravel route of the same path',
            self::$server?->getOutput() . self::$server?->getErrorOutput(),
        );
    }
}
