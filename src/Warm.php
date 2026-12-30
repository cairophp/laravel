<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use ArrayIterator;
use ArrayObject;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Session\Session;
use Illuminate\Cookie\CookieJar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\MaintenanceModeManager;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Routing\Contracts\CallableDispatcher;
use Illuminate\Routing\Contracts\ControllerDispatcher;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteAction;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Pluralizer;
use ReflectionClass;
use ReflectionProperty;
use SplObjectStorage;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;
use WeakMap;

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
    /** The path of the request that warms the framework itself: one that no app has a page for. */
    public const NOWHERE = '/__cairo/warm';

    /** What only holds other values, each of which keeps() looks at (ObjectGraph::beyond()). */
    private const HOLDERS = [Closure::class, WeakMap::class, SplObjectStorage::class, ArrayObject::class, ArrayIterator::class];

    /**
     * The services of the framework's own that every request would build
     * again after a warm request, and that hold the app's configuration
     * and nothing of a request: the ones keeps() may keep. A list and not
     * a rule, because a service of Laravel's can keep what a request did
     * in an array (Vite, the assets of a page to preload): such a service
     * is built again for every request, as it is without this list, unless
     * boot makes it.
     */
    private const KEPT = [
        'blade.compiler', 'redirect', ExceptionHandler::class, ResponseFactory::class,
        MaintenanceModeManager::class, CallableDispatcher::class, ControllerDispatcher::class,
    ];

    /** The services nearly every request asks the container for (the list Laravel Octane warms). */
    private const SERVICES = [
        'auth', 'cache', 'cache.store', 'config', 'cookie', 'db', 'db.factory', 'db.transactions', 'encrypter', 'files',
        'hash', 'log', 'router', 'routes', 'session', 'session.store', 'translator', 'url', 'view',
    ];

    /**
     * What needs no request: the services nearly every request asks for are
     * made, the Eloquent models of app/Models are booted, with the inflector
     * that names their tables and what Eloquent remembers of a model's
     * class, the object of the default database connection is made (it
     * connects at its first query), and the routes are prepared.
     */
    public static function app(Application $app): void
    {
        foreach (self::SERVICES as $service) {
            $app->bound($service) && $app->make($service);
        }
        Pluralizer::inflector();
        foreach (self::models($app) as $class) {
            try {
                self::model(new $class());
            } catch (Throwable) {
                // A model that boot cannot make is booted by the first request that uses it.
            }
        }
        try {
            $app->bound('db') && $app->make('db')->connection();
        } catch (Throwable) {
            // No usable default connection: an app without a database.
        }
        self::routes($app);
    }

    /**
     * What Eloquent finds out about a model's class at first use and keeps in statics: its
     * table, which of its methods are accessors and mutators, the types of its casts, its
     * collection and builder classes, whether it soft deletes. Asked of an empty model, for the
     * columns the class names itself. No query is sent and no accessor, mutator or scope of the
     * app runs: those are a request's to run.
     */
    private static function model(Model $model): void
    {
        $model->getTable();
        $model->getMutatedAttributes();
        $castType = Closure::bind(fn (string $key): string => $this->getCastType($key), $model, $model::class);
        $columns = [
            $model->getKeyName(), ...array_keys($model->getCasts()), ...$model->getFillable(), ...$model->getHidden(),
            ...$model->getVisible(), ...$model->getAppends(),
            ...($model->usesTimestamps() ? [$model->getCreatedAtColumn(), $model->getUpdatedAtColumn()] : []),
        ];
        foreach (array_unique(array_filter($columns, 'is_string')) as $column) {
            $model->hasGetMutator($column);
            $model->hasSetMutator($column);
            $model->hasAttributeGetMutator($column);
            $model->hasAttributeSetMutator($column);
            $model->hasCast($column) && $castType($column);
        }
        $model->newCollection();
        $model->newModelQuery();
        $model->getDates();
        method_exists($model, 'isSoftDeletable') && $model::isSoftDeletable();   // not in every Laravel this package takes
        method_exists($model, 'isPrunable') && $model::isPrunable();
    }

    /**
     * What the router works out for a route when a request first meets it: the pattern its
     * path is matched with, its middleware in the order they run, and the closure of a cached
     * route, which Laravel builds from its text. Nothing of the app runs for it: no middleware
     * is made, no closure is called, and a route whose controller is asked for its middleware
     * as an object (getMiddleware()) is left to the request that makes the controller.
     */
    private static function routes(Application $app): void
    {
        try {
            $router = $app->make('router');
            foreach ($router->getRoutes()->getRoutes() as $route) {
                try {
                    Closure::bind(fn () => $this->compileRoute(), $route, Route::class)();
                    $action = $route->getAction();
                    if (RouteAction::containsSerializedClosure($action)) {
                        // Twice: Laravel builds it from the text each time, and a distribution
                        // that keeps the ones it met again (FastLara) keeps it from the second.
                        unserialize($action['uses'])->getClosure();
                        unserialize($action['uses'])->getClosure();
                    }
                    $controller = $route->getControllerClass();
                    if ($controller !== null && !is_a($controller, HasMiddleware::class, true) && method_exists($controller, 'getMiddleware')) {
                        continue;
                    }
                    $router->gatherRouteMiddleware($route);
                } catch (Throwable) {
                    // The first request to the route prepares it.
                }
            }
        } catch (Throwable) {
            // An app without HTTP routes.
        }
    }

    /**
     * Whole requests, each answered once through the HTTP kernel, so what a
     * request builds on its way is built. First one that needs no word of
     * the app ($framework): a GET for a path the app has no route for
     * (NOWHERE), which passes the global middleware and is answered 404 by
     * the exception handler, as any visitor's is. What Laravel builds for
     * every request, whatever its route, is then built: the pipeline with
     * the global middleware, the request's own services, the handler and
     * its error page. An app with a route for every path (a fallback, a
     * catch-all) gets none: that route is code of the app's, which the app
     * names itself. Then the paths the app names in `cairo.warm`
     * (middleware, the route, views, the services of its controller).
     *
     * Each has the header X-Cairo-Warm: 1, for an app that counts its
     * requests. Then the container is put back to hold what it held before,
     * as Laravel ends a request's lifecycle, but for the services of the
     * framework's own in KEPT that a warm request made and that hold
     * nothing of a request (keeps()): those stay, as if boot had made them,
     * so that no request makes them again. What they left of their visitor
     * in the services boot made is forgotten (forgetTheVisitor()). What a
     * warm request left elsewhere (in a static, in a service that boot
     * made) every world starts with: the paths are the app's choice, and
     * are pages that any visitor gets.
     *
     * @param list<string> $paths
     * @return list<string> a line for each path that was not answered well
     */
    public static function requests(Application $app, array $paths, bool $framework = true): array
    {
        if ($framework && !self::routed($app, self::NOWHERE)) {
            $paths = [self::NOWHERE, ...$paths];
        }
        if ($paths === []) {
            return [];
        }
        $instances = new ReflectionProperty(Container::class, 'instances');
        $before = $instances->getValue($app);
        $booted = [];
        foreach (ObjectGraph::of($app) as $object) {
            $booted[spl_object_id($object)] = $object;
        }
        $nonce = self::vite($before)?->cspNonce();
        $kernel = $app->make(Kernel::class);
        $failed = [];
        foreach ($paths as $path) {
            try {
                $request = self::request($path);
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);
                // The framework's own is answered as the app answers a page it does not have
                // just then (a 503 in maintenance mode): nothing to tell of.
                if ($response->getStatusCode() >= 500 && $path !== self::NOWHERE) {
                    $failed[] = "GET {$path} answered {$response->getStatusCode()}";
                }
            } catch (Throwable $e) {
                $failed[] = "GET {$path} threw " . $e::class . ': ' . $e->getMessage();
            }
        }
        $after = $instances->getValue($app);
        foreach (array_diff_key($after, $before) as $abstract => $instance) {
            if (!in_array($abstract, self::KEPT, true) || !self::keeps($instance, $booted)) {
                $app->forgetInstance((string) $abstract);
            }
        }
        foreach ($before as $abstract => $instance) {
            if (($after[$abstract] ?? null) !== $instance) {
                $app->instance((string) $abstract, $instance);   // boot's request, where a warm one was
            }
        }
        $app->forgetScopedInstances();
        $app->resolved('auth') && $app->make('auth')->forgetGuards();
        self::forgetTheVisitor($instances->getValue($app), $nonce);
        Facade::clearResolvedInstances();
        return $failed;
    }

    /**
     * Whether a service of KEPT that a warm request made stays for every
     * request. The app can bind a class of its own to one of those names,
     * or hand one what a request is about, so it stays only where it is
     * an object of the framework's own, from which nothing that the warm
     * requests made can be reached (apart from what boot made, which every
     * world starts with anyway) but the framework's own objects, closures
     * and PHP's own collections, whose contents are looked at too. Not a
     * request, a response, a route, an exception or a model, which are a
     * request's, and no object of the app's or a package's classes, which
     * could hold what a request is about in any form.
     *
     * @param array<int, object> $booted the objects boot made, by spl_object_id()
     */
    private static function keeps(mixed $instance, array $booted): bool
    {
        if (!is_object($instance) || !self::framework($instance)) {
            return false;
        }
        $made = ObjectGraph::beyond($instance, $booted);
        if ($made === null) {
            return false;
        }
        foreach ($made as $object) {
            if (!in_array($object::class, self::HOLDERS, true) && !self::framework($object)) {
                return false;
            }
        }
        return true;
    }

    private static function framework(object $object): bool
    {
        return str_starts_with($object::class, 'Illuminate\\')
            && !$object instanceof SymfonyRequest && !$object instanceof SymfonyResponse
            && !$object instanceof Route && !$object instanceof Throwable && !$object instanceof Model;
    }

    /**
     * The visitor of the warm requests, in the services that boot made and
     * every world starts from: the session, the cookies queued for the
     * answer, and in Vite (which boot makes from Laravel 13.50 on) the
     * assets to preload and the page's nonce, which would be the same one
     * on every page of an app that makes one only where there is none: a
     * new visitor starts with none of it. Octane forgets the same after each request, but gives the
     * session a new token there, which here every world would share: the
     * session is emptied, under a new id, and each request makes its own
     * token, as it does after boot. Only what the container
     * holds: a service that a warm request made and that was forgotten
     * would be made again here, in boot, if it were asked for.
     *
     * @param array<array-key, mixed> $instances what the container holds, by name
     * @param string|null $nonce the one Vite had before the warm requests
     */
    private static function forgetTheVisitor(array $instances, ?string $nonce): void
    {
        $session = $instances['session'] ?? null;
        if ($session instanceof SessionManager) {
            foreach ($session->getDrivers() as $store) {
                if ($store instanceof Session) {
                    $store->flush();
                    $store->migrate();
                }
            }
        }
        $cookies = $instances['cookie'] ?? null;
        if ($cookies instanceof CookieJar) {
            $cookies->flushQueuedCookies();
        }
        $vite = self::vite($instances);
        if ($vite === null) {
            return;
        }
        if (method_exists($vite, 'flush')) {
            $vite->flush();   // Laravel 12 on
        }
        (function () use ($nonce): void {
            $this->nonce = $nonce;   // useCspNonce() takes no "none"
        })->bindTo($vite, Vite::class)();
    }

    /** @param array<array-key, mixed> $instances what the container holds, by name */
    private static function vite(array $instances): ?Vite
    {
        $vite = $instances[Vite::class] ?? null;
        return $vite instanceof Vite ? $vite : null;
    }

    private static function request(string $path): Request
    {
        return Request::create($path, 'GET', [], [], [], ['HTTP_X_CAIRO_WARM' => '1']);
    }

    /** Whether a route of the app answers a GET for $path. Asked of each route, so none is bound to the request. */
    private static function routed(Application $app, string $path): bool
    {
        try {
            $request = self::request($path);
            foreach ($app->make('router')->getRoutes()->getRoutes() as $route) {
                if ($route->matches($request)) {
                    return true;
                }
            }
            return false;
        } catch (Throwable) {
            return true;   // routes that cannot be asked: no request before the app's own
        }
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
