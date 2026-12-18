<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    // Language of the panel chosen by each user (profile): it | en. NULL = the site's (Impostazioni, panel_lang).
    $columns = $db->driver() === 'mysql'
        ? array_column($db->fetchAll('SHOW COLUMNS FROM {users}'), 'Field')
        : array_column($db->fetchAll('PRAGMA table_info({users})'), 'name');
    if (!in_array('lang', $columns, true)) {
        $db->exec('ALTER TABLE {users} ADD COLUMN lang VARCHAR(5) NULL');
    }
};
