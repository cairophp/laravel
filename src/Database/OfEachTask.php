<?php

declare(strict_types=1);

namespace Cairo\Laravel\Database;

use Cairo\Context;
use Closure;
use WeakMap;

/**
 * A value of each task's own, for an object that the tasks of a request
 * share: the request has one, and so has each task that it starts with
 * Cairo\async() or Cairo\go(). A task is known by the context its fiber
 * started with, which is how Cairo\Pool knows whose a PDO is: what is
 * remembered of a PDO here is with the task that has it, and goes with it.
 *
 * @internal
 * @template T of object
 */
final class OfEachTask
{
    /**
     * @param Closure(): T $first makes what a task starts with
     * @param object|null $of what the value tells of: those made for the same object are one value (none: for this object alone)
     */
    public function __construct(private readonly Closure $first, private readonly ?object $of = null)
    {
    }

    /** @return T of the task that runs */
    public function mine(): object
    {
        // Of the thread and not in a property: the values of running tasks are nothing that
        // the booted app holds, so they are not looked through for what its requests share.
        static $tasks = null;
        $tasks ??= new WeakMap();
        $values = $tasks[Context::own()] ??= new WeakMap();
        return $values[$this->of ?? $this] ??= ($this->first)();
    }
}
