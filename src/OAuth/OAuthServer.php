<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\OAuth;

use Aktora\Core\Database;
use Aktora\Mcp\Endpoint;
use Aktora\Mcp\TokenRepository;

/**
 * OAuth 2.1 authorization server for the MCP endpoint: public clients only (Dynamic Client Registration),
 * authorization code + PKCE S256, rotating refresh tokens, access tokens bound to the MCP resource.
 */
final class OAuthServer
{
    public const ACCESS_TTL = 3600;
    public const REFRESH_TTL = 30 * 86400;
    public const CODE_TTL = 300;
    public const REQUEST_TTL = 900;
    public const MAX_CLIENTS = 500;
    public const MAX_GRANTS_PER_USER = 20;
    public const MAX_PENDING_PER_CLIENT = 20;
    /** A registered client that never completes a connection is dropped after this long. */
    public const UNUSED_CLIENT_TTL = 3600;
    /** A client whose connections are all gone is forgotten after this long without use. */
    public const IDLE_CLIENT_TTL = 60 * 86400;

    /**
     * @param list<string> $redirectUris exact HTTPS redirect URIs a client may register (e.g. Claude's callback)
     */
    public function __construct(
        private Database $db,
        private TokenRepository $tokens,
        private array $redirectUris,
        private bool $allowLoopback,
    ) {
    }

    // ---- clients -----------------------------------------------------------

    /**
     * Validates a redirect URI for registration: HTTPS on an allowed host, or a loopback address (native apps).
     */
    public function redirectAllowed(string $uri): bool
    {
        if (strlen($uri) > 500 || preg_match('/[\x00-\x20\x7F"<>\\\\^`{|}]/', $uri) === 1) {
            return false;
        }
        $p = parse_url($uri);
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        if ($p['scheme'] === 'https') {
            // Exact callbacks only: a code must not land on any other page of an allowed site.
            return in_array($uri, $this->redirectUris, true);
        }
        return $p['scheme'] === 'http' && $this->allowLoopback && self::isLoopbackHost($p['host']);
    }

    /**
     * @param list<string> $redirectUris
     * @return string the new client_id
     */
    public function registerClient(string $name, array $redirectUris, string $ip): string
    {
        $clientId = 'aktc_' . bin2hex(random_bytes(16));
        $this->db->insert('oauth_clients', [
            'client_id' => $clientId,
            'name' => $name,
            'redirect_uris' => (string)json_encode($redirectUris, JSON_UNESCAPED_SLASHES),
            'created_ip' => mb_substr($ip, 0, 45),
            'created_at' => $this->db->now(),
        ]);
        return $clientId;
    }

    /**
     * Makes room for a new registration: clients that never completed a connection expire quickly, and at the cap
     * the oldest unused one is evicted, so that registration spam cannot lock out real clients.
     */
    public function makeRoomForClient(): bool
    {
        $this->db->run('DELETE FROM {oauth_clients} WHERE last_used_at IS NULL AND created_at < ?', [gmdate('Y-m-d H:i:s', time() - self::UNUSED_CLIENT_TTL)]);
        if ((int)$this->db->value('SELECT COUNT(*) FROM {oauth_clients}') < self::MAX_CLIENTS) {
            return true;
        }
        $oldest = $this->db->value('SELECT client_id FROM {oauth_clients} WHERE last_used_at IS NULL ORDER BY id LIMIT 1');
        if (!is_string($oldest)) {
            return false;
        }
        $this->db->delete('oauth_requests', ['client_id' => $oldest]);
        $this->db->delete('oauth_clients', ['client_id' => $oldest]);
        return true;
    }

    /** @return array<string,mixed>|null */
    public function client(string $clientId): ?array
    {
        // aegc_: clients registered before 0.57. TODO(rimozione 0.58.0).
        if (preg_match('/^(?:aktc|aegc)_[a-f0-9]{32}$/', $clientId) !== 1) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM {oauth_clients} WHERE client_id = ?', [$clientId]);
        if ($row === null) {
            return null;
        }
        $uris = json_decode((string)$row['redirect_uris'], true);
        $row['redirect_uris'] = is_array($uris) ? array_values(array_filter($uris, 'is_string')) : [];
        return $row;
    }

    /**
     * Exact match against the registered URIs; for loopback URIs the port is ignored (RFC 8252 §7.3), and the
     * URI must still pass today's policy (a host removed from the allowlist stops working).
     * @param array<string,mixed> $client
     */
    public function redirectMatches(array $client, string $uri): bool
    {
        if (!$this->redirectAllowed($uri)) {
            return false;
        }
        /** @var list<string> $registered */
        $registered = $client['redirect_uris'];
        if (in_array($uri, $registered, true)) {
            return true;
        }
        $p = parse_url($uri);
        if (!is_array($p) || ($p['scheme'] ?? '') !== 'http' || !self::isLoopbackHost(strtolower($p['host'] ?? ''))) {
            return false;
        }
        // Only the port may differ; everything else, path case included, must match exactly.
        $strip = static fn(string $u): string => (string)preg_replace('#^(http://(?:\[::1\]|[^/:?\[]+)):\d+#', '$1', $u);
        foreach ($registered as $r) {
            if ($strip($r) === $strip($uri)) {
                return true;
            }
        }
        return false;
    }

    // ---- authorization requests and codes ----------------------------------

    /** @param list<string> $scopes */
    public function storeRequest(string $clientId, string $redirectUri, ?string $state, string $challenge, array $scopes, string $resource): ?string
    {
        $this->db->run('DELETE FROM {oauth_requests} WHERE expires_at < ?', [$this->db->now()]);
        if ((int)$this->db->value('SELECT COUNT(*) FROM {oauth_requests} WHERE client_id = ?', [$clientId]) >= self::MAX_PENDING_PER_CLIENT) {
            return null;
        }
        $id = bin2hex(random_bytes(16));
        $this->db->insert('oauth_requests', [
            'id' => $id,
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $challenge,
            'scopes' => implode(' ', $scopes),
            'resource' => $resource,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::REQUEST_TTL),
        ]);
        return $id;
    }

    /** @return array<string,mixed>|null */
    public function request(string $id): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            return null;
        }
        return $this->db->fetch('SELECT * FROM {oauth_requests} WHERE id = ? AND expires_at > ?', [$id, $this->db->now()]);
    }

    /** Single use: returns false if another tab already consumed it. */
    public function consumeRequest(string $id): bool
    {
        return $this->db->delete('oauth_requests', ['id' => $id]) === 1;
    }

    /**
     * @param array<string,mixed> $req the pending request
     * @param list<string> $scopes the scopes the user approved
     * @return string the authorization code
     */
    public function approve(array $req, int $userId, array $scopes): string
    {
        $now = $this->db->now();
        return $this->db->transaction(function (Database $db) use ($req, $userId, $scopes, $now): string {
            $grantId = $db->insert('oauth_grants', [
                'client_id' => (string)$req['client_id'],
                'user_id' => $userId,
                'scopes' => implode(' ', $scopes),
                'resource' => (string)$req['resource'],
                'redirect_uri' => (string)$req['redirect_uri'],
                'created_at' => $now,
            ]);
            $code = bin2hex(random_bytes(32));
            $db->insert('oauth_codes', [
                'code_hash' => hash('sha256', $code),
                'grant_id' => $grantId,
                'client_id' => (string)$req['client_id'],
                'redirect_uri' => (string)$req['redirect_uri'],
                'code_challenge' => (string)$req['code_challenge'],
                'expires_at' => gmdate('Y-m-d H:i:s', time() + self::CODE_TTL),
            ]);
            $db->run('UPDATE {oauth_clients} SET last_used_at = ? WHERE client_id = ?', [$now, (string)$req['client_id']]);
            return $code;
        });
    }

    // ---- token endpoint ----------------------------------------------------

    /**
     * @return array<string,mixed> token response, or ['error' => ..., 'error_description' => ...]
     */
    public function exchangeCode(string $code, string $clientId, string $redirectUri, string $verifier, ?string $resource): array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $code) !== 1) {
            return self::err('invalid_grant', 'Codice non valido.');
        }
        $row = $this->db->fetch('SELECT * FROM {oauth_codes} WHERE code_hash = ?', [hash('sha256', $code)]);
        if ($row === null) {
            return self::err('invalid_grant', 'Codice non valido.');
        }
        if ($row['used_at'] !== null) {
            // Replay of a code: the first redemption may have been an attacker's, so kill the whole grant.
            $this->revokeGrant((int)$row['grant_id']);
            return self::err('invalid_grant', 'Codice già usato.');
        }
        $marked = $this->db->run('UPDATE {oauth_codes} SET used_at = ? WHERE code_hash = ? AND used_at IS NULL', [$this->db->now(), (string)$row['code_hash']])->rowCount();
        if ($marked !== 1) {
            $this->revokeGrant((int)$row['grant_id']);
            return self::err('invalid_grant', 'Codice già usato.');
        }
        if ((string)$row['expires_at'] <= $this->db->now()) {
            return self::err('invalid_grant', 'Codice scaduto.');
        }
        if (!hash_equals((string)$row['client_id'], $clientId) || !hash_equals((string)$row['redirect_uri'], $redirectUri)) {
            return self::err('invalid_grant', 'Client o redirect_uri non corrispondono.');
        }
        if (!self::pkceValid($verifier, (string)$row['code_challenge'])) {
            return self::err('invalid_grant', 'code_verifier non valido.');
        }
        $grant = $this->usableGrant((int)$row['grant_id']);
        if ($grant === null) {
            return self::err('invalid_grant', 'Autorizzazione non più valida.');
        }
        if ($resource !== null && Endpoint::normalize($resource) !== Endpoint::normalize((string)$grant['resource'])) {
            return self::err('invalid_target', 'resource non corrisponde.');
        }
        return $this->issue($grant);
    }

    /** @return array<string,mixed> */
    public function refresh(string $refreshToken, string $clientId, ?string $resource, ?string $scope): array
    {
        // aegr_: refresh tokens issued before 0.57. TODO(rimozione 0.58.0).
        if (preg_match('/^(?:aktr|aegr)_[a-f0-9]{64}$/', $refreshToken) !== 1) {
            return self::err('invalid_grant', 'Refresh token non valido.');
        }
        $row = $this->db->fetch('SELECT * FROM {oauth_refresh_tokens} WHERE token_hash = ?', [hash('sha256', $refreshToken)]);
        if ($row === null) {
            return self::err('invalid_grant', 'Refresh token non valido.');
        }
        if ($row['used_at'] !== null) {
            // Rotation: a refresh token is good once. Seeing it again means it leaked; end the connection.
            $this->revokeGrant((int)$row['grant_id']);
            return self::err('invalid_grant', 'Refresh token già usato: collegamento revocato.');
        }
        $marked = $this->db->run('UPDATE {oauth_refresh_tokens} SET used_at = ? WHERE token_hash = ? AND used_at IS NULL', [$this->db->now(), (string)$row['token_hash']])->rowCount();
        if ($marked !== 1) {
            $this->revokeGrant((int)$row['grant_id']);
            return self::err('invalid_grant', 'Refresh token già usato.');
        }
        if ((string)$row['expires_at'] <= $this->db->now()) {
            return self::err('invalid_grant', 'Refresh token scaduto.');
        }
        $grant = $this->usableGrant((int)$row['grant_id']);
        if ($grant === null || !hash_equals((string)$grant['client_id'], $clientId)) {
            return self::err('invalid_grant', 'Autorizzazione non più valida.');
        }
        if ($resource !== null && Endpoint::normalize($resource) !== Endpoint::normalize((string)$grant['resource'])) {
            return self::err('invalid_target', 'resource non corrisponde.');
        }
        $narrow = null;
        if ($scope !== null && trim($scope) !== '') {
            $granted = explode(' ', (string)$grant['scopes']);
            $narrow = array_values(array_intersect($granted, preg_split('/\s+/', trim($scope)) ?: []));
            if ($narrow === []) {
                return self::err('invalid_scope', 'Nessuno dei permessi richiesti è stato concesso.');
            }
        }
        return $this->issue($grant, $narrow);
    }

    /**
     * @param array<string,mixed> $grant
     * @param list<string>|null $scopes a subset of the grant's scopes (refresh with "scope")
     * @return array<string,mixed>
     */
    private function issue(array $grant, ?array $scopes = null): array
    {
        $scopes ??= array_values(array_filter(explode(' ', (string)$grant['scopes'])));
        $grantId = (int)$grant['id'];
        $access = $this->tokens->create(
            (int)$grant['user_id'],
            'OAuth: ' . mb_substr((string)($grant['client_name'] ?? ''), 0, 90),
            $scopes,
            gmdate('Y-m-d H:i:s', time() + self::ACCESS_TTL),
            $grantId,
            (string)$grant['resource'],
        );
        $refresh = 'aktr_' . bin2hex(random_bytes(32));
        $now = $this->db->now();
        $this->db->insert('oauth_refresh_tokens', [
            'token_hash' => hash('sha256', $refresh),
            'grant_id' => $grantId,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::REFRESH_TTL),
            'created_at' => $now,
        ]);
        $this->db->update('oauth_grants', ['last_used_at' => $now], ['id' => $grantId]);
        $this->db->run('UPDATE {oauth_clients} SET last_used_at = ? WHERE client_id = ?', [$now, (string)$grant['client_id']]);
        return [
            'access_token' => $access['token'],
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL,
            'refresh_token' => $refresh,
            'scope' => implode(' ', $scopes),
        ];
    }

    /**
     * A grant that can still produce tokens: not revoked, its user active and unchanged since it was approved.
     * @return array<string,mixed>|null
     */
    private function usableGrant(int $grantId): ?array
    {
        $g = $this->db->fetch(
            'SELECT g.*, c.name AS client_name, u.status AS user_status, u.auth_changed_at
             FROM {oauth_grants} g JOIN {users} u ON u.id = g.user_id LEFT JOIN {oauth_clients} c ON c.client_id = g.client_id
             WHERE g.id = ?',
            [$grantId]
        );
        if ($g === null || $g['revoked_at'] !== null || $g['user_status'] !== 'active') {
            return null;
        }
        if ($g['auth_changed_at'] !== null && (string)$g['auth_changed_at'] >= (string)$g['created_at']) {
            return null;
        }
        return $g;
    }

    // ---- revocation and listing --------------------------------------------

    public function revokeGrant(int $grantId): void
    {
        $now = $this->db->now();
        $this->db->run('UPDATE {oauth_grants} SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL', [$now, $grantId]);
        $this->db->run('UPDATE {api_tokens} SET revoked_at = ? WHERE grant_id = ? AND revoked_at IS NULL', [$now, $grantId]);
        $this->db->run('DELETE FROM {oauth_refresh_tokens} WHERE grant_id = ?', [$grantId]);
        $this->db->run('DELETE FROM {oauth_codes} WHERE grant_id = ?', [$grantId]);
    }

    /**
     * Changes what a connection may do, including the access tokens already issued to it (so the change holds
     * from the next call, not from the next hourly refresh); later refreshes use the new set.
     * @param list<string> $scopes
     */
    public function updateGrantScopes(int $grantId, array $scopes): void
    {
        $stored = implode(' ', $scopes);
        $this->db->transaction(function (Database $db) use ($grantId, $stored): void {
            $db->update('oauth_grants', ['scopes' => $stored], ['id' => $grantId]);
            $db->run('UPDATE {api_tokens} SET scopes = ? WHERE grant_id = ? AND revoked_at IS NULL', [$stored, $grantId]);
        });
    }

    public function revokeAll(): void
    {
        foreach ($this->db->fetchAll('SELECT id FROM {oauth_grants} WHERE revoked_at IS NULL') as $g) {
            $this->revokeGrant((int)$g['id']);
        }
    }

    /** RFC 7009: revoking either kind of token ends the whole connection. Unknown tokens are not an error. */
    public function revokeToken(string $token, string $clientId): void
    {
        $grantId = null;
        if (str_starts_with($token, 'aktr_') || str_starts_with($token, 'aegr_')) {
            $grantId = $this->db->value('SELECT grant_id FROM {oauth_refresh_tokens} WHERE token_hash = ?', [hash('sha256', $token)]);
        } elseif (str_starts_with($token, TokenRepository::PREFIX) || str_starts_with($token, TokenRepository::LEGACY_PREFIX)) {
            $grantId = $this->db->value('SELECT grant_id FROM {api_tokens} WHERE token_hash = ? AND grant_id IS NOT NULL', [hash('sha256', $token)]);
        }
        if ($grantId === null) {
            return;
        }
        $owner = $this->db->value('SELECT client_id FROM {oauth_grants} WHERE id = ?', [(int)$grantId]);
        if (is_string($owner) && hash_equals($owner, $clientId)) {
            $this->revokeGrant((int)$grantId);
        }
    }

    /** @return array<string,mixed>|null */
    public function grant(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM {oauth_grants} WHERE id = ?', [$id]);
    }

    /**
     * Connections that can still produce tokens: not revoked, approved after the last password/2FA/account
     * change, and holding a refresh token that has not expired.
     */
    private const USABLE = "g.revoked_at IS NULL AND u.status = 'active'
        AND (u.auth_changed_at IS NULL OR u.auth_changed_at < g.created_at)
        AND EXISTS (SELECT 1 FROM {oauth_refresh_tokens} r WHERE r.grant_id = g.id AND r.used_at IS NULL AND r.expires_at > ?)";

    public function countActiveGrants(int $userId): int
    {
        return (int)$this->db->value(
            'SELECT COUNT(*) FROM {oauth_grants} g JOIN {users} u ON u.id = g.user_id WHERE g.user_id = ? AND ' . self::USABLE,
            [$userId, $this->db->now()]
        );
    }

    /** @return list<array<string,mixed>> */
    public function grants(?int $userId): array
    {
        $sql = 'SELECT g.*, c.name AS client_name, u.username, u.role, CASE WHEN ' . self::USABLE . ' THEN 1 ELSE 0 END AS usable
                FROM {oauth_grants} g LEFT JOIN {oauth_clients} c ON c.client_id = g.client_id JOIN {users} u ON u.id = g.user_id';
        $params = [$this->db->now()];
        if ($userId !== null) {
            $sql .= ' WHERE g.user_id = ?';
            $params[] = $userId;
        }
        return $this->db->fetchAll($sql . ' ORDER BY g.revoked_at IS NOT NULL, g.id DESC LIMIT 100', $params);
    }

    /** Daily cleanup: expired codes, requests and refresh tokens; clients that never completed a connection. */
    public function purge(): int
    {
        $now = $this->db->now();
        $n = $this->db->run('DELETE FROM {oauth_codes} WHERE expires_at < ?', [$now])->rowCount();
        $n += $this->db->run('DELETE FROM {oauth_requests} WHERE expires_at < ?', [$now])->rowCount();
        $n += $this->db->run('DELETE FROM {oauth_refresh_tokens} WHERE expires_at < ? OR used_at < ?', [$now, gmdate('Y-m-d H:i:s', time() - 86400)])->rowCount();
        $n += $this->db->run('DELETE FROM {oauth_clients} WHERE last_used_at IS NULL AND created_at < ?', [gmdate('Y-m-d H:i:s', time() - self::UNUSED_CLIENT_TTL)])->rowCount();
        $n += $this->db->run(
            'DELETE FROM {oauth_clients} WHERE last_used_at < ? AND client_id NOT IN (SELECT client_id FROM {oauth_grants} WHERE revoked_at IS NULL)',
            [gmdate('Y-m-d H:i:s', time() - self::IDLE_CLIENT_TTL)]
        )->rowCount();
        $n += $this->db->run('DELETE FROM {api_tokens} WHERE grant_id IS NOT NULL AND expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 7 * 86400)])->rowCount();
        return $n;
    }

    // ---- helpers -----------------------------------------------------------

    public static function pkceValid(string $verifier, string $challenge): bool
    {
        if (preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier) !== 1) {
            return false;
        }
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return hash_equals($challenge, $computed);
    }

    /** Rate-limit identity: the address itself for IPv4, its /64 for IPv6 (one host usually owns a whole /64). */
    public static function clientNetwork(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return $ip;
        }
        return bin2hex(substr($bin, 0, 8)) . '::/64';
    }

    public static function isLoopbackHost(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** @return array{error:string, error_description:string} */
    private static function err(string $code, string $description): array
    {
        return ['error' => $code, 'error_description' => $description];
    }
}
