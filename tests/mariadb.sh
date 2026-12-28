#!/usr/bin/env bash

# SPDX-FileCopyrightText: 2026-present Mauro Vallotti
#
# SPDX-License-Identifier: GPL-2.0-or-later

# Runs the whole test suite on MariaDB, as on the production hosting (Ionos), instead of SQLite.
# Needs Docker. The first run downloads the official mariadb image; the container listens on 127.0.0.1 only
# and holds nothing but the throwaway databases of the tests (one per test, dropped at the end).
#   tests/mariadb.sh                 the whole suite
#   tests/mariadb.sh --filter Tools  any phpunit option
set -euo pipefail
cd "$(dirname "$0")/.."

NAME=aktora-mariadb-test
IMAGE=${AKTORA_MARIADB_IMAGE:-mariadb:10.11}
PORT=${AKTORA_MARIADB_PORT:-3307}
PASS_FILE=storage/cache/mariadb-test.pass

docker info >/dev/null 2>&1 || { open -a Docker 2>/dev/null || true; for _ in $(seq 1 40); do docker info >/dev/null 2>&1 && break; sleep 3; done; }
docker info >/dev/null 2>&1 || { echo "Docker non risponde: avvia Docker Desktop e riprova." >&2; exit 1; }

if ! docker ps --format '{{.Names}}' | grep -qx "$NAME"; then
  if docker ps -a --format '{{.Names}}' | grep -qx "$NAME" && [ -f "$PASS_FILE" ]; then
    docker start "$NAME" >/dev/null
  else
    docker rm -f "$NAME" >/dev/null 2>&1 || true
    mkdir -p "$(dirname "$PASS_FILE")"
    openssl rand -hex 12 > "$PASS_FILE"
    docker run -d --name "$NAME" -p "127.0.0.1:$PORT:3306" -e MARIADB_ROOT_PASSWORD="$(cat "$PASS_FILE")" "$IMAGE" >/dev/null
  fi
fi
PASS=$(cat "$PASS_FILE")
for _ in $(seq 1 60); do
  docker exec "$NAME" mariadb -uroot -p"$PASS" -e 'SELECT 1' >/dev/null 2>&1 && break
  sleep 2
done
echo "MariaDB $(docker exec "$NAME" mariadb -uroot -p"$PASS" -N -e 'SELECT VERSION()')"

# The same memory as the CI (memory_limit=1G): with the 128M of a default php.ini the image tests can be refused
# halfway through the suite, when the memory already in use leaves no room for decoding a large photo.
AKTORA_TEST_DB="mysql://root:$PASS@127.0.0.1:$PORT" exec php -d memory_limit=1G -d max_execution_time=0 vendor/bin/phpunit --display-deprecations "$@"
