<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Illuminate\Database\Connectors\SQLiteConnector;
use PDO;

/**
 * What Laravel's connector sets on a new SQLite connection (the config's
 * pragmas, foreign keys, busy timeout, journal mode, synchronous), set
 * again: a pooled connection goes from one request to the next, and what a
 * request changed on it (Schema::disableForeignKeyConstraints()) would be
 * the next one's. Laravel's own methods, so a request starts with what a
 * new connection would have.
 *
 * It is the app's connector for SQLite too (Pools::install()), for the one
 * thing it does differently: the PDO it makes is a SQLitePdo.
 */
final class SQLiteSettings extends SQLiteConnector
{
    /**
     * @param string $dsn
     * @param string|null $username
     * @param string|null $password
     * @param array<int, mixed> $options
     * @return PDO
     */
    protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
    {
        // PHP's own Pdo\Sqlite: the class of that name that Symfony's polyfill gives an older PHP adds
        // a function through PDO's older method, which a class that extends it cannot stand in front of.
        return PHP_VERSION_ID < 80400
            ? parent::createPdoConnection($dsn, $username, $password, $options)
            : new SQLitePdo($dsn, $username, $password, $options);
    }

    /** @param array<string, mixed> $config of the connection, from config/database.php */
    public function again(PDO $pdo, array $config): void
    {
        if (method_exists($this, 'configurePragmas')) {   // not in every Laravel this package takes
            $this->configurePragmas($pdo, $config);
        }
        $this->configureForeignKeyConstraints($pdo, $config);
        $this->configureBusyTimeout($pdo, $config);
        $this->configureJournalMode($pdo, $config);
        $this->configureSynchronous($pdo, $config);
    }
}
