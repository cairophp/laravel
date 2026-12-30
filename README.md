# cairophp/laravel

Laravel on the [Cairo](https://github.com/cairophp/cairo) application server.

A PHP thread boots **one** app, and each request it runs at the same time gets a world on that
app: its own values for everything the app's objects and static properties hold. A request
starts with the app as boot left it and leaves nothing in it. Nothing in Laravel or in a package
is replaced or patched for it, and the app needs no Laravel Octane.

It needs Cairo 0.12.0 or newer, the first release with `Cairo\World::keep()`, and 0.21.0 or newer is
the one to run: in older versions, requests that wait at the same time could get each other's data
from a few of PHP's functions. The package's tests run on Cairo 0.21.0. Before 1.0 a minor
version may change what the package's commands and configuration take.
[cairophp/laravel-octane](https://github.com/cairophp/octane) is the driver for an app that is
served through Laravel Octane's own commands.

Cairo's documentation is at [cairophp.github.io/docs](https://cairophp.github.io/docs/):
[A Laravel app on Cairo](https://cairophp.github.io/docs/docs.html#laravel) is a guide
that serves an app both ways, and [How Cairo works](https://cairophp.github.io/docs/how-cairo-works.html)
shows worlds and the rest of the server, step by step.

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

Measured on a Laravel 13 app with 47 packages, 256 requests in flight on four threads: every one
of the 1,664 checks of the isolation suite right, the speed of a booted app for each request,
and 28 to 38% less memory.

## Try it

It needs the `cairo` binary of [Cairo 0.12.1](https://github.com/cairophp/cairo/releases) or
newer, on `PATH` or in the app's root.

```sh
composer require cairophp/laravel
php artisan cairo:install
php artisan cairo:serve
```

`cairo:install` publishes two files into the app:

- `server.php` in the app's root, the Cairo declaration. `cairo:serve` runs
  `cairo serve server.php`, and so can a container or a service file, with no artisan in between.
  `php artisan serve` still works beside it: that command takes a `server.php` in the app's root for
  its own router, and the file hands it on to Laravel's. A file published before that gives a 500
  there: `php artisan vendor:publish --tag=cairo-server --force` writes the new one.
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
| `timeout` | `--timeout` | 30 | The seconds a request may take, see [Deadlines](#deadlines) |
| `stop_when_client_leaves` | `--stop-when-client-leaves` | off | A request ends at its next wait once its client is gone, see [Deadlines](#deadlines) |
| `max_queue_wait` | `--max-queue-wait` | 0 | The seconds a request may wait for its turn before it gets a 503, see [Overload](#overload); 0 for no limit |
| `pool` | `--pool` | `request` | Database connections and Redis clients from pools of the thread, see [Connection pools](#connection-pools): `request`, `statement` or `off` |
| `pool_max` | `--pool-max` | twice `in_flight` | The most connections a thread opens to one server (not to a SQLite file) |
| `warm_framework` | `--warm-framework=off` | on | Each thread requests a page the app does not have, once, before it serves, see [Warm boot](#warm-boot) |
| `warm` (`CAIRO_WARM`) | `--warm` | none | Paths that each thread requests once before it serves, see [Warm boot](#warm-boot) |
| `leaks` | `--leaks` | off | The leak watch, see [What stays shared](#what-stays-shared) |
| | `--binary` | | The path to the cairo binary, when it is not on `PATH` or in the app's root |

An option of `cairo:serve` wins over the configuration file, also when the configuration is
cached.

### With a cairo.yml

From Cairo 0.18 an app can keep its server settings in `cairo.yml` in its root (the
[cairo CLI](https://github.com/cairophp/cli) writes one with `cairo init --laravel`, next to a
production `php.ini`). `cairo serve` reads it, and the App of `server.php` starts from it:

- Laravel answers on the HTTP server the file declares (`$runtime->http($app)` in `server.php`
  returns it), so the file's `listen` is where the server is, and `--host`, `--port`, `host` and
  `port` are not used.
- What the file sets is the file's: its `threads`, `limits.max_in_flight`, `limits.max_requests`,
  `limits.max_queue_wait`, `app.mode` and the server's `public_dir` win over `config/cairo.php`
  and the options of `cairo:serve`. The rest of `config/cairo.php` (the timeout, the pools, the
  warm boot) is read as before. `in_flight` still sizes the pools (`pool_max`), so keep it and
  `limits.max_in_flight` the same when you set the second.

A `server.php` written before 0.5.0 asks for a server of its own (`$app->http($runtime->address())`):
with a `cairo.yml` that declares the HTTP server, the runtime refuses to start and says to use
`$runtime->http($app)`.

### A new world for each request

A request runs in a **new** world, through Laravel's HTTP kernel (its middleware, the router,
`terminate()`): it starts with the app as boot left it, as under PHP-FPM, and what it did to the
app is gone when it ends. Nothing has to be reset, so there is no list of resets that a package
can be missing from.

The other way, a world that is used again and reset between two requests by Laravel Octane's
listeners, was built first (the package ran Octane's worker). Both ways were measured, on
isolation and on speed, before that one was removed.

Isolation: `tests/fixture/isolation-routes.php` has one request set state in 28 places where
code keeps it, and a later request say what it still finds. With a new world it finds 5, all of
them PHP's own state of a thread, which no option gives a request for itself (a static variable
of a function, a global variable, the time zone, an `ini_set()`, `error_reporting()`). With
Octane's resets it finds 16: those 5, and a static property of an app class, a property of a
service that boot made, an event listener, a macro, `Model::unguard()`,
`Model::preventLazyLoading()`, Carbon's test time, `Number`'s locale, data shared with the
views, the query log switch and the count of open transactions.

Speed (cloud VM, PHP 8.6, a Laravel 13 app, one PHP thread with 64 requests at once;
microseconds of the thread for a request, median of four runs):

| | hello | Two queries | Queries and an HTTP call |
|---|---|---|---|
| Octane's worker in a world that is used again | 794 | 2,182 | 3,614 |
| A new world, nothing done before the requests | 488 | 2,595 | 4,148 |
| **A new world after the warm boot (what the package does)** | **483** | **1,928** | **3,089** |
| A new world after the warm boot and three warm paths | 462 | 1,622 | 3,076 |
| For the bound: a world that is used again, with no reset at all | 369 | 1,642 | 3,356 |

The suite of an app with 47 packages gives 1,664 of 1,664 checks right with each of them.

### Warm boot

A new world costs a few microseconds. What costs is what Laravel does at first use and then
remembers: a model's boot, the inflector behind its table name, a service the container builds, a
compiled route. A request that starts with the app as boot left it does those again, so the
thread does them **once, before its requests**, and every world starts with them done:

- Always: the services nearly every request asks the container for are made (auth, cache, the
  router, the session, views and so on), the Eloquent models of `app/Models` are booted, with
  the inflector, and the object of the default database connection is made (it connects at its
  first query). What Eloquent finds out about a model's class at first use is found out: which
  of its methods are accessors and mutators, the types of its casts, its collection and builder
  classes. And the routes are prepared: the pattern each path is matched with, each route's
  middleware in the order they run, the closure of a cached route. No request is involved, no
  query is sent and no code of the app runs for it (no accessor, no scope, no middleware, no
  controller), so nothing of a request is left in the app.
- By default (`warm_framework`): each thread also requests a page the app does not have, once,
  through the HTTP kernel, before it serves: `GET /__cairo/warm`, which passes the global
  middleware and is answered 404 by the app's exception handler, as any visitor's wrong address
  is. What Laravel builds for every request, whatever its route, is then built: the pipeline
  with the global middleware, the request's services, the handler and its error page. No route
  of the app runs for it, and an app that has a route for every path (a fallback route, a
  catch-all) is not asked at all: that route is the app's code, and the app names its own pages
  below. `'warm_framework' => false` (or `--warm-framework=off`) turns it off, for an app whose
  404 does something that a booting thread should not do.
- With `CAIRO_WARM=/,/login` in `.env` (`warm` in `config/cairo.php`, or
  `--warm=/ --warm=/login`): each thread also requests those paths once, through the HTTP
  kernel, before it serves. Whatever a request builds on its way to those pages is then built
  too (the route's middleware, views, the services of its controller): on a page that reads a
  row, the app's own pages warm measured another 4% less CPU. What a warm request left elsewhere
  than in the container, in a static or in a service that boot made, is where every request
  starts: name pages that any visitor gets, run the app's tests against the server, and let
  `--leaks` tell what the requests share. A warm path that fails is logged
  (`warm: GET /x answered 500`) and the server serves without it. `cairo:install` says so.

After the warm requests the container holds what it held before (the instances they made are
forgotten, the scoped ones too, and the auth guards), as at the end of a request's lifecycle,
except seven services of the framework's own that every request would build again the same way:
the Blade compiler, the redirector, the exception handler, the response factory, the maintenance
mode manager and the two route dispatchers stay, when they are the framework's classes and reach
nothing the warm requests made but the framework's own objects. And their visitor is forgotten
where boot's services kept it: the session is emptied under a new id, so each new visitor gets a
CSRF token of its own, and the cookies they queued and the assets Vite was to preload are dropped.
Each warm request has the header `X-Cairo-Warm: 1`, so an app that counts or records its
requests (a listener of `RequestHandled`, Telescope's filter) can leave them out. A client can
send the same header: it is a mark to skip counting by, never a reason to let a request in.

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

**Tasks and transactions.** A task that a request starts with `Cairo\async()` or `Cairo\go()`
has the request's app and a database connection of its own, and its transactions are its own
too: `DB::transaction()` in five tasks at once is five transactions, and `DB::afterCommit()` (or
a job's or an event's "after commit") in a task waits for that task's commit. So a task is not
in the transaction that its request has open: it does not see the rows the request has not
committed, and the request's rollback leaves what the task committed. What belongs to one
transaction stays in one task. A connection that is not pooled (`--pool=off`, `'pool' => false`,
the ones named below) is one session for all tasks of a request: run no transactions on it in
tasks at once.

A Redis command takes a client and gives it back, under either setting. What goes on over
several commands keeps its client: from `MULTI` or `WATCH` until Redis answers `EXEC`,
`DISCARD` or `UNWATCH` (one that Redis refuses, with an exception or with an error reply where
the client's `exceptions` option is off, or that a pipeline queued and then threw, ends
nothing), and for the rest of the request after `client()`. The commands of a pipeline count
in their order, so a `WATCH` or a `MULTI` that it sends after an `EXEC` goes on for its
request. Each task of a request (`Cairo\async()`, `Cairo\go()`, `Concurrency::run()`)
keeps its own: a transaction of a task's is not its request's, nor the other way round, and a
command that Laravel sends once more (after a closed connection) goes to the client of the
task that sent it. A command that changes the client
for what comes after it (`SELECT`, `AUTH`, `HELLO`, `SWAPDB`, a cluster's `READONLY`, `READWRITE`
and `ASKING`, and `CLIENT` unless it only reads,
as `CLIENT ID`, `INFO`, `LIST` and `GETNAME` do) keeps it for the rest of the request too, and
it is closed when the request ends: the next request never finds another request's database,
user or name on its client. A command sent with `executeRaw()` or `executeCommand()` counts as
the same command sent by its name, and so does one in the callback of a pipeline or a
transaction, and one sent on the client that `client()` returns: each client's commands are
watched where Predis makes them (its command processor, where a key prefix is put on too). A
client that only listens (`SUBSCRIBE`) or that was sent `RESET` or `QUIT` is closed as well, and
`UNWATCH` inside `MULTI` ends nothing. A client that was sent `WATCH` gets `UNWATCH` before it
goes back to the pool, whatever ended its `WATCH` (also a refusal that came in a raw command's
reply, which reads as any answer does), and is closed if that fails: one
round trip, for those clients only. What is not seen is a command that passes no such place:
a raw command or a command object built by hand that is sent on the client of `client()`, or
handed to a pipeline or a transaction inside its callback (`$pipe->executeCommand(...)`). Code
that changes its client that way calls `disconnect()` on that Predis client when it is done,
and Predis connects it again as the connection is configured.

When every connection of a pool is out, a request waits for one, and only its fiber waits. A
transaction that a request left open is rolled back when its connection goes back. A request
that ends between `MULTI` and `EXEC` has its client closed, and so has one whose command a
deadline or a cancel cut off before its answer came: that answer would be the next one's.

The pools are there before the providers boot, so a Redis connection that boot takes and an
object keeps (a service that a provider's `boot()` gives `Redis::connection()`) is a pooled
one too: each request's commands on it go to a client of the pool, as they do on the
connection that a request takes itself. What boot set on it is carried: the database of
`SELECT`, the name of `CLIENT SETNAME` and the user of `AUTH` become that connection's, every
client its pool makes is in that database, with that name and that user, and the client that
boot used is closed. The connection's config is the place for the database and the login
(`database`, `username`, `password`); a connection of the same name that a request takes
itself has what its config says. What boot did to the client that no config can say
(`HELLO`, a subscription, `MONITOR`, `RESET`) is not carried: its requests' clients are made
as the config says, and the log names the connection and the command, once for each app
that boots. A Predis connection with the pools off is closed after boot and connects again in
each request. A phpredis one is closed too, and when a request starts it gets a client of the
request's own from the package's connector, also when Laravel's made the connection (in a
provider's `register()`, or through a `RedisManager` of the app's own): phpredis keeps its
socket in C, where every request of a thread would find the same one. That client connects as the request starts, whether the
request uses it or not (phpredis has no client that connects on its first command), so every
request of such an app pays a connect. A phpredis connection made by hand, without a
connector, that the app keeps stops it at boot, with its name: nothing could give its
requests a client of their own. So does a kept Predis connection whose boot-time database,
name or login cannot be carried to a pool.

A pool is the thread's, not a part of the app that each request gets a copy of: the app's
objects that are kept for every request (Cairo's worlds) leave the pools out, and the clients
that only a pool holds. A client that boot sent a command on stays in its pool for the
thread's requests, as the pool's other clients do. A Predis client that an object keeps itself
(a service that boot gave `Redis::connection()->client()`) is no pool's: it is closed before
the app is kept, and each request that uses it connects it for itself, a connect for each
such request.

A pool has twice as many connections as the thread has requests in flight, unless `--pool-max`
names a number, and opens one only when every open one is in use: an app whose requests each
use one connection opens `in_flight` of them. The rest is for the tasks of requests,
which each take a connection of their own while their request keeps its: in a pool of
`in_flight` connections, the tasks of requests that each had one waited for a connection that
only the end of a request gives back, and the requests waited for their tasks, until the
deadline. Keep `--pool-max` above `in_flight` where requests run tasks that query, or use
`--pool=statement`, which gives a connection back after each statement.

A connection in `config/database.php`, of a database or of Redis, takes a `pool` entry:

```php
'mysql' => [
    'driver' => 'mysql',
    // ...
    'pool' => [
        'max' => 16,          // the most connections a thread opens (--pool-max, or twice in_flight)
        'wait' => 2.0,        // seconds a request waits for a free one before it fails (none: until its deadline)
        'lifetime' => 1800,   // seconds before a connection is retired (0: never)
        'idle_time' => 300,   // seconds unused before it is retired (0: never)
        'hold' => 'request',  // or 'statement'; databases only
        'reset' => false,     // true: what a request left on a connection reaches no other (SQLite, PostgreSQL)
    ],
],
'reports' => ['driver' => 'pgsql', /* ... */ 'pool' => false],   // this one stays Laravel's own
```

How it is hooked: `Connection::resolverFor()`, Laravel's own way to name the class of a
driver's connections, for `mysql`, `mariadb`, `pgsql`, `sqlsrv` and `sqlite` (`src/Database`), and
`RedisManager::extend()` for `predis` (`src/Redis`). The pooled classes extend Laravel's, because
Laravel asks a connection for its class in the cache, the queue and the rate limiter.

SQLite's settings are its connection's, so a pooled SQLite connection gets those of its config
again before the next request has it (foreign keys, busy timeout, journal mode, synchronous, the
`pragmas`: what Laravel's connector sets on a new one): a request that turned its foreign keys
off leaves them off for nobody.

A connection holds more than its settings, and by default all of it stays on the connection for
the request that has it next, as with any pool (Go's `database/sql`, HikariCP, Octane on any
server). What a request leaves there, unless the connection is reset:

| Left on the connection | MySQL, MariaDB | PostgreSQL | SQLite |
|---|---|---|---|
| Session variables and settings | `SET @var`, `SET time_zone`, `SET sql_mode`, `USE` | `SET`, `SET ROLE` | `PRAGMA`s the config does not name (`query_only`) |
| Transaction isolation | `SET SESSION TRANSACTION ISOLATION LEVEL` | `SET SESSION CHARACTERISTICS` | |
| Temporary tables | yes | yes | yes, and attached databases |
| Locks of the user | `GET_LOCK()` not released | session advisory locks (`pg_advisory_lock()`) | |
| Prepared statements, PDO attributes | yes | yes | yes, and the SQL functions and collations PHP added |
| `'reset' => true` | no pool: a connection for each request | `DISCARD ALL`, then the config's settings again | the connection is closed when a request changed it |

An open transaction is never left: it is rolled back before the connection goes back. On SQLite
temporary tables, attached databases, the SQL functions and collations that
PHP code added, the settings the config does not name (`query_only`) and PDO's attributes, on the
other drivers what a request sets (`SET ...`). An app whose requests must not see each other's
(one tenant's temporary table, a function that reads one request's data) names `'reset' => true`
in the `pool` entry of its SQLite connection. A connection that a request left changed in any of
those is then not given to the next request: it is closed, with a line in the log that names
what was left, and the next request opens a new one, as every request did before there was a
pool. So an app that adds a function or leaves a temporary table in every request gets nothing
from such a pool, and `'pool' => false` on that connection says so without the log lines.
Looking at a connection costs about 0.1 ms of a request that used it, and about 0.5 ms on
PHP 8.3, where SQLite has to be asked for the list of all its functions.

On a PostgreSQL connection `'reset' => true` has the server make the session as new before the
next request has it: `DISCARD ALL`, PostgreSQL's own statement for that and the one PgBouncer
runs between two clients, which drops what was set (`SET`, a role), the temporary tables, the
prepared statements and the advisory locks. Then the settings that Laravel's connector sets on a
new connection are set again (the config's `search_path`, `timezone`, `isolation_level`,
`synchronous_commit`). That is two round trips to the server for each request that used the
connection, which measured 6 to 9% fewer requests a second on pages of one to three queries.
It is for `hold: request`: under `hold: statement` a connection goes back after each statement,
and each one would pay for it. MySQL, MariaDB and SQL Server have no such option yet: no SQL
statement of theirs clears a session, and PDO has no way to ask for it. So `'reset' => true` on a
MySQL or MariaDB connection makes it a request's own (no pool, as with `'pool' => false`, which
the log says once), and without it what a request sets on a connection (`USE`, `SET @var`,
`SET time_zone`, a temporary table) reaches the next request that has it: set it in every
request that needs it, or name `'reset' => true`.
A file has no limit of connections to keep, and a request keeps its SQLite connection until it
ends, so `--pool-max` does not count for it: no request and no task waits for one (a thread
keeps up to 1024, or the `max` of the connection's own `pool` entry).

What is not pooled, and stays as Laravel has it: an in-memory SQLite database and one named by
a `file:` URI (each connection of a pool would be a database of its own), a connection that was
given a PDO by hand, the phpredis client (not built yet), and Redis clusters. A phpredis client
is one connection for each request's app, as Laravel makes it: the tasks of one request share
it, and on a Cairo after 0.16.0 their commands take turns on it with nothing to set (up to 0.16.0, add
`$app->nonBlocking(['redis'], perConnection: true)` to the app's `server.php`, or
use Predis). A `MULTI` is the connection's, so commands of other tasks land in it: use Predis
where tasks at once run Redis transactions. A client for each request is many short connections to one Redis server, each of
which leaves a socket in TIME_WAIT behind it on the closing side; a Unix socket, or Predis with
the pools, avoids them. A request's phpredis client is closed when the request ends, not when
PHP collects it. A phpredis connection whose config asks for `persistent` (in its entry,
its `url`, the shared `options` or its own `options`, as Laravel's connector reads them)
connects for each request all the same: phpredis would hand a persistent socket from one
request to the next with what the last one left on it, a `WATCH`, a name or a login. The log
names such a connection once for each app that boots. A cluster stays Laravel's own. `hold: statement` is taken for
MySQL and MariaDB (on a Laravel that reads the id of an inserted row inside the statement) and
PostgreSQL; elsewhere a request keeps its connection. The tasks of `Concurrency::run()` each
get a connection of their own.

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

A task of `Cairo\async()` or `Cairo\go()` is lighter: it shares the request's app, with its user
and its route, and has its own connection and transactions (see [Connection
pools](#connection-pools)).

## Packages that support Laravel Octane

A package that keeps something for a request in an app that lives on follows the requests by
Laravel Octane's events. The runtime speaks that protocol: it sets `$_SERVER['LARAVEL_OCTANE']`,
as Octane's servers do, and fires `RequestReceived`, `RequestHandled` and `RequestTerminated` of
`Laravel\Octane\Events` around each request, where Octane's worker fires them, with the app as
its own sandbox (the request's world is what keeps its changes apart). In an app that has no
`laravel/octane` it declares those three classes and the contract `OperationTerminated` itself
(`src/Octane/events.php`), so a listener that a package registered under their names is called
either way. Laravel Telescope, for one, records a request from the first event to the last.

In an app that has `laravel/octane` too, Octane's own listeners (`Laravel\Octane\Listeners`, in
`octane.listeners`) are not registered: they reset the app between two requests of a worker, which
a new world has done already, and they cost a request about 435 µs (hello of the bench app, one
thread, 64 requests at once, medians of six runs: 540 µs without the events and 975 µs with
Octane's listeners; measured again, 590 µs without the events and 585 µs with the events
alone). The listeners that the app added to `octane.listeners` itself stay.

Laravel Octane's own API (`Octane::concurrently()`, `Octane::tick()`, its tables and cache) is
not part of this package: an app that uses it runs on
[cairophp/laravel-octane](https://github.com/cairophp/octane), the Octane driver.

## Deadlines

A request may take `timeout` seconds (30, as Laravel Octane's `max_execution_time`), counted
from when the server has read its head: reading a slow upload and waiting for a free place on a
thread are part of them. Past them:

- The client gets a `504`, whatever the request's code does then.
- What the request waits for (a query, an HTTP call, a `sleep()`) throws
  `Cairo\Context\DeadlineExceeded`, which Laravel reports as any exception. Code that never
  waits gets the same exception at its next loop or call.
- Code that catches it and goes on is unwound 50 ms later the way `exit()` does it, as PHP ends
  a script at `max_execution_time`: no `catch` and no `finally` runs, destructors do.
- Only that request is stopped. The requests beside it on the thread go on, and the thread is
  not replaced: the request's world is dropped with it, so the next request finds nothing of
  what it did to the app. Its database transaction is rolled back and its place in the
  connection pool is free.

A client that leaves does not stop its request, as under PHP-FPM and Octane: the request runs to
its end, or to its timeout, so a request that writes in several steps is not cut between two of
them. (Cairo's own rule, which a handler of a Cairo app gets, ends every wait of a request once
its client has left. The runtime runs Laravel under a context of `withoutCancel()` for the time
the request has.)

`stop_when_client_leaves` (off by default) turns that around, for an app that wants what a Go
server does: the request runs under its own context, and once its client has left, its next wait
(a query, an HTTP call, a `sleep()`) throws `Cairo\Context\Canceled`. A transaction it has open
is rolled back, `finally` blocks and `terminate()` run, its place is free for a client that is
still there, and Laravel's log has no error for it. Code that never waits runs to its end either
way. Under overload, where clients give up while their requests run, this is what keeps a server
from working for nobody. Leave it off when a request writes in several steps that belong
together and are not one transaction: it can be stopped between two of them.

A response that is sent while it is made (`response()->stream()`, `eventStream()`, a download)
is the exception: it writes to its client, so it stops at its next wait once the client has
left, as PHP stops a script that writes to a client that is gone. Nothing is logged for it, and
`terminate()` still runs.

## Overload

When more requests come than the threads can run, they wait for a place (`in_flight`), in Go,
where a waiting request costs no PHP memory. Three things keep the server answering then:

- A request whose client left while it waited is never run.
- Once the request that has waited longest has waited 0.1 s, the newest goes first (Cairo 0.16
  and newer; `Cairo\App::newestFirstAfter()` in `server.php` changes the time, and 0 keeps the
  order of arrival). Under overload the oldest request is the one closest to its client's own
  timeout: served in order, every answer comes too late.
- `max_queue_wait` (off by default; Cairo 0.16 and newer): a request that has waited that many
  seconds gets a `503` with `Retry-After` right then, and is not run.

`stop_when_client_leaves` ([Deadlines](#deadlines)) does the same for a request that already
runs.

## Routes beside Laravel's: routes/cairo.php

`routes/cairo.php`, when the app has one, declares routes on Cairo's own HTTP server, beside
Laravel's. Each thread runs it as it boots, with the server as `$http`, and Cairo answers its
routes before Laravel's. That is the place for a hot route whose answer needs nothing of Laravel,
answered by a handler in Go or Rust that is compiled into the cairo binary (Cairo 0.18 and newer,
[native routes](https://cairophp.github.io/docs/docs.html#native-routes)). The class names the
language, and the name is the one the handler registered:

```php
<?php

use Cairo\Http\GoRoute;
use Cairo\Http\RustRoute;

/** @var Cairo\Http\Server $http */
$http->get('/api/v1/chirps', new GoRoute('chirps.feed'));              // cairo.Route("chirps.feed", h) in Go
$http->get('/api/v1/chirps/{chirp}', new RustRoute('chirps.show'));    // route "chirps.show" => show in cairo::module!
```

Such a request never reaches Laravel: no middleware, session or authentication of the app runs
for it, so the handler checks what it needs itself. Cairo's own middleware, metrics, traces, the
`timeout` and `compress()` still apply. The server does not start when the binary has no route of
that name in that language (`cairo funcs` lists what it has). A Laravel route with the same method
and path is never reached, and the server says so in its log as each thread boots.

A PHP handler works there too (`fn (Cairo\Http\Request $req, Cairo\Context $ctx): Cairo\Http\Response`),
for something Laravel has no part in, such as a health check. It runs outside Laravel, where the
thread's one booted app is shared by every request: read from it, change nothing of it.

Keep a route that needs the framework in Laravel, and call a native function from its controller
instead.

## What stays shared

Each request has its own values for declared properties and static properties. What it does not
have for itself:

- The contents of PHP's own collections that boot made (an `ArrayObject`, a `WeakMap`, an
  `SplObjectStorage`), and properties added to an object that its class does not declare. `-v`
  lists the ones the app has.
- Static variables of functions and methods, and global variables.
- What PHP has once for a thread: the time zone of `date_default_timezone_set()`, a setting of
  `ini_set()`, `error_reporting()`. A request that changes one changes it for the requests
  beside it and after it.
- An object that boot made and that nothing reachable from the container or a static property
  holds, or that is reached only through arrays nested more than four deep inside an object
  (five inside a static property): the walk goes that far into arrays, as deeper ones are rare
  in a booted app and each level costs every boot.
- What a library keeps in C (a connection of an extension that boot opened). The database
  connections and Redis connections of Laravel are closed after boot, or carried to their
  pools (see [Connection pools](#connection-pools)).

The leak watch (`leaks` in `config/cairo.php`, or `cairo:serve --leaks`) looks after every
request and logs each find once: a property that was
added to an object of the app or the contents of one of PHP's collections that a request
changed, and a property of the booted app that changed outside every world. It reads every
object of the app each time, so it is for a test run.

## What was tried and dropped

Worlds that are used again, with Laravel Octane's worker and its resets between two requests:
slower than a new world after the warm boot, and a later request found 16 of 28 kinds of state
where a new world leaves 5 (the numbers are under [A new world for each
request](#a-new-world-for-each-request)).

Sharing one app with no worlds at all, on a copy of the app for each request
(commit `5a7d3fa`): as fast, but PHP alone leaves two things shared that worlds keep apart, what
a closure captured with `use ($app)` and the statics of classes that load after the server
started, and 1,654 to 1,658 of the 1,664 checks were right.

## Coding agents

From Cairo 0.15.2, `cairo skills publish --laravel`, run in the app's
directory, writes skills for coding agents (Claude Code, Codex, Copilot,
Cursor, Gemini CLI and others) into `.agents/skills` and `.claude/skills`:
Cairo's own, with its documentation, and one for Laravel on Cairo (this package and the Octane driver), so an agent knows
how to write code that runs well on it. The skills name the binary's
release: run the command again after each upgrade of Cairo
([`cairo skills publish`](https://cairophp.github.io/docs/docs.html#command-line--cairo-skills-publish)).

## Tests

`tests/ServerTest.php` serves a real Laravel app and checks that requests running at once in one
app each keep their own user, route, request, URL, configuration, locale, view data, container
instance, database transaction and what a closure captured, and that the leak watch names what
they do share. `tests/IsolationTest.php` checks that a
request finds nothing in the app of what an earlier one set in 28 places, that the models are
booted before the first request, and that every request starts with what a warm request left.
`tests/DeadlineTest.php` checks that a request past its timeout is answered 504 and stopped,
waiting or not, that the request beside it and the one after it are untouched, that its
transaction is rolled back, and that a request whose client left runs to its end.
`tests/StreamTest.php` checks that a streamed response, one whose callback is a generator, an
event stream and a download reach their client while they are made, eight at once on one
thread, and that a stream stops when its client leaves.
`tests/OctaneEventsTest.php` checks that listeners on Laravel Octane's events are called for
each of the requests at once, in an app without Laravel Octane.
`tests/CommandsTest.php` installs, serves, asks for the status, reloads (a new
thread boots the app again) and stops. `tests/ConcurrencyTest.php` checks that the tasks of
`Concurrency::run()` overlap and each have their own state.

```sh
tests/fixture/setup.sh /tmp/app
CAIRO_LARAVEL_TEST_APP=/tmp/app CAIRO_BINARY=/path/to/cairo vendor/bin/phpunit
```

Without the two variables the tests skip. CI runs them all but the `phpredis` group, none skipped, with the binary of a
Cairo release for each PHP it is released for, a MariaDB, a PostgreSQL and a Redis, and once a week against the
newest Laravel.

`tests/SqlitePoolTest.php` checks the pool of the SQLite database that a new Laravel app has:
two requests in turn have one connection, a request starts with the settings of the config
whatever the one before set, eight requests and their tasks at once wait for no connection
under `--pool-max=2`, an in-memory database keeps its one connection, and with `'reset' => true`
a connection that a request left changed is closed.

`tests/PostgresResetTest.php` checks `'reset' => true` against a real PostgreSQL database
(`CAIRO_LARAVEL_TEST_PGSQL_DATABASE`, with `_HOST`, `_PORT`, `_USERNAME` and `_PASSWORD`): a
setting, a temporary table and an advisory lock that a request left are gone for the next one,
and without the option they are still there.

`tests/PoolTest.php` and `tests/RedisPoolTest.php` check the connection pools against a real
MySQL, MariaDB or PostgreSQL database and a real Redis server (the test app then needs
`predis/predis`): requests at once each have their own connection, more requests than
connections take turns, a transaction keeps its connection and its rows, and one that a request
left open ends with it. `tests/TaskTransactionsTest.php` checks the tasks of a request: tasks at
once each commit their own transaction, also a nested one, what waits for a commit waits for the
task's own, and a task gets the id of the row it inserted. For Redis also: a `WATCH` that goes on after a pipeline's own `EXEC`, or
after a `DISCARD` that Redis refused in a reply, aborts its request's next transaction and
no other request's, and a command that Laravel sends once more does not land in the `MULTI`
of another task. `tests/RedisKeptTest.php` checks a Redis connection that boot took
and an object keeps: it is pooled, fifty requests at once on one thread each read their own
value, the database, the name and the user that boot gave it are those of its requests'
clients, `HELLO` at boot is logged by its name, and with the pools off each request connects
for itself. A Predis client that boot's service keeps reads each request's own value, and a
connection that boot sent a command on loses at most one request when the server closes its
clients. Its phpredis test, and `tests/PhpRedisTest.php` (a request's own phpredis
connection, closed when the request ends, and one that asks for `persistent`, taken in a
request or kept from a provider's `register()`: a `WATCH` that a request left is not the next
one's), are the group `phpredis`: they need a cairo binary built with phpredis, which a
release's PHP has not, and CI leaves that group out. They skip without `CAIRO_LARAVEL_TEST_DB_DATABASE` (with `_DRIVER`,
`_HOST`, `_PORT`, `_USERNAME`, `_PASSWORD` beside it) and `CAIRO_LARAVEL_TEST_REDIS_HOST` (with
`_PORT` and `_DB`; that database is flushed).

`tests/packages` is the package suite: an app with 47 packages that people install, a route for
each one that can be asked something, and a runner that requires every one of 32 users at once
to get their own answer, and Telescope to have recorded each request once. Its `README.md` has
how to run it and the results.

## License

Apache-2.0
