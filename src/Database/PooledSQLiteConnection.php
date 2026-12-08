<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Illuminate\Database\SQLiteConnection;

/** Laravel's SQLiteConnection over a pool of the thread (TakesFromPool). */
final class PooledSQLiteConnection extends SQLiteConnection
{
    use TakesFromPool;
}
