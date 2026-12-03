<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Laravel\Octane\Worker;

/**
 * EXPERIMENT, no worlds. One booted app for all the requests a thread runs
 * at once, each of which has a copy of it to itself: of its objects
 * (AppCopy) and of the statics of its classes (Statics). The booted app
 * serves nothing; it is what copies are made from.
 *
 * A copy serves one request at a time. With $reuse it keeps what it holds
 * for its next one, as a worker process does: Octane's worker and its
 * listeners run on it unchanged, and its database connections are its own.
 * Without, a request gets a new copy, the app as boot left it.
 */
final class Copies
{
    /** @var list<array{Worker, list<list<mixed>>}> a copy's worker and its statics */
    private array $idle = [];

    public readonly AppCopy $plan;
    public readonly Statics $statics;

    /** What the requests still share, when it is looked for. */
    public readonly ?Leaks $leaks;

    /** How many copies were made. */
    public int $made = 0;

    /**
     * @param Worker $worker booted; it serves no request
     * @param bool $watch look for what the requests still share (Leaks)
     */
    public function __construct(Worker $worker, private readonly bool $reuse = true, bool $watch = false)
    {
        $graph = ObjectGraph::of($worker);
        SharedApp::closeConnections($worker->application(), $graph);
        $this->plan = new AppCopy($graph);
        $this->statics = new Statics();
        $this->leaks = $watch ? new Leaks($graph, $this->statics->covered) : null;
    }

    /**
     * Runs $serve with a copy of the app that no other request is on.
     *
     * @template T
     * @param callable(Worker): T $serve
     * @return T
     */
    public function with(callable $serve): mixed
    {
        [$worker, $statics] = array_pop($this->idle) ?? $this->make();
        $this->statics->restore($statics);
        try {
            return $serve($worker);
        } finally {
            if ($this->reuse) {
                $this->idle[] = [$worker, $this->statics->save()];
            }
        }
    }

    /** @return array{Worker, list<list<mixed>>} */
    private function make(): array
    {
        $this->made++;
        $map = $this->plan->make();
        return [$this->plan->root($map), $this->statics->of($map)];
    }
}
