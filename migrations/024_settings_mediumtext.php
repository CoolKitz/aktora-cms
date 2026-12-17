<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    // On MySQL a TEXT column holds 64 KB: the tools' settings, the visitor texts of many languages or the custom
    // codes of "Monitoraggio e pixel" can need more (saving would fail in strict mode). MEDIUMTEXT holds 16 MB.
    // SQLite has no such limit.
    if ($db->driver() === 'mysql') {
        $type = (string)$db->value("SELECT data_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{settings}' AND column_name = 'value'");
        if (strtolower($type) === 'text') {
            $db->exec('ALTER TABLE {settings} MODIFY value MEDIUMTEXT NULL');
        }
    }
};
