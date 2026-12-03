<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Cairo\World;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Laravel\Octane\Worker;

/**
 * One booted app for all the requests of a PHP thread.
 *
 * The thread boots one app, outside every world. Then each object the app is
 * made of is kept (Cairo\World::keep()): from there on a world has its own
 * values for the properties of those objects, as it has for every static
 * property, and starts with what they held after boot. Each request in
 * flight runs in a world of the thread's, so what it does to the container,
 * the router, the auth manager or a package's singleton is its world's, and
 * the objects themselves, and everything they hold that no request changes,
 * exist once.
 *
 * A world serves one request at a time. With $reuse it keeps what it holds
 * for its next one, as a worker process does: Octane's worker and its
 * listeners run inside it unchanged, and its database connections are its
 * own. Without, a request gets a new world and so the app as boot left it,
 * as under PHP-FPM, and nothing has to be reset.
 */
final class SharedApp
{
    /** @var list<World> */
    private array $idle = [];

    /** How many objects were found, and how many values a world has (objects' properties and statics). */
    public readonly int $objects;
    public readonly int $slots;

    /** @var array<string, int> what stays one for all requests (ObjectGraph::shared()) */
    public readonly array $shared;

    /** With $watch: what looks, after a request, for what the requests share and one of them changed. */
    public readonly ?Leaks $leaks;

    /** @param Worker $worker booted, outside every world */
    public function __construct(private readonly Worker $worker, private readonly bool $reuse = true, bool $watch = false)
    {
        $app = $worker->application();
        $objects = ObjectGraph::of($app);
        self::closeConnections($app, $objects);
        $this->objects = count($objects);
        $this->shared = ObjectGraph::shared($objects);
        $this->slots = World::keep($objects);
        $this->leaks = $watch ? new Leaks($objects) : null;
    }

    /**
     * Runs $serve with the app, in a world that no other request is in.
     *
     * @template T
     * @param callable(Worker): T $serve
     * @return T
     */
    public function with(callable $serve): mixed
    {
        $worker = $this->worker;
        if (!$this->reuse) {
            return (new World())->run(static fn (): mixed => $serve($worker));
        }
        $world = array_pop($this->idle) ?? new World();
        try {
            return $world->run(static fn (): mixed => $serve($worker));
        } finally {
            $this->idle[] = $world;
        }
    }

    /**
     * A connection that boot opened is one socket, which the worlds would
     * share: each world connects for itself.
     *
     * @param list<object> $objects
     */
    public static function closeConnections(Application $app, array $objects): void
    {
        foreach ($objects as $object) {
            if ($object instanceof Connection) {
                $object->disconnect();
            }
        }
        if ($app->resolved('redis')) {
            $redis = $app->make('redis');
            foreach (array_keys($redis->connections() ?? []) as $name) {
                $redis->purge($name);
            }
        }
    }
}
