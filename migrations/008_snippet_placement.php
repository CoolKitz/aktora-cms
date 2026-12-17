<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{snippets}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({snippets})'), 'name'));
    // Automatic insertion: 'none' (only where a page writes the marker), 'all' (every page except the listed
    // ones) or 'pages' (only the listed pages); at the top or bottom of the body.
    if (!in_array('placement', $columns, true)) {
        $db->exec("ALTER TABLE {snippets} ADD COLUMN placement VARCHAR(10) NOT NULL DEFAULT 'none'");
    }
    if (!in_array('position', $columns, true)) {
        $db->exec("ALTER TABLE {snippets} ADD COLUMN position VARCHAR(10) NOT NULL DEFAULT 'top'");
    }
    $db->exec("CREATE TABLE IF NOT EXISTS {snippet_pages} (
        snippet_id $fk NOT NULL,
        page_id $fk NOT NULL,
        PRIMARY KEY (snippet_id, page_id)
    )$engine");
};
