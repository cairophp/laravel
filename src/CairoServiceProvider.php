<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Illuminate\Redis\Connectors\PredisConnector;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\ServiceProvider;

final class CairoServiceProvider extends ServiceProvider
{
    /**
     * CAIRO_LARAVEL_POOL (request or statement), which the serve command
     * sets, has every app that boots on a Cairo thread take its database
     * connections and its Predis clients from the thread's pools.
     */
    public function register(): void
    {
        $hold = (string) getenv('CAIRO_LARAVEL_POOL');
        if (($hold !== 'request' && $hold !== 'statement') || !class_exists(\Cairo\Pool::class)) {
            return;
        }
        $defaults = ['max' => max(1, (int) (getenv('CAIRO_LARAVEL_POOL_MAX') ?: getenv('CAIRO_LARAVEL_CONCURRENCY') ?: 16))];
        Database\DatabasePools::install(['hold' => $hold] + $defaults);
        $pooled = function (RedisManager $redis) use ($defaults): void {
            $redis->extend('predis', fn () => new Redis\PooledPredisConnector(new PredisConnector(), $defaults));
        };
        $this->app->afterResolving('redis', $pooled);
        // Registered after boot (the worker does that for an app that was not told of this
        // package): the connections that boot made are made again, from the pools.
        if ($this->app->resolved('db')) {
            $db = $this->app->make('db');
            array_map($db->purge(...), array_keys($db->getConnections()));
        }
        if ($this->app->resolved('redis')) {
            $redis = $this->app->make('redis');
            $pooled($redis);
            array_map($redis->purge(...), array_keys($redis->connections() ?? []));
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Commands\SharedCommand::class]);
        }
    }
}
