<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;

/*
 * Since 0.56 every table of Aktora carries a prefix ("aktora_"), and the tables of sandboxed plugins sit inside it
 * ("aktora_wp_*", aeg_* in 0.54–0.55). Migrator::adoptLegacy renamed the tables before this ran; here the lists of
 * tables each plugin created follow the new names, so deleting a plugin still drops its tables.
 */
return static function (Database $db): void {
    foreach ($db->fetchAll('SELECT slug, data_tables FROM {plugins} WHERE data_tables IS NOT NULL') as $row) {
        $list = json_decode((string)$row['data_tables'], true);
        if (!is_array($list)) {
            continue;
        }
        $renamed = array_values(array_unique(array_map(
            static fn(mixed $t): mixed => is_string($t) && preg_match('/^aeg_[a-z0-9_]{1,60}$/', $t) === 1 ? $db->pluginPrefix() . substr($t, 4) : $t,
            $list
        )));
        if ($renamed !== $list) {
            $db->run('UPDATE {plugins} SET data_tables = ? WHERE slug = ?', [json_encode($renamed), $row['slug']]);
        }
    }
};
