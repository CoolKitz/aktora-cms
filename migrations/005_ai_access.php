<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $id = $mysql ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    // Personal access tokens for the MCP endpoint. Only the SHA-256 of the token is stored.
    $db->exec("CREATE TABLE IF NOT EXISTS {api_tokens} (
        id $id,
        user_id $fk NOT NULL,
        name VARCHAR(100) NOT NULL,
        token_hash VARCHAR(64) NOT NULL UNIQUE,
        token_hint VARCHAR(20) NOT NULL,
        scopes VARCHAR(255) NOT NULL,
        expires_at VARCHAR(32) NULL,
        last_used_at VARCHAR(32) NULL,
        last_used_ip VARCHAR(45) NULL,
        revoked_at VARCHAR(32) NULL,
        created_at VARCHAR(32) NOT NULL
    )$engine");
    // Re-runnable: on MySQL each DDL statement commits on its own, so a run that stopped halfway must be resumable.
    $hasIndex = $mysql
        ? (int)$db->value("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = '{api_tokens}' AND index_name = '{idx_api_tokens_user}'") > 0
        : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = '{idx_api_tokens_user}'") > 0;
    if (!$hasIndex) {
        $db->exec('CREATE INDEX {idx_api_tokens_user} ON {api_tokens} (user_id)');
    }
    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{page_revisions}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({page_revisions})'), 'name'));
    $add = static function (string $column, string $definition) use ($db, $columns): void {
        if (!in_array($column, $columns, true)) {
            $db->exec("ALTER TABLE {page_revisions} ADD COLUMN $column $definition");
        }
    };

    // A pending revision is a change proposed through the MCP endpoint for a published page: it stays out of the
    // live site until someone applies it.
    $add('pending', 'TINYINT NOT NULL DEFAULT 0');
    $add('source', 'VARCHAR(20) NULL');
    // NULL on revisions saved before this migration: applying them leaves the page's meta tags untouched.
    $add('meta_title', 'VARCHAR(255) NULL');
    $add('meta_description', 'VARCHAR(500) NULL');
};
