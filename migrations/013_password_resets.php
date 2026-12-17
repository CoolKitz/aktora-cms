<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    // "Forgotten password" links: only the SHA-256 of the token is stored; single use, short-lived.
    $db->exec("CREATE TABLE IF NOT EXISTS {password_resets} (
        token_hash VARCHAR(64) NOT NULL PRIMARY KEY,
        user_id $fk NOT NULL,
        requested_by VARCHAR(20) NOT NULL DEFAULT 'self',
        created_at VARCHAR(32) NOT NULL,
        expires_at VARCHAR(32) NOT NULL,
        used_at VARCHAR(32) NULL
    )$engine");
    $exists = $mysql
        ? (int)$db->value("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = '{password_resets}' AND index_name = '{idx_password_resets_user}'") > 0
        : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = '{idx_password_resets_user}'") > 0;
    if (!$exists) {
        $db->exec('CREATE INDEX {idx_password_resets_user} ON {password_resets} (user_id)');
    }
};
