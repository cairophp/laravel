#!/usr/bin/env bash
# setup.sh DIR [VERSION]: a fresh Laravel app in DIR with this package and
# the test routes, for tests/ServerTest.php (CAIRO_LARAVEL_TEST_APP=DIR).
# VERSION is a Composer constraint of laravel/laravel (^12.0); the newest
# without one.
set -euo pipefail
dir=$1
pkg=$(cd "$(dirname "$0")/../.." && pwd)
app=(laravel/laravel "$dir")
if [ -n "${2:-}" ]; then
    app+=("$2")
fi
composer create-project "${app[@]}" --no-interaction --quiet
cd "$dir"
composer config repositories.cairo-laravel "{\"type\":\"path\",\"url\":\"$pkg\",\"options\":{\"symlink\":true}}"
composer require cairophp/laravel:@dev --no-interaction --quiet
printf "\nrequire '%s/tests/fixture/routes.php';\n" "$pkg" >> routes/web.php
printf "<?php\n\nrequire '%s/tests/fixture/cairo-routes.php';\n" "$pkg" > routes/cairo.php
php artisan cairo:install
