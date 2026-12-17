<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $db->exec("ALTER TABLE {pages} ADD COLUMN lang VARCHAR(10) NOT NULL DEFAULT 'it'");
    $db->exec('ALTER TABLE {pages} ADD COLUMN translation_group VARCHAR(40) NULL');
    $db->exec('CREATE INDEX {idx_pages_translation} ON {pages} (translation_group)');
};
