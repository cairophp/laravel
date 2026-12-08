<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

/**
 * The PDO of a SQLite connection where PHP has the class for it (8.4 and
 * newer), which says whether PHP code added a SQL function to it. Nothing
 * takes a function off a connection again, so one that a request added
 * would be the next request's. SQLite can be asked: it lists every function
 * it has, which measured 0.2 ms of a request, most of what the whole look at
 * a pooled connection cost (SQLiteLeftovers). Noting it here costs nothing,
 * and that list is asked for only where a connection is not of this class:
 * on PHP 8.3, and where an app has a connector of its own for SQLite.
 */
final class SQLitePdo extends \Pdo\Sqlite
{
    private bool $added = false;

    /** Has PHP code added a SQL function to this connection, or loaded an extension into it? */
    public function added(): bool
    {
        return $this->added;
    }

    public function createFunction(string $function_name, callable $callback, int $num_args = -1, int $flags = 0): bool
    {
        $this->added = true;
        return parent::createFunction($function_name, $callback, $num_args, $flags);
    }

    public function createAggregate(string $name, callable $step, callable $finalize, int $numArgs = -1): bool
    {
        $this->added = true;
        return parent::createAggregate($name, $step, $finalize, $numArgs);
    }

    public function loadExtension(string $name): void
    {
        $this->added = true;
        parent::loadExtension($name);
    }

    /** PDO's older name for it (deprecated in PHP 8.5), which PDO would answer itself, past createFunction(). */
    public function sqliteCreateFunction(string $function_name, callable $callback, int $num_args = -1, int $flags = 0): bool
    {
        return $this->createFunction($function_name, $callback, $num_args, $flags);
    }

    /** As sqliteCreateFunction(). */
    public function sqliteCreateAggregate(string $name, callable $step, callable $finalize, int $numArgs = -1): bool
    {
        return $this->createAggregate($name, $step, $finalize, $numArgs);
    }
}
