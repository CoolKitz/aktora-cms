<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

final class SessionManager
{
    private bool $started = false;
    /** @var array<string,mixed> */
    private array $data = [];
    private bool $testMode = false;
    private bool $commitRegistered = false;

    public function __construct(
        private string $name,
        private string $savePath,
        private bool $secure,
        private int $idleTimeout,
        private int $absoluteTimeout,
    ) {
    }

    /** In tests there is no real PHP session; keep state in memory. */
    public function enableTestMode(): void
    {
        $this->testMode = true;
        $this->started = true;
    }

    public function start(): void
    {
        if ($this->started) {
            return;
        }
        if (!is_dir($this->savePath)) {
            @mkdir($this->savePath, 0700, true);
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        if (PHP_VERSION_ID < 80400) {
            // Deprecated (and fixed at 32 hex chars, 128 bits) from PHP 8.4.
            ini_set('session.sid_length', '48');
            ini_set('session.sid_bits_per_character', '6');
        }
        ini_set('session.gc_maxlifetime', (string)$this->absoluteTimeout);
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Strict');
        if (is_writable($this->savePath)) {
            session_save_path($this->savePath);
        }
        session_name($this->name);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $this->secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_start();
        $this->started = true;
        // The data lives here, not in $_SESSION: plugin code runs in the same request and can read and write any
        // superglobal (a plugin could otherwise sign whoever views its shortcode in as someone else). $_SESSION is
        // filled again only by commit(), right before PHP writes it.
        $this->data = is_array($_SESSION ?? null) ? $_SESSION : [];
        $_SESSION = [];
        if (!$this->commitRegistered) {
            $this->commitRegistered = true;
            register_shutdown_function(fn() => $this->commit());
        }
        $this->enforceTimeouts();
    }

    /** Writes the session and closes it: what anyone puts in $_SESSION afterwards is never saved. */
    public function commit(): void
    {
        if ($this->testMode || !$this->started || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION = $this->data;
        session_write_close();
        $_SESSION = [];
        $this->started = false;
    }

    private function enforceTimeouts(): void
    {
        $now = time();
        $created = $this->data['_created'] ?? null;
        $last = $this->data['_last'] ?? null;
        if (
            ($created !== null && $now - (int)$created > $this->absoluteTimeout)
            || ($last !== null && $now - (int)$last > $this->idleTimeout)
        ) {
            $this->destroy();
            $this->start();
            return;
        }
        $this->data['_created'] ??= $now;
        $this->data['_last'] = $now;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function regenerate(): void
    {
        if ($this->testMode) {
            return;
        }
        session_regenerate_id(true);
    }

    public function destroy(): void
    {
        $this->data = [];
        if ($this->testMode) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
        $this->started = false;
    }

    /** Flash messages: shown once. */
    public function flash(string $type, string $message): void
    {
        $flashes = $this->data['_flash'] ?? [];
        $flashes[] = ['type' => $type, 'message' => $message];
        $this->data['_flash'] = $flashes;
    }

    /** @return list<array{type:string,message:string}> */
    public function pullFlashes(): array
    {
        $flashes = $this->data['_flash'] ?? [];
        unset($this->data['_flash']);
        return is_array($flashes) ? $flashes : [];
    }
}
