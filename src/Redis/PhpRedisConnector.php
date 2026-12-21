<?php

declare(strict_types=1);

namespace Cairo\Laravel\Redis;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Redis\Connectors\PhpRedisConnector as LaravelPhpRedisConnector;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\ConfigurationUrlParser;

/**
 * Laravel's phpredis connector, with `persistent` off: phpredis keeps a
 * persistent socket for the thread and hands it from one request to the
 * next, with what the last one left on it (a WATCH, a name, a login). On
 * the runtime each request's client connects for itself. A cluster is
 * Laravel's own.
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

    public function connect(array $config, array $options)
    {
        $config['persistent'] = false;
        if (isset($config['options']) && is_array($config['options'])) {
            unset($config['options']['persistent']);
        }
        unset($options['persistent']);
        return parent::connect($config, $options);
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
