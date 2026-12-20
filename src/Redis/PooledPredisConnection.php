<?php

declare(strict_types=1);

namespace Cairo\Laravel\Redis;

use Cairo\Context;
use Cairo\Pool;
use Closure;
use Illuminate\Redis\Connections\PredisConnection;
use Predis\Command\CommandInterface;

/**
 * Laravel's Predis connection over a pool of the thread's clients, as a
 * command on go-redis takes a connection for itself: each command takes a
 * client and gives it back, so the requests of a thread need as many
 * clients as they have commands under way at once.
 *
 * What goes on over several commands keeps its client: from MULTI or
 * WATCH until EXEC, DISCARD or UNWATCH, and for the rest of the request
 * after client(), or after a pipeline, a transaction or a subscription
 * that was asked for as an object. A request that ends in the middle of
 * one has its client closed, not given to the next request.
 */
final class PooledPredisConnection extends PredisConnection
{
    private const BEGINS = ['multi' => true, 'watch' => true, 'pubsubloop' => true, 'monitor' => true];
    private const ENDS = ['exec' => true, 'discard' => true, 'unwatch' => true];

    /**
     * What changes the client for the commands after it (its database, its
     * user, its name, its protocol): the request keeps that client for the
     * rest of its commands, and it is closed when the request ends, not
     * given to another with the change on it. CLIENT is one unless its
     * subcommand only reads (CLIENT_READS).
     */
    private const CHANGES = ['select' => true, 'auth' => true, 'client' => true, 'hello' => true, 'swapdb' => true];

    /**
     * The subcommands of CLIENT that only read. Every other one counts as a
     * change, one that a newer Redis adds too.
     */
    private const CLIENT_READS = ['id' => true, 'info' => true, 'list' => true, 'getname' => true, 'getredir' => true, 'trackinginfo' => true, 'help' => true];

    /** The request that changed its client: nothing it ends gives the client back. */
    private int $changed = self::NOBODY;

    private const NOBODY = -1;

    /** The request that keeps its client until it ends. */
    private int $keptBy = self::NOBODY;

    /** The request that is in the middle of something on its client. */
    private int $midway = self::NOBODY;

    /** @param array<string, mixed> $config */
    public function __construct(private readonly Pool $pool, array $config)
    {
        parent::__construct(null, $config);
    }

    /** The request's own client, which it keeps from here on. */
    public function client()
    {
        $this->keptBy = Context::current()->requestId;
        return $this->client = $this->pool->get();
    }

    public function command($method, array $parameters = [])
    {
        [$name, $arguments] = self::sent($method, $parameters);
        $request = Context::current()->requestId;
        $client = $this->pool->get();
        // Laravel's command() reads the client from this connection, which the tasks of a
        // request share: no other fiber of the thread runs between here and there. Before
        // Cairo's time slices none could.
        if (function_exists('Cairo\\keepTurn')) {
            \Cairo\keepTurn();
        }
        $this->client = $client;
        try {
            return parent::command($method, $parameters);
        } finally {
            if (self::changes($name, $arguments)) {
                $this->changed = $request;
                $this->begun($request);
            } elseif (isset(self::BEGINS[$name]) || (($name === 'pipeline' || $name === 'transaction') && !self::hasCallback($arguments))) {
                $this->begun($request);
            } elseif (isset(self::ENDS[$name]) && $this->changed !== $request) {
                $this->midway = self::NOBODY;
            }
            if ($this->keptBy !== $request && $this->midway !== $request) {
                $this->pool->put();
            }
        }
    }

    public function createSubscription($channels, Closure $callback, $method = 'subscribe')
    {
        try {
            parent::createSubscription($channels, $callback, $method);
        } finally {
            // A client that was subscribed is not one to send commands on.
            $this->midway = self::NOBODY;
            $this->pool->discard();
        }
    }

    /**
     * The command that the server gets, in lower case, and its arguments:
     * executeRaw() and executeCommand() send the one they are given, which
     * keeps or changes its client as the same command sent by its name does.
     *
     * @param array<array-key, mixed> $parameters
     * @return array{0: string, 1: array<array-key, mixed>}
     */
    private static function sent(string $method, array $parameters): array
    {
        $name = strtolower($method);
        $given = $parameters[0] ?? null;
        if ($name === 'executeraw' && is_array($given) && $given !== []) {
            $given = array_values($given);
            return [strtolower((string) array_shift($given)), $given];
        }
        if ($name === 'executecommand' && $given instanceof CommandInterface) {
            return [strtolower($given->getId()), $given->getArguments()];
        }
        return [$name, $parameters];
    }

    /** @param array<array-key, mixed> $arguments */
    private static function changes(string $name, array $arguments): bool
    {
        if ($name !== 'client') {
            return isset(self::CHANGES[$name]);
        }
        $asked = $arguments[0] ?? null;
        return !is_string($asked) || !isset(self::CLIENT_READS[strtolower($asked)]);
    }

    /** @param array<array-key, mixed> $parameters */
    private static function hasCallback(array $parameters): bool
    {
        foreach ($parameters as $parameter) {
            if (is_callable($parameter)) {
                return true;
            }
        }
        return false;
    }

    private function begun(int $request): void
    {
        if ($this->midway === $request) {
            return;
        }
        $this->midway = $request;
        // Runs before the pool takes the client back (last deferred, first run).
        Context::defer(function () use ($request): void {
            if ($this->changed === $request) {
                $this->changed = self::NOBODY;
            }
            if ($this->midway === $request) {
                $this->midway = self::NOBODY;
                $this->pool->discard();
            }
        });
    }
}
