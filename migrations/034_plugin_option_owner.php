<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $tables = $mysql
        ? array_map(static fn(array $r): string => (string)array_values($r)[0], $db->fetchAll('SHOW TABLES'))
        : array_map('strval', array_column($db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"), 'name'));
    // New installations have no wp_options (036 creates the plugin options table with this column); one belonging to a WordPress
    // sharing the database is never changed.
    if (!in_array('wp_options', $tables, true) || in_array('wp_posts', $tables, true) || in_array('wp_users', $tables, true)) {
        return;
    }
    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'wp_options'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info(wp_options)'), 'name'));
    // The sandboxed plugin an option belongs to: other plugins need the "database" permission to touch it.
    // Options saved before this version have none and go to the first plugin that uses them.
    if (!in_array('plugin', $columns, true)) {
        $db->exec('ALTER TABLE wp_options ADD COLUMN plugin VARCHAR(100) NULL');
    }
};
