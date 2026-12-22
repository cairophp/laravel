<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Redis clients from pools of the thread (Cairo\Laravel\Redis). Needs a
 * Redis server (CAIRO_LARAVEL_TEST_REDIS_HOST, with _PORT and _DB beside it;
 * the database is flushed) and predis/predis in the test app.
 */
final class RedisPoolTest extends ServerCase
{
    public function testACommandTakesAClientAndGivesItBack(): void
    {
        $this->serve(2);
        $start = microtime(true);
        $answers = $this->all(array_map(static fn (int $i): string => "/cairo-test/redis/ids/{$i}/300", range(1, 8)));
        $took = microtime(true) - $start;
        foreach ($answers as $n => $answer) {
            self::assertSame($n + 1, $answer['value']);
        }
        self::assertLessThanOrEqual(2, count(array_unique([...array_column($answers, 'first'), ...array_column($answers, 'second')])));
        // The pause of a request holds no client: 8 of them overlap on 2 clients.
        self::assertLessThan(0.9, $took, sprintf('took %.2fs: requests waited for a client during their pause', $took));
        $this->assertAllBack(2);
    }

    public function testATransactionKeepsItsClient(): void
    {
        $this->serve(4);
        // Transactions that pause between MULTI and EXEC, among requests that send plain commands.
        $paths = [];
        foreach (range(1, 4) as $i) {
            $paths[] = "/cairo-test/redis/multi/{$i}";
            $paths[] = "/cairo-test/redis/ids/{$i}/20";
        }
        foreach ($this->all($paths) as $n => $answer) {
            $i = intdiv($n, 2) + 1;
            if ($n % 2 === 0) {
                self::assertSame(['set' => 'OK', 'incr' => $i + 1, 'value' => $i + 1], $answer);
            } else {
                self::assertSame($i, $answer['value'], 'a command went into the transaction of another request');
                self::assertGreaterThan(0, $answer['first']);
            }
        }
        $this->assertAllBack(4);
    }

    public function testACallbackKeepsItsClientAndTheCacheWorks(): void
    {
        $this->serve(4);
        foreach ($this->all(array_map(static fn (int $i): string => "/cairo-test/redis/callback/{$i}", range(1, 8))) as $n => $answer) {
            self::assertSame(['transaction' => $n + 11, 'pipeline' => $n + 12], $answer);
        }
        foreach ($this->all(array_map(static fn (int $i): string => "/cairo-test/redis/cache/{$i}", range(1, 8))) as $n => $answer) {
            self::assertSame(['value' => $n + 1, 'locked' => true, 'again' => false, 'added' => 3], $answer);
        }
        $this->assertAllBack(4);
    }

    public function testATransactionLeftOpenEndsWithItsRequest(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['queued' => 'QUEUED'], $this->json('/cairo-test/redis/left-open/1'));
        // The next request has the only client the pool may open: a new one.
        self::assertSame(['value' => null], $this->json('/cairo-test/redis/get/open:1'));
        self::assertSame(['first', 'second', 'value'], array_keys($this->json('/cairo-test/redis/ids/7/0')));
        self::assertSame(['value' => '7'], $this->json('/cairo-test/redis/get/value:7'));
    }

    /** A client that a request moved to another database (SELECT) is that request's, and no other's after it. */
    public function testAClientThatARequestChangedIsNotGivenOn(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['value' => 'in 14'], $this->json('/cairo-test/redis/moved'));
        // The only client the pool may open: the next request's is in the connection's database.
        self::assertSame(['value' => null], $this->json('/cairo-test/redis/get/moved'));
    }

    /** The same for a SELECT that executeRaw() sent. */
    public function testAClientThatARawCommandChangedIsNotGivenOn(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['value' => 'in 14'], $this->json('/cairo-test/redis/moved-raw'));
        self::assertSame(['value' => null], $this->json('/cairo-test/redis/get/moved-raw'));
    }

    /** READONLY, READWRITE and ASKING change what a cluster's client does: the client is no other request's after it. */
    #[\PHPUnit\Framework\Attributes\DataProvider('clusterCommands')]
    public function testAClusterCommandKeepsTheClientOutOfThePool(string $command): void
    {
        $this->serve(1, '--in-flight=1');
        $sent = $this->json("/cairo-test/redis/cluster/{$command}")['id'];
        self::assertNotSame($sent, $this->json('/cairo-test/redis/asked/0')['first']);
    }

    /** @return array<string, array{string}> */
    public static function clusterCommands(): array
    {
        return ['readonly' => ['readonly'], 'readwrite' => ['readwrite'], 'asking' => ['asking']];
    }

    public function testAClientThatARequestNamedIsNotGivenOn(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['name' => 'cairo-test'], $this->json('/cairo-test/redis/named'));
        // The only client the pool may open: the next request's has the name of a new one.
        self::assertNotSame('cairo-test', $this->json('/cairo-test/redis/name')['name']);
    }

    /** CLIENT ID, INFO and the like read: the request keeps no client for them, and none is closed. */
    public function testAQuestionAboutTheClientKeepsNoClient(): void
    {
        $this->serve(2);
        $start = microtime(true);
        $answers = $this->all(array_fill(0, 8, '/cairo-test/redis/asked/300'));
        $took = microtime(true) - $start;
        $clients = array_unique([...array_column($answers, 'first'), ...array_column($answers, 'second')]);
        self::assertLessThanOrEqual(2, count($clients), 'the pool opened new clients after CLIENT ID');
        self::assertLessThan(0.9, $took, sprintf('took %.2fs: requests kept their client during their pause', $took));
        $this->assertAllBack(2);
        // The clients that answered are the pool's still.
        self::assertContains($this->json('/cairo-test/redis/asked/0')['first'], $clients);
    }

    /**
     * A change of the client inside the callback of a pipeline or a transaction, sent raw
     * with the argument's name, or made on the client that client() hands out.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('moves')]
    public function testAClientMovedOutOfSightIsNotGivenOn(string $path, string $key): void
    {
        $this->serve(1, '--in-flight=1');
        $this->json($path);
        // The only client the pool may open: the next request's is in the connection's database.
        self::assertSame(['value' => null], $this->json("/cairo-test/redis/get/{$key}"));
    }

    /** @return array<string, array{string, string}> */
    public static function moves(): array
    {
        return [
            'pipeline' => ['/cairo-test/redis/moved-in/pipeline', 'moved-in-pipeline'],
            'transaction' => ['/cairo-test/redis/moved-in/transaction', 'moved-in-transaction'],
            'raw, named argument' => ['/cairo-test/redis/moved-raw-named', 'moved-raw-named'],
            'client()' => ['/cairo-test/redis/moved-bare', 'moved-bare'],
        ];
    }

    /** CLIENT's subcommand is the first argument that is sent, whatever its key. */
    public function testASubcommandIsReadInTheOrderItIsSentIn(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['name' => 'LIST'], $this->json('/cairo-test/redis/named-out-of-order'));
        self::assertNotSame('LIST', $this->json('/cairo-test/redis/name')['name']);
    }

    public function testAClientThatListensIsNotGivenOn(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['ok' => true], $this->json('/cairo-test/redis/listened'));
        self::assertSame(['value' => null], $this->json('/cairo-test/redis/get/nothing'));
    }

    public function testATransactionLeftOpenInAPipelineEndsWithItsRequest(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['ok' => true], $this->json('/cairo-test/redis/left-open-in-pipeline/1'));
        self::assertSame(['value' => null], $this->json('/cairo-test/redis/get/open-pipe:1'));
        self::assertSame(['first', 'second', 'value'], array_keys($this->json('/cairo-test/redis/ids/7/0')));
    }

    /** A DISCARD that Redis refused ends nothing: the client's WATCH goes on, and so it is given to nobody. */
    public function testARefusedDiscardKeepsTheClientOutOfThePool(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['ok' => true], $this->json('/cairo-test/redis/discard-refused'));
        self::assertSame(['aborted' => false], $this->json('/cairo-test/redis/tx'));
    }

    /** An EXEC before a WATCH in one pipeline ends no WATCH: the client is given on unwatched. */
    public function testAWatchAfterAnExecInAPipelineIsNotGivenOn(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['ok' => true], $this->json('/cairo-test/redis/pipeline-watch'));
        self::assertSame(['aborted' => false], $this->json('/cairo-test/redis/tx'));
    }

    /** A DISCARD that Redis refused and Predis returned (exceptions => false) ends no WATCH: the client is given on unwatched. */
    public function testARefusedDiscardThatIsReturnedIsNotGivenOn(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['discard' => 'ERR DISCARD without MULTI'], $this->json('/cairo-test/redis/discard-returned'));
        self::assertSame(['aborted' => false], $this->json('/cairo-test/redis/tx/quiet'));
    }

    /**
     * A WATCH that goes on is its request's until the request ends it: the transaction that the
     * request sends next is aborted by it, as Redis has it, on the client that watches.
     */
    #[DataProvider('watchesThatGoOn')]
    public function testAWatchThatGoesOnIsItsRequestsOwn(string $path): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertTrue($this->json($path)['aborted']);
        self::assertSame(['aborted' => false], $this->json('/cairo-test/redis/tx'));
        self::assertSame(['aborted' => false], $this->json('/cairo-test/redis/tx/quiet'));
    }

    /** @return array<string, array{string}> */
    public static function watchesThatGoOn(): array
    {
        return [
            'after an EXEC in one pipeline' => ['/cairo-test/redis/pipeline-watch/exec'],
            'after a DISCARD that Redis refused in a reply' => ['/cairo-test/redis/discard-returned/exec'],
        ];
    }

    /** A client whose UNWATCH is refused is dropped, not given on. */
    public function testAClientWhoseUnwatchIsRefusedIsDropped(): void
    {
        $this->serve(1, '--in-flight=1');
        $watched = $this->json('/cairo-test/redis/unwatch-refused/watch')['id'];
        self::assertNotSame($watched, $this->json('/cairo-test/redis/unwatch-refused/next')['id']);
    }

    /**
     * A command that Laravel retries once its connection was lost runs again on its own fiber's
     * client, not on the client of a task of the same request that has a MULTI open.
     */
    public function testARetriedCommandStaysOnItsFibersClient(): void
    {
        $this->serve(2, '--in-flight=1');
        $answer = $this->json('/cairo-test/redis/retried');
        self::assertSame(['OK'], $answer['task'], 'the retried command went into the task\'s transaction');
        self::assertContains($answer['blpop'], [null, 'lost']);
    }

    /** An EXEC that a pipeline's callback queued and never sent ends nothing: the MULTI goes on with the client. */
    public function testAnExecQueuedInAPipelineThatThrewEndsNothing(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['ok' => true], $this->json('/cairo-test/redis/pipeline-throws/1'));
        self::assertSame(['value' => null], $this->json('/cairo-test/redis/get/pipe-throws:1'));
        self::assertSame(7, $this->json('/cairo-test/redis/ids/7/0')['value']);
    }

    /** A task's own transaction does not end the transaction of the fiber that started it. */
    public function testATasksTransactionLeavesItsRequestsOwn(): void
    {
        $this->serve(2, '--in-flight=1');
        self::assertSame(['ok' => true], $this->json('/cairo-test/redis/two-fibers/1'));
        self::assertSame(['value' => null], $this->json('/cairo-test/redis/get/first:1'));
        self::assertSame(7, $this->json('/cairo-test/redis/ids/7/0')['value']);
        self::assertSame(8, $this->json('/cairo-test/redis/ids/8/0')['value']);
    }

    /** A command that its context's deadline cut off leaves its client out of the pool. */
    public function testACommandCutOffLeavesItsClientOutOfThePool(): void
    {
        $this->serve(1, '--in-flight=1');
        self::assertSame(['ok' => true], $this->json('/cairo-test/redis/cut'));
        self::assertSame(7, $this->json('/cairo-test/redis/ids/7/0')['value']);
    }

    /** UNWATCH inside MULTI ends nothing: the client stays its transaction's until EXEC. */
    public function testAnUnwatchInsideATransactionKeepsItsClient(): void
    {
        $this->serve(1);
        $paths = [];
        foreach (range(1, 3) as $i) {
            $paths[] = "/cairo-test/redis/multi-unwatch/{$i}";
            $paths[] = "/cairo-test/redis/ids/{$i}/20";
        }
        foreach ($this->all($paths) as $n => $answer) {
            $i = intdiv($n, 2) + 1;
            if ($n % 2 === 0) {
                self::assertSame(['incr' => $i + 1, 'value' => $i + 1], $answer);
            } else {
                self::assertGreaterThan(0, $answer['first'], 'a command went into the transaction of another request');
                self::assertGreaterThan(0, $answer['second'], 'a command went into the transaction of another request');
            }
        }
        $this->assertAllBack(1);
    }

    /** A callback that changes nothing gives its client back as it was: the pool opens no other. */
    public function testACallbackThatChangesNothingKeepsThePoolsClient(): void
    {
        $this->serve(1, '--in-flight=1');
        $client = $this->json('/cairo-test/redis/asked/0')['first'];
        self::assertSame(['transaction' => 11, 'pipeline' => 12], $this->json('/cairo-test/redis/callback/1'));
        self::assertSame($client, $this->json('/cairo-test/redis/asked/0')['first']);
    }

    private function serve(int $max, string $concurrency = '--in-flight=8'): void
    {
        if (!getenv('CAIRO_LARAVEL_TEST_REDIS_HOST')) {
            self::markTestSkipped('set CAIRO_LARAVEL_TEST_REDIS_HOST (a Redis server whose database 15 may be flushed)');
        }
        $this->start($concurrency, '--pool=request', "--pool-max={$max}");
        if ($this->get('/cairo-test/redis/reset')[0] === 404) {
            self::markTestSkipped('the test app has no predis/predis');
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

    /** No request holds a client any more, and the pool never opened more than $max. */
    private function assertAllBack(int $max): void
    {
        $pools = $this->madeWith($max, $this->json('/cairo-test/redis/stats'));
        self::assertNotEmpty($pools, 'the client came from no pool');
        foreach ($pools as $pool) {
            self::assertLessThanOrEqual($max, $pool['open']);
            self::assertSame($pool['open'], $pool['idle']);
            self::assertSame(0, $pool['waiting']);
        }
    }
}
