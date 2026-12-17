<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

final class Migrator
{
    public function __construct(private Database $db, private string $migrationsDir)
    {
    }

    /**
     * Tables created by the migration files in $dir (read, not run), without the prefix ("pages"). Together with
     * "migrations" and the tables of sandboxed WordPress plugins ("wp_*" after the prefix, see Wp\Wpdb), these are
     * the tables of Aktora: backups and updates touch only these, never tables of other applications sharing the
     * database.
     * @return list<string>
     */
    public static function declaredTables(string $dir): array
    {
        $names = [];
        foreach (glob(rtrim($dir, '/') . '/*.php') ?: [] as $file) {
            $names = array_merge($names, self::tablesInSource((string)file_get_contents($file)));
        }
        return array_values(array_unique($names));
    }

    /** @return list<string> names without the prefix ({pages}; a bare name in the migrations of 0.55 and older) */
    public static function tablesInSource(string $php): array
    {
        preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"{]?([a-z_][a-z0-9_]{0,63})/i', $php, $m);
        return array_values(array_unique(array_map('strtolower', $m[1])));
    }

    /**
     * Whether $table (its real name) is a table of this installation of Aktora.
     * @param list<string> $declared names without the prefix (declaredTables)
     */
    public static function isOwnTable(Database $db, string $table, array $declared): bool
    {
        $name = $db->logical($table);
        return $name !== null && preg_match('/^[a-z_][a-z0-9_]{0,63}$/', $name) === 1
            && ($name === 'migrations' || str_starts_with($name, 'wp_') || in_array($name, $declared, true));
    }

    /**
     * Real names of the tables of this installation present in the database.
     * @param list<string> $declared
     * @return list<string>
     */
    public static function ownTables(Database $db, array $declared): array
    {
        return array_values(array_filter($db->allTables(), static fn(string $t): bool => self::isOwnTable($db, $t, $declared)));
    }

    /**
     * Installations made before 0.56 named their tables without a prefix (and the plugins' tables aeg_*): they take
     * the prefix now, in one go. Only for an installation whose configuration names no prefix, and only when the
     * "migrations" table is the one of Aktora (Laravel and others have their own). Tables with the new names left by
     * an update that went back (0.55 put its own tables back beside them) are the older copy: they go. They are told
     * apart from the tables of another site installed later with the same prefix by their list of migrations, a
     * renamed copy of ours (same names, same dates); for anything else LegacyTablesConflict, and nothing changes.
     * Plugin tables (aeg_*) are taken only when a plugin of ours created them (plugins.data_tables) or for the
     * options table: an aeg_* table of another application stays where it is.
     * @return array<string,string> old name => new name
     * @throws LegacyTablesConflict
     */
    public function adoptLegacy(): array
    {
        if (!$this->db->legacyNames()) {
            return [];
        }
        $tables = $this->db->allTables();
        if (!in_array('migrations', $tables, true)) {
            return [];
        }
        $raw = $this->db->raw();
        $applied = array_column($raw->fetchAll('SELECT name FROM migrations'), 'name');
        if (!in_array('001_initial', $applied, true)) {
            return [];
        }
        $declared = self::declaredTables($this->migrationsDir);
        $ours = ['aeg_options'];
        try {
            foreach ($raw->fetchAll('SELECT data_tables FROM plugins WHERE data_tables IS NOT NULL') as $row) {
                $list = json_decode((string)$row['data_tables'], true);
                $ours = array_merge($ours, is_array($list) ? array_filter($list, 'is_string') : []);
            }
        } catch (\Throwable) {
            // before 0.54 there is no data_tables, and no aeg_* table either
        }
        $map = [];
        foreach ($tables as $t) {
            if ($t === 'migrations' || ($t !== 'search_fts' && !str_starts_with($t, 'wp_') && in_array($t, $declared, true))) {
                $map[$t] = $this->db->table($t);
            } elseif (preg_match('/^aeg_[a-z0-9_]{1,60}$/', $t) === 1 && in_array($t, $ours, true)) {
                $map[$t] = $this->db->pluginPrefix() . substr($t, 4);
            }
        }
        $taken = array_values(array_intersect($map, $tables));
        if ($taken !== [] && !$this->leftoverOfAWayBack($raw, $tables)) {
            throw new LegacyTablesConflict('Tables named ' . implode(', ', array_slice($taken, 0, 5)) . ' belong to another installation: the tables of this one keep their names.');
        }
        $sqlite = $this->db->driver() === 'sqlite';
        try {
            if ($sqlite) {
                // FTS5 keeps the name of its content table as text: the search tables are made again with the new
                // names (migration 032) and filled from the renamed search_index.
                foreach (['search_index_ai', 'search_index_ad', 'search_index_au', $this->db->table('search_index') . '_ai', $this->db->table('search_index') . '_ad', $this->db->table('search_index') . '_au'] as $trigger) {
                    $raw->exec('DROP TRIGGER IF EXISTS ' . $raw->quoteIdent($trigger));
                }
                foreach (['search_fts', $this->db->table('search_fts')] as $fts) {
                    try {
                        $raw->exec('DROP TABLE IF EXISTS ' . $raw->quoteIdent($fts));
                    } catch (\Throwable) {
                        // no FTS5 in this SQLite: there is nothing to drop
                    }
                }
            }
            $tables = $this->db->allTables();
            foreach ($map as $old => $new) {
                if (in_array($new, $tables, true)) {
                    $raw->exec('DROP TABLE ' . $raw->quoteIdent($new));
                }
            }
            if ($sqlite) {
                $prefix = $this->db->prefix();
                $raw->transaction(function (Database $raw) use ($map, $prefix): void {
                    foreach ($map as $old => $new) {
                        $raw->exec('ALTER TABLE ' . $raw->quoteIdent($old) . ' RENAME TO ' . $raw->quoteIdent($new));
                    }
                    // In SQLite index names belong to the whole file and stay with the renamed table: they take the
                    // prefix too. Otherwise the way back to 0.55, which makes its tables again with their indexes,
                    // would find the names taken and stop halfway (its database not restored).
                    foreach ($map as $new) {
                        foreach ($raw->fetchAll("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL", [$new]) as $ix) {
                            $name = (string)$ix['name'];
                            if (str_starts_with($name, $prefix) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                                continue;
                            }
                            $sql = preg_replace('/^(\s*CREATE\s+(?:UNIQUE\s+)?INDEX\s+)(?:IF\s+NOT\s+EXISTS\s+)?["`]?' . $name . '["`]?(?=\s)/i', '${1}' . $raw->quoteIdent($prefix . $name), (string)$ix['sql'], 1, $count);
                            if ($count !== 1 || !is_string($sql)) {
                                continue;
                            }
                            $raw->exec('DROP INDEX ' . $raw->quoteIdent($name));
                            $raw->exec($sql);
                        }
                    }
                });
                (require $this->migrationsDir . '/032_search_index.php')($this->db);
                try {
                    $this->db->exec("INSERT INTO {search_fts}({search_fts}) VALUES('rebuild')");
                } catch (\Throwable) {
                    // no FTS5: the search uses the older engine
                }
            } elseif ($map !== []) {
                // One statement: MySQL renames all of them or none.
                $raw->exec('RENAME TABLE ' . implode(', ', array_map(static fn(string $o, string $n): string => $raw->quoteIdent($o) . ' TO ' . $raw->quoteIdent($n), array_keys($map), $map)));
            }
        } catch (\Throwable $e) {
            // Another request did it at the same moment: fine if the tables are there now.
            if (!in_array($this->db->table('migrations'), $this->db->allTables(), true)) {
                throw $e;
            }
            return [];
        }
        return $map;
    }

    /**
     * Whether the tables with the new names are a renamed copy of ours: their list of migrations holds every row of
     * ours, with the same date (a site installed separately applied its migrations at other moments).
     * @param list<string> $tables
     */
    private function leftoverOfAWayBack(Database $raw, array $tables): bool
    {
        $copy = $this->db->table('migrations');
        if (!in_array($copy, $tables, true)) {
            return false;
        }
        $rows = static fn(string $t): array => array_map(static fn(array $r): string => $r['name'] . '|' . $r['applied_at'], $raw->fetchAll('SELECT name, applied_at FROM ' . $raw->quoteIdent($t)));
        try {
            $mine = $rows('migrations');
            return $mine !== [] && array_diff($mine, $rows($copy)) === [];
        } catch (\Throwable) {
            return false; // not a copy of ours: nothing is dropped
        }
    }

    /** @return list<string> applied migration names */
    public function migrate(): array
    {
        $this->adoptLegacy();
        $this->db->exec('CREATE TABLE IF NOT EXISTS {migrations} (name VARCHAR(191) PRIMARY KEY, applied_at VARCHAR(32) NOT NULL)');
        $applied = array_column($this->db->fetchAll('SELECT name FROM {migrations}'), 'name');
        $files = glob(rtrim($this->migrationsDir, '/') . '/*.php') ?: [];
        sort($files);
        $done = [];
        foreach ($files as $file) {
            $name = basename($file, '.php');
            if (in_array($name, $applied, true)) {
                continue;
            }
            $migration = require $file;
            if (!is_callable($migration)) {
                throw new \RuntimeException("Migration $name must return a callable");
            }
            $migration($this->db);
            $this->db->insert('migrations', ['name' => $name, 'applied_at' => $this->db->now()]);
            $done[] = $name;
        }
        return $done;
    }
}
