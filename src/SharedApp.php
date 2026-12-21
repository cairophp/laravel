<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Cairo\Laravel\Redis\PooledPredisConnection;
use Cairo\World;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Redis\Connections\PhpRedisConnection;

/**
 * One booted app for all the requests of a PHP thread.
 *
 * The thread boots one app, outside every world. Then each object the app is
 * made of is kept (Cairo\World::keep()): from there on a world has its own
 * values for the properties of those objects, as it has for every static
 * property, and starts with what they held after boot. Each request runs in
 * a new world of the thread's, so what it does to the container, the
 * router, the auth manager or a package's singleton is its world's and ends
 * with it, and the objects themselves, and everything they hold that no
 * request changes, exist once.
 */
final class SharedApp
{
    /** How many objects were found, and how many values a world has (objects' properties and statics). */
    public readonly int $objects;
    public readonly int $slots;

    /** @var array<string, int> what stays one for all requests (ObjectGraph::shared()) */
    public readonly array $shared;

    /** With $watch: what looks, after a request, for what the requests share and one of them changed. */
    public readonly ?Leaks $leaks;

    /** @param Application $app booted, outside every world */
    public function __construct(Application $app, bool $watch = false)
    {
        $objects = ObjectGraph::of($app);
        self::closeConnections($app, $objects);
        $this->objects = count($objects);
        $this->shared = ObjectGraph::shared($objects);
        $this->slots = World::keep($objects);
        $this->leaks = $watch ? new Leaks($objects) : null;
    }

    /**
     * A connection that boot opened is one socket, which the worlds would
     * share: each world connects for itself. A Redis connection that the
     * app's objects hold (a service that boot() gave Redis::connection())
     * is pooled, as the pools were installed before boot: what boot made of
     * its client (a database, a name, a user) becomes its config, which every
     * client of its pool is made with (PooledPredisConnection::carryBoot()).
     * One that is not pooled (taken in register(), or with the pools off) is
     * closed here too.
     *
     * @param list<object> $objects
     */
    public static function closeConnections(Application $app, array $objects): void
    {
        foreach ($objects as $object) {
            if ($object instanceof Connection) {
                $object->disconnect();
            } elseif ($object instanceof PooledPredisConnection) {
                $other = $object->carryBoot();
                if ($other !== null) {
                    self::notCarried((string) $object->getName(), $other);
                }
            } elseif ($object instanceof RedisConnection) {
                // Predis's own client closes its socket, which it opens again on the next command.
                $object instanceof PhpRedisConnection ? $object->disconnect() : $object->client()->disconnect();
            }
        }
        if ($app->resolved('redis')) {
            $redis = $app->make('redis');
            foreach (array_keys($redis->connections() ?? []) as $name) {
                $redis->purge($name);
            }
        }
    }

    /** A command that boot sent on a kept Redis connection and that no config can say. */
    private static function notCarried(string $connection, string $command): void
    {
        error_log("cairo: the Redis connection \"{$connection}\" was sent {$command} while the app booted, which its requests' clients do not have: they are made as its config says");
    }
}
