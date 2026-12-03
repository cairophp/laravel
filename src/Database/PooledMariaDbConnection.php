<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Illuminate\Database\MariaDbConnection;

/** Laravel's MariaDbConnection over a pool of the thread (TakesFromPool). */
final class PooledMariaDbConnection extends MariaDbConnection
{
    use TakesFromPool;
}
