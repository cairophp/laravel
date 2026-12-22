<?php

declare(strict_types=1);

namespace Cairo\Laravel\Redis;

/**
 * What Laravel's connection calls its client through: each call goes to the
 * client that the calling fiber holds. The tasks of a request share the
 * connection and each have a client of their own, and Laravel reads the
 * connection's client again whenever it sends a command once more, after a
 * wait in which another task sent a command on its own. So the connection
 * keeps no client of one fiber where another would read it.
 *
 * @mixin \Predis\Client
 */
final class HeldClient
{
    public function __construct(private readonly PooledPredisConnection $connection)
    {
    }

    /** @param array<array-key, mixed> $arguments */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->connection->held()->{$method}(...$arguments);
    }
}
