#!/usr/bin/env bash
# run.sh DIR [CAIRO]: the package suite on the app that setup.sh made in DIR.
# Every package's route must give each of many users at once their own
# answer: with 8 threads that each run one request at a time, which says that
# the app and its routes are right, and then on ONE thread whose app runs 8
# requests at once, each in a world of its own. The thread is replaced with
# its app every 1,600 requests.
set -euo pipefail
dir=$1
cairo=${2:-$(command -v cairo)}
here=$(cd "$(dirname "$0")" && pwd)
port=${PORT:-8089}
cd "$dir"

serve() {   # THREADS IN-FLIGHT
  log="storage/logs/pk-$1x$2.log"
  php artisan cairo:serve --binary="$cairo" --port="$port" --threads="$1" --in-flight="$2" --max-requests=200 > "$log" 2>&1 &
  server=$!
  for _ in $(seq 1 120); do curl -sf -o /dev/null "http://127.0.0.1:$port/pk" && break; sleep 0.5; done
  status=0
  php "$here/run.php" "http://127.0.0.1:$port" 32 || status=$?
  php artisan cairo:stop > /dev/null || kill "$server"
  wait "$server" 2> /dev/null || true
  grep -q "request_threads=$1 " "$log" || { echo "the server did not run with $1 threads:"; cat "$log"; status=1; }
  return "$status"
}
echo "== 8 threads, one request at a time in each app"
serve 8 1
echo "== 1 thread, 8 requests at once in its app"
serve 1 8
