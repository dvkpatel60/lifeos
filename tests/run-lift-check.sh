#!/usr/bin/env bash
# Checks what each feature saves you, with one demanding scenario per feature in a real Chrome.
# It starts its own LifeOS and MySQL with made-up data and removes both afterwards. Your own LifeOS is never touched.
#
#   tests/run-lift-check.sh                 every feature
#   tests/run-lift-check.sh Now Calendar    only these
#
# Needs Docker, Node 22.9 or later, Google Chrome, and either Selenium for python3 or uv. Screenshots and results.json go to LIFT_OUT.
set -euo pipefail
cd "$(dirname "$0")/.."

command -v "${LIFT_CHROME:-google-chrome}" >/dev/null || { echo 'Install Google Chrome, or set LIFT_CHROME.' >&2; exit 1; }
if python3 -c 'import selenium' 2>/dev/null; then python=(python3)
elif command -v uv >/dev/null; then python=(uv run --quiet --no-project --with selenium==4.46.0 python)
else echo 'Install Selenium for python3, or uv.' >&2; exit 1; fi

project="lifeos-lift-$(openssl rand -hex 4)"
work=$(mktemp -d)
export LIFT_OUT="${LIFT_OUT:-$(mktemp -d -t lifeos-lift-XXXXXX)}"
mkdir -p "$LIFT_OUT"
port=$(python3 -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')
export LIFEOS_USERNAME=lift LIFEOS_PASSWORD LIFT_URL="http://localhost:$port"
LIFEOS_PASSWORD=$(openssl rand -hex 16)

# An empty env file keeps the real .env, with its keys and sign-in, out of the throwaway copy.
cat > "$work/env" <<ENV
LIFEOS_USERNAME=$LIFEOS_USERNAME
LIFEOS_PASSWORD=$LIFEOS_PASSWORD
LIFEOS_DB_PASSWORD=$(openssl rand -hex 16)
LIFEOS_DB_ROOT_PASSWORD=$(openssl rand -hex 16)
LIFEOS_PORT=127.0.0.1:$port
ENV
cat > "$work/compose.yml" <<YML
services:
  app:
    image: $project
    restart: "no"
    environment:
      LIFEOS_LOCAL_AI_BASE_URL: http://localhost:11434/v1
  planner:
    image: $project-planner
    restart: "no"
  db:
    restart: "no"
YML
compose=(docker compose -p "$project" --env-file "$work/env" -f docker-compose.yml -f "$work/compose.yml")

cleanup() {
  "${compose[@]}" down --volumes >/dev/null 2>&1 || true
  docker image rm "$project" "$project-planner" >/dev/null 2>&1 || true
  rm -f "$work/env" "$work/compose.yml"
  rmdir "$work" 2>/dev/null || true
}
trap cleanup EXIT

echo 'Starting a throwaway LifeOS…'
"${compose[@]}" up -d --build --wait >"$LIFT_OUT/start.log" 2>&1 || { tail -20 "$LIFT_OUT/start.log" >&2; exit 1; }
"${compose[@]}" cp tests/lift/played_model.php app:/tmp/played_model.php >/dev/null 2>&1
"${compose[@]}" exec -d -e "LIFT_DUE=$(date -u -d '+59 days' +%F)" app php -S 127.0.0.1:11434 /tmp/played_model.php

"${python[@]}" -B tests/lift/run.py "$@"
