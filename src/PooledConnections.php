<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Cairo\Pool;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use PDO;

/**
 * EXPERIMENT: the database connections of requests that each get a new
 * world. Such a request makes its own Connection, and a server connection
 * for each would be opened and closed with it: its PDO comes from a pool of
 * the thread instead (Cairo\Pool), the request's own until it ends, when an
 * open transaction is rolled back.
 */
final class PooledConnections
{
    private const DRIVERS = ['mysql', 'mariadb', 'pgsql', 'sqlsrv'];

    /** Call it at boot, outside every world: the pools are the thread's. */
    public static function install(Application $app, int $max): void
    {
        $factory = $app->make('db.factory');
        $db = $app->make('db');
        foreach ($app->make('config')->get('database.connections', []) as $name => $config) {
            if (!in_array($config['driver'] ?? '', self::DRIVERS, true)) {
                continue;
            }
            $pool = new Pool(static fn (): PDO => $factory->make($config, $name)->getPdo(), max: $max);
            $db->extend($name, static function (array $config, string $name) use ($factory, $pool): Connection {
                $pdo = static fn (): PDO => $pool->get();
                return $factory->make($config, $name)->setPdo($pdo)->setReadPdo($pdo);
            });
        }
    }
}
