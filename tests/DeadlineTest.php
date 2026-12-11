<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

/**
 * The time a request may take (`timeout`): past it the client has its 504
 * and the request's code is stopped, with nothing of it left for the next
 * request of the thread. A client that leaves stops nothing, unless the app
 * asked for it (`stop_when_client_leaves`).
 */
final class DeadlineTest extends ServerCase
{
    public function testARequestThatWaitsPastTheTimeoutIsAnswered504AndStopped(): void
    {
        $this->start('--in-flight=4', '--timeout=1');
        $start = microtime(true);
        [$slow, $quick] = $this->atOnce(['/cairo-test/waits/4000', '/cairo-test/waits/200']);
        self::assertLessThan(2.5, microtime(true) - $start, 'the request was not answered at its timeout');
        self::assertStringNotContainsString('done', $slow);
        self::assertSame('{"done":true}', $quick, 'a request beside the slow one was stopped with it');
        $this->json('/cairo-test/forget-notes');
        self::assertSame(504, $this->get('/cairo-test/waits/4000')[0]);
        $notes = $this->notes();
        self::assertContains('waits: start', $notes);
        self::assertNotContains('waits: after the wait', $notes);
        self::assertSame([], $this->json('/cairo-test/probe'));
    }

    public function testCodeThatNeverWaitsIsStoppedAndLeavesNothingInTheApp(): void
    {
        $this->start('--in-flight=1', '--timeout=1');
        $this->json('/cairo-test/forget-notes');
        $start = microtime(true);
        self::assertSame(504, $this->get('/cairo-test/deaf/4000')[0]);
        self::assertLessThan(2.5, microtime(true) - $start);
        // The thread's one place is free again, well before the route would have ended.
        self::assertSame([], $this->json('/cairo-test/probe'), 'what the stopped request did to the app is still there');
        self::assertLessThan(3.0, microtime(true) - $start, 'the code ran on after its timeout');
        self::assertSame(['user' => null], $this->json('/cairo-test/whoami'));
        $notes = $this->notes();
        self::assertContains('deaf: caught Cairo\\Context\\DeadlineExceeded', $notes);
        self::assertNotContains('deaf: end', $notes);
    }

    public function testARequestRunsToItsEndWhenItsClientLeaves(): void
    {
        $this->start('--in-flight=2', '--timeout=10');
        $this->json('/cairo-test/forget-notes');
        $h = curl_init(self::$base . '/cairo-test/waits/600');
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 150]);
        self::assertFalse(curl_exec($h), 'the client was to leave before the answer');
        $deadline = microtime(true) + 5;
        do {
            usleep(100_000);
            $notes = $this->notes();
        } while (!in_array('waits: finally', $notes, true) && microtime(true) < $deadline);
        self::assertSame(['waits: start', 'waits: after the wait', 'waits: after the query', 'waits: finally'], $notes);
    }

    public function testWithTheSettingARequestIsStoppedAtItsNextWaitOnceItsClientLeft(): void
    {
        $this->start('--in-flight=2', '--timeout=10', '--stop-when-client-leaves');
        $this->json('/cairo-test/forget-notes');
        $log = getenv('CAIRO_LARAVEL_TEST_APP') . '/storage/logs/laravel.log';
        $logged = is_file($log) ? filesize($log) : 0;
        $h = curl_init(self::$base . '/cairo-test/waits/600');
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 150]);
        self::assertFalse(curl_exec($h), 'the client was to leave before the answer');
        $deadline = microtime(true) + 5;
        do {
            usleep(100_000);
            $notes = $this->notes();
        } while (!in_array('waits: finally', $notes, true) && microtime(true) < $deadline);
        self::assertSame(['waits: start', 'waits: caught Cairo\\Context\\Canceled', 'waits: finally'], $notes);
        // A client that stays is served as ever, and nobody's leaving is an error in the app's log.
        self::assertSame('{"done":true}', $this->get('/cairo-test/waits/10')[1]);
        clearstatcache();
        self::assertSame($logged, is_file($log) ? filesize($log) : 0, 'a client that left was logged as an error');
    }

    public function testATransactionOfAStoppedRequestIsRolledBackAndItsConnectionIsFree(): void
    {
        if (!getenv('CAIRO_LARAVEL_TEST_DB_DATABASE')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_DB_DATABASE (a MySQL, MariaDB or PostgreSQL database)');
        }
        $this->start('--in-flight=2', '--timeout=1', '--pool=request', '--pool-max=1');
        $this->json('/cairo-test/pool/reset');
        self::assertSame(504, $this->get('/cairo-test/pool/stopped/1')[0]);
        // The pool's one place: a request that still held it would keep this one waiting.
        self::assertSame(['before' => 0, 'after' => 0], $this->json('/cairo-test/pool/insert/2'));
        self::assertSame([2], $this->json('/cairo-test/pool/rows'));
    }

    public function testTheSettingComesFromTheConfigurationAndFromTheServersEnvironment(): void
    {
        self::assertFalse(\Cairo\Laravel\Settings::from([])->stopWhenClientLeaves);
        self::assertTrue(\Cairo\Laravel\Settings::from(['stop_when_client_leaves' => true])->stopWhenClientLeaves);
        self::assertTrue(\Cairo\Laravel\Settings::from([], ['CAIRO_LARAVEL_STOP_WHEN_CLIENT_LEAVES' => '1'])->stopWhenClientLeaves);
    }

    public function testATimeoutThatIsNoTimeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cairo.timeout');
        \Cairo\Laravel\Settings::from(['timeout' => 0]);
    }

    /** @return list<string> how far the routes of this test came */
    private function notes(): array
    {
        return $this->json('/cairo-test/notes')['notes'];
    }
}
