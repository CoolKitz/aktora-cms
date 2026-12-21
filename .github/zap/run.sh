#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026-present Mauro Vallotti
# SPDX-License-Identifier: GPL-2.0-or-later

# The weekly ZAP scan (also runnable on a computer with Docker): builds the site container from this checkout
# (vendor/ installed with composer install --no-dev), signs in as an editor, runs ZAP against that container only,
# checks the report and PHP's error log, and removes what it created. Optional: ZAP_PREFIX (names of the containers).
set -euo pipefail
cd "$(dirname "$0")/../.."
P=${ZAP_PREFIX:-aktora-zap}
ZAP_IMAGE='zaproxy/zap-stable@sha256:d0fa70b1d435b883ed66ab97f8b50a5406dc75e9fbaeef80a8884293c8f9437c'
OUT=.github/zap/out
cleanup() {
    [ -n "${ZAP_KEEP:-}" ] && return
    docker rm -f "$P-site" "$P-zap" >/dev/null 2>&1 || true
    docker network rm "$P-net" >/dev/null 2>&1 || true
    docker image rm "$P-site" >/dev/null 2>&1 || true
}
trap cleanup EXIT

rm -rf "$OUT" && mkdir -p "$OUT" && chmod 777 "$OUT"
docker build -q -t "$P-site" .github/zap >/dev/null
docker network create "$P-net" >/dev/null
docker run -d --name "$P-site" --network "$P-net" --network-alias sito.aktora.test -v "$PWD:/var/www/html" "$P-site" >/dev/null
# www-data writes config/ and storage/, as the hosting's user does.
docker exec "$P-site" sh -c 'mkdir -p /var/www/html/config /var/www/html/storage && chown -R www-data /var/www/html/config /var/www/html/storage'
PASS="zap-$(openssl rand -hex 12)"
docker exec -u www-data -w /var/www/html "$P-site" php .github/zap/prepare.php "$PASS"

# Sign in as the editor with curl from inside the network (session cookie "__Host-…" over https).
SIGNIN='set -e; c=/tmp/j; u=https://sito.aktora.test
curl -sk -c $c -b $c $u/admin/login -o /tmp/l.html
t=$(sed -n "s/.*name=\"_token\" value=\"\([^\"]*\)\".*/\1/p" /tmp/l.html | head -1)
curl -sk -c $c -b $c -o /dev/null -H "Origin: $u" --data-urlencode "_token=$t" --data-urlencode login=redattore --data-urlencode "password=$1" $u/admin/login
n=$(curl -sk -b $c -o /dev/null -w "%{http_code}" $u/admin)
[ "$n" = 200 ] || { echo "pannello dopo l accesso: HTTP $n" >&2; exit 1; }
awk "\$6 ~ /^__Host-/ {print \$6\"=\"\$7}" $c'
COOKIE=$(docker run --rm --network "$P-net" --entrypoint sh "$P-site" -c "$SIGNIN" sh "$PASS" | tail -1)
[ -n "$COOKIE" ] || { echo "Accesso dell'editor non riuscito"; exit 1; }

# The replacer rule takes no environment variables: the cookie goes into a copy of the plan, outside the reports.
sed "s|\${ZAP_SESSION_COOKIE}|$COOKIE|" .github/zap/plan.yaml > .github/zap/.plan.run.yaml
chmod 644 .github/zap/.plan.run.yaml
docker run --rm --name "$P-zap" --network "$P-net" -v "$PWD/.github/zap:/zap/wrk:rw" "$ZAP_IMAGE" \
    zap.sh -cmd -autorun /zap/wrk/.plan.run.yaml -config 'anticsrf.tokens.token(0).name=_token' > "$OUT/zap.log" 2>&1 \
    || { rm -f .github/zap/.plan.run.yaml; tail -40 "$OUT/zap.log"; exit 1; }
rm -f .github/zap/.plan.run.yaml
grep -E '^Job ' "$OUT/zap.log" || true

status=0
python3 .github/zap/check.py "$OUT/zap-report.json" || status=1
# Errors and warnings PHP wrote while being attacked (display_errors is off, as in production).
docker exec "$P-site" cat /var/log/php_errors.log > "$OUT/php_errors.log"
if [ -s "$OUT/php_errors.log" ]; then
    echo "Avvisi di PHP durante la scansione:"; sort "$OUT/php_errors.log" | cut -c 27- | sort | uniq -c | sort -rn | head -20
    status=1
fi
# Written by www-data inside the container: removed from there (the runner may not own it).
docker exec "$P-site" rm -f /var/www/html/config/config.php || true
exit $status
