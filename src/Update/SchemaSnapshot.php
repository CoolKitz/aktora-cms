<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Update;

use Aktora\Core\Database;

/**
 * The shape of the tables of Aktora before an update: the CREATE statement of each (and, on SQLite, its indexes).
 * Putting a backup back after a failed update needs the old shape too: a migration of the new version may have
 * added a column or a table, and the next update would trip over it. Only tables of Aktora are captured, and a
 * restore drops only the tables the new version's migrations declare: tables of other applications sharing a
 * MySQL database are never touched.
 * Self-contained on purpose (no other class of Aktora): the way back may run this copy with the code of the older version.
 */
final class SchemaSnapshot
{
    /**
     * @param list<string> $tables real names of the tables of Aktora to capture (those missing are skipped)
     * @return array<string, array{create:string, indexes:list<string>}>
     */
    public static function capture(Database $db, array $tables): array
    {
        $out = [];
        if ($db->driver() === 'sqlite') {
            foreach ($db->fetchAll("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $row) {
                $name = (string)$row['name'];
                if (!in_array($name, $tables, true)) {
                    continue;
                }
                $indexes = array_values(array_filter(array_map(static fn(array $r): string => (string)$r['sql'], $db->fetchAll("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL ORDER BY name", [$name]))));
                $out[$name] = ['create' => (string)$row['sql'], 'indexes' => $indexes];
            }
            return $out;
        }
        foreach ($db->fetchAll('SHOW TABLES') as $row) {
            $name = (string)array_values($row)[0];
            if (!in_array($name, $tables, true) || preg_match('/^[a-z_][a-z0-9_]{0,63}$/', $name) !== 1) {
                continue;
            }
            $create = $db->fetchAll('SHOW CREATE TABLE ' . $db->quoteIdent($name));
            $out[$name] = ['create' => (string)($create[0]['Create Table'] ?? ''), 'indexes' => []];
        }
        return $out;
    }

    /**
     * Drops the tables the new version added ($added: declared by its migrations, not there before) and recreates
     * the ones whose definition changed (empty: the backup refills them). Returns the tables recreated or dropped.
     * @param array<string, array{create:string, indexes:list<string>}> $before
     * @param list<string> $added
     * @return list<string>
     */
    public static function restore(Database $db, array $before, array $added): array
    {
        $now = self::capture($db, array_merge(array_keys($before), $added));
        $touched = [];
        foreach ($now as $name => $def) {
            if (!isset($before[$name]) && in_array($name, $added, true)) {
                $db->exec('DROP TABLE ' . $db->quoteIdent($name));
                $touched[] = $name;
            }
        }
        foreach ($before as $name => $def) {
            if ($def['create'] === '' || (isset($now[$name]) && self::same($now[$name], $def))) {
                continue;
            }
            // Only single CREATE statements are ever run from the snapshot.
            foreach (array_merge([$def['create']], $def['indexes']) as $sql) {
                if (preg_match('/^\s*CREATE\s+(TABLE|INDEX|UNIQUE\s+INDEX)\s/i', $sql) !== 1 || str_contains($sql, ';')) {
                    throw new \RuntimeException('Unexpected statement in the schema snapshot of ' . $name);
                }
            }
            if (isset($now[$name])) {
                $db->exec('DROP TABLE ' . $db->quoteIdent($name));
            }
            $db->exec($def['create']);
            foreach ($def['indexes'] as $index) {
                // SQLite: index names belong to the whole file; one with this name may still sit on a renamed copy
                // of the table (0.56 renamed the tables of older installations).
                if ($db->driver() === 'sqlite' && preg_match('/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\s+(?:IF\s+NOT\s+EXISTS\s+)?["`]?([A-Za-z_][A-Za-z0-9_]*)/i', $index, $m) === 1) {
                    $db->exec('DROP INDEX IF EXISTS ' . $db->quoteIdent($m[1]));
                }
                $db->exec($index);
            }
            $touched[] = $name;
        }
        return $touched;
    }

    /**
     * schema.json is SQL the rescue runs: it carries an HMAC with the key of this installation, so a file written
     * into storage by someone else is refused.
     * @param array<string,mixed> $data
     */
    public static function seal(array $data, string $key): string
    {
        $json = (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return (string)json_encode(['data' => $json, 'mac' => hash_hmac('sha256', $json, $key)], JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{tables: array<string, array{create:string, indexes:list<string>}>, added: list<string>}|null
     */
    public static function open(string $sealed, string $key): ?array
    {
        $outer = json_decode($sealed, true);
        if (
            $key === '' || !is_array($outer) || !is_string($outer['data'] ?? null) || !is_string($outer['mac'] ?? null)
            || !hash_equals(hash_hmac('sha256', $outer['data'], $key), $outer['mac'])
        ) {
            return null;
        }
        $data = json_decode($outer['data'], true);
        if (!is_array($data) || !is_array($data['tables'] ?? null) || !is_array($data['added'] ?? null)) {
            return null;
        }
        $tables = [];
        foreach ($data['tables'] as $name => $def) {
            if (is_string($name) && is_array($def) && is_string($def['create'] ?? null) && is_array($def['indexes'] ?? null)) {
                $tables[$name] = ['create' => $def['create'], 'indexes' => array_values(array_filter($def['indexes'], 'is_string'))];
            }
        }
        return ['tables' => $tables, 'added' => array_values(array_filter($data['added'], 'is_string'))];
    }

    /**
     * @param array{create:string, indexes:list<string>} $a
     * @param array{create:string, indexes:list<string>} $b
     */
    private static function same(array $a, array $b): bool
    {
        $norm = static fn(string $sql): string => (string)preg_replace('/\s+AUTO_INCREMENT=\d+/', '', $sql);
        $ia = $a['indexes'];
        $ib = $b['indexes'];
        sort($ia);
        sort($ib);
        return $norm($a['create']) === $norm($b['create']) && $ia === $ib;
    }
}
