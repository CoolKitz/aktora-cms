<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';

    $columnsOf = static fn(string $table): array => $mysql
        ? array_map('strval', array_column($db->fetchAll('SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?', [$db->table($table)]), 'name'))
        : array_map('strval', array_column($db->fetchAll("PRAGMA table_info({$db->table($table)})"), 'name'));
    // Sharing (Open Graph / Twitter) and structured data of a page; revisions carry them too, so that
    // proposals, restores and comparisons cover them. NULL in a revision = not part of that revision.
    foreach (['pages', 'page_revisions'] as $table) {
        $existing = $columnsOf($table);
        $add = static function (string $column, string $definition) use ($db, $table, $existing): void {
            if (!in_array($column, $existing, true)) {
                $db->exec("ALTER TABLE {$db->table($table)} ADD COLUMN $column $definition");
            }
        };
        $add('og_title', 'VARCHAR(255) NULL');
        $add('og_description', 'VARCHAR(500) NULL');
        $add('og_image_id', "$fk NULL");
        $add('og_type', 'VARCHAR(10) NULL');
        $add('jsonld', "$text NULL");
    }
};
