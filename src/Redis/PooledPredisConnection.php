<?php

declare(strict_types=1);

namespace Cairo\Laravel\Redis;

use Cairo\Context;
use Cairo\Pool;
use Closure;
use Illuminate\Redis\Connections\PredisConnection;
use Predis\ClientInterface;
use Predis\Command\CommandInterface;
use Predis\Response\ErrorInterface;
use RuntimeException;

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
 *
 * Laravel's own command() finds the client through HeldClient, which asks
 * for the calling fiber's each time: the connection is one object for the
 * tasks of a request, and holds no client of one where another reads it.
 *
 * What a command does to its client is the client's watch to tell
 * (ClientWatch): a command that changes the client for those after it (its
 * database, its user, its name, its protocol) keeps it for the rest of the
 * request, and it is closed when the request ends. A client with no watch
 * is kept and closed so after any command.
 */
final class PooledPredisConnection extends PredisConnection
{
    /** What a request asks for as an object and uses over several commands. */
    private const KEEPS = ['pubsubloop' => true, 'monitor' => true];

    /** The request that changed its client: nothing it ends gives the client back. */
    private int $changed = self::NOBODY;

    private const NOBODY = -1;

    /** The request that keeps its client until it ends. */
    private int $keptBy = self::NOBODY;

    /**
     * The fibers that are in the middle of something on their client, by
     * their own context: the tasks of a request each have a client of their own.
     *
     * @var array<int, true>
     */
    private array $midway = [];

    /** The client that the last command went to: boot's own, when boot is over. */
    private ?ClientInterface $last = null;

    /** The key of a config that names the clients its pool makes (CLIENT SETNAME). */
    public const NAME = 'cairo_client_name';

    /**
     * @param array<string, mixed> $poolConfig the connection's config (Laravel 13's PredisConnection keeps its own $config)
     * @param (Closure(array<string, mixed>): ?Pool)|null $poolFor the pool of a config
     */
    public function __construct(private Pool $pool, private array $poolConfig, private readonly ?Closure $poolFor = null)
    {
        // Laravel's command() calls the client of the fiber that runs it, each time it reads it.
        parent::__construct(new HeldClient($this), $poolConfig);
    }

    /** @internal The client that the calling fiber holds (HeldClient). */
    public function held(): ClientInterface
    {
        return $this->pool->get();
    }

    /**
     * Boot is over: what its commands made of this connection's client (the
     * database of SELECT, the name of CLIENT SETNAME, the user of AUTH)
     * becomes the connection's own config, whose pool makes every client so,
     * and boot's client is closed. Returns the name of a command that changed
     * the client otherwise, which no config can say, or null.
     *
     * @throws RuntimeException where no pool can be made for that config
     * (Pools::of() takes none whose config does not serialize): the app does
     * not boot, rather than serve its requests with what the config says
     */
    public function carryBoot(): ?string
    {
        $watch = $this->last !== null ? ClientWatch::of($this->last) : null;
        if ($watch === null || !$watch->changed) {
            return null;
        }
        $config = $this->poolConfig;
        if ($watch->database !== null) {
            $config['database'] = $watch->database;
        }
        if ($watch->name !== null) {
            $config[self::NAME] = $watch->name;
        }
        if ($watch->auth !== null) {
            [$config['username'], $config['password']] = $watch->auth;
        }
        $pool = $this->poolFor !== null ? ($this->poolFor)($config) : null;
        if ($pool === null) {
            // Its requests' clients would not be in that database, with that name or as that user.
            throw new RuntimeException(sprintf(
                'The Redis connection "%s" was given a database, a name or a login while the app booted, which cannot be carried to its requests\' clients: set them in its config (config/database.php)',
                (string) $this->getName()
            ));
        }
        $this->pool->discard();
        $this->pool = $pool;
        $this->poolConfig = $config;
        $this->last = null;
        $this->changed = $this->keptBy = self::NOBODY;
        $this->midway = [];
        return $watch->other;
    }

    /**
     * The app is about to be kept for every request (SharedApp): the client
     * that boot took last is no client of a request. One that boot still
     * holds (kept with client(), changed with no watch, or in the middle of a
     * MULTI, a WATCH or a pipeline) leaves the pool and is closed; one that
     * went back to the pool stays there, the thread's, as its other clients are.
     */
    public function forgetBootClient(): void
    {
        $held = $this->keptBy !== self::NOBODY || $this->changed !== self::NOBODY || $this->midway !== [];
        if ($this->last !== null && $held) {
            $this->pool->discard();
            $this->last->disconnect();
        }
        $this->last = null;
        $this->changed = $this->keptBy = self::NOBODY;
        $this->midway = [];
    }

    /** The request's own client, which it keeps from here on. */
    public function client()
    {
        $this->keptBy = Context::current()->requestId;
        return $this->last = $this->pool->get();
    }

    public function command($method, array $parameters = [])
    {
        $name = strtolower($method);
        $request = Context::current()->requestId;
        $client = $this->pool->get();
        $watch = ClientWatch::of($client);
        $wasOpen = $watch?->open() ?? false;
        if ($watch !== null) {
            self::raw($name, $parameters, $watch);
        }
        $this->last = $client;
        $fiber = spl_object_id(Context::own());
        $came = false;
        try {
            $answer = parent::command($method, $parameters);
            // An error that came as a reply (the client's option 'exceptions' => false) is a command that failed.
            $came = !self::refused($name, $answer);
            return $answer;
        } finally {
            if ($came) {
                $watch?->done();
            } else {
                $watch?->failed();
            }
            if ($watch === null || $watch->changed) {
                // The request keeps that client for the rest of its commands, and it is
                // closed when the request ends, not given to another with the change on it.
                $this->changed = $request;
                $this->begun($fiber);
            } elseif ($watch->open() || isset(self::KEEPS[$name]) || (($name === 'pipeline' || $name === 'transaction') && !self::hasCallback($parameters))) {
                $this->begun($fiber);
            } elseif ($wasOpen && $this->changed !== $request) {
                unset($this->midway[$fiber]);
            }
            if ($this->keptBy !== $request && !isset($this->midway[$fiber])) {
                // A command that the context's end cut off may have left a reply on the way.
                Context::current()->err() !== null ? $this->pool->discard() : $this->pool->put();
            }
        }
    }

    public function createSubscription($channels, Closure $callback, $method = 'subscribe')
    {
        try {
            parent::createSubscription($channels, $callback, $method);
        } finally {
            // A client that was subscribed is not one to send commands on.
            unset($this->midway[spl_object_id(Context::own())]);
            $this->pool->discard();
        }
    }

    /**
     * Tells the watch of the command that executeRaw() and executeCommand()
     * send: it is the one they are given, and passes no processor of the
     * client's. One that cannot be read here may be any.
     *
     * @param array<array-key, mixed> $parameters
     */
    private static function raw(string $name, array $parameters, ClientWatch $watch): void
    {
        if ($name === 'executeraw') {
            $given = $parameters[0] ?? $parameters['arguments'] ?? null;
            $id = is_array($given) ? array_shift($given) : null;
            is_string($id) ? $watch->saw($id, $given) : $watch->unread();
        } elseif ($name === 'executecommand') {
            $given = $parameters[0] ?? $parameters['command'] ?? null;
            $given instanceof CommandInterface ? $watch->saw($given->getId(), $given->getArguments()) : $watch->unread();
        }
    }

    /** Redis answered the command, or one of a pipeline's, with an error. */
    private static function refused(string $name, mixed $answer): bool
    {
        if ($name !== 'pipeline' || !is_array($answer)) {
            return $answer instanceof ErrorInterface;
        }
        foreach ($answer as $reply) {
            if ($reply instanceof ErrorInterface) {
                return true;
            }
        }
        return false;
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

    private function begun(int $fiber): void
    {
        if (isset($this->midway[$fiber])) {
            return;
        }
        $this->midway[$fiber] = true;
        $request = Context::current()->requestId;
        // Runs before the pool takes the client back (last deferred, first run).
        Context::defer(function () use ($fiber, $request): void {
            if ($this->changed === $request) {
                $this->changed = self::NOBODY;
            }
            if (isset($this->midway[$fiber])) {
                unset($this->midway[$fiber]);
                $this->pool->discard();
            }
        });
    }
}
