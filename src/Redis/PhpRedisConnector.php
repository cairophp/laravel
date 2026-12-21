<?php

declare(strict_types=1);

namespace Cairo\Laravel\Redis;

use Cairo\Context;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connectors\PhpRedisConnector as LaravelPhpRedisConnector;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\ConfigurationUrlParser;
use ReflectionFunction;

/**
 * Laravel's phpredis connector, with `persistent` off: phpredis keeps a
 * persistent socket for the thread and hands it from one request to the
 * next, with what the last one left on it (a WATCH, a name, a login). On
 * the runtime each request's client connects for itself, and is closed
 * when the request ends. A cluster is Laravel's own.
 */
final class PhpRedisConnector extends LaravelPhpRedisConnector
{
    public static function install(Application $laravel): void
    {
        $fresh = static function (RedisManager $redis): void {
            // Laravel binds the closure to the manager: the class by its name, not self.
            $redis->extend('phpredis', fn () => new PhpRedisConnector());
        };
        $laravel->afterResolving('redis', $fresh);
        if ($laravel->resolved('redis')) {
            $redis = $laravel->make('redis');
            $fresh($redis);
            array_map($redis->purge(...), array_keys($redis->connections() ?? []));
        }
    }

    /**
     * The phpredis connections whose config asks for `persistent`, where
     * Laravel's connector reads it: the connection's entry (its `url` too),
     * the `options` of all connections, and its own `options`.
     *
     * @return list<string> their names
     */
    public static function persistent(Application $laravel): array
    {
        $redis = (array) $laravel->make('config')->get('database.redis', []);
        if (($redis['client'] ?? 'phpredis') !== 'phpredis') {
            return [];
        }
        $shared = (array) ($redis['options'] ?? []);
        unset($shared['parameters']);
        $names = [];
        foreach ($redis as $name => $config) {
            if (in_array($name, ['client', 'options', 'clusters'], true) || !is_array($config)) {
                continue;
            }
            $config = (new ConfigurationUrlParser())->parseConfiguration($config);
            if (self::asked($config, $shared)) {
                $names[] = (string) $name;
            }
        }
        return $names;
    }

    /**
     * A kept connection that Laravel's own connector made (in a provider's
     * register(), before install(), or by a RedisManager of the app's own)
     * connects its requests' clients as this one does. One of a connector
     * that the app made itself stays as it is.
     */
    public static function adopt(PhpRedisConnection $connection): void
    {
        $ours = new self();   // made here: in the closure, self is the connection's class
        (function () use ($ours): void {
            $made = $this->connector instanceof Closure ? (new ReflectionFunction($this->connector))->getClosureThis() : null;
            if ($made !== null && $made::class === LaravelPhpRedisConnector::class) {
                $this->connector = Closure::bind($this->connector, $ours, LaravelPhpRedisConnector::class);
            }
        })->call($connection);
    }

    /** Every client that Laravel's connector makes, the first of a connection and those it connects again. */
    protected function createClient(array $config)
    {
        $config['persistent'] = false;
        $client = parent::createClient($config);
        if (Context::current()->requestId !== 0) {
            // PHP would close it once it frees the client, which a cycle may put off until its collector runs.
            Context::defer(static fn () => $client->close());
        }
        return $client;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $shared
     */
    private static function asked(array $config, array $shared): bool
    {
        // Laravel's connector merges them in this order, the last one winning.
        $merged = array_merge($config, $shared, (array) ($config['options'] ?? []));
        return (bool) ($merged['persistent'] ?? false);
    }
}
