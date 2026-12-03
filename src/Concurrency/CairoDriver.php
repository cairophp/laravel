<?php

declare(strict_types=1);

namespace Cairo\Laravel\Concurrency;

use Cairo\Context;
use Cairo\World;
use Carbon\CarbonInterval;
use Closure;
use Illuminate\Concurrency\ConcurrencyManager;
use Illuminate\Contracts\Concurrency\Driver;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Arr;
use Illuminate\Support\Defer\DeferredCallback;
use Illuminate\Support\Facades\Context as LaravelContext;
use Throwable;

use function Cairo\async;
use function Cairo\await;
use function Illuminate\Support\defer;

/**
 * Laravel's Concurrency::run() on a Cairo thread. Each task is a fiber of
 * the thread that runs the request, so the waits of the tasks overlap, and
 * runs in a world of its own on the thread's one app: it starts with the app
 * as boot left it, as a task of Laravel's process driver starts with a new
 * app, and what it does to the app is gone with it. Nothing is serialized:
 * a task returns its result as it is, and a failed task throws its own
 * exception to the caller, once the other tasks have ended.
 *
 * As with the process driver, a task has the request's Context (Laravel's)
 * and nothing else of the request: not its user, not its route.
 */
final class CairoDriver implements Driver
{
    /**
     * Makes "cairo" a driver of the app's concurrency manager, and its
     * default where the configuration names a driver that starts processes
     * (process, fork), which a server of threads should not.
     */
    public static function install(Application $laravel): void
    {
        if (!class_exists(ConcurrencyManager::class)) {
            return;   // Laravel before 11.23
        }
        $manager = $laravel->make(ConcurrencyManager::class);
        // The manager binds the closure to itself: no `self` in it.
        $manager->extend('cairo', fn (): CairoDriver => new CairoDriver());
        if (in_array($manager->getDefaultInstance(), ['process', 'fork'], true)) {
            $manager->setDefaultInstance('cairo');
        }
    }

    /**
     * @param Closure|array<array-key, Closure> $tasks
     * @param CarbonInterval|int|null $timeout seconds until the tasks are given up: Cairo\Context\DeadlineExceeded is thrown
     * @return array<array-key, mixed> each task's result under the task's key
     */
    public function run(Closure|array $tasks, CarbonInterval|int|null $timeout = null): array
    {
        $tasks = Arr::wrap($tasks);
        $context = LaravelContext::dehydrate();
        $run = static function () use ($tasks, $context): array {
            $running = [];
            foreach ($tasks as $key => $task) {
                $running[$key] = async(static fn (): mixed => (new World())->run(static function () use ($task, $context): mixed {
                    LaravelContext::hydrate($context);
                    return $task();
                }));
            }
            $results = [];
            $failure = null;
            foreach ($running as $key => $task) {
                try {
                    $results[$key] = await($task);
                } catch (Throwable $e) {
                    $failure ??= $e;   // the others end first: none outlives the call
                }
            }
            if ($failure !== null) {
                throw $failure;
            }
            return $results;
        };
        if ($timeout === null) {
            return $run();
        }
        $scope = Context::current()->withTimeout((float) ($timeout instanceof CarbonInterval ? $timeout->totalSeconds : $timeout));
        try {
            return $scope->run($run);
        } finally {
            $scope->cancel();
        }
    }

    /** @param Closure|array<array-key, Closure> $tasks */
    public function defer(Closure|array $tasks): DeferredCallback
    {
        return defer(fn () => $this->run($tasks));
    }
}
