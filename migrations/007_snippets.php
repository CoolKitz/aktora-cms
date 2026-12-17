<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $id = $mysql ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $text = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    // Reusable fragments (header, footer, nav…) that pages include with <!--snippet:key-->, so a block shared by
    // several pages is edited once instead of duplicated everywhere (Aktora has no themes/templates).
    $db->exec("CREATE TABLE IF NOT EXISTS {snippets} (
        id $id,
        name VARCHAR(100) NOT NULL,
        snippet_key VARCHAR(60) NOT NULL UNIQUE,
        html $text NULL,
        css $text NULL,
        js $text NULL,
        author_id $fk NULL,
        created_at VARCHAR(32) NOT NULL,
        updated_at VARCHAR(32) NOT NULL
    )$engine");

    $db->exec("CREATE TABLE IF NOT EXISTS {snippet_revisions} (
        id $id,
        snippet_id $fk NOT NULL,
        name VARCHAR(100) NOT NULL,
        html $text NULL,
        css $text NULL,
        js $text NULL,
        user_id $fk NULL,
        created_at VARCHAR(32) NOT NULL,
        pending TINYINT NOT NULL DEFAULT 0,
        source VARCHAR(20) NULL
    )$engine");

    $hasIndex = $mysql
        ? (int)$db->value("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = '{snippet_revisions}' AND index_name = '{idx_snippet_revisions_snippet}'") > 0
        : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = '{idx_snippet_revisions_snippet}'") > 0;
    if (!$hasIndex) {
        $db->exec('CREATE INDEX {idx_snippet_revisions_snippet} ON {snippet_revisions} (snippet_id)');
    }
};
