<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Illuminate\Database\MySqlConnection;

/** Laravel's MySqlConnection over a pool of the thread (TakesFromPool). */
final class PooledMySqlConnection extends MySqlConnection
{
    use TakesFromPool;
}
