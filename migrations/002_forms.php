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

    $db->exec("CREATE TABLE {forms} (
        id $id,
        slug VARCHAR(80) NOT NULL UNIQUE,
        name VARCHAR(120) NOT NULL,
        fields $text NOT NULL,
        recipients VARCHAR(500) NULL,
        subject VARCHAR(200) NULL,
        success_message VARCHAR(500) NULL,
        success_url VARCHAR(500) NULL,
        turnstile TINYINT NOT NULL DEFAULT 1,
        honeypot VARCHAR(60) NOT NULL DEFAULT 'website',
        store TINYINT NOT NULL DEFAULT 1,
        active TINYINT NOT NULL DEFAULT 1,
        created_at VARCHAR(32) NOT NULL,
        updated_at VARCHAR(32) NOT NULL
    )$engine");

    $db->exec("CREATE TABLE {form_submissions} (
        id $id,
        form_id $fk NOT NULL,
        data $text NOT NULL,
        ip VARCHAR(45) NOT NULL,
        user_agent VARCHAR(500) NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'new',
        created_at VARCHAR(32) NOT NULL
    )$engine");
    $db->exec('CREATE INDEX {idx_submissions_form} ON {form_submissions} (form_id, id)');
};
