<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

/**
 * A streamed response, an event stream and a file reach the client while Laravel makes them, and
 * the app is as it was for the request after.
 */
final class StreamTest extends ServerCase
{
    public function testAStreamedResponseArrivesWhileItIsMade(): void
    {
        $this->start();
        [$early, $body] = $this->timed('/cairo-test/stream');
        self::assertSame("part 1\npart 2 for nobody, 2\n", $body);
        self::assertLessThan(0.25, $early, 'the first part waited for the second');

        [$early, $body] = $this->timed('/cairo-test/events');
        self::assertStringStartsWith("event: update\ndata: one\n\nevent: update\ndata: two\n\n", $body);
        self::assertLessThan(0.25, $early, 'the first event waited for the second');
        self::assertSame(['user' => null], $this->json('/cairo-test/whoami'));
    }

    public function testAStreamOfAGeneratorSendsWhatItYields(): void
    {
        $this->start();
        [$early, $body] = $this->timed('/cairo-test/stream/generator');
        self::assertSame("part 1\npart 2 for nobody\n", $body);
        self::assertLessThan(0.25, $early, 'the first part waited for the second');
    }

    public function testAFileIsSentWholeAndInRanges(): void
    {
        $this->start();
        $file = (string) file_get_contents(getenv('CAIRO_LARAVEL_TEST_APP') . '/composer.json');
        self::assertSame([200, $file], $this->get('/cairo-test/download'));
        self::assertSame([206, substr($file, 3, 5)], $this->get('/cairo-test/download', ['Range: bytes=3-7']));
    }

    public function testAStreamStopsWhenItsClientLeaves(): void
    {
        $this->start('--in-flight=2');
        $app = (string) getenv('CAIRO_LARAVEL_TEST_APP');
        $note = "{$app}/storage/framework/cairo-test-stream-left.log";
        @unlink($note);
        $log = "{$app}/storage/logs/laravel.log";
        $logged = is_file($log) ? (int) filesize($log) : 0;
        $h = curl_init(self::$base . '/cairo-test/stream/slow/left');
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 350]);
        self::assertFalse(curl_exec($h), 'the client was to leave in the middle of the stream');
        // The stream would take a second: by then it has stopped, some pieces in.
        usleep(1_300_000);
        $pieces = file($note, FILE_IGNORE_NEW_LINES);
        self::assertContains('piece 1', $pieces);
        self::assertNotContains('end', $pieces, 'the stream went on for a client that had left');
        clearstatcache();
        self::assertSame('', is_file($log) ? (string) file_get_contents($log, false, null, $logged) : '', 'a client that left is nothing to report');
        self::assertSame(['user' => null], $this->json('/cairo-test/whoami'));
    }

    public function testStreamsAtOnceEachReachTheirOwnClient(): void
    {
        $this->start('--in-flight=8');
        $start = microtime(true);
        $bodies = $this->atOnce(array_fill(0, 8, '/cairo-test/stream'));
        self::assertSame(array_fill(0, 8, "part 1\npart 2 for nobody, 2\n"), $bodies);
        self::assertLessThan(1.5, microtime(true) - $start, 'eight streams of 0.3 s did not overlap');
    }
}
