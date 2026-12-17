<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $fk = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    // Sign-in with Google: the account is linked by Google's stable subject id ("sub"), never by email; the email
    // is kept only to show which account is linked. has_password = 0 for invited users who chose Google only
    // (their password_hash is a random, unknown value).
    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{users}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({users})'), 'name'));
    if (!in_array('google_sub', $columns, true)) {
        $db->exec('ALTER TABLE {users} ADD COLUMN google_sub VARCHAR(255) NULL');
    }
    if (!in_array('google_email', $columns, true)) {
        $db->exec('ALTER TABLE {users} ADD COLUMN google_email VARCHAR(191) NULL');
    }
    if (!in_array('has_password', $columns, true)) {
        $db->exec('ALTER TABLE {users} ADD COLUMN has_password TINYINT NOT NULL DEFAULT 1');
    }
    // When the current password was chosen (null: before this version, or none): shown to administrators, who need
    // to know whether a Google-only account gained a password before they unlink a compromised Google account.
    if (!in_array('password_set_at', $columns, true)) {
        $db->exec('ALTER TABLE {users} ADD COLUMN password_set_at VARCHAR(32) NULL');
    }
    $exists = $mysql
        ? (int)$db->value("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = '{users}' AND index_name = '{idx_users_google_sub}'") > 0
        : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = '{idx_users_google_sub}'") > 0;
    if (!$exists) {
        $db->exec('CREATE UNIQUE INDEX {idx_users_google_sub} ON {users} (google_sub' . ($mysql ? '(191)' : '') . ')');
    }

    // Invitations for users created by an administrator without a password: only the SHA-256 of the token is
    // stored; single use, 7 days, only the newest one works.
    $db->exec("CREATE TABLE IF NOT EXISTS {user_invites} (
        token_hash VARCHAR(64) NOT NULL PRIMARY KEY,
        user_id $fk NOT NULL,
        created_by $fk NULL,
        created_at VARCHAR(32) NOT NULL,
        expires_at VARCHAR(32) NOT NULL,
        used_at VARCHAR(32) NULL
    )$engine");
    $exists = $mysql
        ? (int)$db->value("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = '{user_invites}' AND index_name = '{idx_user_invites_user}'") > 0
        : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = '{idx_user_invites_user}'") > 0;
    if (!$exists) {
        $db->exec('CREATE INDEX {idx_user_invites_user} ON {user_invites} (user_id)');
    }
};
