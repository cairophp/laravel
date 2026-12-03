<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Illuminate\Database\SqlServerConnection;

/** Laravel's SqlServerConnection over a pool of the thread (TakesFromPool). */
final class PooledSqlServerConnection extends SqlServerConnection
{
    use TakesFromPool;
}
