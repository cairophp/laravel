<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Illuminate\Database\PostgresConnection;

/** Laravel's PostgresConnection over a pool of the thread (TakesFromPool). */
final class PooledPostgresConnection extends PostgresConnection
{
    use TakesFromPool;
}
