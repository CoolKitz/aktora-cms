<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

use PDO;
use PDOStatement;

final class Database
{
    /** Prefix of every table of Aktora when the configuration names none (installations made before 0.56). */
    public const DEFAULT_PREFIX = 'aktora_';
    /** A prefix is one word and an underscore: "wp_" and "aeg_" belong to WordPress and to the plugins of 0.54–0.55. */
    private const PREFIX_RE = '/^[a-z][a-z0-9]{1,15}_$/';

    private PDO $pdo;
    private string $driver;
    private string $prefix;
    /** The configuration names no prefix: an installation made before 0.56 (see Migrator::adoptLegacy). */
    private bool $legacy;
    /** {name} in the SQL of Aktora becomes the prefixed table; never in the SQL of plugins (see raw()). */
    private bool $placeholders = true;

    /** @param array<string,mixed> $cfg */
    public function __construct(array $cfg)
    {
        $driver = (string)($cfg['driver'] ?? 'mysql');
        $this->driver = $driver;
        $this->prefix = self::checkedPrefix((string)($cfg['prefix'] ?? self::DEFAULT_PREFIX));
        $this->legacy = !isset($cfg['prefix']);
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];
        if ($driver === 'sqlite') {
            $path = (string)($cfg['sqlite_path'] ?? ':memory:');
            // PHP 8.4+ gives the SQLite class (Pdo\Sqlite::createFunction); 8.2–8.3 only have the old method on PDO.
            $this->pdo = PHP_VERSION_ID >= 80400 ? PDO::connect('sqlite:' . $path, null, null, $options) : new PDO('sqlite:' . $path, null, null, $options);
            // MD5(), as MySQL has it: the search index tells a changed page by the hash of its HTML.
            if (class_exists('Pdo\\Sqlite') && $this->pdo instanceof \Pdo\Sqlite) {
                $this->pdo->createFunction('aktora_md5', static fn(?string $v): ?string => $v === null ? null : md5($v), 1, \Pdo\Sqlite::DETERMINISTIC);
            } elseif (method_exists($this->pdo, 'sqliteCreateFunction')) {
                $this->pdo->sqliteCreateFunction('aktora_md5', static fn(?string $v): ?string => $v === null ? null : md5($v), 1);
            }
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
        } elseif ($driver === 'mysql') {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string)($cfg['host'] ?? 'localhost'),
                (int)($cfg['port'] ?? 3306),
                (string)($cfg['name'] ?? '')
            );
            // Pdo\Mysql (PHP 8.4+) holds the constant now; the old name is deprecated from 8.5, still needed on 8.2–8.3.
            $initCommand = defined('Pdo\\Mysql::ATTR_INIT_COMMAND') ? (int)constant('Pdo\\Mysql::ATTR_INIT_COMMAND') : (int)constant('PDO::MYSQL_ATTR_INIT_COMMAND');
            $options[$initCommand] = "SET sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION', time_zone='+00:00'";
            $this->pdo = new PDO($dsn, (string)($cfg['user'] ?? ''), (string)($cfg['pass'] ?? ''), $options);
        } else {
            throw new \InvalidArgumentException('Unsupported database driver');
        }
    }

    public function driver(): string
    {
        return $this->driver;
    }

    public static function validPrefix(string $prefix): bool
    {
        return preg_match(self::PREFIX_RE, $prefix) === 1 && !in_array($prefix, ['wp_', 'aeg_'], true);
    }

    public function legacyNames(): bool
    {
        return $this->legacy;
    }

    /**
     * The prefix, only if valid (letters, digits and one final underscore): safe to write into SQL.
     * @psalm-taint-escape sql
     */
    private static function checkedPrefix(string $prefix): string
    {
        if (!self::validPrefix($prefix)) {
            throw new \InvalidArgumentException('Invalid table prefix');
        }
        return $prefix;
    }

    /** The prefix of the tables of this installation ("aktora_"). */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /** Prefix of the tables of sandboxed plugins: inside the prefix of Aktora, never matching one of its own tables. */
    public function pluginPrefix(): string
    {
        return $this->prefix . 'wp_';
    }

    /** The real name of a table of Aktora ("pages" → "aktora_pages"). */
    public function table(string $name): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]{0,63}$/', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid table name');
        }
        return $this->prefix . $name;
    }

    /** The name of a table of Aktora without the prefix, or null for a table that does not carry it. */
    public function logical(string $table): ?string
    {
        return str_starts_with($table, $this->prefix) && strlen($table) > strlen($this->prefix) ? substr($table, strlen($this->prefix)) : null;
    }

    /**
     * Every table of the database, Aktora' and others' (SQLite's own excluded).
     * @return list<string>
     */
    public function allTables(): array
    {
        return $this->driver === 'sqlite'
            ? array_map('strval', array_column($this->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"), 'name'))
            : array_map(static fn(array $r): string => (string)array_values($r)[0], $this->fetchAll('SHOW TABLES'));
    }

    /**
     * The same connection, with SQL run exactly as written: for the SQL of sandboxed plugins, where "{users}" must
     * stay text and never become a table of Aktora.
     */
    public function raw(): self
    {
        $copy = clone $this;
        $copy->placeholders = false;
        return $copy;
    }

    /** A table name as given to insert/update/delete: without the prefix, or exactly as written on raw(). */
    private function name(string $table): string
    {
        return $this->placeholders ? $this->table($table) : $table;
    }

    /** Replaces {name} with the prefixed table (names only: "{}" and JSON in literals are left alone). */
    public function sql(string $sql): string
    {
        if (!$this->placeholders || !str_contains($sql, '{')) {
            return $sql;
        }
        return (string)preg_replace_callback('/\{([a-z][a-z0-9_]{0,63})\}/', fn(array $m): string => $this->prefix . $m[1], $sql);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @param array<int|string,mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($this->sql($sql));
        foreach ($params as $k => $v) {
            $key = is_int($k) ? $k + 1 : $k;
            $type = match (true) {
                is_int($v) => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($key, is_bool($v) ? (int)$v : $v, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    /**
     * @param array<int|string,mixed> $params
     * @return array<string,mixed>|null
     */
    public function fetch(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @param array<int|string,mixed> $params
     * @return list<array<string,mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @param array<int|string,mixed> $params */
    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** @param array<string,mixed> $data $table: name without the prefix (exactly as written on raw()) */
    public function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quoteIdent($this->name($table)),
            implode(', ', array_map(fn($c) => $this->quoteIdent($c), $cols)),
            implode(', ', array_fill(0, count($cols), '?'))
        );
        $this->run($sql, array_values($data));
        return (int)$this->pdo->lastInsertId();
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $where
     */
    public function update(string $table, array $data, array $where): int
    {
        $set = implode(', ', array_map(fn($c) => $this->quoteIdent($c) . ' = ?', array_keys($data)));
        $cond = implode(' AND ', array_map(fn($c) => $this->quoteIdent($c) . ' = ?', array_keys($where)));
        $sql = sprintf('UPDATE %s SET %s WHERE %s', $this->quoteIdent($this->name($table)), $set, $cond);
        return $this->run($sql, array_merge(array_values($data), array_values($where)))->rowCount();
    }

    /** @param array<string,mixed> $where */
    public function delete(string $table, array $where): int
    {
        $cond = implode(' AND ', array_map(fn($c) => $this->quoteIdent($c) . ' = ?', array_keys($where)));
        return $this->run(sprintf('DELETE FROM %s WHERE %s', $this->quoteIdent($this->name($table)), $cond), array_values($where))->rowCount();
    }

    public function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $fn($this);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function exec(string $sql): void
    {
        $this->pdo->exec($this->sql($sql));
    }

    /**
     * Identifiers are validated against a strict regex before quoting.
     * @psalm-taint-escape sql
     */
    public function quoteIdent(string $ident): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $ident) !== 1) {
            throw new \InvalidArgumentException('Invalid identifier');
        }
        return $this->driver === 'mysql' ? '`' . $ident . '`' : '"' . $ident . '"';
    }

    public function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
