<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

use Aktora\Core\Database;

/**
 * Minimal $wpdb. Every statement is checked so that only tables with the plugin prefix ("aktora_wp_", the prefix of
 * Aktora followed by "wp_") can be referenced: Aktora' own tables (aktora_users, aktora_pages…) and those of other
 * applications sharing the database (a real WordPress uses "wp_") are therefore unreachable from plugin SQL.
 * Plugin SQL runs on Database::raw(): "{name}" in it stays text, never a table of Aktora.
 */
final class Wpdb
{
    /** Names a plugin may never create or use after the prefix: WordPress keeps accounts there, Aktora does not. */
    private const RESERVED = ['users', 'usermeta'];

    public string $prefix = '';
    public string $base_prefix = '';
    public string $options = '';
    public string $last_error = '';
    public string $last_query = '';
    public int $insert_id = 0;
    public int $num_rows = 0;
    public int $rows_affected = 0;

    private const DENIED = '/^\s*(DROP\s+DATABASE|GRANT|REVOKE|SET\s+GLOBAL|LOAD\s+DATA|CREATE\s+(USER|FUNCTION|PROCEDURE|TRIGGER|EVENT)|ALTER\s+(USER|DATABASE)|SHOW\s+GRANTS|ATTACH|DETACH|PRAGMA|VACUUM)\b/i';

    /**
     * Kept static on purpose: plugin code can see this object ($GLOBALS['wpdb']) and an (array) cast or
     * var_export() exposes instance properties, never static ones.
     */
    private static ?Database $conn = null;
    /** Prefix of the tables of sandboxed plugins, and the real name of the table "plugins" of Aktora. */
    private static string $pre = '';
    private static string $pluginsTable = '';

    public function __construct(Database $db)
    {
        self::$conn = $db->raw();
        self::$pre = $db->pluginPrefix();
        self::$pluginsTable = $db->table('plugins');
        $this->prefix = $this->base_prefix = self::$pre;
        $this->options = self::$pre . 'options';
    }

    /**
     * Names a plugin may never create or use (real names).
     * @return list<string>
     */
    private static function reserved(): array
    {
        return array_map(static fn(string $n): string => self::$pre . $n, self::RESERVED);
    }

    private static function db(): Database
    {
        return self::$conn ?? throw new \LogicException('wpdb not initialised');
    }

    public function prepare(string $query, mixed ...$args): string
    {
        if ($args !== [] && is_array($args[0]) && count($args) === 1) {
            $args = array_values($args[0]);
        }
        $query = str_replace(["'%s'", '"%s"', "'%d'", '"%d"'], ['%s', '%s', '%d', '%d'], $query);
        $i = 0;
        $out = preg_replace_callback('/%(%|[dfsi])/', function (array $m) use (&$i, $args): string {
            if ($m[1] === '%') {
                return '%';
            }
            $v = $args[$i++] ?? null;
            return match ($m[1]) {
                'd' => (string)(int)$v,
                'f' => (string)(float)$v,
                'i' => '`' . preg_replace('/[^A-Za-z0-9_]/', '', (string)$v) . '`',
                default => $this->quote((string)$v),
            };
        }, $query);
        return $out ?? $query;
    }

    public function query(string $query): int|bool
    {
        $this->last_error = '';
        $this->last_query = $query;
        $ddl = self::ddl($query);
        if (!$this->allowed($query) || $ddl === false) {
            $this->last_error = (\Aktora\Core\Brand::NAME . ': query rejected (only ') . self::$pre . '* tables are accessible)';
            return false;
        }
        try {
            $created = $ddl !== null && $ddl['create'] && !self::tableExists($ddl['table']);
            $stmt = self::db()->run($query);
            if ($created) {
                self::recordTable($ddl['table']);
            } elseif ($ddl !== null && $ddl['drop'] !== []) {
                self::unrecordTables($ddl['drop']);
            }
            $this->rows_affected = $stmt->rowCount();
            if (preg_match('/^\s*INSERT|^\s*REPLACE/i', $query) === 1) {
                $this->insert_id = (int)self::db()->pdo()->lastInsertId();
            }
            return $this->rows_affected;
        } catch (\Throwable $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }

    /** @return list<object|array<array-key,mixed>>|null */
    public function get_results(string $query, string $output = 'OBJECT'): ?array
    {
        $this->last_error = '';
        $this->last_query = $query;
        if (!$this->allowed($query)) {
            $this->last_error = (\Aktora\Core\Brand::NAME . ': query rejected');
            return null;
        }
        try {
            $rows = self::db()->fetchAll($query);
        } catch (\Throwable $e) {
            $this->last_error = $e->getMessage();
            return null;
        }
        $this->num_rows = count($rows);
        if ($output === 'ARRAY_A') {
            return $rows;
        }
        if ($output === 'ARRAY_N') {
            return array_map('array_values', $rows);
        }
        return array_map(fn($r) => (object)$r, $rows);
    }

    /** @return object|array<array-key,mixed>|null */
    public function get_row(string $query, string $output = 'OBJECT', int $y = 0): object|array|null
    {
        $rows = $this->get_results($query, $output);
        return $rows[$y] ?? null;
    }

    public function get_var(string $query, int $x = 0, int $y = 0): mixed
    {
        $rows = $this->get_results($query, 'ARRAY_N');
        return $rows[$y][$x] ?? null;
    }

    /** @return list<mixed> */
    public function get_col(string $query, int $x = 0): array
    {
        $rows = $this->get_results($query, 'ARRAY_N') ?? [];
        return array_map(fn($r) => $r[$x] ?? null, $rows);
    }

    /** @param array<string,mixed> $data */
    public function insert(string $table, array $data, mixed $format = null): int|false
    {
        if (!$this->tableAllowed($table) || $data === []) {
            $this->last_error = (\Aktora\Core\Brand::NAME . ': table not allowed');
            return false;
        }
        $cols = array_map(fn($c) => self::db()->quoteIdent((string)$c), array_keys($data));
        $sql = 'INSERT INTO ' . self::db()->quoteIdent($table) . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($data), '?')) . ')';
        try {
            self::db()->run($sql, array_values(array_map([self::class, 'scalar'], $data)));
            $this->insert_id = (int)self::db()->pdo()->lastInsertId();
            return 1;
        } catch (\Throwable $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }

    /** @param array<string,mixed> $data */
    public function replace(string $table, array $data, mixed $format = null): int|false
    {
        return $this->insert($table, $data, $format);
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $where
     */
    public function update(string $table, array $data, array $where, mixed $format = null, mixed $whereFormat = null): int|false
    {
        if (!$this->tableAllowed($table) || $data === [] || $where === []) {
            $this->last_error = (\Aktora\Core\Brand::NAME . ': table not allowed');
            return false;
        }
        try {
            return self::db()->update($table, array_map([self::class, 'scalar'], $data), array_map([self::class, 'scalar'], $where));
        } catch (\Throwable $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }

    /** @param array<string,mixed> $where */
    public function delete(string $table, array $where, mixed $whereFormat = null): int|false
    {
        if (!$this->tableAllowed($table) || $where === []) {
            $this->last_error = (\Aktora\Core\Brand::NAME . ': table not allowed');
            return false;
        }
        try {
            return self::db()->delete($table, array_map([self::class, 'scalar'], $where));
        } catch (\Throwable $e) {
            $this->last_error = $e->getMessage();
            return false;
        }
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    public function get_charset_collate(): string
    {
        return self::db()->driver() === 'mysql' ? 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' : '';
    }

    public function get_table_name(string $name): string
    {
        return $this->prefix . $name;
    }

    /** Minimal dbDelta(): runs CREATE TABLE statements for plugin tables, ignoring existing ones. */
    public function dbDelta(string $sql): void
    {
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $stmt, $m) !== 1) {
                continue;
            }
            if (!$this->tableAllowed($m[1]) || self::ddl($stmt) === false || !$this->allowed($stmt)) {
                continue;
            }
            $stmt = preg_replace('/^CREATE\s+TABLE\s+(?!IF)/i', 'CREATE TABLE IF NOT EXISTS ', $stmt) ?? $stmt;
            if (self::db()->driver() === 'sqlite') {
                $stmt = self::toSqlite($stmt);
            }
            try {
                $created = !self::tableExists($m[1]);
                self::db()->exec($stmt);
                if ($created) {
                    self::recordTable($m[1]);
                }
            } catch (\Throwable $e) {
                $this->last_error = $e->getMessage();
            }
        }
    }

    /**
     * Only tables with the plugin prefix may be referenced. String literals are removed first; then any comment,
     * double-quoted identifier, multi-statement, file/dynamic-SQL keyword, schema-qualified name or identifier
     * naming a non-plugin table rejects the statement.
     */
    public function allowed(string $sql): bool
    {
        if (!self::permitted()) {
            return false;
        }
        if (preg_match(self::DENIED, $sql) === 1 || str_contains($sql, "\0") || strlen($sql) > 1_000_000) {
            return false;
        }
        $stripped = preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/s", "''", $sql);
        if ($stripped === null || str_contains($stripped, "'")) {
            return false;
        }
        if (preg_match('/"|--|#|\/\*|;\s*\S|\\\\/', $stripped) === 1) {
            return false;
        }
        if (preg_match('/\b(LOAD_FILE|OUTFILE|DUMPFILE|PREPARE|EXECUTE|HANDLER|ATTACH|PRAGMA|LOAD_EXTENSION|INFORMATION_SCHEMA|PERFORMANCE_SCHEMA|SQLITE_MASTER|SQLITE_SCHEMA|SQLITE_TEMP_MASTER|SLEEP|BENCHMARK|GET_LOCK|INTO\s+@)\b/i', $stripped) === 1) {
            return false;
        }
        if (preg_match('/`[^`]*[^A-Za-z0-9_`][^`]*`/', $stripped) === 1) {
            return false;
        }
        $core = self::coreTables();
        $schemas = self::schemas();
        preg_match_all('/`?([A-Za-z_][A-Za-z0-9_$]*)`?(\s*\.\s*`?[A-Za-z_][A-Za-z0-9_$]*`?)?/', $stripped, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $ident = strtolower($match[1]);
            if (($match[2] ?? '') !== '' && !str_starts_with($ident, self::$pre)) {
                // alias.column is fine; schema.table never is (it would reach any table of any visible database,
                // past the name checks below), so a qualifier naming a database is refused even as an alias.
                if (in_array($ident, $core, true) || in_array($ident, $schemas, true)) {
                    return false;
                }
            }
            if (in_array($ident, $core, true)) {
                return false;
            }
        }
        return true;
    }

    /** @return list<string> lower-case names of the databases this connection can name (schema.table) */
    private static function schemas(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $db = self::db();
        $names = $db->driver() === 'sqlite'
            ? array_column($db->fetchAll('PRAGMA database_list'), 'name')
            : array_map(fn($r) => (string)array_values($r)[0], $db->fetchAll('SHOW DATABASES'));
        $names = array_map(static fn($n): string => strtolower((string)$n), $names);
        return $cache = array_values(array_unique(array_merge($names, ['main', 'temp', 'information_schema', 'mysql', 'performance_schema', 'sys'])));
    }

    /** @return list<string> lower-case names of every non-plugin table */
    private static function coreTables(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $db = self::db();
        $names = $db->driver() === 'sqlite'
            ? array_column($db->fetchAll("SELECT name FROM sqlite_master WHERE type IN ('table','view')"), 'name')
            : array_map(fn($r) => (string)array_values($r)[0], $db->fetchAll('SHOW TABLES'));
        $core = [];
        foreach ($names as $name) {
            $name = strtolower((string)$name);
            if (!str_starts_with($name, self::$pre) || in_array($name, self::reserved(), true)) {
                $core[] = $name;
            }
        }
        return $cache = array_values(array_unique(array_merge($core, ['users', 'pages', 'page_revisions', 'media', 'settings', 'audit_log', 'rate_limits', 'forms', 'form_submissions', 'plugins', 'migrations', 'wp_users', 'wp_usermeta', 'wp_options', 'wp_posts'], self::reserved())));
    }

    /** Plugins reach the database only with the "database" permission. */
    private static function permitted(): bool
    {
        return Runtime::instance()?->permits(Permissions::DATABASE) ?? false;
    }

    private function tableAllowed(string $table): bool
    {
        return self::permitted() && self::validName($table);
    }

    private static function validName(string $table): bool
    {
        return self::$pre !== '' && str_starts_with($table, self::$pre) && preg_match('/^[a-z0-9_]{1,60}$/', substr($table, strlen(self::$pre))) === 1
            && !in_array($table, self::reserved(), true);
    }

    /**
     * Statements that create, change or drop tables name only plugin tables (lower case, as the backups and the
     * ownership records expect). Returns null for any other statement, false when it is refused.
     * @return array{create:bool, table:string, drop:list<string>}|false|null
     */
    private static function ddl(string $sql): array|false|null
    {
        $sql = ltrim($sql);
        if (preg_match('/^(RENAME|TRUNCATE)\b/i', $sql) === 1) {
            return preg_match('/^TRUNCATE\s+(?:TABLE\s+)?`?([A-Za-z0-9_]+)`?\s*;?\s*$/i', $sql, $m) === 1 && self::validName($m[1])
                ? ['create' => false, 'table' => $m[1], 'drop' => []] : false;
        }
        if (preg_match('/^CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $sql, $m) === 1) {
            return self::validName($m[1]) && preg_match('/\bSELECT\b/i', $sql) !== 1 ? ['create' => stripos(substr($sql, 0, 20), 'TEMPORARY') === false, 'table' => $m[1], 'drop' => []] : false;
        }
        if (preg_match('/^CREATE\s+(?:UNIQUE\s+|FULLTEXT\s+)?INDEX\s+`?[A-Za-z0-9_]+`?\s+ON\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m) === 1) {
            return self::validName($m[1]) ? ['create' => false, 'table' => $m[1], 'drop' => []] : false;
        }
        if (preg_match('/^ALTER\s+TABLE\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m) === 1) {
            return self::validName($m[1]) && preg_match('/\bRENAME\b(?!\s+(COLUMN|INDEX|KEY)\b)/i', $sql) !== 1 ? ['create' => false, 'table' => $m[1], 'drop' => []] : false;
        }
        if (preg_match('/^DROP\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+EXISTS\s+)?(.+?)\s*;?\s*$/is', $sql, $m) === 1) {
            $names = array_map(static fn(string $n): string => trim($n, " \t\n`"), explode(',', $m[1]));
            foreach ($names as $name) {
                if (!self::validName($name)) {
                    return false;
                }
            }
            return ['create' => false, 'table' => $names[0], 'drop' => $names];
        }
        if (preg_match('/^(CREATE|ALTER|DROP)\b/i', $sql) === 1) {
            return false; // views, triggers, other schema objects
        }
        return null;
    }

    private static function tableExists(string $table): bool
    {
        $db = self::db();
        return $db->driver() === 'sqlite'
            ? $db->value("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]) !== null
            : $db->value('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]) !== null;
    }

    /** Remembers which plugin created a table (in "plugins", out of reach of plugin SQL), to drop it with the plugin. */
    private static function recordTable(string $table): void
    {
        $slug = Runtime::instance()?->currentPlugin;
        if ($slug === null) {
            return;
        }
        $db = self::db();
        $plugins = $db->quoteIdent(self::$pluginsTable);
        foreach ($db->fetchAll("SELECT slug, data_tables FROM $plugins WHERE data_tables IS NOT NULL") as $row) {
            if (in_array($table, PluginManager::dataTables($row['data_tables'], self::$pre), true)) {
                return; // created again after a drop by another plugin: the first owner keeps it
            }
        }
        $current = PluginManager::dataTables($db->value("SELECT data_tables FROM $plugins WHERE slug = ?", [$slug]), self::$pre);
        $current[] = $table;
        $db->run("UPDATE $plugins SET data_tables = ? WHERE slug = ?", [json_encode(array_values(array_unique($current))), $slug]);
    }

    /** @param list<string> $tables */
    private static function unrecordTables(array $tables): void
    {
        $db = self::db();
        $plugins = $db->quoteIdent(self::$pluginsTable);
        foreach ($db->fetchAll("SELECT slug, data_tables FROM $plugins WHERE data_tables IS NOT NULL") as $row) {
            $owned = PluginManager::dataTables($row['data_tables'], self::$pre);
            $left = array_values(array_diff($owned, $tables));
            if ($left !== $owned) {
                $db->run("UPDATE $plugins SET data_tables = ? WHERE slug = ?", [$left === [] ? null : json_encode($left), $row['slug']]);
            }
        }
    }

    private function quote(string $v): string
    {
        return self::db()->pdo()->quote($v);
    }

    public static function scalar(mixed $v): mixed
    {
        return is_scalar($v) || $v === null ? $v : json_encode($v);
    }

    private static function toSqlite(string $stmt): string
    {
        // The auto_increment column becomes SQLite's rowid alias; the table's own PRIMARY KEY clause then goes.
        $auto = '/\b(big)?int(\(\d+\))?(\s+unsigned)?\s+not\s+null\s+auto_increment/i';
        if (preg_match($auto, $stmt) === 1) {
            $stmt = preg_replace($auto, 'INTEGER PRIMARY KEY AUTOINCREMENT', $stmt, 1) ?? $stmt;
            $stmt = preg_replace('/,\s*PRIMARY\s+KEY\s*\(\s*`?\w+`?\s*\)/i', '', $stmt) ?? $stmt;
        }
        $stmt = preg_replace('/\bauto_increment\b/i', '', $stmt) ?? $stmt;
        $stmt = preg_replace('/,\s*(UNIQUE\s+)?KEY\s+`?\w+`?\s*\([^)]*\)/i', '', $stmt) ?? $stmt;
        $stmt = preg_replace('/\)\s*(ENGINE|DEFAULT\s+CHARACTER\s+SET|DEFAULT\s+CHARSET)[^;]*$/i', ')', $stmt) ?? $stmt;
        $stmt = preg_replace('/\b(tiny|small|medium|long)?(int|text)(\(\d+\))?/i', '$2', $stmt) ?? $stmt;
        $stmt = preg_replace('/\bdatetime\b|\btimestamp\b/i', 'TEXT', $stmt) ?? $stmt;
        return $stmt;
    }
}
