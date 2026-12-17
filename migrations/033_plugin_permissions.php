<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $text = $mysql ? 'LONGTEXT' : 'TEXT';
    // Re-runnable: on MySQL each DDL statement commits on its own, so a run that stopped halfway must be resumable.
    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{plugins}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({plugins})'), 'name'));
    $add = static function (string $column, string $definition) use ($db, $columns): void {
        if (!in_array($column, $columns, true)) {
            $db->exec("ALTER TABLE {plugins} ADD COLUMN $column $definition");
        }
    };
    // granted: JSON {"permissions":[…],"hosts":[…]} approved by an administrator (NULL: never approved).
    $add('granted', "$text NULL");
    // denied: JSON of what the plugin tried to do without permission, shown in the panel until approved.
    $add('denied', "$text NULL");
    // review: permissions granted automatically (plugins active before this version) that an administrator should check.
    $add('review', 'TINYINT NOT NULL DEFAULT 0');
    // changed: plugin files changed after the scan while the plugin was active.
    $add('changed', 'TINYINT NOT NULL DEFAULT 0');
    // Plugins already active keep working: their permissions are taken from a fresh scan on first use (PluginManager).
    $db->exec('UPDATE {plugins} SET review = 1 WHERE enabled = 1 AND granted IS NULL');
};
