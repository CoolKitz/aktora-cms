<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

final class Settings
{
    /** @var array<string,string|null>|null */
    private ?array $cache = null;

    public function __construct(private Database $db)
    {
    }

    public function get(string $key, string $default = ''): string
    {
        $this->load();
        return $this->cache[$key] ?? $default;
    }

    public function set(string $key, string $value): void
    {
        $this->load();
        $k = $this->db->quoteIdent('key');
        $exists = $this->db->value("SELECT COUNT(*) FROM {settings} WHERE $k = ?", [$key]);
        if ((int)$exists > 0) {
            $this->db->run("UPDATE {settings} SET value = ? WHERE $k = ?", [$value, $key]);
        } else {
            try {
                $this->db->run("INSERT INTO {settings} ($k, value) VALUES (?, ?)", [$key, $value]);
            } catch (\PDOException) {
                // Another request wrote the same key meanwhile.
                $this->db->run("UPDATE {settings} SET value = ? WHERE $k = ?", [$value, $key]);
            }
        }
        $this->cache[$key] = $value;
    }

    /** Forgets what this request has read, so the next get() sees what other requests wrote meanwhile. */
    public function reload(): void
    {
        $this->cache = null;
    }

    private function load(): void
    {
        if ($this->cache !== null) {
            return;
        }
        $this->cache = [];
        $k = $this->db->quoteIdent('key');
        foreach ($this->db->fetchAll("SELECT $k AS k, value FROM {settings}") as $row) {
            $this->cache[(string)$row['k']] = $row['value'] === null ? null : (string)$row['value'];
        }
    }
}
