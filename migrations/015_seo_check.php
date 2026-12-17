<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    // Content/visibility choice, not an operational setting: like meta_description, it is revisioned and
    // proposable via MCP on a published page (unlike the cache exclusion added in 014).
    foreach (['pages', 'page_revisions'] as $table) {
        $mysql = $db->driver() === 'mysql';
        $columns = $mysql
            ? array_map('strval', array_column($db->fetchAll('SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?', [$db->table($table)]), 'name'))
            : array_map('strval', array_column($db->fetchAll("PRAGMA table_info({$db->table($table)})"), 'name'));
        if (!in_array('no_index', $columns, true)) {
            // NULL on page_revisions means "this revision predates the field": applyRevision leaves it alone.
            $definition = $table === 'pages' ? 'TINYINT NOT NULL DEFAULT 0' : 'TINYINT NULL';
            $db->exec("ALTER TABLE {$db->table($table)} ADD COLUMN no_index $definition");
        }
    }
};
