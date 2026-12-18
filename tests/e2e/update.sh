#!/usr/bin/env bash

# SPDX-FileCopyrightText: 2026-present Mauro Vallotti
#
# SPDX-License-Identifier: GPL-2.0-or-later

# End-to-end test of an update from the panel, in a real Chrome, as an administrator does it in production:
# the package of HEAD is built and signed (into a temporary folder, never the publisher's AKTORA_UPDATES_DIR), served by a
# local copy of the update server; a site with the code of <from-ref> is installed with its own config and SQLite
# database, treated as https (force_https: cookies Secure and __Host- as in production) and with 2FA for admins.
# Scenarios (tests/e2e/update.mjs): normal, stale "__Host-" cookie left by an earlier attempt, session lost halfway
# (sign in again → update page → "Continua"), way back ("Torna alla versione precedente").
#
#   tests/e2e/update.sh <git ref of the version sites have now>     e.g. tests/e2e/update.sh e4b9f0a
#
# Needs: a clean HEAD with a version not yet published in the temporary folder (always true), the signing key,
# Node 22+ and Google Chrome. Ports 8810 (site) and 8801 (update server), never 8787.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
FROM=${1:?uso: tests/e2e/update.sh <git ref della versione di partenza>}
WORK=$(mktemp -d "${TMPDIR:-/tmp}/aktora-e2e.XXXXXX")
UPD=$WORK/upd
SITE_PORT=8810
UPD_PORT=8801
cleanup() { pkill -f "php -S localhost:$SITE_PORT" 2>/dev/null || true; pkill -f "php -S 127.0.0.1:$UPD_PORT" 2>/dev/null || true; }
trap cleanup EXIT
cleanup

echo "Pacchetto di HEAD ($(php -r 'require "'"$ROOT"'/vendor/autoload.php"; echo \Aktora\Core\App::VERSION;')), firmato, in $UPD"
AKTORA_UPDATES_DIR=$UPD php "$ROOT/tools/release.php" publish preview "e2e" >/dev/null
KEY="e2e_$(openssl rand -hex 16)"
php -r 'file_put_contents($argv[2], json_encode(["keys" => [["id" => "e2e", "name" => "e2e", "hash" => hash("sha256", $argv[1]), "active" => true, "preview" => true, "created" => date("Y-m-d")]]]));' "$KEY" "$UPD/aktora-updates-data/keys.json"
(cd "$UPD" && php -S 127.0.0.1:$UPD_PORT www/index.php >"$WORK/update-server.log" 2>&1 &)

NEW=$(php -r 'require $argv[1] . "/vendor/autoload.php"; echo \Aktora\Core\App::VERSION;' "$ROOT")
TOTP=$(php -r 'require $argv[1] . "/vendor/autoload.php"; echo \Aktora\Security\Totp::base32Encode(random_bytes(20));' "$ROOT")
FAILED=0
for SCENARIO in normal stale relogin rollback; do
    SITE=$WORK/site-$SCENARIO
    mkdir -p "$SITE"
    git -C "$ROOT" archive "$FROM" | tar -x -C "$SITE"
    cp -R "$ROOT/vendor" "$SITE/"
    composer dump-autoload -q -d "$SITE"   # the classes of the starting version, not those of HEAD
    APPKEY=$(php "$SITE/bin/aktora" key | tail -1)
    cat > "$SITE/config/config.php" <<PHP
<?php
return [
    'app_key' => '$APPKEY',
    'debug' => false,
    'force_https' => true,
    'storage_dir' => '$SITE/storage',
    'db' => ['driver' => 'sqlite', 'sqlite_path' => '$SITE/storage/aktora.sqlite'],
    'update_server' => 'http://127.0.0.1:$UPD_PORT',
    'security' => ['require_2fa_roles' => ['admin'], 'require_passkey_roles' => []],
];
PHP
    mkdir -p "$SITE/storage"
    php "$SITE/bin/aktora" migrate >/dev/null
    php "$SITE/bin/aktora" user:create admin@example.test admin 'Prova-Lunga-2026!' admin >/dev/null
    (cd "$SITE" && php -r '
        require "vendor/autoload.php";
        $app = new Aktora\Core\App(Aktora\Core\App::loadConfig(getcwd()), getcwd());
        $s = $app->settings();
        $s->set("site_url", "https://localhost:'$SITE_PORT'");
        $s->set("home_slug", "home");
        $s->set("update_channel", "preview");
        $s->set("update_key", $app->crypto()->encrypt($argv[1]));
        $app->users()->update(1, ["totp_enabled" => 1, "totp_secret" => $app->crypto()->encrypt($argv[2])]);
        $app->pages()->create(["slug" => "home", "title" => "Home", "status" => "published", "html" => "<p>home</p>", "css" => "", "js" => "", "head" => ""], null);
        // Data of a sandboxed plugin, under the prefix of the starting version (wp_ before 0.54, aeg_ since,
        // {wp_*} = aktora_wp_* since 0.57). The file e2e-prefix keeps the name the tables have in the database.
        $master = fn(string $n): bool => $app->db()->value("SELECT name FROM sqlite_master WHERE name = ?", [$n]) !== null;
        if ($master("aktora_wp_options")) {
            $app->db()->insert("wp_options", ["option_name" => "e2e_opt", "option_value" => "j:1", "autoload" => "yes", "plugin" => "e2e"]);
            $app->db()->exec("CREATE TABLE {wp_e2e_items} (id INTEGER)");
            $app->db()->exec("INSERT INTO {wp_e2e_items} (id) VALUES (42)");
            $p = "aktora_wp_";
        } else {
            $p = $master("wp_options") ? "wp_" : "aeg_";
            $app->db()->insert($p . "options", ["option_name" => "e2e_opt", "option_value" => "j:1", "autoload" => "yes", "plugin" => "e2e"]);
            $app->db()->exec("CREATE TABLE {$p}e2e_items (id INTEGER)");
            $app->db()->exec("INSERT INTO {$p}e2e_items (id) VALUES (42)");
        }
        // Recorded as the table of a plugin, as $wpdb does (since 0.54): only those take the prefix of 0.56.
        if ($p === "aeg_") {
            $app->db()->insert("plugins", ["slug" => "e2e", "name" => "E2E", "enabled" => 0, "updated_at" => "now", "data_tables" => json_encode(["aeg_e2e_items"])]);
        }
        file_put_contents(getcwd() . "/storage/e2e-prefix", $p);
    ' "$KEY" "$TOTP")
    (cd "$SITE" && php -S localhost:$SITE_PORT -t public public/index.php >"$WORK/site-$SCENARIO.log" 2>&1 &)
    sleep 1
    if SCENARIO=$SCENARIO TOTP=$TOTP NEW=$NEW BASE="http://localhost:$SITE_PORT" WORK="$WORK" node "$ROOT/tests/e2e/update.mjs" \
        && php -r '
            // The plugin data is where the version now running looks for it: aktora_wp_* after the update (since
            // 0.56 every table of Aktora has the prefix aktora_), the starting names after the way back.
            $db = new PDO("sqlite:" . $argv[1] . "/storage/aktora.sqlite");
            $back = $argv[2] === "rollback";
            $p = $back ? file_get_contents($argv[1] . "/storage/e2e-prefix") : "aktora_wp_";
            $tables = $db->query("SELECT name FROM sqlite_master WHERE type = \"table\"")->fetchAll(PDO::FETCH_COLUMN);
            $core = $back && $p !== "aktora_wp_" ? ["pages", "users", "migrations"] : ["aktora_pages", "aktora_users", "aktora_migrations"];
            // After the way back the renamed copies may stay (the old code does not know them): the next update
            // drops them before moving the tables again. After the update no old name is left.
            $gone = $back ? [] : ["pages", "users", "migrations", "aeg_options", "aeg_e2e_items", "wp_options", "wp_e2e_items"];
            $ok = $db->query("SELECT option_value FROM {$p}options WHERE option_name = \"e2e_opt\"")->fetchColumn() === "j:1"
                && (string)$db->query("SELECT id FROM {$p}e2e_items")->fetchColumn() === "42"
                && array_diff($core, $tables) === [] && array_intersect($gone, $tables) === []
                && (string)$db->query("SELECT title FROM " . $core[0] . " WHERE slug = \"home\"")->fetchColumn() === "Home";
            if (!$ok) { fwrite(STDERR, "tabelle non al loro posto (prefisso dei plugin atteso $p)\n"); exit(1); }
            // Every translation of the panel arrived with the update (they live inside src/, which every
            // version replaces: a folder outside the package list would stay behind without an error).
            $missing = $back ? [] : array_filter(array_map("basename", glob($argv[3] . "/src/I18n/lang/en/*.php") ?: []), fn($f) => !is_file($argv[1] . "/src/I18n/lang/en/" . $f));
            if ($missing !== []) { fwrite(STDERR, "traduzioni mancanti nella versione installata: " . implode(", ", $missing) . "\n"); exit(1); }
        ' "$SITE" "$SCENARIO" "$ROOT"; then
        echo "OK      $SCENARIO"
    else
        echo "FALLITO $SCENARIO (log: $WORK/site-$SCENARIO.log)"
        FAILED=1
    fi
    pkill -f "php -S localhost:$SITE_PORT" 2>/dev/null || true
    sleep 1
done
[ $FAILED -eq 0 ] && rm -rf "$WORK"
exit $FAILED
