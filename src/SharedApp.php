<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Cairo\Laravel\Redis\PooledPredisConnection;
use Cairo\World;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Predis\ClientInterface as PredisClient;
use RuntimeException;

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

    /** @var list<PhpRedisConnection> the phpredis connections that the app's objects hold */
    private readonly array $phpRedis;

    /** @param Application $app booted, outside every world */
    public function __construct(Application $app, bool $watch = false)
    {
        $this->phpRedis = self::closeConnections($app, ObjectGraph::of($app));
        // Again: what the closing let go of (a client that boot took) is no part of the app.
        $objects = ObjectGraph::of($app);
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
     * closed here too, and a phpredis one that Laravel's own connector made
     * connects as the package's (PhpRedisConnector::adopt()).
     *
     * @param list<object> $objects
     * @return list<PhpRedisConnection> those of phpredis, which ownClients() gives each request a client of
     */
    public static function closeConnections(Application $app, array $objects): array
    {
        $phpRedis = [];
        foreach ($objects as $object) {
            if ($object instanceof Connection) {
                $object->disconnect();
            } elseif ($object instanceof PooledPredisConnection) {
                $other = $object->carryBoot();
                if ($other !== null) {
                    self::notCarried((string) $object->getName(), $other);
                }
                $object->forgetBootClient();
            } elseif ($object instanceof PredisClient) {
                // A Predis client that an object keeps (a connection's client()): its socket
                // would be every request's; each request's world connects it for itself.
                $object->disconnect();
            } elseif ($object instanceof RedisConnection) {
                // Predis's own client closes its socket, which it opens again on the next command.
                $object instanceof PhpRedisConnection ? $object->disconnect() : $object->client()->disconnect();
                if ($object instanceof PhpRedisConnection) {
                    // Without a connector, nothing can give its requests a client of their own.
                    if ((fn (): bool => $this->connector === null)->call($object)) {
                        throw new RuntimeException(sprintf(
                            'The phpredis connection "%s" that the app keeps was made without a connector, so its requests would share one client: take it from Laravel\'s Redis manager (Redis::connection())',
                            (string) $object->getName()
                        ));
                    }
                    Redis\PhpRedisConnector::adopt($object);
                    $phpRedis[] = $object;
                }
            }
        }
        if ($app->resolved('redis')) {
            $redis = $app->make('redis');
            foreach (array_keys($redis->connections() ?? []) as $name) {
                $redis->purge($name);
            }
        }
        return $phpRedis;
    }

    /**
     * In a request's world: each phpredis connection that the app's objects
     * hold gets a client of the request's own, from the connection's
     * connector. phpredis keeps its socket in C, where no world has its own:
     * the requests of a thread would share one, and a request's SELECT, AUTH
     * or MULTI would reach the others. The client is the world's, and goes
     * with it when the request ends.
     */
    public function ownClients(): void
    {
        foreach ($this->phpRedis as $connection) {
            (function (): void {
                $this->client = ($this->connector)();   // closeConnections() refused one without
            })->call($connection);
        }
    }

    /** A command that boot sent on a kept Redis connection and that no config can say. */
    private static function notCarried(string $connection, string $command): void
    {
        error_log("cairo: the Redis connection \"{$connection}\" was sent {$command} while the app booted, which its requests' clients do not have: they are made as its config says");
    }
}
