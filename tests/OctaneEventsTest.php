<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

/**
 * The runtime tells the app that it lives on as Laravel Octane's servers do, and fires Octane's
 * events around each request, also in an app that has no Laravel Octane.
 */
final class OctaneEventsTest extends ServerCase
{
    public function testEachRequestIsAnnouncedByOctanesEvents(): void
    {
        $this->start('--in-flight=8');
        $log = getenv('CAIRO_LARAVEL_TEST_APP') . '/storage/framework/cairo-test-octane.log';
        @unlink($log);
        $ids = range(1, 16);
        $answers = $this->atOnce(array_map(static fn (int $id): string => "/cairo-test/octane/{$id}", $ids));
        $want = [];
        foreach ($ids as $i => $id) {
            // The listener's word to the app is there for its own request, among the others.
            self::assertSame(['octane' => true, 'received' => "cairo-test/octane/{$id}"], json_decode($answers[$i], true));
            array_push($want, "received cairo-test/octane/{$id}", "handled cairo-test/octane/{$id} 200", "terminated cairo-test/octane/{$id} 200");
        }
        $noted = file($log, FILE_IGNORE_NEW_LINES);
        sort($noted);
        sort($want);
        self::assertSame($want, $noted);
    }
}
