<?php

declare(strict_types=1);

namespace Cairo\Laravel\Tests;

use Cairo\Laravel\Database\DatabasePools;
use PHPUnit\Framework\TestCase;

/**
 * PDO cannot make a MySQL session as new, so a connection that asks for a
 * reset is not pooled: what one request set never reaches another.
 */
final class MysqlResetTest extends TestCase
{
    public function testAMysqlConnectionThatAsksForAResetIsNotPooled(): void
    {
        foreach (['mysql', 'mariadb'] as $driver) {
            $pool = DatabasePools::of(['driver' => $driver, 'host' => '127.0.0.1', 'pool' => ['reset' => true]], static fn () => throw new \LogicException('not connected'));
            self::assertNull($pool, "{$driver} with reset was pooled");
        }
    }
}
