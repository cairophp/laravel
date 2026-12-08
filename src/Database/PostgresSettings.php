<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Illuminate\Database\Connectors\PostgresConnector;
use PDO;

/**
 * A pooled PostgreSQL connection as new, for a connection whose `pool` entry
 * asks for it (`'reset' => true`): what a request set on it (`SET`, a role),
 * its temporary tables, prepared statements and advisory locks are the
 * session's, and the next request would find them. `DISCARD ALL` is
 * PostgreSQL's own statement for that, the one PgBouncer runs between two
 * clients. It puts the settings back to the server's, so what Laravel's
 * connector sets on a new connection is set again, with Laravel's own methods.
 *
 * Not the default: it is two more round trips for each request that used
 * the connection, and no pool of Go's or Java's does it unasked either.
 */
final class PostgresSettings extends PostgresConnector
{
    /** @param array<string, mixed> $config of the connection, from config/database.php */
    public function asNew(PDO $pdo, array $config): void
    {
        $pdo->exec('discard all');   // alone: PostgreSQL refuses it among other statements
        $this->configureIsolationLevel($pdo, $config);
        $this->configureTimezone($pdo, $config);
        $this->configureSearchPath($pdo, $config);
        if (method_exists($this, 'configureSynchronousCommit')) {   // not in every Laravel this package takes
            $this->configureSynchronousCommit($pdo, $config);
        }
    }
}
