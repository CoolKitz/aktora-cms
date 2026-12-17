<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{passkeys}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({passkeys})'), 'name'));
    // The domain (RP ID) a passkey was made for: when the panel moves to its own address, the old ones no longer
    // sign in there and do not count as "has a passkey". Existing ones: the site's public https address, if set.
    if (!in_array('rp_id', $columns, true)) {
        $db->exec('ALTER TABLE {passkeys} ADD COLUMN rp_id VARCHAR(253) NULL');
        $key = $mysql ? '`key`' : '"key"';
        $site = (string)($db->value("SELECT value FROM {settings} WHERE $key = 'site_url'") ?? '');
        $p = parse_url($site);
        if (is_array($p) && ($p['scheme'] ?? '') === 'https' && is_string($p['host'] ?? null)) {
            $db->run('UPDATE {passkeys} SET rp_id = ?', [rtrim(strtolower($p['host']), '.')]);
        }
    }
};
