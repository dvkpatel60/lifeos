#!/usr/bin/env bash
# The API and the MCP server against a real app on a disposable localhost MySQL. Never pointed at production.
# Needs: composer install --working-dir=laravel, and npm ci --prefix mcp.
set -euo pipefail
cd "$(dirname "$0")/.."
: "${LIFEOS_TEST_DB_PORT:=3308}"
: "${LIFEOS_TEST_DB_PASSWORD?Set the disposable MySQL root password, which may be empty only for a local fixture.}"
export LIFEOS_TEST_DB_PORT LIFEOS_TEST_DB_PASSWORD
for needed in laravel/vendor mcp/node_modules; do
    if [[ ! -d "$needed" ]]; then echo "Missing $needed. See the top of this script." >&2; exit 1; fi
done
port=39185
server_pid=''
cleanup() {
    if [[ -n "$server_pid" ]]; then kill "$server_pid" 2>/dev/null || true; wait "$server_pid" 2>/dev/null || true; fi
    php tests/mysql_fixture.php --remove || true
}
trap cleanup EXIT
php tests/mysql_fixture.php "$LIFEOS_TEST_DB_PORT"
app="$(php -r 'echo json_decode(file_get_contents(".secrets/api-test-context.json"))->directory;')"
php tests/api_mysql_test.php
php tests/todo_handoff_race_test.php

# Where the test plays an AI model.
export LIFEOS_LOCAL_AI_BASE_URL=http://127.0.0.1:39186/v1
export LIFEOS_TIMEZONE=UTC APP_ENV=testing APP_DEBUG=false APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" SESSION_DRIVER=file
php -S "127.0.0.1:$port" -t "$app/laravel/public" "$app/laravel/public/index.php" >"$app/server.log" 2>&1 &
server_pid="$!"
for i in {1..50}; do
    if curl --noproxy '*' -fsS "http://127.0.0.1:$port/login.php" >/dev/null 2>&1; then break; fi
    if [[ "$i" == 50 ]] || ! kill -0 "$server_pid"; then
        cat "$app/server.log" >&2; tail -n 30 "$app"/laravel/storage/logs/*.log >&2 || true; exit 1
    fi
    sleep .2
done
LIFEOS_TEST_BASE_URL="http://127.0.0.1:$port" node --test mcp/test/local-api.test.js
