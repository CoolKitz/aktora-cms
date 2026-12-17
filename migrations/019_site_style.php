<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $id = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $long = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    // "Stile del sito": every save is a new row (JSON: colours, font files, text levels, base style switch, global
    // CSS and JS). The newest row is the style in use; older ones are the history that can be restored.
    $db->exec("CREATE TABLE IF NOT EXISTS {site_styles} (
        id $id,
        data $long NOT NULL,
        user_id $fk NULL,
        note VARCHAR(255) NULL,
        created_at VARCHAR(32) NOT NULL
    )$engine");

    // Operational, like no_cache: a page that brings its own complete design can leave the site style out.
    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{pages}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({pages})'), 'name'));
    if (!in_array('no_site_style', $columns, true)) {
        $db->exec('ALTER TABLE {pages} ADD COLUMN no_site_style TINYINT NOT NULL DEFAULT 0');
    }
};
