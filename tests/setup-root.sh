#!/bin/bash
# Builds a fake Unraid filesystem at $UM_ROOT with the plugin installed (from src/ + the
# theme files), Unraid's stock login page, a settings-page harness and a cut-down
# update.php. With --serve, also starts PHP's web server on 127.0.0.1:$UM_PORT.
set -euo pipefail
TESTS=$(cd "$(dirname "$0")" && pwd)
REPO=$(dirname "$TESTS")
: "${UM_ROOT:?set UM_ROOT}"
UM_PORT=${UM_PORT:-8899}

rm -rf "$UM_ROOT"
P=$UM_ROOT/usr/local/emhttp/plugins/unraid.matrix
W=$UM_ROOT/usr/local/emhttp
mkdir -p "$P/themes" "$W/webGui/include" "$W/harness" "$UM_ROOT/boot/config/plugins/unraid.matrix" \
         "$UM_ROOT/var/local/emhttp" "$UM_ROOT/tmp"
cp -r "$REPO/src/usr/local/emhttp/plugins/unraid.matrix/." "$P/"
cp "$REPO"/*_login.php "$P/themes/"
cp "$TESTS/.unraid/.login.php" "$W/webGui/include/.login.php"
printf 'NAME="Tower"\nmdColor="green-on"\n' > "$UM_ROOT/var/local/emhttp/var.ini"
mkdir -p "$W/webGui/javascript"
cp "$TESTS/.unraid/dynamix.js" "$W/webGui/javascript/dynamix.js"
cp "$TESTS/harness/settings.php" "$W/harness/settings.php"
cp "$TESTS/harness/update.php" "$W/update.php"

if [ "${1:-}" = "--serve" ]; then
  pkill -f "php.*-S 127.0.0.1:$UM_PORT" 2>/dev/null || true
  sleep 0.3
  (cd "$W" && UM_ROOT="$UM_ROOT" UM_TESTS="$TESTS" nohup php -d short_open_tag=On -d display_errors=1 -d error_reporting=E_ALL \
      -S "127.0.0.1:$UM_PORT" > "$UM_ROOT/php-server.log" 2>&1 &)
  for _ in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$UM_PORT/harness/settings.php" && break; sleep 0.2; done
fi
