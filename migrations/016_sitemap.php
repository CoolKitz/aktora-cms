<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    // Operational, not content: like no_cache (014), these are not revisioned and not reachable via MCP, only
    // from the panel. settings holds indexnow_enabled/indexnow_key (schema-less, no migration needed for those).
    $columns = $db->driver() === 'mysql'
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{pages}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({pages})'), 'name'));
    $add = static function (string $column, string $definition) use ($db, $columns): void {
        if (!in_array($column, $columns, true)) {
            $db->exec("ALTER TABLE {pages} ADD COLUMN $column $definition");
        }
    };
    $add('no_sitemap', 'TINYINT NOT NULL DEFAULT 0');
    $add('sitemap_priority', 'VARCHAR(4) NULL');
    $add('sitemap_changefreq', 'VARCHAR(10) NULL');
};
