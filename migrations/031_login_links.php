<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    // Sign-in links by email: only keyed hashes of the link, of the code and of the browser that asked are kept;
    // a row is deleted when used, when it expires, and with the credentials or the address it was sent to.
    $db->exec("CREATE TABLE IF NOT EXISTS {login_links} (
        token_hash VARCHAR(64) NOT NULL PRIMARY KEY,
        user_id $fk NOT NULL,
        browser_hash VARCHAR(64) NOT NULL,
        code_hash VARCHAR(64) NOT NULL,
        attempts INT NOT NULL DEFAULT 0,
        created_at VARCHAR(32) NOT NULL,
        expires_at VARCHAR(32) NOT NULL
    )$engine");
    foreach (['idx_login_links_user' => 'user_id', 'idx_login_links_browser' => 'browser_hash'] as $name => $column) {
        $exists = $mysql
            ? (int)$db->value("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = '{login_links}' AND index_name = ?", [$db->table($name)]) > 0
            : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = ?", [$db->table($name)]) > 0;
        if (!$exists) {
            $db->exec("CREATE INDEX {$db->table($name)} ON {login_links} ($column)");
        }
    }
};
