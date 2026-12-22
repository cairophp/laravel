<?php

declare(strict_types=1);

namespace Cairo\Laravel\Redis;

use Closure;

/**
 * The client of a pooled connection as Laravel's command() reads it: each
 * call goes to the client that the calling fiber holds of the pool. The
 * tasks of a request share the connection, and Laravel reads its client
 * again to retry a command whose connection was lost, after a wait in which
 * another task may have taken a client of its own.
 */
final class FiberClient
{
    /** @param Closure(): object $client the calling fiber's client */
    public function __construct(private readonly Closure $client)
    {
    }

    /** @param array<array-key, mixed> $arguments */
    public function __call(string $method, array $arguments): mixed
    {
        return ($this->client)()->{$method}(...$arguments);
    }
}
