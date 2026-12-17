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

    // Folders of the media library: only a label in the database (up to three levels). The address of a file
    // (/media/ID/name) never depends on its folder, so moving files never breaks a link.
    $db->exec("CREATE TABLE IF NOT EXISTS {media_folders} (
        id $id,
        name VARCHAR(100) NOT NULL,
        parent_id INTEGER NULL,
        created_at VARCHAR(32) NOT NULL
    )$engine");
    $index('idx_media_folders_parent', 'CREATE INDEX {idx_media_folders_parent} ON {media_folders} (parent_id)');

    $columns = $mysql
        ? array_column($db->fetchAll('SHOW COLUMNS FROM {media}'), 'Field')
        : array_column($db->fetchAll('PRAGMA table_info({media})'), 'name');
    if (!in_array('folder_id', $columns, true)) {
        $db->exec('ALTER TABLE {media} ADD COLUMN folder_id INTEGER NULL');
    }
    $index('idx_media_folder', 'CREATE INDEX {idx_media_folder} ON {media} (folder_id)');
};
