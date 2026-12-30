<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

/**
 * A request starts with the app as boot left it: nothing that an earlier
 * request did to the app is there, and what the thread did before its
 * requests (the warm boot) is.
 */
final class IsolationTest extends ServerCase
{
    /** What PHP itself has once for a thread: no world has its own of these. */
    private const THE_THREADS = [
        'a static variable of a function',
        'a global variable',
        'the time zone (date_default_timezone_set)',
        'an ini setting (ini_set)',
        'error_reporting()',
    ];

    public function testARequestLeavesNothingInTheAppForTheNextOne(): void
    {
        $this->start('--in-flight=1');
        self::assertSame([], $this->json('/cairo-test/probe'));
        $this->json('/cairo-test/dirty');
        self::assertSame(self::THE_THREADS, $this->json('/cairo-test/probe'));
    }

    public function testModelsAndTheDefaultConnectionAreMadeBeforeTheFirstRequest(): void
    {
        $this->start('--in-flight=1');
        $warmed = $this->json('/cairo-test/warmed');
        self::assertContains('App\\Models\\User', $warmed['models']);
        self::assertTrue($warmed['inflector']);
        self::assertCount(1, $warmed['connections']);
    }

    public function testWhatEloquentAndTheRouterRememberIsThereBeforeTheFirstRequest(): void
    {
        $this->start('--in-flight=1');
        // The first request of the thread, and it asks no model and no other route anything.
        $warmed = $this->json('/cairo-test/warmed');
        self::assertContains('App\\Models\\User', $warmed['mutators']);
        self::assertNotSame([], $warmed['casts'], 'the types of the casts of App\\Models\\User');
        self::assertTrue($warmed['route']['compiled']);
        self::assertContains('web', $warmed['route']['middleware'] ?? [], 'the middleware of a route no request was on');
        // And the app is as boot left it for all that: a request finds nothing of another.
        self::assertSame([], $this->json('/cairo-test/probe'));
    }

    public function testEveryRequestStartsWithWhatAWarmRequestLeft(): void
    {
        $this->start('--in-flight=1', '--warm=/cairo-test/counted', '--warm=/cairo-test/whoami');
        // One from the warm request and one of its own, however many came before.
        self::assertSame(['count' => 2], $this->json('/cairo-test/counted'));
        self::assertSame(['count' => 2], $this->json('/cairo-test/counted'));
        $this->json('/cairo-test/dirty');
        self::assertSame(self::THE_THREADS, $this->json('/cairo-test/probe'));
        self::assertSame(['user' => null], $this->json('/cairo-test/whoami'));
    }

    public function testTheFrameworksServicesThatAWarmRequestMadeStayWithEachRequestsOwnValues(): void
    {
        $this->start('--in-flight=1', '--warm=/cairo-test/kept/warm');
        $first = $this->json('/cairo-test/kept/first');
        $second = $this->json('/cairo-test/kept/second');
        // Made once, before the first request, and by no request since: but the app's own
        // singleton and Vite, which each request makes again, unless boot made it (Laravel 13.50).
        $handler = 'Illuminate\\Contracts\\Debug\\ExceptionHandler';
        $vite = 'Illuminate\\Foundation\\Vite';
        $byBoot = $first['viteByBoot'];
        self::assertSame([$handler => 1, $vite => $byBoot ? 1 : 2, 'cairo-test.lazy' => 2, 'redirect' => 1], $first['built']);
        self::assertSame([$handler => 1, $vite => $byBoot ? 1 : 3, 'cairo-test.lazy' => 3, 'redirect' => 1], $second['built']);
        // What the warm request did to the handler every request finds; what the first did, not the second.
        self::assertContains('warm', $first['dontReport']);
        self::assertSame($first['dontReport'], $second['dontReport']);
        self::assertNotContains('first', $second['dontReport']);
    }

    public function testANewVisitorStartsNothingOfTheWarmRequestsVisitor(): void
    {
        $this->start('--in-flight=1', '--warm=/cairo-test/visitor');
        $first = $this->json('/cairo-test/visitor');
        $second = $this->json('/cairo-test/visitor');
        // Each new visitor's session is its own.
        self::assertNotSame($first['token'], $second['token']);
        self::assertSame(40, strlen($first['token']));
        self::assertSame(['warm' => null, 'queued' => false, 'nonce' => null], array_diff_key($first, ['token' => 0]));
        self::assertSame(['warm' => null, 'queued' => false, 'nonce' => null], array_diff_key($second, ['token' => 0]));
    }

    public function testAThreadAsksForAPageTheAppDoesNotHaveBeforeItServes(): void
    {
        $this->start('--in-flight=1', '--warm=/cairo-test/counted');
        // The framework's own request first, then the app's, each marked, and none of a client's:
        // a request starts with the app as boot left it, however many came before.
        $warm = ['/__cairo/warm 1 404', '/cairo-test/counted 1 200'];
        self::assertSame($warm, $this->json('/cairo-test/warm-requests'));
        self::assertSame($warm, $this->json('/cairo-test/warm-requests'));
        self::assertSame([404, $this->get('/cairo-test/nothing-here')[1]], $this->get('/__cairo/warm'));
    }

    public function testNoPageIsAskedForWhenTheAppTurnsItOff(): void
    {
        $this->start('--in-flight=1', '--warm-framework=off');
        self::assertSame([], $this->json('/cairo-test/warm-requests'));
    }

    public function testAnAppWithAFallbackRouteIsNotAskedForIt(): void
    {
        $this->env = ['CAIRO_TEST_FALLBACK' => '1'];
        $this->start('--in-flight=1');
        self::assertSame([], $this->json('/cairo-test/warm-requests'));
        self::assertSame([404, 'the app has a page for every path'], $this->get('/cairo-test/nothing-here'));
    }

    public function testAWarmPathThatFailsIsLoggedAndTheServerServes(): void
    {
        $this->start('--warm=/cairo-test/fails');
        self::assertSame([200, 'hello'], $this->get('/cairo-test/hello'));
        self::assertStringContainsString('warm: GET /cairo-test/fails answered 500', self::$server->getOutput() . self::$server->getErrorOutput());
    }
}
