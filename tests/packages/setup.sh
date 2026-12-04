#!/usr/bin/env bash
# setup.sh DIR: a fresh Laravel app in DIR with this package and the packages
# of packages.txt, each used by a route of app/routes.php, for run.sh.
# Needs a MySQL or MariaDB database that it may fill: DB_HOST, DB_PORT,
# DB_DATABASE, DB_USERNAME and DB_PASSWORD in the environment.
set -euo pipefail
dir=$1
here=$(cd "$(dirname "$0")" && pwd)
pkg=$(cd "$here/../.." && pwd)

if [ ! -f "$dir/artisan" ]; then
  composer create-project laravel/laravel "$dir" --no-interaction --quiet
fi
cd "$dir"
composer config repositories.cairo-laravel "{\"type\":\"path\",\"url\":\"$pkg\",\"options\":{\"symlink\":true}}"
composer config --no-plugins allow-plugins.wikimedia/composer-merge-plugin true
composer require cairophp/laravel:@dev --no-interaction --quiet
while read -r package; do
  [ -n "$package" ] && composer require "$package" --no-interaction --quiet -W
done < "$here/packages.txt"

set_env() { sed -i "/^#\? \?$1=/d" .env; printf '%s=%s\n' "$1" "$2" >> .env; }
set_env DB_CONNECTION mysql
set_env DB_HOST "${DB_HOST:-127.0.0.1}"
set_env DB_PORT "${DB_PORT:-3306}"
set_env DB_DATABASE "$DB_DATABASE"
set_env DB_USERNAME "$DB_USERNAME"
set_env DB_PASSWORD "$DB_PASSWORD"
set_env SCOUT_DRIVER collection
set_env SESSION_DRIVER file
set_env CACHE_STORE file

# What each package asks an app to do once.
php artisan cairo:install
php artisan vendor:publish --tag=sanctum-migrations --no-interaction --quiet
php artisan vendor:publish --provider='Spatie\Permission\PermissionServiceProvider' --no-interaction --quiet
php artisan vendor:publish --provider='Spatie\Activitylog\ActivitylogServiceProvider' --tag=activitylog-migrations --no-interaction --quiet
php artisan vendor:publish --provider='Laravel\Pennant\PennantServiceProvider' --no-interaction --quiet
php artisan vendor:publish --provider='Laravel\Pulse\PulseServiceProvider' --no-interaction --quiet
php artisan telescope:install --no-interaction --quiet
php artisan horizon:install --no-interaction --quiet
php artisan filament:install --panels --no-interaction --quiet
php artisan jwt:secret --force --no-interaction --quiet

mkdir -p app/Pk resources/views/pages/pk-folio
cp "$here"/app/*.php app/Pk/
grep -q PkServiceProvider bootstrap/providers.php || sed -i 's/^];/    App\\Pk\\PkServiceProvider::class,\n];/' bootstrap/providers.php
printf '<div>folio {{ $id }}</div>\n' > 'resources/views/pages/pk-folio/[id].blade.php'
printf '<!DOCTYPE html><html><head>@inertiaHead</head><body>@inertia</body></html>\n' > resources/views/app.blade.php

php artisan migrate:fresh --force --quiet
php artisan tinker --execute='
    foreach (range(1, 64) as $id) {
        App\Pk\PkUser::create(["id" => $id, "name" => "User {$id}", "email" => "user{$id}@example.com", "password" => "x"]);
    }
    Spatie\Permission\Models\Role::create(["name" => "even"]);
    Spatie\Permission\Models\Role::create(["name" => "odd"]);
' > /dev/null
php artisan route:cache --quiet
php artisan config:cache --quiet
