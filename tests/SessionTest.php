<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

/**
 * A request that brings no session cookie starts a session of its own,
 * with a CSRF token of its own, also on a thread that warm requests
 * (cairo.warm) ran pages with sessions on before it served.
 */
final class SessionTest extends ServerCase
{
    public function testARequestWithoutACookieGetsATokenOfItsOwn(): void
    {
        $this->env = ['CAIRO_LARAVEL_WARM' => '/cairo-test/token'];
        $this->start();
        [, $first] = $this->get('/cairo-test/token');
        [, $second] = $this->get('/cairo-test/token');
        self::assertSame(40, strlen($first), "token: {$first}");
        self::assertNotSame($first, $second, 'two requests without a cookie got the same CSRF token');
    }
}
