# The package suite

The runtime boots one Laravel app on each PHP thread and runs every request
on it in a world of its own (`Cairo\World`). This suite is the proof that
the packages people install run that way: one app with the 47 packages of
`packages.txt`, a route for each package that can be asked something
(`app/routes.php`), and a runner that asks each route for 32 users at once
and requires every answer to be the asked user's, and Telescope to have
recorded each of those requests once.

```sh
DB_DATABASE=pk DB_USERNAME=... DB_PASSWORD=... tests/packages/setup.sh /tmp/pk-app
tests/packages/run.sh /tmp/pk-app /path/to/cairo
```

`setup.sh` makes the app (it needs a MySQL or MariaDB database it may
fill). `run.sh` runs the runner against 8 threads that each run one request
at a time, which says that the app and its routes are right, and then
against ONE thread whose app runs 8 requests at once.

## Results

Laravel 13.45, PHP 8.6.0, Cairo 0.12.0, 2026-12-03.

| | Requests right |
|---|---|
| 8 threads, one request at a time in each app | 1,664 of 1,664, and Telescope recorded 1,600 of the 1,600 on the package routes |
| 1 thread, 8 requests at once in its app | 1,664 of 1,664, and Telescope recorded 1,600 of 1,600 |

Every package is booted in the app. How far the suite goes with each:

| Used by a route, for 32 users at once | Its pages answered | Booted with the app |
|---|---|---|
| laravel/sanctum, spatie/laravel-permission, livewire/livewire, inertiajs/inertia-laravel, laravel/socialite, barryvdh/laravel-debugbar, laravel/pennant, laravel/passport, laravel/cashier, laravel/scout, spatie/laravel-activitylog, spatie/laravel-query-builder, spatie/laravel-data, spatie/laravel-translatable, maatwebsite/excel, intervention/image-laravel, barryvdh/laravel-dompdf, php-open-source-saver/jwt-auth, sentry/sentry-laravel, yajra/laravel-datatables-oracle, nwidart/laravel-modules, league/flysystem-aws-s3-v3, predis/predis, mcamara/laravel-localization | laravel/telescope (and each request recorded), laravel/horizon, laravel/pulse, laravel/fortify, laravel/folio, filament/filament, opcodesio/log-viewer | laravel/octane (its events are what Telescope follows the requests by), laravel/reverb, spatie/laravel-medialibrary, spatie/laravel-backup, spatie/laravel-settings, spatie/laravel-multitenancy, stancl/tenancy, darkaonline/l5-swagger, owen-it/laravel-auditing, laravel/ui, livewire/volt, itsgoingd/clockwork, laravel/jetstream, santigarcor/laratrust, lab404/laravel-impersonate, spatie/laravel-responsecache |

Debugbar stores every request of the suite too.

Left out: `tymon/jwt-auth` cannot be installed beside
`php-open-source-saver/jwt-auth`, its maintained fork (both bind the same
services).

What the suite does not say: a package that is only booted here may do
something on a request that the suite never sends. Serve the app with
`php artisan cairo:serve --leaks` to have the runtime log what its requests
share and one of them changed.
