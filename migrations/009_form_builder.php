<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{forms}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({forms})'), 'name'));
    $add = static function (string $column, string $definition) use ($db, $columns): void {
        if (!in_array($column, $columns, true)) {
            $db->exec("ALTER TABLE {forms} ADD COLUMN $column $definition");
        }
    };
    // Styling and placement of a form in pages: its own CSS, the submit label, and automatic insertion
    // ('none' = only where a page writes <!--form:slug-->, 'all' = every page except the listed ones,
    // 'pages' = only the listed pages) at the top or bottom of the content.
    $add('css', "$text NULL");
    $add('submit_label', 'VARCHAR(60) NULL');
    $add('placement', "VARCHAR(10) NOT NULL DEFAULT 'none'");
    $add('position', "VARCHAR(10) NOT NULL DEFAULT 'bottom'");
    $db->exec("CREATE TABLE IF NOT EXISTS {form_pages} (
        form_id $fk NOT NULL,
        page_id $fk NOT NULL,
        PRIMARY KEY (form_id, page_id)
    )$engine");
};
