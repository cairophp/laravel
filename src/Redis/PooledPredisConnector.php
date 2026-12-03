<?php

declare(strict_types=1);

namespace Cairo\Laravel\Redis;

use Cairo\Laravel\Pools;
use Illuminate\Contracts\Redis\Connector;
use Illuminate\Redis\Connectors\PredisConnector;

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
        $pool = Pools::of(
            ['redis', $config, $options],
            ((array) $settings) + $this->defaults,
            static fn () => $connector->connect($config, $options)->client()
        );
        return $pool === null ? $connector->connect($config, $options) : new PooledPredisConnection($pool, $config);
    }

    public function connectToCluster(array $config, array $clusterOptions, array $options)
    {
        return $this->connector->connectToCluster($config, $clusterOptions, $options);
    }
}
