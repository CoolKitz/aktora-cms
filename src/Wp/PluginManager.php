<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

use Aktora\Core\Database;
use Aktora\I18n\PanelText;

/**
 * Discovers WordPress plugins under storage/plugins/{slug}/, scans them, keeps their enabled state and
 * serves transformed (sandboxed) copies of their PHP files from storage/cache/plugins/.
 */
final class PluginManager
{
    /** Largest plugin archive, counted on the bytes extracted. */
    private const MAX_ZIP_BYTES = 100 * 1024 * 1024;
    public const ALLOWED_ASSET_EXT = ['css', 'js', 'map', 'json', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'ico', 'woff', 'woff2', 'ttf', 'eot', 'mp3', 'mp4', 'webm', 'txt', 'html'];

    public function __construct(
        private Database $db,
        private string $pluginsDir,
        private string $cacheDir,
        private PluginScanner $scanner = new PluginScanner(),
    ) {
    }

    public function pluginsDir(): string
    {
        return $this->pluginsDir;
    }

    /**
     * @return list<array{slug:string, dir:string, file:string, name:string, version:string, description:string, author:string, status:array<string,mixed>|null}>
     */
    public function discover(): array
    {
        $plugins = [];
        if (!is_dir($this->pluginsDir)) {
            return [];
        }
        $statuses = [];
        foreach ($this->db->fetchAll('SELECT * FROM {plugins}') as $row) {
            $statuses[(string)$row['slug']] = $row;
        }
        foreach (scandir($this->pluginsDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !self::isValidSlug($entry) || !is_dir($this->pluginsDir . '/' . $entry)) {
                continue;
            }
            $header = $this->header($entry);
            if ($header === null) {
                continue;
            }
            $plugins[] = $header + ['status' => $statuses[$entry] ?? null];
        }
        return $plugins;
    }

    /** @return array{slug:string, dir:string, file:string, name:string, version:string, description:string, author:string}|null */
    public function header(string $slug): ?array
    {
        // The slug becomes a path: checked here too, not only by the callers (routes, scan, the plugins table).
        if (!self::isValidSlug($slug)) {
            return null;
        }
        $dir = $this->pluginsDir . '/' . $slug;
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $head = (string)file_get_contents($file, false, null, 0, 8192);
            if (preg_match('/^[ \t\/*#@]*Plugin Name:\s*(.+)$/mi', $head, $m) !== 1) {
                continue;
            }
            $get = static function (string $key) use ($head): string {
                return preg_match('/^[ \t\/*#@]*' . preg_quote($key, '/') . ':\s*(.+)$/mi', $head, $mm) === 1 ? trim(strip_tags($mm[1])) : '';
            };
            return [
                'slug' => $slug,
                'dir' => $dir,
                'file' => basename($file),
                'name' => mb_substr(trim(strip_tags($m[1])), 0, 200),
                'version' => mb_substr($get('Version'), 0, 50),
                'description' => mb_substr($get('Description'), 0, 500),
                'author' => mb_substr($get('Author'), 0, 100),
            ];
        }
        return null;
    }

    /**
     * @return list<array{slug:string, dir:string, file:string, name:string, granted:array{permissions:list<string>, hosts:list<string>}, denied:array{permissions:list<string>, hosts:list<string>}}>
     */
    public function enabled(): array
    {
        $rows = $this->db->fetchAll('SELECT slug, granted, denied FROM {plugins} WHERE enabled = 1 ORDER BY slug');
        $out = [];
        foreach ($rows as $row) {
            $h = $this->header((string)$row['slug']);
            if ($h === null) {
                continue;
            }
            $granted = $row['granted'] === null ? $this->adoptLegacy($h['slug']) : self::grantOf($row['granted']);
            $out[] = ['slug' => $h['slug'], 'dir' => $h['dir'], 'file' => $h['file'], 'name' => $h['name'], 'granted' => $granted, 'denied' => self::grantOf($row['denied'])];
        }
        return $out;
    }

    /**
     * A plugin that was active before permissions existed keeps working: it gets what a fresh scan finds, and the
     * panel asks an administrator to review it.
     * @return array{permissions:list<string>, hosts:list<string>}
     */
    private function adoptLegacy(string $slug): array
    {
        try {
            $scan = $this->scan($slug);
        } catch (\Throwable) {
            return ['permissions' => [], 'hosts' => []];
        }
        $granted = self::grantFromScan($scan, null);
        $this->db->update('plugins', ['granted' => self::encode($granted), 'review' => 1], ['slug' => $slug]);
        return $granted;
    }

    /**
     * What an approval grants: every permission the scan found (all or nothing) plus those the plugin tried to use,
     * and the chosen hosts when it may use the network (null: the hosts found by the scan).
     * @param array<string,mixed> $scan
     * @param list<string>|null $hosts
     * @param array{permissions:list<string>, hosts:list<string>} $denied
     * @return array{permissions:list<string>, hosts:list<string>}
     */
    public static function grantFromScan(array $scan, ?array $hosts, array $denied = ['permissions' => [], 'hosts' => []]): array
    {
        $perms = Permissions::normalize(array_merge(array_map('strval', (array)($scan['permissions'] ?? [])), $denied['permissions']));
        if (!in_array(Permissions::NETWORK, $perms, true)) {
            return ['permissions' => $perms, 'hosts' => []];
        }
        $list = [];
        foreach ($hosts ?? array_map('strval', (array)($scan['hosts'] ?? [])) as $h) {
            $clean = Permissions::cleanHost((string)$h);
            if ($clean !== null) {
                $list[$clean] = true;
            }
        }
        $list = array_slice(array_keys($list), 0, Permissions::MAX_HOSTS);
        sort($list);
        return ['permissions' => $perms, 'hosts' => $list];
    }

    /** @return array{permissions:list<string>, hosts:list<string>} */
    public static function grantOf(mixed $json): array
    {
        $d = is_string($json) ? json_decode($json, true) : null;
        $d = is_array($d) ? $d : [];
        $perms = Permissions::normalize(array_map('strval', array_filter((array)($d['permissions'] ?? []), 'is_string')));
        $hosts = array_values(array_filter(array_map(fn($h) => is_string($h) ? Permissions::cleanHost($h) : null, (array)($d['hosts'] ?? []))));
        return ['permissions' => $perms, 'hosts' => array_slice(array_values(array_unique($hosts)), 0, Permissions::MAX_HOSTS)];
    }

    /** @param array{permissions:list<string>, hosts:list<string>} $grant */
    private static function encode(array $grant): string
    {
        return (string)json_encode($grant, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Where a plugin stands with its permissions, for the panel.
     * @param array<string,mixed> $row a row of the plugins table
     * @return array{granted:array{permissions:list<string>, hosts:list<string>}|null, requested:list<string>, hosts:list<string>, new:list<string>, newHosts:list<string>, denied:array{permissions:list<string>, hosts:list<string>}, review:bool, changed:bool, attention:bool}
     */
    public static function permissionState(array $row): array
    {
        $scan = is_string($row['scan'] ?? null) ? (json_decode((string)$row['scan'], true) ?: []) : [];
        $requested = Permissions::normalize(array_map('strval', (array)($scan['permissions'] ?? [])));
        $hosts = in_array(Permissions::NETWORK, $requested, true) ? array_map('strval', (array)($scan['hosts'] ?? [])) : [];
        $granted = ($row['granted'] ?? null) === null ? null : self::grantOf($row['granted']);
        $denied = self::grantOf($row['denied'] ?? null);
        $new = $granted === null ? [] : array_values(array_diff($requested, $granted['permissions']));
        $newHosts = $granted === null ? [] : array_values(array_diff($hosts, $granted['hosts']));
        $enabled = (int)($row['enabled'] ?? 0) === 1;
        $review = (int)($row['review'] ?? 0) === 1;
        $changed = (int)($row['changed'] ?? 0) === 1;
        $attention = $enabled && ($review || $changed || $new !== [] || $newHosts !== [] || $denied['permissions'] !== [] || $denied['hosts'] !== []);
        return ['granted' => $granted, 'requested' => $requested, 'hosts' => $hosts, 'new' => $new, 'newHosts' => $newHosts, 'denied' => $denied, 'review' => $review, 'changed' => $changed, 'attention' => $attention];
    }

    /** Active plugins whose permissions need an administrator (new permissions, refused attempts, changed files). */
    public function needingAttention(): int
    {
        try {
            $rows = $this->db->fetchAll('SELECT * FROM {plugins} WHERE enabled = 1');
        } catch (\Throwable) {
            return 0;
        }
        return count(array_filter($rows, fn($r) => self::permissionState($r)['attention']));
    }

    /** Remembers (once) what a plugin tried to do without permission, so the panel can offer to approve it. */
    public function recordDenied(string $slug, string $permission, ?string $host = null): void
    {
        if (!isset(Permissions::ALL[$permission])) {
            return;
        }
        try {
            $row = $this->db->fetch('SELECT denied FROM {plugins} WHERE slug = ? AND enabled = 1', [$slug]);
            if ($row === null) {
                return;
            }
            $denied = self::grantOf($row['denied']);
            $host = $host !== null ? Permissions::cleanHost($host) : null;
            $add = !in_array($permission, $denied['permissions'], true) || ($host !== null && !in_array($host, $denied['hosts'], true) && count($denied['hosts']) < 20);
            if (!$add) {
                return;
            }
            $denied['permissions'] = Permissions::normalize(array_merge($denied['permissions'], [$permission]));
            if ($host !== null && !in_array($host, $denied['hosts'], true) && count($denied['hosts']) < 20) {
                $denied['hosts'][] = $host;
            }
            $this->db->update('plugins', ['denied' => self::encode($denied)], ['slug' => $slug]);
        } catch (\Throwable) {
            // never break the page because the note could not be written
        }
    }

    public function markChanged(string $slug): void
    {
        try {
            $this->db->run('UPDATE {plugins} SET changed = 1 WHERE slug = ? AND enabled = 1 AND changed = 0', [$slug]);
        } catch (\Throwable) {
        }
    }

    public function anyEnabled(): bool
    {
        try {
            return (int)$this->db->value('SELECT COUNT(*) FROM {plugins} WHERE enabled = 1') > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{files:int, blocked:list<array<string,mixed>>, warnings:list<array<string,mixed>>, replaced:array<string,int>, permissions:list<string>, hosts:list<string>, hash:string} */
    public function scan(string $slug): array
    {
        $header = $this->header($slug);
        if ($header === null) {
            throw new \RuntimeException(PanelText::t('Plugin non trovato'));
        }
        $result = $this->scanner->scan($header['dir']);
        $result['hash'] = $this->sourceHash($header['dir']);
        $this->db->transaction(function (Database $db) use ($slug, $header, $result): void {
            $exists = $db->fetch('SELECT slug FROM {plugins} WHERE slug = ?', [$slug]) !== null;
            $data = [
                'name' => $header['name'],
                'version' => $header['version'],
                'scan' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'scan_hash' => $result['hash'],
                'updated_at' => $db->now(),
                'changed' => 0,
            ];
            if ($exists) {
                $db->update('plugins', $data, ['slug' => $slug]);
            } else {
                $db->insert('plugins', $data + ['slug' => $slug, 'enabled' => 0, 'acknowledged' => 0]);
            }
        });
        $this->clearCache($slug);
        return $result;
    }

    /**
     * Approves the plugin's permissions (all of them, with the chosen hosts) and activates it; on an active plugin
     * it approves the new ones. Refused when the files changed after the scan or the scan found blocking code.
     * Permissions the plugin only tried to use (not found in its code) are granted only when $grantAttempted.
     * @param list<string>|null $hosts null: the hosts found by the scan
     * @return list<string> errors (empty on success)
     */
    public function enable(string $slug, bool $acknowledgeWarnings, ?array $hosts = null, bool $grantAttempted = false): array
    {
        $row = $this->db->fetch('SELECT * FROM {plugins} WHERE slug = ?', [$slug]);
        $header = $this->header($slug);
        if ($row === null || $header === null) {
            return [PanelText::t('Esegui prima la scansione del plugin.')];
        }
        if ($row['scan_hash'] !== $this->sourceHash($header['dir'])) {
            return [PanelText::t('I file del plugin sono cambiati dopo la scansione: ripeti la scansione.')];
        }
        $scan = json_decode((string)$row['scan'], true) ?: [];
        if (!empty($scan['blocked'])) {
            return [PanelText::t('Il plugin usa funzioni non consentite e non può essere attivato.')];
        }
        if (!empty($scan['warnings']) && !$acknowledgeWarnings) {
            return [PanelText::t('Il plugin contiene avvisi: conferma di averli letti per attivarlo.')];
        }
        $wasEnabled = (int)$row['enabled'] === 1;
        $denied = $wasEnabled && $grantAttempted ? self::grantOf($row['denied']) : ['permissions' => [], 'hosts' => []];
        $grant = self::grantFromScan($scan, $hosts, $denied);
        $this->db->update('plugins', [
            'enabled' => 1,
            'acknowledged' => $acknowledgeWarnings ? 1 : 0,
            'granted' => self::encode($grant),
            'denied' => null,
            'review' => 0,
            'changed' => 0,
            'updated_at' => $this->db->now(),
        ], ['slug' => $slug]);
        return [];
    }

    /** @return array{permissions:list<string>, hosts:list<string>}|null */
    public function granted(string $slug): ?array
    {
        $row = $this->db->fetch('SELECT granted FROM {plugins} WHERE slug = ?', [$slug]);
        return $row === null || $row['granted'] === null ? null : self::grantOf($row['granted']);
    }

    /** Deactivates the plugin and forgets what was approved: activating it again asks for approval. */
    public function revoke(string $slug): void
    {
        $this->db->update('plugins', ['enabled' => 0, 'granted' => null, 'denied' => null, 'review' => 0, 'changed' => 0, 'updated_at' => $this->db->now()], ['slug' => $slug]);
    }

    /** Whether the plugin's files are still those of its last scan. */
    public function scanIsCurrent(string $slug): bool
    {
        $header = $this->header($slug);
        $hash = $this->db->value('SELECT scan_hash FROM {plugins} WHERE slug = ?', [$slug]);
        return $header !== null && is_string($hash) && hash_equals($hash, $this->sourceHash($header['dir']));
    }

    public function disable(string $slug): void
    {
        $this->db->update('plugins', ['enabled' => 0, 'updated_at' => $this->db->now()], ['slug' => $slug]);
    }

    public function forget(string $slug): void
    {
        $this->db->delete('plugins', ['slug' => $slug]);
        $this->clearCache($slug);
    }

    /**
     * Tables a plugin created (recorded by Wpdb) from the JSON kept in plugins.data_tables. Only valid plugin table
     * names come back, whatever the column holds.
     * @return list<string>
     */
    public static function dataTables(mixed $json, string $prefix): array
    {
        $list = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($list)) {
            return [];
        }
        return array_values(array_unique(array_filter($list, static fn($t): bool => is_string($t)
            && $prefix !== '' && str_starts_with($t, $prefix) && preg_match('/^[a-z0-9_]{1,60}$/', substr($t, strlen($prefix))) === 1
            && !in_array(substr($t, strlen($prefix)), ['options', 'users', 'usermeta'], true))));
    }

    /**
     * What deleting the plugin "with its data" removes: its options and the tables it created.
     * @return array{options:int, tables:list<string>}
     */
    public function data(string $slug): array
    {
        return [
            'options' => (int)$this->db->value('SELECT COUNT(*) FROM {wp_options} WHERE plugin = ?', [$slug]),
            'tables' => self::dataTables($this->db->value('SELECT data_tables FROM {plugins} WHERE slug = ?', [$slug]), $this->db->pluginPrefix()),
        ];
    }

    /** Deletes the plugin's files (and its sandbox data); with $withData also its options and its tables. */
    public function remove(string $slug, bool $withData = false): void
    {
        if ($withData) {
            $data = $this->data($slug);
            $this->db->run('DELETE FROM {wp_options} WHERE plugin = ?', [$slug]);
            foreach ($data['tables'] as $table) {
                $this->db->raw()->exec('DROP TABLE IF EXISTS ' . $this->db->quoteIdent($table));
            }
        }
        $this->forget($slug);
        if (self::isValidSlug($slug)) {
            self::rrmdir($this->pluginsDir . '/' . $slug);
            self::rrmdir(dirname($this->cacheDir) . '/../plugins-data/' . $slug);
        }
    }

    /**
     * Returns the sandboxed copy of any plugin file that is about to be executed: it is re-analysed and rewritten
     * whenever the source changes, and refused (BlockedCall) if it contains constructs that cannot be neutralised.
     */
    public function preparedFile(string $slug, string $relative): ?string
    {
        if (!self::isValidSlug($slug)) {
            return null;
        }
        $source = realpath($this->pluginsDir . '/' . $slug . '/' . $relative);
        $base = realpath($this->pluginsDir . '/' . $slug);
        if ($source === false || $base === false || !is_file($source) || !str_starts_with($source, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }
        $rel = substr($source, strlen($base) + 1);
        $target = $this->cacheDir . '/' . $slug . '/' . $rel . '.php';
        $stamp = filemtime($source) . ':' . filesize($source);
        $stampFile = $target . '.stamp';
        if (!is_file($target) || @file_get_contents($stampFile) !== $stamp) {
            if (is_file($target)) {
                $this->markChanged($slug); // edited after it was prepared: the panel asks for a new scan
            }
            $dir = dirname($target);
            if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
                throw new BlockedCall(PanelText::t('Cache dei plugin non scrivibile'));
            }
            $transformed = $this->scanner->transform((string)file_get_contents($source), $source);
            $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $transformed, LOCK_EX) === false || !@rename($tmp, $target)) {
                @unlink($tmp);
                throw new BlockedCall(PanelText::t('Cache dei plugin non scrivibile'));
            }
            @file_put_contents($stampFile, $stamp, LOCK_EX);
        }
        return $target;
    }

    /**
     * Resolves a path a plugin wants to include. Only files inside the plugins folder are allowed and they are
     * always executed from their sandboxed copy, whatever their extension. Writable data folders are never includable.
     */
    public function resolveInclude(string $path, string $currentPlugin, string $stubsDir, string $dataDir): string
    {
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            throw new BlockedCall("include: file non trovato ($path)");
        }
        $stubs = realpath($stubsDir);
        if ($stubs !== false && str_starts_with($real, $stubs . DIRECTORY_SEPARATOR)) {
            return $real;
        }
        $base = realpath($this->pluginsDir);
        if ($base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            throw new BlockedCall("include fuori dalla cartella dei plugin non consentito ($path)");
        }
        $parts = explode(DIRECTORY_SEPARATOR, substr($real, strlen($base) + 1), 2);
        $prepared = $this->preparedFile($parts[0], $parts[1] ?? '');
        if ($prepared === null) {
            throw new BlockedCall("include non consentito ($path)");
        }
        return $prepared;
    }

    /** @return array{path:string, mime:string}|null */
    public function asset(string $slug, string $relative): ?array
    {
        if (!self::isValidSlug($slug) || str_contains($relative, "\0")) {
            return null;
        }
        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_ASSET_EXT, true)) {
            return null;
        }
        $base = realpath($this->pluginsDir . '/' . $slug);
        $real = realpath($this->pluginsDir . '/' . $slug . '/' . $relative);
        if ($base === false || $real === false || !is_file($real) || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            return null;
        }
        $mime = match ($ext) {
            'css' => 'text/css; charset=utf-8', 'js' => 'application/javascript; charset=utf-8', 'map', 'json' => 'application/json',
            'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
            'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'eot' => 'application/vnd.ms-fontobject',
            'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'html' => 'text/plain; charset=utf-8', default => 'text/plain; charset=utf-8',
        };
        return ['path' => $real, 'mime' => $mime];
    }

    /**
     * Installs a plugin from a zip archive.
     * @return array{slug?:string, error?:string}
     */
    public function installZip(string $zipPath): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return ['error' => PanelText::t('Estensione zip non disponibile: carica la cartella del plugin via FTP in storage/plugins/.')];
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['error' => PanelText::t('Archivio zip non valido.')];
        }
        $root = null;
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            $stat = $zip->statIndex($i);
            $total += (int)($stat['size'] ?? 0);
            if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, "\0")) {
                $zip->close();
                return ['error' => PanelText::t('Archivio non sicuro (percorsi non validi).')];
            }
            if ($zip->numFiles > 5000 || $total > self::MAX_ZIP_BYTES) {
                $zip->close();
                return ['error' => PanelText::t('Archivio troppo grande.')];
            }
            $first = explode('/', $name, 2)[0];
            if ($root === null) {
                $root = $first;
            } elseif ($root !== $first) {
                $zip->close();
                return ['error' => PanelText::t('Lo zip deve contenere una sola cartella (quella del plugin).')];
            }
        }
        if ($root === null || !self::isValidSlug($root)) {
            $zip->close();
            return ['error' => PanelText::t('Nome della cartella del plugin non valido.')];
        }
        $target = $this->pluginsDir . '/' . $root;
        if (is_dir($target)) {
            $zip->close();
            return ['error' => PanelText::t('Esiste già un plugin con questa cartella: eliminalo prima.')];
        }
        if (!is_dir($this->pluginsDir) && !@mkdir($this->pluginsDir, 0750, true)) {
            $zip->close();
            return ['error' => PanelText::t('Cartella plugin non scrivibile.')];
        }
        $ok = $this->extract($zip, $this->pluginsDir);
        $zip->close();
        if ($ok === null) {
            self::rrmdir($target);
            return ['error' => PanelText::t('Archivio troppo grande.')];
        }
        if (!$ok || $this->header($root) === null) {
            self::rrmdir($target);
            return ['error' => PanelText::t('Lo zip non contiene un plugin WordPress valido (manca l\'intestazione "Plugin Name").')];
        }
        return ['slug' => $root];
    }

    /**
     * Extracts the archive (names already checked) counting the bytes really written: the sizes an archive declares
     * can be forged, so the cap is enforced on the data itself. Null when it goes over the cap.
     */
    private function extract(\ZipArchive $zip, string $dir): ?bool
    {
        $written = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            $path = $dir . '/' . $name;
            if (str_ends_with($name, '/')) {
                if (!is_dir($path) && !@mkdir($path, 0750, true)) {
                    return false;
                }
                continue;
            }
            if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0750, true)) {
                return false;
            }
            $in = $zip->getStreamIndex($i);
            $out = @fopen($path, 'wb');
            if ($in === false || $out === false) {
                return false;
            }
            try {
                while (!feof($in)) {
                    $chunk = fread($in, 65536);
                    if ($chunk === false) {
                        return false;
                    }
                    if ($chunk === '') {
                        break;
                    }
                    $written += strlen($chunk);
                    if ($written > self::MAX_ZIP_BYTES) {
                        return null;
                    }
                    if (fwrite($out, $chunk) !== strlen($chunk)) {
                        return false;
                    }
                }
            } finally {
                fclose($in);
                fclose($out);
            }
        }
        return true;
    }

    public static function isValidSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_\-]{0,99}$/i', $slug) === 1;
    }

    private function sourceHash(string $dir): string
    {
        $h = hash_init('sha256');
        foreach (PluginScanner::allFiles($dir) as $f) {
            hash_update($h, $f . ':' . (string)filesize($f) . ':' . (string)hash_file('sha256', $f));
        }
        return hash_final($h);
    }

    private function clearCache(string $slug): void
    {
        if (self::isValidSlug($slug)) {
            self::rrmdir($this->cacheDir . '/' . $slug);
        }
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) && !is_link($p) ? self::rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
