<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

return static function (Database $db): void {
    $mysql = $db->driver() === 'mysql';
    $id = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';

    // Known crawlers only (Seo\Crawlers::BOTS), one row per bot and UTC day: no IPs, no user agents. The bot id
    // comes from a fixed list, so a forged user agent can never add rows beyond bots × days kept.
    // hits: requests other than robots.txt; robots_reads: robots.txt fetches; refused: answered 403.
    $db->exec("CREATE TABLE IF NOT EXISTS {crawler_hits} (
        id $id,
        bot VARCHAR(40) NOT NULL,
        day VARCHAR(10) NOT NULL,
        hits INTEGER NOT NULL DEFAULT 0,
        robots_reads INTEGER NOT NULL DEFAULT 0,
        refused INTEGER NOT NULL DEFAULT 0,
        last_path VARCHAR(191) NULL,
        last_seen VARCHAR(32) NULL
    )$engine");
    $exists = $mysql
        ? (int)$db->value("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = '{crawler_hits}' AND index_name = '{idx_crawler_hits_bot_day}'") > 0
        : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = '{idx_crawler_hits_bot_day}'") > 0;
    if (!$exists) {
        $db->exec('CREATE UNIQUE INDEX {idx_crawler_hits_bot_day} ON {crawler_hits} (bot, day)');
    }
};
