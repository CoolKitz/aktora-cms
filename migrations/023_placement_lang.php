<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    // "Multilingua": a fragment or form inserted "in tutto il sito" can be limited to the pages of one language
    // ('' = every language). Pages are compared by their base language code ("en-GB" counts as "en").
    foreach (['snippets', 'forms'] as $table) {
        $columns = $mysql
            ? array_map('strval', array_column($db->fetchAll('SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?', [$db->table($table)]), 'name'))
            : array_map('strval', array_column($db->fetchAll('PRAGMA table_info(' . $db->table($table) . ')'), 'name'));
        if (!in_array('placement_lang', $columns, true)) {
            $db->exec("ALTER TABLE {$db->table($table)} ADD COLUMN placement_lang VARCHAR(10) NOT NULL DEFAULT ''");
        }
    }
};
