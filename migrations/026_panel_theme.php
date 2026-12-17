<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    // Theme of the panel chosen by each user (profile): style (glass | lavanda) and appearance (auto | light |
    // dark). NULL = the site default of Impostazioni (panel_theme, panel_appearance).
    $columns = $db->driver() === 'mysql'
        ? array_column($db->fetchAll('SHOW COLUMNS FROM {users}'), 'Field')
        : array_column($db->fetchAll('PRAGMA table_info({users})'), 'name');
    if (!in_array('theme', $columns, true)) {
        $db->exec('ALTER TABLE {users} ADD COLUMN theme VARCHAR(10) NULL');
    }
    if (!in_array('appearance', $columns, true)) {
        $db->exec('ALTER TABLE {users} ADD COLUMN appearance VARCHAR(10) NULL');
    }
};
