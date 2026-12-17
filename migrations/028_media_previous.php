<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    // Replacing a file keeps its id and address; the version it replaced is kept (one level) to go back to:
    // filename, name, type, sizes, dimensions and hash as JSON.
    $columns = $db->driver() === 'mysql'
        ? array_column($db->fetchAll('SHOW COLUMNS FROM {media}'), 'Field')
        : array_column($db->fetchAll('PRAGMA table_info({media})'), 'name');
    if (!in_array('previous', $columns, true)) {
        $db->exec('ALTER TABLE {media} ADD COLUMN previous TEXT NULL');
    }
};
