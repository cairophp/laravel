# cairophp/laravel

Laravel on the [Cairo](https://github.com/cairophp/cairo) application server.

**This is an experiment, not a release.** To serve a Laravel app on Cairo today, use
[cairophp/laravel-octane](https://github.com/cairophp/octane), the Octane driver. What is here
answers one question: can the requests that a PHP thread runs at the same time share **one**
booted app, instead of each having its own?

The first answer uses worlds and needs a Cairo built with `Cairo\World::keep()`, which no Cairo
release has. The second, [without worlds](#without-worlds), needs nothing of Cairo that is not
in `main` today.

## The idea

In Cairo's fiber mode a PHP thread runs many requests at once, each in its own fiber. A Laravel
app keeps the state of the request it serves in its own objects (the container, the router, the
auth manager, a package's singleton), so the Octane driver boots one app for each request a
thread has in flight: 64 at once are 64 booted apps.

Here a thread boots one app. Then it takes every object the app is made of (what can be reached
from the container and from static properties, through properties, arrays and closures) and
hands them to Cairo: from there on each request has its own values for the properties of those
objects, as it already has for static properties, and starts with what they held after boot.
The objects, and everything in them that no request changes, exist once. Cairo swaps the values
that differ when it switches between two requests.

Nothing in Laravel, in Octane or in a package is replaced or patched for it.

## Try it

The package is not on Packagist.

```sh
composer config repositories.cairo-laravel vcs https://github.com/cairophp/laravel
composer require cairophp/laravel:dev-main
php artisan cairo:shared --workers=4 --concurrency=64 -v
```

| Option | What it does |
|--------|--------------|
| `--host`, `--port` | Where to listen (127.0.0.1:8000) |
| `--workers` | PHP threads, each with one booted app (`auto`: one for each CPU) |
| `--concurrency` | Requests a thread serves at once in its app (8) |
| `--max-requests` | Requests for each of them before the thread is replaced (500) |
| `--serve` | How a request is served, see below (`octane`, `kernel`, `router`, `copies`, `copy`) |
| `--pool` | Database connections and Redis clients from pools of the thread, see [Connection pools](#connection-pools): `request` or `statement` |
| `--pool-max` | The connections a thread opens to one server (the concurrency) |
| `--binary` | The path to the cairo binary |

With `-v` each thread logs how many objects it found, how many values a request has of its own,
and what stays one for all requests.

### Three ways to serve a request, on worlds

| `--serve` | A request runs | Its state afterwards |
|-----------|----------------|----------------------|
| `octane` | Octane's worker, unchanged | Kept for the next request of the same view, and reset by Octane's listeners, as in an Octane worker. A view has its own database connections |
| `kernel` | Laravel's HTTP kernel, without Octane | Dropped. Every request starts with the app as boot left it, as under PHP-FPM, so nothing has to be reset. Database connections come from a pool of the thread (`--pool=request` unless told otherwise) |
| `router` | The router, without the kernel | As `kernel`. The global middleware and the terminating callbacks do not run: this one is here to measure what the kernel costs, not to serve an app |

## Without worlds

`--serve=copies` and `--serve=copy` share one booted app with no `Cairo\World` at all. The booted
app serves nothing. A request runs on a **copy** of it: every object the app is made of is
cloned, each property of a clone that named one of the app's objects names that object's clone,
and the static properties of the classes that are loaded get a value for each copy (through
`Cairo\RequestLocal`, which Cairo has had since before worlds). What to clone is worked out
once, when the thread starts.

| `--serve` | A request runs | Its state afterwards |
|-----------|----------------|----------------------|
| `copies` | Octane's worker, unchanged, on a copy | Kept for the copy's next request and reset by Octane's listeners. A copy has its own database connections. A thread makes as many copies as it has had requests at once |
| `copy` | Octane's worker on a new copy | Dropped with the copy. Database connections come from a pool of the thread |

PHP alone cannot do all that worlds do, so three things stay shared by the requests of a thread
that worlds keep apart:

- **What a closure captured.** A closure that took an object of the app with `use ($app)` goes
  on naming the booted app's object in every copy: PHP has no way to give a closure another
  value. A closure bound to an object (`$this`) is bound to the copy.
- **The statics of a class that loads after the server started.** Cairo takes request-local
  statics before the server starts only. With `CAIRO_LARAVEL_LEARN=<file>` the server writes
  down the classes that loaded late and keep an object in a static, and the next thread loads
  them before it serves.
- **What PHP will not clone** (`-v` lists it): PHP's own objects and those with a private
  `__clone()`.

`CAIRO_LARAVEL_LEAKS=1` looks for both after every request and logs each find once: a property
of the booted app that changed although no request runs on it, and a static of a late class that
holds something. It reads every object of the app each time, so it is for a test run.

## Connection pools

With `--pool`, no app and no request owns a connection. A thread has a **pool** for each
database and each Redis server its apps connect to, as a Go program has its `sql.DB`, and a
request takes a connection from there when it runs a statement. The Laravel objects stay what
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
request on the same app starts with a transaction count of zero. A request that ends between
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
  connections and Redis connections of Laravel are closed after boot, and each request's view
  opens its own.

## Tests

`tests/ServerTest.php` serves a real Laravel app and checks that requests running at once in one
app each keep their own user, route, request, URL, configuration, locale, view data, container
instance and database transaction.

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
