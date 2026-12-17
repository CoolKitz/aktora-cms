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

    // "Sicurezza del sito": what the browsers of visitors refused (or would have refused) because of the public
    // Content-Security-Policy, one row per directive, blocked origin (or "inline", "eval"…) and page path. No IP,
    // no user agent, no query string.
    $db->exec("CREATE TABLE IF NOT EXISTS {csp_reports} (
        id $id,
        directive VARCHAR(40) NOT NULL,
        blocked VARCHAR(191) NOT NULL,
        path VARCHAR(191) NOT NULL,
        hits INTEGER NOT NULL DEFAULT 0,
        first_seen VARCHAR(32) NOT NULL,
        last_seen VARCHAR(32) NOT NULL
    )$engine");
    $index('idx_csp_reports_key', 'CREATE UNIQUE INDEX {idx_csp_reports_key} ON {csp_reports} (directive, blocked, path)');
};
