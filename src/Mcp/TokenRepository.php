<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Mcp;

use Aktora\Core\Database;

final class TokenRepository
{
    public const PREFIX = 'akt_';
    /** Tokens made before 0.57. TODO(rimozione 0.58.0): from then they must be created again. */
    public const LEGACY_PREFIX = 'aeg_';
    public const MAX_PER_USER = 20;

    public function __construct(private Database $db)
    {
    }

    /**
     * @param list<string> $scopes
     * @return array{id:int, token:string} the plaintext token, to be shown once and never stored
     */
    public function create(int $userId, string $name, array $scopes, ?string $expiresAt, ?int $grantId = null, ?string $resource = null): array
    {
        $token = self::PREFIX . bin2hex(random_bytes(24));
        $id = $this->db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => $name,
            'token_hash' => self::hash($token),
            'token_hint' => substr($token, 0, 8) . '…' . substr($token, -4),
            'scopes' => implode(' ', $scopes),
            'expires_at' => $expiresAt,
            'created_at' => $this->db->now(),
            'grant_id' => $grantId,
            'resource' => $resource,
        ]);
        return ['id' => $id, 'token' => $token];
    }

    /**
     * Resolves a presented token to its row joined with the owner's account fields. Revoked, expired and
     * malformed tokens resolve to null; account checks (status, role, 2FA) are left to the caller.
     * Personal tokens (grant_id NULL) and OAuth access tokens (grant_id set) are both found here.
     * @return array<string,mixed>|null
     */
    public function findUsable(string $token): ?array
    {
        if (preg_match('/^(?:' . self::PREFIX . '|' . self::LEGACY_PREFIX . ')[a-f0-9]{48}$/', $token) !== 1) {
            return null;
        }
        $row = $this->db->fetch(
            'SELECT t.*, u.username, u.role, u.status AS user_status, u.totp_enabled, u.auth_changed_at
             FROM {api_tokens} t JOIN {users} u ON u.id = t.user_id WHERE t.token_hash = ?',
            [self::hash($token)]
        );
        if ($row === null || !hash_equals((string)$row['token_hash'], self::hash($token))) {
            return null;
        }
        $now = $this->db->now();
        if ($row['revoked_at'] !== null || ($row['expires_at'] !== null && (string)$row['expires_at'] <= $now)) {
            return null;
        }
        // A password change, 2FA reset or admin edit of the account also retires the tokens issued before it.
        if ($row['auth_changed_at'] !== null && (string)$row['auth_changed_at'] >= (string)$row['created_at']) {
            return null;
        }
        return $row;
    }

    /** Records the last use, at most once a minute per token to spare the database. */
    public function touch(int $id, string $ip, ?string $lastUsedAt): void
    {
        $now = $this->db->now();
        if ($lastUsedAt !== null && strtotime($now . ' UTC') - (int)strtotime($lastUsedAt . ' UTC') < 60) {
            return;
        }
        $this->db->update('api_tokens', ['last_used_at' => $now, 'last_used_ip' => mb_substr($ip, 0, 45)], ['id' => $id]);
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM {api_tokens} WHERE id = ?', [$id]);
    }

    /** @return list<array<string,mixed>> */
    public function forUser(int $userId): array
    {
        return $this->db->fetchAll(
            'SELECT t.*, u.username, u.role FROM {api_tokens} t JOIN {users} u ON u.id = t.user_id WHERE t.user_id = ? AND t.grant_id IS NULL ORDER BY t.id DESC',
            [$userId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->db->fetchAll('SELECT t.*, u.username, u.role FROM {api_tokens} t JOIN {users} u ON u.id = t.user_id WHERE t.grant_id IS NULL ORDER BY t.id DESC');
    }

    public function countActive(int $userId): int
    {
        return (int)$this->db->value(
            'SELECT COUNT(*) FROM {api_tokens} WHERE user_id = ? AND grant_id IS NULL AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > ?)',
            [$userId, $this->db->now()]
        );
    }

    /**
     * Changes the permissions of a token in place: the next call made with it already uses the new set
     * (McpController reads scopes from the row on every request).
     * @param list<string> $scopes
     */
    public function updateScopes(int $id, array $scopes): void
    {
        $this->db->update('api_tokens', ['scopes' => implode(' ', $scopes)], ['id' => $id]);
    }

    public function revoke(int $id): void
    {
        $this->db->run('UPDATE {api_tokens} SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL', [$this->db->now(), $id]);
    }

    public function revokeAll(): void
    {
        $this->db->run('UPDATE {api_tokens} SET revoked_at = ? WHERE revoked_at IS NULL', [$this->db->now()]);
    }

    public function revokeAllForUser(int $userId): void
    {
        $this->db->run('UPDATE {api_tokens} SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', [$this->db->now(), $userId]);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
