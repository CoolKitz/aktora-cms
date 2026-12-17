<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $long = $mysql ? 'MEDIUMTEXT' : 'TEXT';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    // An FTS5 table left without its search_index (an update rolled back drops search_index, the only one of the two
    // the updater knows by name) would disagree with the new one: it goes, and is built again below.
    if (!$mysql && (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '{search_index}'") === 0) {
        try {
            $db->exec('DROP TABLE IF EXISTS {search_fts}');
        } catch (\Throwable) {
            // no FTS5 in this SQLite: there is nothing to drop
        }
    }
    // The text of the pages the site search may show, one row per page, kept in step with the pages by
    // Tools\SearchIndex (signature = what the row was built from). Derived data: never in a backup, emptied on restore.
    $db->exec("CREATE TABLE IF NOT EXISTS {search_index} (
        page_id $fk NOT NULL PRIMARY KEY,
        lang VARCHAR(10) NOT NULL DEFAULT '',
        title VARCHAR(500) NOT NULL DEFAULT '',
        description TEXT NULL,
        body $long NULL,
        signature VARCHAR(64) NOT NULL
    )$engine");
    if ($mysql) {
        // Relevance from the database: the title alone (to weigh it more) and everything together.
        foreach (['ft_search_title' => 'title', 'ft_search_all' => 'title, description, body'] as $name => $cols) {
            $exists = (int)$db->value('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?', [$db->table('search_index'), $name]) > 0;
            if (!$exists) {
                $db->exec("ALTER TABLE {search_index} ADD FULLTEXT $name ($cols)");
            }
        }
        return;
    }
    // SQLite: an FTS5 table over search_index (external content), kept in step by triggers. A host whose SQLite has no
    // FTS5 keeps the search working with the older engine: the error is swallowed here and the table simply missing.
    try {
        $db->exec("CREATE VIRTUAL TABLE IF NOT EXISTS {search_fts} USING fts5(title, description, body, content='{search_index}', content_rowid='page_id', tokenize='unicode61 remove_diacritics 2')");
        $db->exec("CREATE TRIGGER IF NOT EXISTS {search_index}_ai AFTER INSERT ON {search_index} BEGIN
            INSERT INTO {search_fts}(rowid, title, description, body) VALUES (new.page_id, new.title, new.description, new.body); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS {search_index}_ad AFTER DELETE ON {search_index} BEGIN
            INSERT INTO {search_fts}({search_fts}, rowid, title, description, body) VALUES ('delete', old.page_id, old.title, old.description, old.body); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS {search_index}_au AFTER UPDATE ON {search_index} BEGIN
            INSERT INTO {search_fts}({search_fts}, rowid, title, description, body) VALUES ('delete', old.page_id, old.title, old.description, old.body);
            INSERT INTO {search_fts}(rowid, title, description, body) VALUES (new.page_id, new.title, new.description, new.body); END");
    } catch (\Throwable) {
        // no FTS5 in this SQLite
    }
};
