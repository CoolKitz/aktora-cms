<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';

    $columnsOf = static fn(string $table): array => $mysql
        ? array_map('strval', array_column($db->fetchAll('SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?', [$db->table($table)]), 'name'))
        : array_map('strval', array_column($db->fetchAll("PRAGMA table_info({$db->table($table)})"), 'name'));
    $add = static function (string $table, string $column, string $definition) use ($db, $columnsOf): void {
        if (!in_array($column, $columnsOf($table), true)) {
            $db->exec("ALTER TABLE {$db->table($table)} ADD COLUMN $column $definition");
        }
    };
    // Scheduled publication (UTC, like every other date): a draft goes online at publish_at, a published page
    // goes back to draft at unpublish_at. schedule_user_id is whoever set it: their authority is checked again
    // when the time comes.
    $add('pages', 'publish_at', 'VARCHAR(32) NULL');
    $add('pages', 'unpublish_at', 'VARCHAR(32) NULL');
    $add('pages', 'schedule_user_id', "$fk NULL");
    // Set when an assistant scheduled it: the token (or its OAuth connection) must still allow publishing.
    $add('pages', 'schedule_token_id', "$fk NULL");
    // A pending proposal applied at a given time.
    $add('page_revisions', 'apply_at', 'VARCHAR(32) NULL');
    $add('page_revisions', 'apply_user_id', "$fk NULL");
    $add('page_revisions', 'apply_token_id', "$fk NULL");
    // Fingerprint of the page content when the proposal was scheduled: if the page changes in the meantime the
    // proposal is not applied (it would silently undo those changes).
    $add('page_revisions', 'apply_base', 'VARCHAR(64) NULL');
};
