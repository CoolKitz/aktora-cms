<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $id = $mysql ? 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $text = $mysql ? 'TEXT' : 'TEXT';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    // OAuth clients registered through Dynamic Client Registration (RFC 7591). Public clients only: no secret.
    $db->exec("CREATE TABLE IF NOT EXISTS {oauth_clients} (
        id $id,
        client_id VARCHAR(64) NOT NULL UNIQUE,
        name VARCHAR(100) NOT NULL,
        redirect_uris $text NOT NULL,
        created_ip VARCHAR(45) NULL,
        created_at VARCHAR(32) NOT NULL,
        last_used_at VARCHAR(32) NULL
    )$engine");

    // A pending authorization request, between /oauth/authorize and the user's decision (kept server side
    // because the session cookie is SameSite=Strict and does not survive the cross-site arrival).
    $db->exec("CREATE TABLE IF NOT EXISTS {oauth_requests} (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        client_id VARCHAR(64) NOT NULL,
        redirect_uri VARCHAR(500) NOT NULL,
        state VARCHAR(500) NULL,
        code_challenge VARCHAR(128) NOT NULL,
        scopes VARCHAR(255) NOT NULL,
        resource VARCHAR(500) NOT NULL,
        expires_at VARCHAR(32) NOT NULL
    )$engine");

    $index = static function (string $name, string $table, string $cols) use ($db, $mysql): void {
        $exists = $mysql
            ? (int)$db->value('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?', [$db->table($table), $db->table($name)]) > 0
            : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = ?", [$db->table($name)]) > 0;
        if (!$exists) {
            $db->exec("CREATE INDEX {$db->table($name)} ON {$db->table($table)} ($cols)");
        }
    };
    $index('idx_oauth_requests_expires', 'oauth_requests', 'expires_at');
    $index('idx_oauth_requests_client', 'oauth_requests', 'client_id');

    // A grant is one connection approved by a user: the unit the panel shows and revokes.
    $db->exec("CREATE TABLE IF NOT EXISTS {oauth_grants} (
        id $id,
        client_id VARCHAR(64) NOT NULL,
        user_id $fk NOT NULL,
        scopes VARCHAR(255) NOT NULL,
        resource VARCHAR(500) NOT NULL,
        redirect_uri VARCHAR(500) NOT NULL,
        created_at VARCHAR(32) NOT NULL,
        last_used_at VARCHAR(32) NULL,
        revoked_at VARCHAR(32) NULL
    )$engine");

    $db->exec("CREATE TABLE IF NOT EXISTS {oauth_codes} (
        code_hash VARCHAR(64) NOT NULL PRIMARY KEY,
        grant_id $fk NOT NULL,
        client_id VARCHAR(64) NOT NULL,
        redirect_uri VARCHAR(500) NOT NULL,
        code_challenge VARCHAR(128) NOT NULL,
        expires_at VARCHAR(32) NOT NULL,
        used_at VARCHAR(32) NULL
    )$engine");

    // Refresh tokens rotate on every use; presenting a used one revokes the whole grant (theft detection).
    $db->exec("CREATE TABLE IF NOT EXISTS {oauth_refresh_tokens} (
        token_hash VARCHAR(64) NOT NULL PRIMARY KEY,
        grant_id $fk NOT NULL,
        expires_at VARCHAR(32) NOT NULL,
        used_at VARCHAR(32) NULL,
        created_at VARCHAR(32) NOT NULL
    )$engine");

    $index('idx_oauth_grants_user', 'oauth_grants', 'user_id');
    $index('idx_oauth_refresh_grant', 'oauth_refresh_tokens', 'grant_id');

    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{api_tokens}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({api_tokens})'), 'name'));
    // Access tokens issued through OAuth live in api_tokens too (same check on /mcp), tied to their grant.
    if (!in_array('grant_id', $columns, true)) {
        $db->exec("ALTER TABLE {api_tokens} ADD COLUMN grant_id $fk NULL");
    }
    if (!in_array('resource', $columns, true)) {
        $db->exec('ALTER TABLE {api_tokens} ADD COLUMN resource VARCHAR(500) NULL');
    }
    $index('idx_api_tokens_grant', 'api_tokens', 'grant_id');
};
