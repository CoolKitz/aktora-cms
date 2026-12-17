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

    // Passkeys (WebAuthn): the public key of each one, never a secret. cred_hash (SHA-256 of the credential id)
    // finds a passkey at sign-in; the id itself is kept to tell the browser which passkeys a user already has.
    $db->exec("CREATE TABLE IF NOT EXISTS {passkeys} (
        id $id,
        user_id INTEGER NOT NULL,
        name VARCHAR(100) NOT NULL,
        cred_hash CHAR(64) NOT NULL,
        credential_id TEXT NOT NULL,
        alg INTEGER NOT NULL,
        public_key TEXT NOT NULL,
        sign_count BIGINT NOT NULL DEFAULT 0,
        backed_up INTEGER NOT NULL DEFAULT 0,
        created_at VARCHAR(32) NOT NULL,
        last_used_at VARCHAR(32) NULL
    )$engine");
    $index('idx_passkeys_cred', 'CREATE UNIQUE INDEX {idx_passkeys_cred} ON {passkeys} (cred_hash)');
    $index('idx_passkeys_user', 'CREATE INDEX {idx_passkeys_user} ON {passkeys} (user_id)');

    // The random handle a user's passkeys carry (never the user id or email).
    $columns = $mysql
        ? array_column($db->fetchAll('SHOW COLUMNS FROM {users}'), 'Field')
        : array_column($db->fetchAll('PRAGMA table_info({users})'), 'name');
    if (!in_array('webauthn_handle', $columns, true)) {
        $db->exec('ALTER TABLE {users} ADD COLUMN webauthn_handle VARCHAR(64) NULL');
    }
};
