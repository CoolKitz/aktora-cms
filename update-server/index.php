<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
// Aktora update server. Hands out the signed list of versions of a channel and the packages, only to sites whose key
// is listed (and active) in data/keys.json. The lists are signed on the publisher's computer (tools/release.php):
// this server cannot alter what sites install, only refuse it. Keys are stored as SHA-256 hashes.
// Sites also send a short report of their state (POST /v1/report) and ask, at most hourly, whether the Hub has a
// command for them (GET /v1/commands). The Hub reads the sites (GET /v1/hub/sites) and acts on keys and commands
// (POST /v1/hub/action) with requests signed by the secret in hub.json (HMAC-SHA256, a time and a nonce used once).
// keys.json lives here: the Hub writes it; the publisher's copy is not uploaded any more.
// The data lives in "aktora-updates-data" next to the published folder when there is one (never reachable from the
// web); otherwise in data/ here, closed by .htaccess.
declare(strict_types=1);

(static function (): void {
    // Never a PHP message in an answer (it would show paths, and turn an error into a 200 page).
    ini_set('display_errors', '0');
    $data = is_dir(dirname(__DIR__) . '/aktora-updates-data') ? dirname(__DIR__) . '/aktora-updates-data' : __DIR__ . '/data';
    $versionOk = static fn(mixed $v): bool => is_string($v) && preg_match('/^(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})\z/', $v) === 1;
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $deny = static function (int $code, string $message): void {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $message]);
    };
    $json = static function (mixed $value): void {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    };
    // Reads and rewrites one JSON file; $change gets the content and returns [new content, result]. One writer at a
    // time (a lock file beside it); the new content goes to a temporary file renamed over the old one, so neither a
    // reader nor a crash ever meets half a file. A file that is there but cannot be read is never overwritten (that
    // would lose what it holds): null, nothing written, unless $reset (data that may start again, like nonces).
    // $mustExist: never started from nothing (keys.json, copied to keys.json.bak before every change).
    $update = static function (string $name, \Closure $change, bool $mustExist = false, bool $reset = false) use ($data): mixed {
        $file = $data . '/' . $name;
        $lock = @fopen($file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            return null;
        }
        try {
            $raw = is_file($file) ? @file_get_contents($file) : null;
            if ($raw === false || ($raw === null && $mustExist)) {
                return null;
            }
            $raw = (string)$raw;
            if (str_starts_with($raw, "\xEF\xBB\xBF")) {
                $raw = substr($raw, 3);
            }
            $all = trim($raw) === '' ? [] : json_decode($raw, true);
            if (!is_array($all)) {
                if (!$reset) {
                    return null;
                }
                $all = [];
            }
            [$new, $result] = $change($all);
            if ($new === $all) {
                return $result;
            }
            $out = json_encode($new, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            if ($out === false) {
                return null;
            }
            $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (@file_put_contents($tmp, $out) !== strlen($out)) {
                @unlink($tmp);
                return null;
            }
            @chmod($tmp, 0600);
            if ($mustExist && is_file($file)) {
                @copy($file, $file . '.bak');
                @chmod($file . '.bak', 0600);
            }
            if (!@rename($tmp, $file)) {
                @unlink($tmp);
                return null;
            }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    };
    // Read under a shared lock: never a file another request is halfway through rewriting.
    $readJson = static function (string $name) use ($data): array {
        $fh = @fopen($data . '/' . $name, 'r');
        if ($fh === false) {
            return [];
        }
        flock($fh, LOCK_SH);
        $v = json_decode((string)stream_get_contents($fh), true);
        flock($fh, LOCK_UN);
        fclose($fh);
        return is_array($v) ? $v : [];
    };
    // The versions listed in the given channels (signed lists made by the publisher; not checked here).
    $listedCache = [];
    $listed = static function (array $channels) use ($readJson, $versionOk, &$listedCache): array {
        $cacheKey = implode(',', $channels);
        if (isset($listedCache[$cacheKey])) {
            return $listedCache[$cacheKey];
        }
        $out = [];
        foreach ($channels as $c) {
            $m = $readJson('manifest-' . $c . '.json');
            $payload = is_string($m['payload'] ?? null) ? json_decode($m['payload'], true) : null;
            foreach ((array)($payload['versions'] ?? []) as $v) {
                if (is_array($v) && $versionOk($v['version'] ?? null)) {
                    $out[$v['version']] = true;
                }
            }
        }
        return $listedCache[$cacheKey] = array_keys($out);
    };
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? '');
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = (string)parse_url($uri, PHP_URL_PATH);

    // ---- the Hub ----------------------------------------------------------------------------------------------
    if (str_contains($path, '/v1/hub/')) {
        $hub = $readJson('hub.json');
        $secret = is_string($hub['secret'] ?? null) ? $hub['secret'] : '';
        if (strlen($secret) < 32) {
            $deny(404, 'path');
            return;
        }
        $body = (string)file_get_contents('php://input', false, null, 0, 65536);
        $time = (string)($_SERVER['HTTP_X_AKTORA_HUB_TIME'] ?? '');
        $nonce = (string)($_SERVER['HTTP_X_AKTORA_HUB_NONCE'] ?? '');
        $signature = (string)($_SERVER['HTTP_X_AKTORA_HUB_SIGNATURE'] ?? '');
        // What is signed: the part of the address from /v1/ on (the server may live under a prefix, which is not
        // signed); exactly one /v1/ and no query, so what is signed is what is routed.
        $canonical = substr($uri, (int)strpos($uri, '/v1/'));
        if (substr_count($uri, '/v1/') !== 1 || $canonical !== substr($path, (int)strpos($path, '/v1/')) || str_contains($uri, '?')) {
            $deny(401, 'hub');
            return;
        }
        $expected = hash_hmac('sha256', "aktora-hub-v1\n$method\n$canonical\n$time\n$nonce\n" . hash('sha256', $body), $secret);
        if (preg_match('/^\d{1,12}\z/', $time) !== 1 || abs(time() - (int)$time) > 300
            || preg_match('/^[A-Za-z0-9_-]{16,64}\z/', $nonce) !== 1 || !hash_equals($expected, $signature)) {
            $deny(401, 'hub');
            return;
        }
        // Each signed request once: a nonce is kept for ten minutes and one second, longer than a signature can
        // stay valid (first use at t-300, last at t+300: kept until t+301, so the boundary second cannot replay).
        $fresh = $update('hub-nonces.json', static function (array $all) use ($nonce): array {
            $now = time();
            $all = array_filter($all, static fn(mixed $until): bool => is_int($until) && $until > $now);
            if (isset($all[$nonce])) {
                return [$all, false];
            }
            // Full: the oldest go (they are about to expire anyway), never a refusal of the Hub.
            if (count($all) >= 20000) {
                asort($all);
                $all = array_slice($all, count($all) - 19999, null, true);
            }
            $all[$nonce] = $now + 601;
            return [$all, true];
        }, false, true);
        if ($fresh !== true) {
            $deny(401, 'hub');
            return;
        }
        if ($method === 'GET' && $canonical === '/v1/hub/sites') {
            $latest = [];
            foreach (['stable', 'preview'] as $c) {
                $newest = '';
                foreach ($listed([$c]) as $v) {
                    $newest = $newest === '' || version_compare($v, $newest, '>') ? $v : $newest;
                }
                $latest[$c] = $newest;
            }
            $seen = $readJson('seen.json');
            $reports = $readJson('reports.json');
            $commands = $readJson('commands.json');
            $sites = [];
            foreach ((array)($readJson('keys.json')['keys'] ?? []) as $k) {
                if (!is_array($k) || !is_string($k['id'] ?? null)) {
                    continue;
                }
                $id = $k['id'];
                // Never the hash of the key.
                $sites[] = [
                    'id' => $id,
                    'name' => (string)($k['name'] ?? $id),
                    'active' => !empty($k['active']),
                    'preview' => !empty($k['preview']),
                    'created' => (string)($k['created'] ?? ''),
                    'domain' => (string)($k['domain'] ?? ''),
                    'hold' => !empty($k['hold']),
                    'command' => is_array($commands[$id] ?? null) ? $commands[$id] : null,
                    'seen' => is_array($seen[$id] ?? null) ? $seen[$id] : null,
                    'report' => is_array($reports[$id] ?? null) ? $reports[$id] : null,
                ];
            }
            $json(['generated' => time(), 'latest' => $latest, 'sites' => $sites]);
            return;
        }
        if ($method === 'POST' && $canonical === '/v1/hub/action') {
            $in = json_decode($body, true);
            $in = is_array($in) && !array_is_list($in) ? $in : [];
            $idOk = static fn(mixed $v): bool => is_string($v) && preg_match('/^[a-z0-9][a-z0-9-]{1,40}\z/', $v) === 1;
            // Names: no control, format (invisible, bidirectional) or line-separator characters, no HTML characters.
            $name = static fn(mixed $v): string => is_string($v) ? mb_substr(trim((string)preg_replace(['/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', '/[<>"\'&]/u'], [' ', ''], $v)), 0, 120) : '';
            $domain = static fn(mixed $v): ?string => is_string($v) && ($v === '' || (strlen($v) <= 253 && preg_match('/^(?=.{1,253}\z)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}[a-z0-9]\z/', $v) === 1)) ? $v : null;
            $action = is_string($in['action'] ?? null) ? $in['action'] : '';
            $bool = static fn(mixed $v): ?bool => is_bool($v) ? $v : null;
            // Every change of keys.json under its lock; $change returns an error word or '' (done).
            $onKeys = static function (\Closure $change) use ($update): string {
                $result = $update('keys.json', static function (array $all) use ($change): array {
                    $keys = is_array($all['keys'] ?? null) ? $all['keys'] : [];
                    $error = $change($keys);
                    return [$error === '' ? ['keys' => $keys] + $all : $all, $error];
                }, true);
                // keys.json missing or unreadable: nothing is written (the keys it holds must not be lost).
                return is_string($result) ? $result : 'storage';
            };
            // A command waiting for a site, dropped when it can no longer be carried out.
            $dropCommand = static function (string $site) use ($update): void {
                $update('commands.json', static function (array $all) use ($site): array {
                    unset($all[$site]);
                    return [$all, null];
                });
            };
            $error = match ($action) {
                'create_key' => !$idOk($in['id'] ?? null) || $name($in['name'] ?? null) === '' || $domain($in['domain'] ?? '') === null
                    || !is_string($in['hash'] ?? null) || preg_match('/^[a-f0-9]{64}\z/', $in['hash']) !== 1 || $bool($in['preview'] ?? false) === null
                    ? 'invalid' : $onKeys(static function (array &$keys) use ($in, $name, $domain, $bool): string {
                        foreach ($keys as $k) {
                            if (!is_array($k)) {
                                continue;
                            }
                            if (($k['id'] ?? '') === $in['id']) {
                                return 'exists';
                            }
                            if (hash_equals((string)($k['hash'] ?? ''), $in['hash'])) {
                                return 'invalid';
                            }
                        }
                        $keys[] = ['id' => $in['id'], 'name' => $name($in['name']), 'hash' => $in['hash'], 'active' => true, 'preview' => $bool($in['preview'] ?? false) === true,
                            'domain' => (string)$domain($in['domain'] ?? ''), 'hold' => false, 'created' => gmdate('Y-m-d')];
                        return '';
                    }),
                'edit_key', 'set_hold', 'set_active' => !$idOk($in['id'] ?? null) ? 'invalid' : $onKeys(static function (array &$keys) use ($in, $action, $name, $domain, $bool): string {
                        foreach ($keys as &$k) {
                            if (!is_array($k) || ($k['id'] ?? '') !== $in['id']) {
                                continue;
                            }
                            if ($action === 'edit_key') {
                                // A field left out keeps its value; a field of the wrong type is refused.
                                $n = array_key_exists('name', $in) ? $name($in['name']) : (string)($k['name'] ?? '');
                                $d = array_key_exists('domain', $in) ? $domain($in['domain']) : (string)($k['domain'] ?? '');
                                $p = array_key_exists('preview', $in) ? $bool($in['preview']) : !empty($k['preview']);
                                if ($n === '' || $d === null || $p === null) {
                                    return 'invalid';
                                }
                                $k['name'] = $n;
                                $k['domain'] = $d;
                                $k['preview'] = $p;
                            } else {
                                $v = $bool($in[$action === 'set_hold' ? 'hold' : 'active'] ?? null);
                                if ($v === null) {
                                    return 'invalid';
                                }
                                $k[$action === 'set_hold' ? 'hold' : 'active'] = $v;
                            }
                            return '';
                        }
                        return 'unknown';
                    }),
                'command' => (static function () use ($in, $idOk, $versionOk, $readJson, $listed, $update): string {
                    $ids = is_array($in['ids'] ?? null) && array_is_list($in['ids']) ? array_values(array_unique($in['ids'], SORT_REGULAR)) : [];
                    $version = $in['version'] ?? null;
                    if ($ids === [] || count($ids) > 500 || !$versionOk($version)) {
                        return 'invalid';
                    }
                    $byId = [];
                    foreach ((array)($readJson('keys.json')['keys'] ?? []) as $k) {
                        if (is_array($k) && is_string($k['id'] ?? null)) {
                            $byId[$k['id']] = $k;
                        }
                    }
                    foreach ($ids as $i) {
                        // Only active sites, and only a version listed in a channel the site may use.
                        if (!$idOk($i) || !isset($byId[$i]) || empty($byId[$i]['active'])
                            || !in_array($version, $listed(empty($byId[$i]['preview']) ? ['stable'] : ['stable', 'preview']), true)) {
                            return 'invalid';
                        }
                    }
                    $done = $update('commands.json', static function (array $all) use ($ids, $version): array {
                        foreach ($ids as $i) {
                            $all[$i] = ['id' => bin2hex(random_bytes(8)), 'version' => $version, 'at' => time()];
                        }
                        return [$all, ''];
                    });
                    return is_string($done) ? $done : 'storage';
                })(),
                'cancel' => !$idOk($in['id'] ?? null) ? 'invalid' : (static function () use ($update, $in): string {
                    $done = $update('commands.json', static function (array $all) use ($in): array {
                        unset($all[$in['id']]);
                        return [$all, ''];
                    });
                    return is_string($done) ? $done : 'storage';
                })(),
                default => 'invalid',
            };
            if ($error !== '') {
                $deny(400, $error);
                return;
            }
            // A command no longer for this site: the key switched off or on (an old command must not wake up with
            // it), or the site moved to the stable channel only (a preview version is not for it any more).
            if (in_array($action, ['set_active', 'edit_key'], true) && is_string($in['id'] ?? null)) {
                $waiting = $readJson('commands.json')[$in['id']]['version'] ?? null;
                if ($action === 'set_active' || (is_string($waiting) && !in_array($waiting, $listed(['stable']), true) && ($in['preview'] ?? null) === false)) {
                    $dropCommand($in['id']);
                }
            }
            // A key switched off: the site's technical report goes with it (the privacy notice for the testers says so).
            if ($action === 'set_active' && ($in['active'] ?? null) === false && is_string($in['id'] ?? null)) {
                $update('reports.json', static function (array $all) use ($in): array {
                    unset($all[$in['id']]);
                    return [$all, null];
                });
            }
            $json(['ok' => true]);
            return;
        }
        $deny(404, 'path');
        return;
    }

    // ---- the sites --------------------------------------------------------------------------------------------
    $given = (string)($_SERVER['HTTP_X_AKTORA_KEY'] ?? '');
    $keys = $readJson('keys.json');
    $site = null;
    if (preg_match('/^[A-Za-z0-9_-]{20,100}$/', $given) === 1) {
        $hash = hash('sha256', $given);
        foreach ((array)($keys['keys'] ?? []) as $k) {
            if (is_array($k) && is_string($k['hash'] ?? null) && hash_equals($k['hash'], $hash)) {
                $site = $k;
            }
        }
    }
    if ($site === null || empty($site['active'])) {
        $deny(403, 'key');
        return;
    }
    $id = (string)$site['id'];
    $channels = empty($site['preview']) ? ['stable'] : ['stable', 'preview'];

    if ($method === 'POST' && str_ends_with($path, '/v1/report')) {
        $raw = (string)file_get_contents('php://input', false, null, 0, 8193);
        $in = strlen($raw) <= 8192 ? json_decode($raw, true) : null;
        if (!is_array($in) || array_is_list($in)) {
            $deny(400, 'report');
            return;
        }
        // Only known fields, each checked: what a site says is shown in the Hub.
        // Texts: no control characters and no HTML characters (the Hub shows them as text anyway).
        $text = static fn(mixed $v, int $max): string => is_string($v) ? mb_substr(trim((string)preg_replace(['/[\x00-\x1F\x7F]+/u', '/[<>"\'&]/u'], [' ', ''], $v)), 0, $max) : '';
        $int = static fn(mixed $v): int => is_int($v) && $v >= 0 && $v < 4102444800 ? $v : 0;
        $match = static fn(string $pattern, mixed $v): string => is_string($v) && strlen($v) <= 200 && preg_match($pattern, $v) === 1 ? $v : '';
        $last = is_array($in['last_update'] ?? null) ? $in['last_update'] : [];
        $report = [
            'received' => time(),
            'version' => $versionOk($in['version'] ?? null) ? $in['version'] : '',
            'php' => $match('/^\d{1,2}\.\d{1,2}(\.\d{1,3})?\z/', $in['php'] ?? null),
            'db' => in_array($in['db'] ?? null, ['mysql', 'sqlite'], true) ? $in['db'] : '',
            'db_version' => $text($in['db_version'] ?? null, 60),
            'site_name' => $text($in['site_name'] ?? null, 120),
            'site_url' => $match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[A-Za-z0-9._~\-/]*)?\z#', $in['site_url'] ?? null),
            'channel' => in_array($in['channel'] ?? null, ['stable', 'preview'], true) ? $in['channel'] : '',
            'auto' => ($in['auto'] ?? null) === true,
            'window' => $match('/^\d{1,2}-\d{1,2}\z/', $in['window'] ?? null),
            'backup_last' => $int($in['backup_last'] ?? null),
            'cron_last' => $int($in['cron_last'] ?? null),
            'accepts_commands' => ($in['accepts_commands'] ?? null) === true,
            'last_update' => in_array($last['result'] ?? null, ['ok', 'failed', 'rolledback'], true)
                ? ['result' => $last['result'], 'version' => $versionOk($last['version'] ?? null) ? $last['version'] : '', 'at' => $int($last['at'] ?? null)]
                : null,
        ];
        // At most one report a minute per site.
        $stored = $update('reports.json', static function (array $all) use ($id, $report): array {
            if (is_array($all[$id] ?? null) && time() - (int)($all[$id]['received'] ?? 0) < 60) {
                return [$all, false];
            }
            $all[$id] = $report;
            return [$all, true];
        });
        if ($stored !== true) {
            $deny(429, 'later');
            return;
        }
        $json(['ok' => true]);
        return;
    }
    // At most hourly: whether the Hub wants this site updated now, or holds its updates. Also a contact.
    $version = (string)($_SERVER['HTTP_X_AKTORA_VERSION'] ?? '');
    $touch = static function () use ($update, $id, $version, $versionOk): void {
        $update('seen.json', static function (array $all) use ($id, $version, $versionOk): array {
            $all[$id] = ['version' => $versionOk($version) ? $version : '', 'at' => gmdate('c')];
            return [$all, null];
        });
    };
    if ($method === 'GET' && str_ends_with($path, '/v1/commands')) {
        // Sites ask hourly: a site asking again within 20 seconds is told to wait.
        $allowed = $update('asked.json', static function (array $all) use ($id): array {
            $now = time();
            if (is_int($all[$id] ?? null) && $now - $all[$id] < 20 && $all[$id] <= $now) {
                return [$all, false];
            }
            $all[$id] = $now;
            return [$all, true];
        }, false, true);
        if ($allowed !== true) {
            $deny(429, 'later');
            return;
        }
        $touch();
        // A command is done once the site has (at least) the version asked for, and dropped when its version is no
        // longer listed in a channel this site may use (withdrawn, or the site moved to stable only).
        $mayUse = $listed($channels);
        $command = $update('commands.json', static function (array $all) use ($id, $version, $versionOk, $mayUse): array {
            $c = is_array($all[$id] ?? null) ? $all[$id] : null;
            if ($c !== null && (($versionOk($version) && version_compare($version, (string)($c['version'] ?? '0.0.0'), '>='))
                || !in_array($c['version'] ?? null, $mayUse, true))) {
                unset($all[$id]);
                $c = null;
            }
            return [$all, $c];
        });
        $hold = !empty($site['hold']);
        $json(['hold' => $hold, 'update' => !$hold && is_array($command) ? ['id' => (string)$command['id'], 'version' => (string)$command['version']] : null]);
        return;
    }
    if ($method !== 'GET') {
        $deny(405, 'method');
        return;
    }

    if (str_ends_with($path, '/v1/manifest')) {
        $channel = $_GET['channel'] ?? '';
        if (!is_string($channel) || !in_array($channel, $channels, true) || !is_file($data . '/manifest-' . $channel . '.json')) {
            $deny(403, 'channel');
            return;
        }
        // Last contact per site (for the Hub): version reported by the site, time.
        $touch();
        header('Content-Type: application/json; charset=utf-8');
        readfile($data . '/manifest-' . $channel . '.json');
        return;
    }
    if (str_ends_with($path, '/v1/package')) {
        $version = $_GET['version'] ?? '';
        if (!$versionOk($version)) {
            $deny(404, 'version');
            return;
        }
        // Only versions listed in a channel this site may use.
        $file = $data . '/packages/aktora-' . $version . '.zip';
        if (!in_array($version, $listed($channels), true) || !is_file($file)) {
            $deny(404, 'version');
            return;
        }
        header('Content-Type: application/zip');
        header('Content-Length: ' . filesize($file));
        readfile($file);
        return;
    }
    $deny(404, 'path');
})();
