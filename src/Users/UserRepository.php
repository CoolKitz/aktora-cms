<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Users;

use Aktora\Core\Database;
use Aktora\I18n\PanelText;

final class UserRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM {users} WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByLogin(string $login): ?array
    {
        $login = mb_strtolower(trim($login));
        return $this->db->fetch('SELECT * FROM {users} WHERE LOWER(username) = ? OR LOWER(email) = ?', [$login, $login]);
    }

    /** @return array<string,mixed>|null */
    public function findByGoogleSub(string $sub): ?array
    {
        return $sub === '' ? null : $this->db->fetch('SELECT * FROM {users} WHERE google_sub = ?', [$sub]);
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->db->fetchAll('SELECT id, email, username, role, status, totp_enabled, last_login_at, created_at, has_password, google_sub, google_email, lang FROM {users} ORDER BY username ASC');
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM {users}');
    }

    public function countAdmins(): int
    {
        return (int)$this->db->value("SELECT COUNT(*) FROM {users} WHERE role = 'admin' AND status = 'active'");
    }

    public function create(string $email, string $username, string $passwordHash, string $role): int
    {
        $now = $this->db->now();
        return $this->db->insert('users', [
            'email' => mb_strtolower(trim($email)),
            'username' => trim($username),
            'password_hash' => $passwordHash,
            'password_set_at' => $now,
            'role' => $role,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @param array<string,mixed> $fields */
    public function update(int $id, array $fields): void
    {
        $fields['updated_at'] = $this->db->now();
        $this->db->update('users', $fields, ['id' => $id]);
    }

    public function delete(int $id): void
    {
        foreach ($this->db->fetchAll('SELECT id FROM {oauth_grants} WHERE user_id = ?', [$id]) as $g) {
            $this->db->delete('oauth_refresh_tokens', ['grant_id' => (int)$g['id']]);
            $this->db->delete('oauth_codes', ['grant_id' => (int)$g['id']]);
        }
        $this->db->delete('oauth_grants', ['user_id' => $id]);
        $this->db->delete('api_tokens', ['user_id' => $id]);
        $this->db->delete('user_invites', ['user_id' => $id]);
        $this->db->delete('password_resets', ['user_id' => $id]);
        $this->db->delete('login_links', ['user_id' => $id]);
        $this->db->delete('passkeys', ['user_id' => $id]);
        $this->db->delete('users', ['id' => $id]);
    }

    /** "Forgotten password" links and sign-in links stop working: they were sent for the credentials of before. */
    public function forgetPasswordResets(int $userId): void
    {
        $this->db->run('DELETE FROM {password_resets} WHERE user_id = ? AND used_at IS NULL', [$userId]);
        $this->db->run('DELETE FROM {login_links} WHERE user_id = ?', [$userId]);
    }

    /** Pending invitations and reset links stop working (the address they were sent to may no longer be the user's). */
    public function forgetEmailLinks(int $userId): void
    {
        $this->forgetPasswordResets($userId);
        $this->db->run('DELETE FROM {user_invites} WHERE user_id = ? AND used_at IS NULL', [$userId]);
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM {users} WHERE LOWER(email) = ?';
        $params = [mb_strtolower(trim($email))];
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        return (int)$this->db->value($sql, $params) > 0;
    }

    public function usernameExists(string $username, ?int $exceptId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM {users} WHERE LOWER(username) = ?';
        $params = [mb_strtolower(trim($username))];
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        return (int)$this->db->value($sql, $params) > 0;
    }

    /** @return list<string> */
    public static function validateUsername(string $username): array
    {
        $errors = [];
        if (preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username) !== 1) {
            $errors[] = PanelText::t('Il nome utente deve avere 3-60 caratteri: lettere, numeri, punto, trattino o underscore.');
        }
        return $errors;
    }

    /** @return list<string> */
    public static function validateEmail(string $email): array
    {
        $errors = [];
        if (mb_strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = PanelText::t('Indirizzo email non valido.');
        }
        return $errors;
    }
}
