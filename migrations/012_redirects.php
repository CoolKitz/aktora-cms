<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $id = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    // source: normalized old address ("/old-page", "/?p=123"); match_type 'exact' or 'prefix' (the source and
    // everything below it). target_type: 'page' (target_page_id, follows slug changes), 'path' (internal),
    // 'url' (external https, confirmed explicitly) or 'gone' (410). append_rest: for prefix rules, the part of the
    // address after the source is appended to the destination (/blog/x → /news/x).
    $db->exec("CREATE TABLE IF NOT EXISTS {redirects} (
        id $id,
        source VARCHAR(191) NOT NULL,
        match_type VARCHAR(10) NOT NULL DEFAULT 'exact',
        target_type VARCHAR(10) NOT NULL,
        target_page_id $fk NULL,
        target VARCHAR(1000) NULL,
        code SMALLINT NOT NULL DEFAULT 301,
        append_rest TINYINT NOT NULL DEFAULT 0,
        hits INTEGER NOT NULL DEFAULT 0,
        last_hit_at VARCHAR(32) NULL,
        origin VARCHAR(20) NOT NULL DEFAULT 'manual',
        note VARCHAR(255) NULL,
        user_id $fk NULL,
        created_at VARCHAR(32) NOT NULL,
        updated_at VARCHAR(32) NOT NULL
    )$engine");
    // Addresses that ended in a 404 (no IPs), to turn the frequent ones into redirects.
    $db->exec("CREATE TABLE IF NOT EXISTS {not_found} (
        id $id,
        path VARCHAR(191) NOT NULL,
        hits INTEGER NOT NULL DEFAULT 1,
        referrer VARCHAR(191) NULL,
        first_seen VARCHAR(32) NOT NULL,
        last_seen VARCHAR(32) NOT NULL
    )$engine");

    $index = static function (string $name, string $table, string $cols, bool $unique) use ($db, $mysql): void {
        $exists = $mysql
            ? (int)$db->value('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?', [$db->table($table), $db->table($name)]) > 0
            : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = ?", [$db->table($name)]) > 0;
        if (!$exists) {
            $db->exec('CREATE ' . ($unique ? 'UNIQUE ' : '') . "INDEX {$db->table($name)} ON {$db->table($table)} ($cols)");
        }
    };
    $index('idx_redirects_source', 'redirects', 'source, match_type', true);
    $index('idx_redirects_page', 'redirects', 'target_page_id', false);
    $index('idx_not_found_path', 'not_found', 'path', true);
};
