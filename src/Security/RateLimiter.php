<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

use Aktora\Core\Database;

final class RateLimiter
{
    /** $secret (the installation's app key) keys the hashes: a stored row never gives back the IP or name it counts. */
    public function __construct(private Database $db, private string $secret = '')
    {
    }

    /**
     * Returns seconds remaining in lockout, or 0 if the action is allowed.
     */
    public function retryAfter(string $bucket, string $identifier, int $maxAttempts, int $windowSeconds, int $lockoutSeconds): int
    {
        $key = $this->key($bucket, $identifier);
        $row = $this->db->fetch('SELECT attempts, first_at, locked_until FROM {rate_limits} WHERE key_hash = ?', [$key]);
        if ($row === null) {
            return 0;
        }
        $now = time();
        if ($row['locked_until'] !== null && (int)$row['locked_until'] > $now) {
            return (int)$row['locked_until'] - $now;
        }
        if ($now - (int)$row['first_at'] > $windowSeconds) {
            return 0;
        }
        if ((int)$row['attempts'] >= $maxAttempts) {
            $until = $now + $lockoutSeconds;
            $this->db->update('rate_limits', ['locked_until' => $until], ['key_hash' => $key]);
            return $lockoutSeconds;
        }
        return 0;
    }

    public function hit(string $bucket, string $identifier, int $windowSeconds): void
    {
        $this->consume($bucket, $identifier, 1, $windowSeconds);
    }

    /** Adds $amount to a counter that restarts $windowSeconds after its first use (quotas: pages, kilobytes…). */
    public function consume(string $bucket, string $identifier, int $amount, int $windowSeconds): void
    {
        $key = $this->key($bucket, $identifier);
        $now = time();
        $row = $this->db->fetch('SELECT attempts, first_at FROM {rate_limits} WHERE key_hash = ?', [$key]);
        if ($row === null) {
            try {
                $this->db->insert('rate_limits', ['key_hash' => $key, 'attempts' => $amount, 'first_at' => $now, 'locked_until' => null]);
                return;
            } catch (\PDOException) {
                // Another request created the row meanwhile: count on it.
                $row = $this->db->fetch('SELECT attempts, first_at FROM {rate_limits} WHERE key_hash = ?', [$key]);
                if ($row === null) {
                    return;
                }
            }
        }
        if ($now - (int)$row['first_at'] > $windowSeconds) {
            $this->db->update('rate_limits', ['attempts' => $amount, 'first_at' => $now, 'locked_until' => null], ['key_hash' => $key]);
            return;
        }
        $this->db->update('rate_limits', ['attempts' => (int)$row['attempts'] + $amount], ['key_hash' => $key]);
    }

    /** Current value of a consume() counter, 0 once its window is over. */
    public function used(string $bucket, string $identifier, int $windowSeconds): int
    {
        $row = $this->db->fetch('SELECT attempts, first_at FROM {rate_limits} WHERE key_hash = ?', [$this->key($bucket, $identifier)]);
        if ($row === null || time() - (int)$row['first_at'] > $windowSeconds) {
            return 0;
        }
        return (int)$row['attempts'];
    }

    public function clear(string $bucket, string $identifier): void
    {
        $this->db->delete('rate_limits', ['key_hash' => $this->key($bucket, $identifier)]);
    }

    public function purgeOlderThan(int $seconds): void
    {
        $this->db->run('DELETE FROM {rate_limits} WHERE first_at < ? AND (locked_until IS NULL OR locked_until < ?)', [time() - $seconds, time()]);
    }

    /**
     * The stored key of a counter. Keyed with the installation's secret: a plain hash of an IP could be reversed by
     * trying the 256 endings of an address already shortened elsewhere. An IPv6 address counts as its /64, the block
     * one connection usually owns, so changing address inside it does not reset the limits.
     */
    private function key(string $bucket, string $identifier): string
    {
        $bin = @inet_pton($identifier);
        if ($bin !== false && strlen($bin) === 16) {
            $identifier = bin2hex(substr($bin, 0, 8)) . '::/64';
        }
        $data = $bucket . "\0" . mb_strtolower($identifier);
        return $this->secret !== '' ? hash_hmac('sha256', $data, $this->secret) : hash('sha256', $data);
    }
}
