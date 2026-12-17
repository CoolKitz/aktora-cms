<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $text = $mysql ? 'LONGTEXT' : 'TEXT';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    $db->exec("CREATE TABLE {plugins} (
        slug VARCHAR(100) NOT NULL PRIMARY KEY,
        name VARCHAR(200) NOT NULL,
        version VARCHAR(50) NULL,
        enabled TINYINT NOT NULL DEFAULT 0,
        scan $text NULL,
        scan_hash VARCHAR(64) NULL,
        acknowledged TINYINT NOT NULL DEFAULT 0,
        updated_at VARCHAR(32) NOT NULL
    )$engine");

    // The options store of the plugin shim was created here as wp_options until 0.54: since then it is the plugin options table
    // ({wp_options}, aeg_options in 0.54–0.55), created by 036 (a wp_options here would clash with a WordPress sharing the database).
};
