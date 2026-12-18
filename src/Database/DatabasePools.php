<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Cairo\Laravel\Pools;
use Cairo\Pool;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use PDO;

/**
 * Database connections through pools, as Go's database/sql has them: the
 * requests of a thread share a pool for each database, and a request's
 * Laravel connection takes its PDO from there instead of opening its own.
 *
 * Hooked through Connection::resolverFor(), Laravel's own way to name the
 * class of a driver's connections. A connection in config/database.php
 * takes a 'pool' entry: false to keep it out, or an array of
 * max (connections a thread opens), wait (seconds a request waits for a
 * free one before it fails; none: until its deadline), lifetime and
 * idle_time (seconds before a connection is retired), hold
 * ('request': a request keeps its connection until it ends; 'statement':
 * it goes back after each statement outside a transaction), and reset
 * (true: nothing that a request left on a connection reaches the next one).
 */
final class DatabasePools
{
    private const CONNECTIONS = [
        'mysql' => PooledMySqlConnection::class,
        'mariadb' => PooledMariaDbConnection::class,
        'pgsql' => PooledPostgresConnection::class,
        'sqlsrv' => PooledSqlServerConnection::class,
        'sqlite' => PooledSQLiteConnection::class,
    ];

    /** The connections a thread keeps to one SQLite file, unless its config names a number. */
    private const FILE_MAX = 1024;

    /**
     * Has the connections that the app makes from now on take from pools.
     *
     * @param array{max?: int, wait?: ?float, lifetime?: float, idle_time?: float, hold?: string, reset?: bool} $defaults
     *        for the connections whose config says nothing else
     */
    public static function install(array $defaults = []): void
    {
        self::defaults($defaults);
        foreach (self::CONNECTIONS as $driver => $class) {
            Connection::resolverFor($driver, static function ($pdo, $database, $prefix, $config) use ($class) {
                $connection = new $class($pdo, $database, $prefix, $config);
                if (!$pdo instanceof Closure || ($config['pool'] ?? []) === false || self::inMemory($config)) {
                    return $connection;   // a PDO that is there already, the app said no, or a database that is one connection's own
                }
                $pool = self::of($config, $pdo);
                return $pool === null ? $connection : $connection->takeFrom($pool, self::perStatement($config));
            });
        }
    }

    /**
     * The pool of the connections that $config describes, made on first use.
     *
     * @internal
     * @param array<string, mixed> $config of a connection, from config/database.php
     * @param Closure(): \PDO $connect opens one
     */
    public static function of(array $config, Closure $connect): ?Pool
    {
        $settings = ((array) ($config['pool'] ?? [])) + self::ofAFile($config) + self::defaults();
        // By what is connected to, not by name: an app may point a name at another database (a tenant's).
        unset($config['pool'], $config['name'], $settings['hold']);
        $reset = ($settings['reset'] ?? false) === true;
        if ($reset && in_array($config['driver'] ?? '', ['mysql', 'mariadb'], true)) {
            // PDO's MySQL driver has no way to make a session as new (no
            // COM_RESET_CONNECTION): what a request set would reach the next
            // one, which reset forbids. Such a connection is a request's own.
            self::once("'reset' => true on a {$config['driver']} connection: PDO cannot make its session as new, so it is not pooled (a connection for each request)");
            return null;
        }
        return Pools::of($config, $settings, ...self::kept($config, $connect, $reset));
    }

    /** Logs $line once for the thread. */
    private static function once(string $line): void
    {
        static $said = [];
        if (!isset($said[$line])) {
            $said[$line] = true;
            error_log("cairo: {$line}");
        }
    }

    /**
     * An in-memory SQLite database lives in its connection: each one a pool opened
     * would be a database of its own. By the rule of Laravel's SQLiteConnector, which
     * takes every `file:` name for one.
     *
     * @param array<string, mixed> $config
     */
    private static function inMemory(array $config): bool
    {
        $path = (string) ($config['database'] ?? '');
        return ($config['driver'] ?? '') === 'sqlite' && ($path === ':memory:' || str_starts_with($path, 'file:')
            || str_contains($path, '?mode=memory') || str_contains($path, '&mode=memory'));
    }

    /**
     * A SQLite file has no limit of connections for a pool to keep, and a request keeps
     * its connection until it ends (Laravel asks it for the id of the row it inserted):
     * with as few as a database server gets, the tasks of requests that each have one
     * would wait for each other. The pool only keeps the file open, so its limit is one
     * that the requests of a thread and their tasks do not reach.
     *
     * @param array<string, mixed> $config
     * @return array{max?: int}
     */
    private static function ofAFile(array $config): array
    {
        return ($config['driver'] ?? '') === 'sqlite' ? ['max' => self::FILE_MAX] : [];
    }

    /**
     * How the pool opens a connection, and what one gets before its next request. A
     * SQLite connection holds its settings, so it gets those of the config again. A
     * connection holds more than those (SQLite: temporary tables, attached databases,
     * SQL functions), which stays on it, as with any pool, unless the app asked for
     * a reset ($asNew): a SQLite connection that a request left changed in any other
     * way is then refused, so the pool closes it, and a PostgreSQL connection is made
     * as new by the server.
     *
     * @param array<string, mixed> $config
     * @param Closure(): PDO $connect
     * @return array{Closure(): PDO, (Closure(PDO): void)|null}
     */
    private static function kept(array $config, Closure $connect, bool $asNew): array
    {
        if (($config['driver'] ?? '') === 'pgsql' && $asNew) {
            $asNew = new PostgresSettings();
            return [$connect, static fn (PDO $pdo) => $asNew->asNew($pdo, $config)];
        }
        if (($config['driver'] ?? '') !== 'sqlite') {
            return [$connect, null];
        }
        $settings = new SQLiteSettings();
        if (!$asNew) {
            return [$connect, static fn (PDO $pdo) => $settings->again($pdo, $config)];
        }
        $leftovers = new SQLiteLeftovers();
        return [
            static fn (): PDO => $leftovers->opened($connect()),
            static function (PDO $pdo) use ($settings, $leftovers, $config): void {
                $settings->again($pdo, $config);
                $leftovers->refuse($pdo);
            },
        ];
    }

    /** @param array<string, mixed> $config */
    private static function perStatement(array $config): bool
    {
        $hold = ((array) ($config['pool'] ?? []))['hold'] ?? self::defaults()['hold'] ?? 'request';
        // Where Laravel asks the connection for the id of a row after the statement that
        // inserted it has returned, that must be the same connection: the request keeps it.
        return $hold === 'statement' && match ($config['driver'] ?? '') {
            'mysql', 'mariadb' => method_exists(MySqlConnection::class, 'getLastInsertId'),
            'pgsql' => true,
            default => false,
        };
    }

    /**
     * @param array<string, mixed>|null $set
     * @return array<string, mixed>
     */
    private static function defaults(?array $set = null): array
    {
        static $defaults = [];
        return $set === null ? $defaults : $defaults = $set;
    }
}
