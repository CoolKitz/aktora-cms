<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $id = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $index = static function (string $name, string $sql) use ($db, $mysql): void {
        $exists = $mysql
            ? (int)$db->value('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name = ? AND table_name LIKE ?', [$db->table($name), str_replace('_', '\\_', $db->prefix()) . '%']) > 0
            : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = ?", [$db->table($name)]) > 0;
        if (!$exists) {
            $db->exec($sql);
        }
    };

    // "Link rotti": every distinct link found in the published pages and fragments, with the result of its last
    // check. state: pending (in the current run), ok, broken, warning (could not be verified: 401/403/429…).
    // url_hash keeps the unique index short (URLs can be long). ignored and notified survive the next runs.
    $db->exec("CREATE TABLE IF NOT EXISTS {link_checks} (
        id $id,
        url_hash VARCHAR(64) NOT NULL,
        url TEXT NOT NULL,
        external TINYINT NOT NULL DEFAULT 0,
        state VARCHAR(10) NOT NULL DEFAULT 'pending',
        detail VARCHAR(191) NULL,
        checked_at VARCHAR(32) NULL,
        broken_since VARCHAR(32) NULL,
        ignored TINYINT NOT NULL DEFAULT 0,
        notified TINYINT NOT NULL DEFAULT 0
    )$engine");
    $index('idx_link_checks_hash', 'CREATE UNIQUE INDEX {idx_link_checks_hash} ON {link_checks} (url_hash)');
    $index('idx_link_checks_state', 'CREATE INDEX {idx_link_checks_state} ON {link_checks} (state)');
    // Where each link is: a page or a fragment (rebuilt at the start of every run).
    $db->exec("CREATE TABLE IF NOT EXISTS {link_sources} (
        id $id,
        link_id INTEGER NOT NULL,
        source_type VARCHAR(10) NOT NULL,
        source_id INTEGER NOT NULL
    )$engine");
    $index('idx_link_sources_link', 'CREATE INDEX {idx_link_sources_link} ON {link_sources} (link_id)');
};
