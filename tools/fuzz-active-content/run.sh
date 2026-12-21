#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026-present Mauro Vallotti
#
# SPDX-License-Identifier: GPL-2.0-or-later

# Differential fuzzing of the author code check against a real Chrome (see gen.php): generates the cases, serves
# them on 127.0.0.1 and opens them in headless Chrome. Prints the cases an Author may save that run code.
#   tools/fuzz-active-content/run.sh <out dir> [cases] [seed] [full]
# "full" renders as the public site does (tools, media); without it only the page and its fragments (PageRenderer).
# Ports 9474 (cases) and 9475 (Chrome), never 8787. Needs Node 22+ and Google Chrome. Exit 1 if a case diverges.
set -euo pipefail
cd "$(dirname "$0")/../.."
OUT=${1:?cartella dei risultati}
PORT=9474
rm -rf "$OUT"
php -d memory_limit=1G tools/fuzz-active-content/gen.php "$OUT" "${2:-20000}" "${3:-1}" "$PORT" "${4:-}"
# A server left by an earlier run would serve its own cases (its workers outlive the parent).
pkill -f "php -S 127.0.0.1:$PORT" 2>/dev/null || true
sleep 1
AKTORA_FUZZ_DIR="$OUT" PHP_CLI_SERVER_WORKERS=8 php -S "127.0.0.1:$PORT" tools/fuzz-active-content/router.php > "$OUT/server.log" 2>&1 &
trap 'pkill -f "php -S 127.0.0.1:$PORT" 2>/dev/null || true' EXIT
sleep 1
AKTORA_FUZZ_DIR="$OUT" AKTORA_FUZZ_PORT=$PORT AKTORA_FUZZ_CDP=9475 node tools/fuzz-active-content/run.mjs | tee "$OUT/run.log"
! grep -q '^DIVERGENZA' "$OUT/run.log"
