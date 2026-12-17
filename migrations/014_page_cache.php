<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';

    // Whether a page opts out of the file cache entirely (e.g. content that must never be served stale). This is
    // an operational/delivery setting, not content: it is not revisioned and not reachable via MCP, like the
    // automatic placement of snippets and forms.
    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{pages}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({pages})'), 'name'));
    if (!in_array('no_cache', $columns, true)) {
        $db->exec('ALTER TABLE {pages} ADD COLUMN no_cache TINYINT NOT NULL DEFAULT 0');
    }
};
