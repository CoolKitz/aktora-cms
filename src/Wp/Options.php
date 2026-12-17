<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

use Aktora\Core\Database;

/** get_option()/update_option() backed by the plugin options table ({wp_options}: aktora_wp_options). Values are JSON-encoded (never PHP serialize). */
final class Options
{
    /** @var array<string, mixed> */
    private array $cache = [];
    /** @var array<string, string|null|false> owner plugin per option (null: nobody yet, false: no such option) */
    private array $owners = [];
    private bool $loaded = false;

    public function __construct(private Database $db)
    {
    }

    public function get(string $name, mixed $default = false): mixed
    {
        $this->load();
        if (!array_key_exists($name, $this->cache)) {
            $row = $this->db->fetch('SELECT option_value, plugin FROM {wp_options} WHERE option_name = ?', [$name]);
            $this->cache[$name] = $row === null ? null : self::decode((string)$row['option_value']);
            $this->owners[$name] = $row === null ? false : ($row['plugin'] === null ? null : (string)$row['plugin']);
        }
        return $this->cache[$name] ?? $default;
    }

    /** @return string|null|false the plugin that owns the option, null if nobody does yet, false if it does not exist */
    public function ownerOf(string $name): string|null|false
    {
        $this->load();
        if (!array_key_exists($name, $this->owners)) {
            $owner = $this->db->fetch('SELECT plugin FROM {wp_options} WHERE option_name = ?', [$name]);
            $this->owners[$name] = $owner === null ? false : ($owner['plugin'] === null ? null : (string)$owner['plugin']);
        }
        return $this->owners[$name];
    }

    /** Gives an option nobody owns yet to a plugin. */
    public function claim(string $name, string $plugin): void
    {
        $this->db->run('UPDATE {wp_options} SET plugin = ? WHERE option_name = ? AND plugin IS NULL', [$plugin, $name]);
        $this->owners[$name] = $this->db->value('SELECT plugin FROM {wp_options} WHERE option_name = ?', [$name]) ?? null;
    }

    public function set(string $name, mixed $value, bool $autoload = true, ?string $owner = null): bool
    {
        if (strlen($name) > 191 || $name === '') {
            return false;
        }
        $encoded = self::encode($value);
        $exists = (int)$this->db->value('SELECT COUNT(*) FROM {wp_options} WHERE option_name = ?', [$name]) > 0;
        if ($exists) {
            $this->db->update('wp_options', ['option_value' => $encoded], ['option_name' => $name]);
        } else {
            $this->db->insert('wp_options', ['option_name' => $name, 'option_value' => $encoded, 'autoload' => $autoload ? 'yes' : 'no', 'plugin' => $owner]);
            $this->owners[$name] = $owner;
        }
        $this->cache[$name] = $value;
        return true;
    }

    public function add(string $name, mixed $value, bool $autoload = true, ?string $owner = null): bool
    {
        $this->load();
        if ($this->get($name, null) !== null) {
            return false;
        }
        return $this->set($name, $value, $autoload, $owner);
    }

    public function delete(string $name): bool
    {
        $deleted = $this->db->delete('wp_options', ['option_name' => $name]) > 0;
        $this->cache[$name] = null;
        $this->owners[$name] = false;
        return $deleted;
    }

    private function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;
        foreach ($this->db->fetchAll("SELECT option_name, option_value, plugin FROM {wp_options} WHERE autoload = 'yes'") as $row) {
            $this->cache[(string)$row['option_name']] = self::decode((string)$row['option_value']);
            $this->owners[(string)$row['option_name']] = $row['plugin'] === null ? null : (string)$row['plugin'];
        }
    }

    private static function encode(mixed $value): string
    {
        return 'j:' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function decode(string $raw): mixed
    {
        if (str_starts_with($raw, 'j:')) {
            return json_decode(substr($raw, 2), true);
        }
        return $raw;
    }
}
