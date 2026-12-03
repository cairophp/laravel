# cairophp/laravel

Laravel on the [Cairo](https://github.com/cairophp/cairo) application server.

A PHP thread boots **one** app, and each request it runs at the same time gets a world on that
app: its own values for everything the app's objects and static properties hold. Nothing in
Laravel, in Octane or in a package is replaced or patched for it.

**Not a release yet.** It needs a Cairo with `Cairo\World::keep()`
([cairophp/cairo#138](https://github.com/cairophp/cairo/pull/138), merged, in the release after
0.11.0). To serve a Laravel app on a released Cairo today, use
[cairophp/laravel-octane](https://github.com/cairophp/octane), the Octane driver.

## The idea

In Cairo's fiber mode a PHP thread runs many requests at once, each in its own fiber. A Laravel
app keeps the state of the request it serves in its own objects (the container, the router, the
auth manager, a package's singleton), so the Octane driver boots one app for each request a
thread has in flight: 64 at once are 64 booted apps.

Here a thread boots one app. Then it takes every object the app is made of (what can be reached
from the container and from static properties, through properties, arrays and closures) and
hands them to Cairo (`Cairo\World::keep()`): from there on each world has its own values for the
properties of those objects, as it already has for static properties, and starts with what they
held after boot. A request runs in a world that no other request is in. The objects, and
everything in them that no request changes, exist once, and Cairo swaps the values when it
switches between two requests.

Measured on a Laravel 13 app with 46 packages, 256 requests in flight on four threads: every one
of the 1,664 checks of the isolation suite right, the speed of a booted app for each request,
and 28 to 38% less memory.

## Try it

The package is not on Packagist.

```sh
composer config repositories.cairo-laravel vcs https://github.com/cairophp/laravel
composer require cairophp/laravel:dev-main
php artisan cairo:install
php artisan cairo:serve
```

`cairo:install` publishes two files into the app:

- `server.php` in the app's root, the Cairo declaration. `cairo:serve` runs
  `cairo serve server.php`, and so can a container or a service file, with no artisan in between.
  It is yours: Laravel answers from the fallback route, so routes of your own on `$http` (a
  WebSocket endpoint, a health check) and other servers on `$app` (gRPC) go next to it.
- `config/cairo.php`, what the runtime reads when a thread boots the app.

| Command | What it does |
|---------|--------------|
| `cairo:install` | Publishes `server.php` and `config/cairo.php` (`--force` overwrites them) |
| `cairo:serve` | Runs the server in the foreground. `--watch` reloads the app when its files change; `-v` has each thread log how many objects it found, how many values a request has of its own, and what stays one for all requests |
| `cairo:reload` | New threads boot the app again and take over; the requests in flight end on the old ones. For new code after a deploy. A change of the address or of the number of threads needs a restart |
| `cairo:stop` | Stops the server once the requests it holds have ended |
| `cairo:status` | Says whether the server is running, with exit code 0 or 1 |

`cairo:reload`, `cairo:stop` and `cairo:status` find the server that `cairo:serve` started through
a file in `storage/logs`. A server that was started with `cairo serve server.php` directly takes
the signals themselves: `SIGUSR1` reloads, `SIGTERM` stops.

| `config/cairo.php` | `cairo:serve` | Default | Meaning |
|--------------------|---------------|---------|---------|
| `host`, `port` | `--host`, `--port` | 127.0.0.1, 8000 | Where the server listens |
| `threads` | `--threads` | `auto` | PHP threads, each with one booted app (`auto`: one for each CPU) |
| `in_flight` | `--in-flight` | 8 | Requests a thread runs at once, each in a world on the thread's app |
| `max_requests` | `--max-requests` | 500 | Requests for each of those before the thread is replaced; 0 for never |
| `pool` | `--pool` | `request` | Database connections and Redis clients from pools of the thread, see [Connection pools](#connection-pools): `request`, `statement` or `off` |
| `pool_max` | `--pool-max` | `in_flight` | The connections a thread opens to one server |
| `leaks` | `--leaks` | off | The leak watch, see [What stays shared](#what-stays-shared) |
| | `--serve` | `octane` | How a request reaches Laravel, see below (`octane`, `kernel`, `router`) |
| | `--binary` | | The path to the cairo binary, when it is not on `PATH` or in the app's root |

An option of `cairo:serve` wins over the configuration file, also when the configuration is
cached.

### Three ways to serve a request

| `--serve` | A request runs | Its state afterwards |
|-----------|----------------|----------------------|
| `octane` | Octane's worker, unchanged, in a world that is used again | Kept for the next request of the same world, and reset by Octane's listeners, as in an Octane worker. What listens to Octane's events goes on working |
| `kernel` | Laravel's HTTP kernel, without Octane, in a new world | Dropped. Every request starts with the app as boot left it, as under PHP-FPM, so nothing has to be reset. Slower on real routes: what a request caches in the app is gone with it |
| `router` | The router, without the kernel | As `kernel`. The global middleware and the terminating callbacks do not run: this one is here to measure what the kernel costs, not to serve an app |

## Connection pools

No world and no request owns a connection. A thread has a **pool** for each database and each
Redis server its app connects to, as a Go program has its `sql.DB`, and a request takes a
connection from there when it runs a statement. `--pool=off` turns the pools off: each world
then opens its own connections and keeps them. The Laravel objects stay what
they are (`DB::connection()` is the app's own `Connection`, with its grammar, its events and its
count of open transactions; `Redis::connection()` is Laravel's Predis connection), so an app
changes nothing: only where the PDO and the Predis client under them come from.

| `--pool` | A request's database connection |
|----------|---------------------------------|
| `request` | Taken at its first statement and kept until the request ends. Everything a session of the database keeps works: `SET`, temporary tables, locks |
| `statement` | Taken for each statement and given back after it, as in Go. A transaction and a cursor keep it until they end. The requests of a thread then need as many connections as they have statements under way at once, not one each. What a session keeps between two statements is lost, so an app that counts on it stays on `request` |

A Redis command takes a client and gives it back, under either setting. What goes on over
several commands keeps its client: from `MULTI` or `WATCH` until `EXEC`, `DISCARD` or
`UNWATCH`, and for the rest of the request after `client()`.

When every connection of a pool is out, a request waits for one, and only its fiber waits. A
transaction that a request left open is rolled back when its connection goes back, and the next
request in the same world starts with a transaction count of zero. A request that ends between
`MULTI` and `EXEC` has its client closed.

A connection in `config/database.php`, of a database or of Redis, takes a `pool` entry:

```php
'mysql' => [
    'driver' => 'mysql',
    // ...
    'pool' => [
        'max' => 16,          // connections a thread opens (--pool-max, or the concurrency)
        'wait' => 2.0,        // seconds a request waits for a free one before it fails (none: until its deadline)
        'lifetime' => 1800,   // seconds before a connection is retired (0: never)
        'idle_time' => 300,   // seconds unused before it is retired (0: never)
        'hold' => 'request',  // or 'statement'; databases only
    ],
],
'sqlite' => ['driver' => 'sqlite', /* ... */ 'pool' => false],   // this one stays Laravel's own
```

How it is hooked: `Connection::resolverFor()`, Laravel's own way to name the class of a
driver's connections, for `mysql`, `mariadb`, `pgsql` and `sqlsrv` (`src/Database`), and
`RedisManager::extend()` for `predis` (`src/Redis`). The pooled classes extend Laravel's, because
Laravel asks a connection for its class in the cache, the queue and the rate limiter.

What is not pooled, and stays as Laravel has it: SQLite, a connection that was given a PDO by
hand, the phpredis client (not built yet), and Redis clusters. `hold: statement` is taken for
MySQL and MariaDB (on a Laravel that reads the id of an inserted row inside the statement) and
PostgreSQL; elsewhere a request keeps its connection. The tasks of one request
(`Octane::concurrently()`) each get a connection of their own, but share the `Connection`
object and so its count of open transactions: a transaction belongs in one task.

## Concurrency

Laravel's `Concurrency::run()` works as it is written, and without processes. On a Cairo thread
the runtime adds a `cairo` driver and makes it the default where the configuration names
`process` or `fork` (a `sync` or a driver of your own stays):

```php
[$users, $orders] = Concurrency::run([
    fn () => User::count(),
    fn () => Order::where('status', 'open')->count(),
]);
```

Each task is a fiber of the thread that runs the request, so their waits overlap, and each has a
world of its own on the thread's app:

- A task starts with the app as boot left it, as a task of Laravel's process driver starts with a
  new app, and what it does to the app is gone with it. It has the request's `Context` (Laravel's,
  as with the process driver) and nothing else of the request: not its user, not its route.
- Its database statements run on a connection of its own from the thread's pool, beside the
  request's, so two queries of one request really run at once.
- Nothing is serialized: a task returns its result as it is, also an object or a closure.
- A task that throws gives the caller its own exception, once the other tasks have ended. With a
  timeout (Laravel 13) the tasks are given up and `Cairo\Context\DeadlineExceeded` is thrown.

`Octane::concurrently()` is not on this driver yet.

## What stays shared

Each request has its own values for declared properties and static properties. What it does not
have for itself:

- The contents of PHP's own collections that boot made (an `ArrayObject`, a `WeakMap`, an
  `SplObjectStorage`), and properties added to an object that its class does not declare. `-v`
  lists the ones the app has.
- Static variables of functions and methods, and global variables.
- An object that boot made and that nothing reachable from the container or a static property
  holds.
- What a library keeps in C (a connection of an extension that boot opened). The database
  connections and Redis connections of Laravel are closed after boot.

The leak watch (`leaks` in `config/cairo.php`, or `cairo:serve --leaks`) looks after every
request and logs each find once: a property that was
added to an object of the app or the contents of one of PHP's collections that a request
changed, and a property of the booted app that changed outside every world. It reads every
object of the app each time, so it is for a test run.

## What was tried and dropped

Sharing one app with no worlds at all, on a copy of the app for each request
(commit `5a7d3fa`): as fast, but PHP alone leaves two things shared that worlds keep apart, what
a closure captured with `use ($app)` and the statics of classes that load after the server
started, and 1,654 to 1,658 of the 1,664 checks were right.

## Tests

`tests/ServerTest.php` serves a real Laravel app and checks that requests running at once in one
app each keep their own user, route, request, URL, configuration, locale, view data, container
instance, database transaction and what a closure captured, and that the leak watch names what
they do share. `tests/CommandsTest.php` installs, serves, asks for the status, reloads (a new
thread boots the app again) and stops. `tests/ConcurrencyTest.php` checks that the tasks of
`Concurrency::run()` overlap and each have their own state.

```sh
tests/fixture/setup.sh /tmp/app
CAIRO_LARAVEL_TEST_APP=/tmp/app CAIRO_BINARY=/path/to/cairo vendor/bin/phpunit
```

Without the two variables the tests skip.

`tests/PoolTest.php` and `tests/RedisPoolTest.php` check the connection pools against a real
MySQL, MariaDB or PostgreSQL database and a real Redis server (the test app then needs
`predis/predis`): requests at once each have their own connection, more requests than
connections take turns, a transaction keeps its connection and its rows, and one that a request
left open ends with it. They skip without `CAIRO_LARAVEL_TEST_DB_DATABASE` (with `_DRIVER`,
`_HOST`, `_PORT`, `_USERNAME`, `_PASSWORD` beside it) and `CAIRO_LARAVEL_TEST_REDIS_HOST` (with
`_PORT` and `_DB`; that database is flushed).

## License

Apache-2.0
