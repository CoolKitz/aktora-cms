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
    $bigint = $mysql ? 'BIGINT' : 'INTEGER';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    $db->exec("CREATE TABLE {users} (
        id $id,
        email VARCHAR(191) NOT NULL UNIQUE,
        username VARCHAR(60) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        role VARCHAR(20) NOT NULL DEFAULT 'viewer',
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        totp_secret TEXT NULL,
        totp_enabled TINYINT NOT NULL DEFAULT 0,
        totp_last_step $bigint NULL,
        recovery_codes TEXT NULL,
        auth_changed_at VARCHAR(32) NULL,
        last_login_at VARCHAR(32) NULL,
        created_at VARCHAR(32) NOT NULL,
        updated_at VARCHAR(32) NOT NULL
    )$engine");

    $db->exec("CREATE TABLE {pages} (
        id $id,
        slug VARCHAR(191) NOT NULL UNIQUE,
        title VARCHAR(255) NOT NULL,
        head $text NULL,
        html $text NULL,
        css $text NULL,
        js $text NULL,
        meta_title VARCHAR(255) NULL,
        meta_description VARCHAR(500) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'draft',
        author_id $fk NULL,
        published_at VARCHAR(32) NULL,
        created_at VARCHAR(32) NOT NULL,
        updated_at VARCHAR(32) NOT NULL
    )$engine");

    $db->exec("CREATE TABLE {page_revisions} (
        id $id,
        page_id $fk NOT NULL,
        title VARCHAR(255) NOT NULL,
        head $text NULL,
        html $text NULL,
        css $text NULL,
        js $text NULL,
        user_id $fk NULL,
        created_at VARCHAR(32) NOT NULL
    )$engine");
    $db->exec('CREATE INDEX {idx_page_revisions_page} ON {page_revisions} (page_id)');

    $db->exec("CREATE TABLE {media} (
        id $id,
        filename VARCHAR(255) NOT NULL UNIQUE,
        original_name VARCHAR(255) NOT NULL,
        mime VARCHAR(100) NOT NULL,
        size $bigint NOT NULL,
        width INT NULL,
        height INT NULL,
        hash VARCHAR(64) NOT NULL,
        visibility VARCHAR(20) NOT NULL DEFAULT 'public',
        user_id $fk NULL,
        created_at VARCHAR(32) NOT NULL
    )$engine");

    $db->exec("CREATE TABLE {audit_log} (
        id $id,
        user_id $fk NULL,
        action VARCHAR(100) NOT NULL,
        target_type VARCHAR(50) NULL,
        target_id VARCHAR(100) NULL,
        ip VARCHAR(45) NOT NULL,
        user_agent VARCHAR(500) NULL,
        details TEXT NULL,
        created_at VARCHAR(32) NOT NULL
    )$engine");
    $db->exec('CREATE INDEX {idx_audit_created} ON {audit_log} (created_at)');

    $db->exec("CREATE TABLE {rate_limits} (
        key_hash VARCHAR(64) NOT NULL PRIMARY KEY,
        attempts INT NOT NULL DEFAULT 0,
        first_at $bigint NOT NULL,
        locked_until $bigint NULL
    )$engine");

    $db->exec("CREATE TABLE {settings} (
        " . ($mysql ? '`key`' : '"key"') . " VARCHAR(100) NOT NULL PRIMARY KEY,
        value TEXT NULL
    )$engine");
};
