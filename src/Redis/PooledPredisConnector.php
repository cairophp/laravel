<?php

declare(strict_types=1);

namespace Cairo\Laravel\Redis;

use Cairo\Laravel\Pools;
use Cairo\Pool;
use Illuminate\Contracts\Redis\Connector;
use Illuminate\Redis\Connectors\PredisConnector;
use LogicException;

/**
 * Makes Laravel's Redis connections take their Predis clients from pools
 * of the thread. A connection in config/database.php (redis) takes a
 * 'pool' entry: false to keep it out, or an array of max, wait, lifetime
 * and idle_time (Cairo\Laravel\Pools). A cluster is Laravel's own.
 */
final class PooledPredisConnector implements Connector
{
    /** @param array{max?: int, wait?: ?float, lifetime?: float, idle_time?: float} $defaults */
    public function __construct(private readonly PredisConnector $connector, private readonly array $defaults)
    {
    }

    public function connect(array $config, array $options)
    {
        $settings = $config['pool'] ?? [];
        unset($config['pool']);
        if ($settings === false) {
            return $this->connector->connect($config, $options);
        }
        $connector = $this->connector;
        $settings = ((array) $settings) + $this->defaults;
        // A pool for a config: the connection's own, and the one that boot moved it to (carryBoot()).
        $poolFor = static fn (array $config): ?Pool => Pools::of(
            ['redis', $config, $options],
            $settings,
            static function () use ($connector, $config, $options) {
                $name = $config[PooledPredisConnection::NAME] ?? null;
                unset($config[PooledPredisConnection::NAME]);
                $client = $connector->connect($config, $options)->client();
                if (is_string($name)) {
                    $client->executeRaw(['CLIENT', 'SETNAME', $name]);
                }
                ClientWatch::on($client);
                return $client;
            },
            // What a request did to a client outside the connection's commands (on client() itself).
            static function ($client): void {
                $watch = ClientWatch::of($client);
                if ($watch === null || $watch->changed || $watch->open()) {
                    throw new LogicException('its request changed it, or left a MULTI or a WATCH open');
                }
                if ($watch->watched) {
                    // What the watch counts as the WATCH's end Redis may not have ended: an EXEC
                    // before it in a pipeline, a DISCARD refused and returned (exceptions => false).
                    $unwatched = $client->executeRaw(['UNWATCH']);
                    if ($unwatched !== 'OK') {
                        throw new LogicException("UNWATCH answered {$unwatched}");
                    }
                    $watch->watched = false;
                }
            }
        );
        $pool = $poolFor($config);
        return $pool === null ? $connector->connect($config, $options) : new PooledPredisConnection($pool, $config, $poolFor);
    }

    public function connectToCluster(array $config, array $clusterOptions, array $options)
    {
        return $this->connector->connectToCluster($config, $clusterOptions, $options);
    }
}
