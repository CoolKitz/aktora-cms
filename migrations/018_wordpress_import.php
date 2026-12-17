<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $id = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $long = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    // One WordPress import (WXR file). The file itself is read once on upload and deleted: what it contains lives
    // in import_items. status: ready (summary shown), running, done, cancelled. phase: media, pages, redirects,
    // finish. options and report are JSON.
    $db->exec("CREATE TABLE IF NOT EXISTS {imports} (
        id $id,
        user_id $fk NULL,
        original_name VARCHAR(255) NOT NULL,
        site_title VARCHAR(255) NULL,
        base_url VARCHAR(255) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'ready',
        phase VARCHAR(16) NULL,
        options TEXT NULL,
        report $long NULL,
        created_at VARCHAR(32) NOT NULL,
        updated_at VARCHAR(32) NOT NULL
    )$engine");
    // kind: page, post (become Aktora pages), block (reusable block, inlined), media (a file to download: wp_id is
    // the attachment id, or 0 for a file found only in the content). result_id: the Aktora page or media created.
    $db->exec("CREATE TABLE IF NOT EXISTS {import_items} (
        id $id,
        import_id $fk NOT NULL,
        kind VARCHAR(10) NOT NULL,
        wp_id INTEGER NOT NULL DEFAULT 0,
        parent_wp_id INTEGER NOT NULL DEFAULT 0,
        wp_status VARCHAR(20) NULL,
        title VARCHAR(255) NULL,
        slug VARCHAR(191) NULL,
        link VARCHAR(1000) NULL,
        date_gmt VARCHAR(32) NULL,
        content $long NULL,
        meta $long NULL,
        selected TINYINT NOT NULL DEFAULT 1,
        done TINYINT NOT NULL DEFAULT 0,
        result_id $fk NULL,
        note VARCHAR(255) NULL
    )$engine");

    $index = static function (string $name, string $table, string $cols) use ($db, $mysql): void {
        $exists = $mysql
            ? (int)$db->value('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?', [$db->table($table), $db->table($name)]) > 0
            : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = ?", [$db->table($name)]) > 0;
        if (!$exists) {
            $db->exec("CREATE INDEX {$db->table($name)} ON {$db->table($table)} ($cols)");
        }
    };
    $index('idx_import_items_job', 'import_items', 'import_id, kind, done');

    // The size of a file as it arrived, before Aktora re-encoded it (images): what the media dashboard compares.
    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{media}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({media})'), 'name'));
    if (!in_array('original_size', $columns, true)) {
        $db->exec('ALTER TABLE {media} ADD COLUMN original_size INTEGER NULL');
    }
};
