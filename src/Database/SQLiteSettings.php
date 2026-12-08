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
 */
final class SQLiteSettings extends SQLiteConnector
{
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
