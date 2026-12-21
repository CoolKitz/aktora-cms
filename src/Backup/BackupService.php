<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Backup;

use Aktora\Core\App;
use Aktora\Core\Migrator;
use Aktora\Security\Crypto;
use Aktora\I18n\PanelText;

final class BackupService
{
    public const EXT = '.aktorabak';
    private const SKIP_TABLES = ['rate_limits', 'import_items'];

    public function __construct(private App $app)
    {
    }

    public function dir(): string
    {
        $dir = $this->app->storageDir() . '/backups';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }
        return $dir;
    }

    /**
     * Creates a backup. With a password the archive is portable (it carries the app key, sealed by the password);
     * without one it is sealed with this installation's app key and only restorable here.
     */
    public function create(?string $password = null, string $label = 'manuale'): string
    {
        @set_time_limit(600);
        $label = preg_replace('/[^a-z0-9-]/', '', strtolower($label)) ?: 'backup';
        $name = 'aktora-' . gmdate('Ymd-His') . '-' . $label . '-' . bin2hex(random_bytes(3)) . self::EXT;
        $path = $this->dir() . '/' . $name;
        $mode = $password !== null ? ArchiveWriter::MODE_PASSWORD : ArchiveWriter::MODE_KEY;
        $writer = new ArchiveWriter($path, $mode, $password ?? $this->rawKey());
        try {
            $db = $this->app->db();
            $tables = array_values(array_filter($this->tables(), static fn(string $t): bool => !self::skipped($t)));
            $manifest = [
                'format' => 1,
                // Since 0.56 the tables are named without the prefix of the installation, so a backup goes back
                // into an installation with another prefix too.
                'table_names' => 'unprefixed',
                'aktora' => App::VERSION,
                'created_at' => gmdate('c'),
                'site_name' => $this->app->settings()->get('site_name', ''),
                'driver' => $db->driver(),
                'tables' => $tables,
                'migrations' => array_column($db->fetchAll('SELECT name FROM {migrations} ORDER BY name'), 'name'),
                'roots' => RecordParser::FILE_ROOTS,
            ];
            if ($password !== null) {
                $manifest['app_key'] = (string)($this->app->config()['app_key'] ?? '');
            }
            $writer->record(['t' => 'manifest'], (string)json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            foreach ($tables as $table) {
                $stmt = $db->run('SELECT * FROM ' . $db->quoteIdent($db->table($table)));
                $rows = [];
                while (($row = $stmt->fetch()) !== false) {
                    $rows[] = $row;
                    if (count($rows) >= 500) {
                        $writer->record(['t' => 'table', 'n' => $table], (string)json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                        $rows = [];
                    }
                }
                $writer->record(['t' => 'table', 'n' => $table], (string)json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            }
            foreach (RecordParser::FILE_ROOTS as $root) {
                $base = $this->app->storageDir() . '/' . $root;
                foreach (self::files($base) as $rel) {
                    $archivePath = $root . '/' . $rel;
                    if (RecordParser::isSafePath($archivePath)) {
                        $writer->file($archivePath, $base . '/' . $rel);
                    }
                }
            }
            $writer->close();
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        @chmod($path, 0600);
        $this->app->settings()->set('backup_last', (string)time());
        return $path;
    }

    /** @return list<array{name:string, size:int, mtime:int, portable:bool}> newest first */
    public function list(): array
    {
        $out = [];
        foreach (glob($this->dir() . '/*' . self::EXT) ?: [] as $file) {
            $mode = ArchiveReader::mode($file);
            if ($mode === null) {
                continue;
            }
            $out[] = ['name' => basename($file), 'size' => (int)filesize($file), 'mtime' => (int)filemtime($file), 'portable' => $mode === ArchiveWriter::MODE_PASSWORD];
        }
        usort($out, fn($a, $b) => [$b['mtime'], $b['name']] <=> [$a['mtime'], $a['name']]);
        return $out;
    }

    public function path(string $name): ?string
    {
        $name = self::validName($name);
        if ($name === null) {
            return null;
        }
        $path = $this->dir() . '/' . $name;
        return is_file($path) ? $path : null;
    }

    /**
     * A file name of the backups folder (letters, digits, dot, dash, underscore, the extension): never a path, so
     * it can come from a form (the installer's list) or an address.
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     */
    private static function validName(string $name): ?string
    {
        return preg_match('/^[A-Za-z0-9._\-]{1,200}' . preg_quote(self::EXT, '/') . '$/', $name) === 1 && !str_starts_with($name, '.') ? $name : null;
    }

    public function delete(string $name): bool
    {
        $path = $this->path($name);
        return $path !== null && @unlink($path);
    }

    /** Keeps the newest $keep backups of one kind: "auto" (daily) or "aggiornamento" (taken by the updates). */
    public function prune(int $keep, string $label = 'auto'): int
    {
        $removed = 0;
        $auto = array_values(array_filter($this->list(), fn($b) => str_contains($b['name'], '-' . $label . '-')));
        foreach (array_slice($auto, max(1, $keep)) as $b) {
            if ($this->delete($b['name'])) {
                $removed++;
            }
        }
        return $removed;
    }

    /** Stores an uploaded archive in the backups folder after checking its signature. */
    public function import(string $tmp, string $originalName): string
    {
        if (ArchiveReader::mode($tmp) === null) {
            throw new BackupException(PanelText::t('Il file caricato non è un backup di {brand}.', ['brand' => \Aktora\Core\Brand::NAME]));
        }
        $name = self::safeName($originalName) . '-' . bin2hex(random_bytes(3)) . self::EXT;
        $target = $this->dir() . '/' . $name;
        if (!(PHP_SAPI === 'cli' ? @copy($tmp, $target) : @move_uploaded_file($tmp, $target))) {
            throw new BackupException(PanelText::t('Salvataggio del file caricato fallito.'));
        }
        @chmod($target, 0600);
        return $name;
    }

    /**
     * Restores a backup: everything is extracted and authenticated first, then the database is replaced in one
     * transaction and file folders are swapped. Returns a short summary. $afterUpdate: the backup the updater took
     * just before a failed update (see Update\Updater).
     * @return array{tables:int, rows:int, files:int}
     */
    /** @param bool $sameSite a way back of an update on this site (its own backup of minutes before): sessions stay */
    public function restore(string $name, ?string $password, bool $afterUpdate = false, bool $sameSite = false): array
    {
        @set_time_limit(900);
        $path = $this->path($name);
        if ($path === null) {
            throw new BackupException(PanelText::t('Backup non trovato.'));
        }
        // Every backup made here is sealed (local key or password): a plain archive was made by hand, and would make
        // the authentication of local backups pointless for whoever can drop a file into storage/backups.
        if (ArchiveReader::mode($path) === ArchiveWriter::MODE_PLAIN) {
            throw new BackupException(PanelText::t('Questo backup non è cifrato e non si può ripristinare: i backup di {brand} sono sempre cifrati.', ['brand' => \Aktora\Core\Brand::NAME]));
        }
        $this->sweepStaging();
        $staging = $this->app->storageDir() . '/.restore-' . bin2hex(random_bytes(6));
        @mkdir($staging, 0700, true);
        try {
            $manifest = ArchiveReader::extract($path, $staging, $password, $this->rawKey());
            $known = array_map(fn($f) => basename($f, '.php'), glob($this->app->rootDir() . '/migrations/*.php') ?: []);
            $unknown = array_diff((array)($manifest['migrations'] ?? []), $known);
            if ($unknown !== []) {
                throw new BackupException(PanelText::t('Il backup proviene da una versione più recente di {brand}: aggiorna prima i file.', ['brand' => \Aktora\Core\Brand::NAME]));
            }
            $summary = $this->restoreDatabase($staging . '/tables', (array)($manifest['tables'] ?? []), self::legacyNames($manifest));
            // The search index is built from the pages: it starts over from the restored ones, at once (until then its
            // rows would be read with the restored pages that took their ids).
            $this->app->searchIndex()->clear();
            $oldKey = is_string($manifest['app_key'] ?? null) ? $manifest['app_key'] : null;
            if ($oldKey !== null && $oldKey !== '' && $oldKey !== ($this->app->config()['app_key'] ?? '')) {
                $this->reencrypt($oldKey);
            }
            $summary['files'] = $this->restoreFiles($staging . '/files');
            $this->app->migrator()->migrate();
            // Import work copies are not in backups: the ones left would belong to imports the restore replaced
            // (and, with reused ids, could mix into a new one).
            if (in_array('import_items', $this->tables(), true)) {
                $this->app->db()->run('DELETE FROM {import_items}');
            }
            // An older backup would bring back tokens revoked since then (or tokens of other accounts with the same
            // ids): after a restore every AI token must be created again. Not after an update that went back: that
            // backup was taken a moment before, with the site locked.
            if (!$afterUpdate) {
                $this->app->tokens()->revokeAll();
                $this->app->oauth()->revokeAll();
                // The same goes for the sessions open in the panel: a user id may now be someone else (a backup of
                // another site), so whoever was signed in signs in again. One second ahead: AuthService compares with ">".
                if (!$sameSite) {
                    $this->app->db()->run('UPDATE {users} SET auth_changed_at = ?', [gmdate('Y-m-d H:i:s', time() + 1)]);
                }
            }
            $this->app->pageCache()->clear();
            // The restored schedules replace the current ones: look at them again on the next request.
            $this->app->scheduler()->refresh();
            self::rrmdir($this->app->storageDir() . '/cache/plugins');
            return $summary;
        } finally {
            self::rrmdir($staging);
        }
    }

    /**
     * Removes the staging folders that a restore killed half-way (a fatal error or a timeout skips its "finally")
     * left behind. Only old ones: a restore running right now in another request keeps its folder.
     */
    private function sweepStaging(): void
    {
        foreach (glob($this->app->storageDir() . '/.restore-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (!is_link($dir) && (int)@filemtime($dir) < time() - 3600) {
                self::rrmdir($dir);
            }
        }
    }

    /**
     * @param list<mixed> $backupTables
     * @param array<string, array{to:string, owned_only:bool}> $renamed backup table => table it goes into
     * @return array{tables:int, rows:int, files:int}
     */
    private function restoreDatabase(string $dir, array $backupTables, array $renamed = []): array
    {
        $db = $this->app->db();
        $current = $this->tables();
        $chunks = [];
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $table = explode('.', basename($file))[0];
            $chunks[$table][] = $file;
        }
        $tables = 0;
        $rows = 0;
        $db->transaction(function () use ($db, $current, $backupTables, $chunks, $renamed, &$tables, &$rows): void {
            foreach ($backupTables as $source) {
                if (!is_string($source)) {
                    continue;
                }
                $table = $renamed[$source]['to'] ?? $source;
                $ownedOnly = $renamed[$source]['owned_only'] ?? false;
                if ($table === '' || !in_array($table, $current, true) || self::skipped($table)) {
                    continue;
                }
                $columns = $this->columns($table);
                $db->run('DELETE FROM ' . $db->quoteIdent($db->table($table)));
                $files = $chunks[$source] ?? [];
                sort($files);
                foreach ($files as $file) {
                    $data = json_decode((string)file_get_contents($file), true);
                    if (!is_array($data)) {
                        throw new BackupException(PanelText::t('Dati non validi per la tabella {table}.', ['table' => $table]));
                    }
                    foreach ($data as $row) {
                        if (!is_array($row) || ($ownedOnly && ($row['plugin'] ?? null) === null)) {
                            continue;
                        }
                        $row = array_intersect_key($row, array_flip($columns));
                        if ($row !== []) {
                            $db->insert($table, array_map(fn($v) => is_scalar($v) || $v === null ? $v : json_encode($v), $row));
                            $rows++;
                        }
                    }
                }
                $tables++;
            }
        });
        if ($db->driver() === 'mysql') {
            foreach ($current as $table) {
                // Keep AUTO_INCREMENT ahead of restored ids.
                try {
                    $db->exec('ALTER TABLE ' . $db->quoteIdent($db->table($table)) . ' AUTO_INCREMENT = 1');
                } catch (\Throwable) {
                }
            }
        }
        return ['tables' => $tables, 'rows' => $rows, 'files' => 0];
    }

    /**
     * Where the tables of a backup go, as names without the prefix. Backups of 0.56 and later already use them
     * ("table_names": "unprefixed"). Older ones named the tables of Aktora without a prefix, which is the same thing, but
     * the tables of sandboxed plugins differently: aeg_* in 0.54–0.55 (now wp_* after the prefix), and wp_* before
     * 0.54. If WordPress shared that database, its wp_* tables were saved too: then only the options our plugins
     * own come back, nothing else ("to" empty: not restored).
     * @param array<string,mixed> $manifest
     * @return array<string, array{to:string, owned_only:bool}>
     */
    private static function legacyNames(array $manifest): array
    {
        if (($manifest['table_names'] ?? null) === 'unprefixed') {
            return [];
        }
        $tables = array_values(array_filter((array)($manifest['tables'] ?? []), 'is_string'));
        $map = [];
        if (in_array('036_sandbox_prefix', (array)($manifest['migrations'] ?? []), true)) {
            foreach ($tables as $t) {
                if (preg_match('/^aeg_[a-z0-9_]{1,60}$/', $t) === 1) {
                    $map[$t] = ['to' => 'wp_' . substr($t, 4), 'owned_only' => false];
                } elseif (str_starts_with($t, 'wp_')) {
                    $map[$t] = ['to' => '', 'owned_only' => false];
                }
            }
            return $map;
        }
        $wordpress = in_array('wp_users', $tables, true) || in_array('wp_posts', $tables, true);
        foreach ($tables as $t) {
            if ($wordpress && str_starts_with($t, 'wp_') && $t !== 'wp_options') {
                $map[$t] = ['to' => '', 'owned_only' => false];
            } elseif ($wordpress && $t === 'wp_options') {
                $map[$t] = ['to' => 'wp_options', 'owned_only' => true];
            }
        }
        return $map;
    }

    private function restoreFiles(string $dir): int
    {
        $count = 0;
        $stamp = bin2hex(random_bytes(4));
        foreach (RecordParser::FILE_ROOTS as $root) {
            $target = $this->app->storageDir() . '/' . $root;
            $incoming = $dir . '/' . $root;
            $old = $this->app->storageDir() . '/.old-' . $root . '-' . $stamp;
            if (is_dir($target) && !@rename($target, $old)) {
                throw new BackupException(PanelText::t('Impossibile sostituire la cartella {dir}.', ['dir' => $root]));
            }
            if (is_dir($incoming)) {
                if (!@rename($incoming, $target)) {
                    @rename($old, $target);
                    throw new BackupException(PanelText::t('Impossibile ripristinare la cartella {dir}.', ['dir' => $root]));
                }
                $count += count(self::files($target));
            } else {
                @mkdir($target, 0750, true);
            }
            self::rrmdir($old);
        }
        return $count;
    }

    private function reencrypt(string $oldKey): void
    {
        try {
            $old = new Crypto($oldKey);
        } catch (\Throwable) {
            return;
        }
        $new = $this->app->crypto();
        $db = $this->app->db();
        foreach ($db->fetchAll('SELECT id, totp_secret FROM {users} WHERE totp_secret IS NOT NULL') as $u) {
            try {
                $db->update('users', ['totp_secret' => $new->encrypt($old->decrypt((string)$u['totp_secret']))], ['id' => (int)$u['id']]);
            } catch (\Throwable) {
                $db->update('users', ['totp_secret' => null, 'totp_enabled' => 0], ['id' => (int)$u['id']]);
            }
        }
        $k = $db->quoteIdent('key');
        $secret = $db->value("SELECT value FROM {settings} WHERE $k = ?", ['turnstile_secret']);
        if (is_string($secret) && $secret !== '') {
            try {
                $db->run("UPDATE {settings} SET value = ? WHERE $k = ?", [$new->encrypt($old->decrypt($secret)), 'turnstile_secret']);
            } catch (\Throwable) {
                $db->run("UPDATE {settings} SET value = '' WHERE $k = ?", ['turnstile_secret']);
            }
        }
    }

    /**
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     */
    private static function safeName(string $original): string
    {
        $base = preg_replace('/[^A-Za-z0-9_\-]/', '-', pathinfo($original, PATHINFO_FILENAME)) ?: 'caricato';
        return substr($base, 0, 120);
    }

    /**
     * Tables a backup never carries: work copies and derived data, rebuilt from the rest (the search index, and on
     * SQLite its FTS5 table and the shadow tables behind it).
     */
    private static function skipped(string $table): bool
    {
        return in_array($table, self::SKIP_TABLES, true) || $table === 'search_index' || str_starts_with($table, 'search_fts');
    }

    /** @return list<string> the tables of Aktora, without the prefix */
    private function tables(): array
    {
        $db = $this->app->db();
        // Only the tables of Aktora: other applications sharing the database are neither saved nor overwritten.
        $own = Migrator::ownTables($db, Migrator::declaredTables($this->app->rootDir() . '/migrations'));
        $names = array_map(static fn(string $t): string => (string)$db->logical($t), $own);
        sort($names);
        return $names;
    }

    /** @return list<string> */
    private function columns(string $table): array
    {
        $db = $this->app->db();
        if ($db->driver() === 'sqlite') {
            return array_map('strval', array_column($db->fetchAll('PRAGMA table_info(' . $db->quoteIdent($db->table($table)) . ')'), 'name'));
        }
        return array_map('strval', array_column($db->fetchAll('SHOW COLUMNS FROM ' . $db->quoteIdent($db->table($table))), 'Field'));
    }

    private function rawKey(): string
    {
        $raw = base64_decode((string)($this->app->config()['app_key'] ?? ''), true);
        if ($raw === false || strlen($raw) < 32) {
            throw new BackupException(PanelText::t('app_key non configurata.'));
        }
        return $raw;
    }

    /** @return list<string> paths relative to $base (regular files only, symlinks skipped) */
    private static function files(string $base): array
    {
        if (!is_dir($base)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f instanceof \SplFileInfo && $f->isFile() && !$f->isLink()) {
                $out[] = str_replace('\\', '/', substr($f->getPathname(), strlen($base) + 1));
            }
        }
        sort($out);
        return $out;
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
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
