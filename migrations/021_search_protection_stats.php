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

    // Pages protected by a password ("Pagine protette"): the hash of the shared password and a version that
    // changes with it, so that access already given (signed cookies) ends when the password changes. Access
    // settings, not content: not revisioned, not reachable via MCP.
    $columns = $mysql
        ? array_map('strval', array_column($db->fetchAll("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{pages}'"), 'name'))
        : array_map('strval', array_column($db->fetchAll('PRAGMA table_info({pages})'), 'name'));
    if (!in_array('access_hash', $columns, true)) {
        $db->exec('ALTER TABLE {pages} ADD COLUMN access_hash VARCHAR(255) NULL');
    }
    if (!in_array('access_version', $columns, true)) {
        $db->exec('ALTER TABLE {pages} ADD COLUMN access_version VARCHAR(32) NULL');
    }

    // "Statistiche senza cookie". Days are the site's local days (Y-m-d). No IP and no user agent is ever stored.
    // Totals per day, kept as long as the tool's setting says:
    $db->exec("CREATE TABLE IF NOT EXISTS {stats_days} (
        id $id,
        day VARCHAR(10) NOT NULL,
        views INTEGER NOT NULL DEFAULT 0,
        visits INTEGER NOT NULL DEFAULT 0,
        visitors INTEGER NOT NULL DEFAULT 0,
        seconds INTEGER NOT NULL DEFAULT 0
    )$engine");
    $index('idx_stats_days_day', 'CREATE UNIQUE INDEX {idx_stats_days_day} ON {stats_days} (day)');
    // Per page and day; seconds/timed: visible time measured and how many views it was measured on.
    $db->exec("CREATE TABLE IF NOT EXISTS {stats_pages} (
        id $id,
        day VARCHAR(10) NOT NULL,
        page_id INTEGER NOT NULL,
        views INTEGER NOT NULL DEFAULT 0,
        visitors INTEGER NOT NULL DEFAULT 0,
        seconds INTEGER NOT NULL DEFAULT 0,
        timed INTEGER NOT NULL DEFAULT 0
    )$engine");
    $index('idx_stats_pages_day_page', 'CREATE UNIQUE INDEX {idx_stats_pages_day_page} ON {stats_pages} (day, page_id)');
    // Visits per day by source, campaign, device, browser (dim = ref, utm_source, utm_medium, utm_campaign,
    // device, browser). The number of distinct values per day is capped (forged referrers cannot grow it).
    $db->exec("CREATE TABLE IF NOT EXISTS {stats_dims} (
        id $id,
        day VARCHAR(10) NOT NULL,
        dim VARCHAR(20) NOT NULL,
        value VARCHAR(100) NOT NULL,
        visits INTEGER NOT NULL DEFAULT 0
    )$engine");
    $index('idx_stats_dims_day_dim_value', 'CREATE UNIQUE INDEX {idx_stats_dims_day_dim_value} ON {stats_dims} (day, dim, value)');

    // Single visits, kept a few days (Stats::VISIT_DAYS) and then deleted. "visitor" is a keyed hash of IP and
    // browser with a key that changes every day and is thrown away: it links the visits of one day and is
    // emptied once that day is over.
    $db->exec("CREATE TABLE IF NOT EXISTS {stats_visits} (
        id $id,
        day VARCHAR(10) NOT NULL,
        visitor VARCHAR(64) NULL,
        started_at VARCHAR(32) NOT NULL,
        last_at VARCHAR(32) NOT NULL,
        views INTEGER NOT NULL DEFAULT 0,
        seconds INTEGER NOT NULL DEFAULT 0,
        source VARCHAR(100) NULL,
        campaign VARCHAR(100) NULL,
        device VARCHAR(20) NULL,
        browser VARCHAR(20) NULL
    )$engine");
    $index('idx_stats_visits_visitor', 'CREATE INDEX {idx_stats_visits_visitor} ON {stats_visits} (visitor, last_at)');
    $index('idx_stats_visits_day', 'CREATE INDEX {idx_stats_visits_day} ON {stats_visits} (day)');
    // The pages of a visit, in order; view_key is the random id the browser sends again with the time spent.
    $db->exec("CREATE TABLE IF NOT EXISTS {stats_views} (
        id $id,
        visit_id INTEGER NOT NULL,
        page_id INTEGER NOT NULL,
        view_key VARCHAR(32) NOT NULL,
        day VARCHAR(10) NOT NULL,
        at VARCHAR(32) NOT NULL,
        seconds INTEGER NULL
    )$engine");
    $index('idx_stats_views_key', 'CREATE UNIQUE INDEX {idx_stats_views_key} ON {stats_views} (view_key)');
    $index('idx_stats_views_visit', 'CREATE INDEX {idx_stats_views_visit} ON {stats_views} (visit_id)');
};
