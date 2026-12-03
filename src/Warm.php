<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Pluralizer;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * What a thread does once, before its requests, so that no request does it.
 *
 * A request runs in a new world and so starts with the app as boot left it:
 * what Laravel does at first use and then remembers (a model's boot, the
 * inflector, a service the container builds) a request would do again. Done
 * here, outside every world and before the app's objects are kept, it is
 * part of what every world starts with.
 */
final class Warm
{
    /** The services nearly every request asks the container for (the list Laravel Octane warms). */
    private const SERVICES = [
        'auth', 'cache', 'cache.store', 'config', 'cookie', 'db', 'db.factory', 'db.transactions', 'encrypter', 'files',
        'hash', 'log', 'router', 'routes', 'session', 'session.store', 'translator', 'url', 'view',
    ];

    /**
     * What needs no request: the services nearly every request asks for are
     * made, the Eloquent models of app/Models are booted, with the inflector
     * that names their tables, and the object of the default database
     * connection is made (it connects at its first query).
     */
    public static function app(Application $app): void
    {
        foreach (self::SERVICES as $service) {
            $app->bound($service) && $app->make($service);
        }
        Pluralizer::inflector();
        foreach (self::models($app) as $class) {
            try {
                (new $class())->getTable();
            } catch (Throwable) {
                // A model that boot cannot make is booted by the first request that uses it.
            }
        }
        try {
            $app->bound('db') && $app->make('db')->connection();
        } catch (Throwable) {
            // No usable default connection: an app without a database.
        }
    }

    /**
     * Whole requests, for an app that names paths in `cairo.warm`: each is
     * answered once through the HTTP kernel, so what a request builds on its
     * way (middleware, the route, views, the services of its controller) is
     * built. Then the container is put back to hold what it held before, as
     * Laravel ends a request's lifecycle. What a warm request left elsewhere
     * (in a static, in a service that boot made) every world starts with:
     * the paths are the app's choice, and are pages that any visitor gets.
     *
     * @param list<string> $paths
     * @return list<string> a line for each path that was not answered well
     */
    public static function paths(Application $app, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $instances = new ReflectionProperty(Container::class, 'instances');
        $before = $instances->getValue($app);
        $kernel = $app->make(Kernel::class);
        $failed = [];
        foreach ($paths as $path) {
            try {
                $request = Request::create($path, 'GET');
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);
                if ($response->getStatusCode() >= 500) {
                    $failed[] = "GET {$path} answered {$response->getStatusCode()}";
                }
            } catch (Throwable $e) {
                $failed[] = "GET {$path} threw " . $e::class . ': ' . $e->getMessage();
            }
        }
        $after = $instances->getValue($app);
        foreach (array_keys(array_diff_key($after, $before)) as $abstract) {
            $app->forgetInstance((string) $abstract);
        }
        foreach ($before as $abstract => $instance) {
            if (($after[$abstract] ?? null) !== $instance) {
                $app->instance((string) $abstract, $instance);   // boot's request, where a warm one was
            }
        }
        $app->forgetScopedInstances();
        $app->resolved('auth') && $app->make('auth')->forgetGuards();
        Facade::clearResolvedInstances();
        return $failed;
    }

    /** @return list<class-string<Model>> the models of app/Models that boot can make */
    private static function models(Application $app): array
    {
        if (!is_dir($dir = $app->path('Models'))) {
            return [];
        }
        $models = [];
        foreach (Finder::create()->in($dir)->files()->name('*.php') as $file) {
            $class = $app->getNamespace() . 'Models\\' . str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (!class_exists($class) || !is_subclass_of($class, Model::class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if (!$reflection->isAbstract() && ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0) {
                $models[] = $class;
            }
        }
        return $models;
    }
}
