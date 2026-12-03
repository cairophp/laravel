<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use ArrayObject;
use Cairo\Pool;
use Closure;
use Throwable;

/**
 * The connection pools of a thread, one for each server its apps connect
 * to, made on first use. The apps a thread runs (one for each request in
 * flight, or one for all) share them: a pool is the thread's, as Go's
 * sql.DB is the process's.
 */
final class Pools
{
    /** How many a thread keeps: an app that makes up connections (one for each tenant) drops the pool unused longest. */
    private const MOST = 64;

    /**
     * @param array<array-key, mixed> $server what is connected to: a pool for each
     * @param array{max?: int, wait?: ?float, lifetime?: float, idle_time?: float} $settings
     *        max: connections the thread opens; wait: seconds a request waits for a free
     *        one before it fails (none: until its deadline); lifetime, idle_time: seconds
     *        before a connection is retired
     * @param Closure(): mixed $connect opens one
     * @return Pool|null none where what is connected to cannot be told from another (its config holds code)
     */
    public static function of(array $server, array $settings, Closure $connect): ?Pool
    {
        try {
            $key = hash('xxh128', serialize([$server, $settings]));
        } catch (Throwable) {
            return null;
        }
        $pools = self::all();
        if (($pool = $pools[$key] ?? null) !== null) {
            unset($pools[$key]);
            $pools[$key] = $pool;   // used last
            return $pool;
        }
        if (count($pools) >= self::MOST) {
            foreach ($pools as $oldest => $unused) {
                unset($pools[$oldest]);
                break;
            }
        }
        return $pools[$key] = new Pool(
            $connect,
            max: max(1, (int) ($settings['max'] ?? 16)),
            acquireTimeout: isset($settings['wait']) ? (float) $settings['wait'] : null,
            maxLifetime: (float) ($settings['lifetime'] ?? 0),
            maxIdleTime: (float) ($settings['idle_time'] ?? 0),
        );
    }

    /** @return array<string, array{open: int, idle: int, waiting: int, max: int}> what each pool of the thread holds */
    public static function stats(): array
    {
        $stats = [];
        foreach (self::all() as $key => $pool) {
            $stats[$key] = $pool->stats();
        }
        return $stats;
    }

    /**
     * A static variable and PHP's own collection, not a static property:
     * Cairo keeps the statics and the objects of an app apart for each app
     * a thread runs, and a pool is the thread's.
     *
     * @return ArrayObject<string, Pool>
     */
    private static function all(): ArrayObject
    {
        static $pools = null;
        return $pools ??= new ArrayObject();
    }
}
