<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

/*
 * The tables of sandboxed plugins move from wp_* to the plugin prefix (aeg_* until 0.55, {prefix}wp_* since 0.56): with wp_* a plugin could reach the tables of a WordPress
 * sharing the MySQL database, and backups saved them as tables of Aktora.
 * Run again after a backup from an older version is restored, or after an update that went back: it must not
 * fail when there is nothing left to move.
 */
return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $list = static fn(): array => $mysql
        ? array_map(static fn(array $r): string => (string)array_values($r)[0], $db->fetchAll('SHOW TABLES'))
        : array_map('strval', array_column($db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"), 'name'));
    $columns = static fn(string $table): array => $mysql
        ? array_map('strval', array_column($db->fetchAll('SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?', [$table]), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info(' . $db->quoteIdent($table) . ')'), 'name'));

    // The tables each plugin created (JSON list): deleting a plugin can then drop them too.
    if (!in_array('data_tables', $columns($db->table('plugins')), true)) {
        $db->exec('ALTER TABLE {plugins} ADD COLUMN data_tables TEXT NULL');
    }

    $tables = $list();
    $legacy = array_values(array_filter($tables, static fn(string $t): bool => preg_match('/^wp_[a-z0-9_]{1,60}$/', $t) === 1));
    // A real WordPress in the same database: its wp_* tables are not ours to move.
    $wordpress = in_array('wp_users', $tables, true) || in_array('wp_posts', $tables, true);
    if (!$wordpress) {
        foreach ($legacy as $old) {
            $new = $db->pluginPrefix() . substr($old, 3);
            if (in_array($new, $tables, true)) {
                // Left by an update that went back: the wp_* copy is the current one.
                $db->exec('DROP TABLE ' . $db->quoteIdent($new));
            }
            $db->exec('ALTER TABLE ' . $db->quoteIdent($old) . ' RENAME TO ' . $db->quoteIdent($new));
        }
    }

    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $id = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $text = $mysql ? 'LONGTEXT' : 'TEXT';
    // WordPress-compatible options store used by the plugin shim; "plugin" is the sandboxed plugin that owns it.
    $db->exec("CREATE TABLE IF NOT EXISTS {wp_options} (
        option_id $id,
        option_name VARCHAR(191) NOT NULL UNIQUE,
        option_value $text NOT NULL,
        autoload VARCHAR(20) NOT NULL DEFAULT 'yes',
        plugin VARCHAR(100) NULL
    )$engine");

    if ($wordpress) {
        // Options our plugins saved in a wp_options shared with WordPress (the ones with an owner) come along;
        // the table and every other wp_* table stay where they are.
        if (in_array('wp_options', $tables, true) && in_array('plugin', $columns('wp_options'), true)) {
            $db->exec("INSERT INTO {wp_options} (option_name, option_value, autoload, plugin)
                SELECT option_name, option_value, autoload, plugin FROM wp_options
                WHERE plugin IS NOT NULL AND option_name NOT IN (SELECT option_name FROM {wp_options})");
        }
        $core = ['wp_commentmeta', 'wp_comments', 'wp_links', 'wp_options', 'wp_postmeta', 'wp_posts', 'wp_term_relationships',
            'wp_term_taxonomy', 'wp_termmeta', 'wp_terms', 'wp_usermeta', 'wp_users'];
        $left = array_values(array_diff($legacy, $core));
        if ($left !== []) {
            $key = $mysql ? '`key`' : '"key"';
            $db->run("DELETE FROM {settings} WHERE $key = 'sandbox_legacy_tables'");
            $db->run("INSERT INTO {settings} ($key, value) VALUES ('sandbox_legacy_tables', ?)", [json_encode(array_slice($left, 0, 100))]);
        }
    }
};
