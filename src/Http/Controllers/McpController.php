<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Mcp\Endpoint;
use Aktora\Mcp\Scopes;
use Aktora\Mcp\Server;
use Aktora\Mcp\Tools;

/**
 * POST /mcp: the MCP endpoint for AI assistants. Authenticated only by a personal access token in the
 * Authorization header; no cookie or session is read or created, so CSRF does not apply.
 */
final class McpController extends BaseController
{
    private const AUTH_FAILURES = 20;
    private const AUTH_WINDOW = 900;
    private const CALLS_PER_MINUTE = 120;
    /**
     * Past SMALL_BODY a legitimate message is a few long strings (a file in base64, a page's code), never many values:
     * json_decode spends tens of bytes on each value, so 9 MB of numbers would need more than 128 MB of memory.
     */
    private const SMALL_BODY = 1024 * 1024;
    private const MAX_VALUES = 10_000;

    /** @param array<string,string> $params */
    public function handle(Request $request, array $params): Response
    {
        if (!Endpoint::transportAllowed($request)) {
            return self::error(403, 'HTTPS richiesto.');
        }
        // A browser page on another site must not reach the endpoint (the token is still required either way).
        $origin = $request->header('origin');
        if ($origin !== null && $origin !== '' && !$this->sameOrigin($origin, $request)) {
            return self::error(403, 'Origine non consentita.');
        }

        $limiter = $this->app->limiter();
        $token = null;
        if (preg_match('/^Bearer\s+(\S{1,200})$/i', trim($request->header('authorization', '') ?? ''), $m) === 1) {
            $token = $this->app->tokens()->findUsable($m[1]);
        }
        if ($token !== null && !$this->accountUsable($token)) {
            $token = null;
        }
        // OAuth access tokens are bound to this resource (RFC 8707): one issued for another URL is refused.
        if (
            $token !== null && $token['resource'] !== null
            && Endpoint::normalize((string)$token['resource']) !== Endpoint::normalize(Endpoint::resource($request))
        ) {
            $token = null;
        }
        if ($token === null) {
            // Always a 401 with the sign-in pointer: clients (claude.ai from shared addresses) rediscover OAuth
            // from it. Tokens have 192 random bits, so the per-address counter only keeps the audit log readable.
            $limited = $limiter->retryAfter('mcp-auth', $request->ip, self::AUTH_FAILURES, self::AUTH_WINDOW, self::AUTH_WINDOW) > 0;
            if (!$limited) {
                $limiter->hit('mcp-auth', $request->ip, self::AUTH_WINDOW);
                if ($request->header('authorization') !== null) {
                    $this->app->audit()->record(null, 'mcp.auth_failed', null, null, $request->ip, $request->userAgent());
                }
            }
            // The resource_metadata pointer is how OAuth clients (claude.ai, Claude Desktop) discover sign-in.
            $challenge = 'Bearer realm="aktora", resource_metadata="' . Endpoint::resourceMetadataUrl($request) . '"';
            if ($request->header('authorization') !== null) {
                $challenge .= ', error="invalid_token"';
            }
            return self::error(401, 'Token mancante, non valido, scaduto o revocato.')->withHeader('WWW-Authenticate', $challenge);
        }

        $tokenId = (int)$token['id'];
        // OAuth access tokens rotate every hour: limits and quotas follow the connection (grant), not the token.
        $quotaKey = $token['grant_id'] !== null ? 'g' . (int)$token['grant_id'] : (string)$tokenId;
        if ($limiter->retryAfter('mcp', $quotaKey, self::CALLS_PER_MINUTE, 60, 60) > 0) {
            return self::error(429, 'Troppe richieste con questo token: rallenta.')->withHeader('Retry-After', '60');
        }
        $limiter->hit('mcp', $quotaKey, 60);

        if (!str_starts_with(strtolower($request->header('content-type', '') ?? ''), 'application/json')) {
            return self::error(415, 'Il corpo deve essere JSON (Content-Type: application/json).');
        }
        $body = $request->rawBody($this->maxBodyBytes());
        if ($body === null || (strlen($body) > self::SMALL_BODY && self::tooManyValues($body))) {
            return self::error(413, 'Richiesta troppo grande.');
        }
        $this->app->tokens()->touch($tokenId, $request->ip, $token['last_used_at'] !== null ? (string)$token['last_used_at'] : null);

        try {
            $message = json_decode($body, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return self::json(Server::error(null, Server::PARSE_ERROR, 'JSON non valido.'));
        }

        $principal = [
            'token_id' => $tokenId,
            'token_name' => (string)$token['name'],
            'quota_key' => $quotaKey,
            'user_id' => (int)$token['user_id'],
            'username' => (string)$token['username'],
            'role' => (string)$token['role'],
            'scopes' => Scopes::effective(Scopes::parse((string)$token['scopes']), (string)$token['role']),
        ];
        $server = new Server($this->app, new Tools($this->app, $principal, $request));
        $response = $server->handle($message);
        if ($response === null) {
            return self::noStore(new Response('', 202));
        }
        return self::json($response);
    }

    /**
     * GET would open a server-sent event stream: this server has nothing to push.
     * @param array<string,string> $params
     */
    public function methodNotAllowed(Request $request, array $params): Response
    {
        return self::error(405, 'Usa POST.')->withHeader('Allow', 'POST');
    }

    /** @param array<string,mixed> $token */
    private function accountUsable(array $token): bool
    {
        if ($token['user_status'] !== 'active') {
            return false;
        }
        // Accounts that must use 2FA cannot act through a token until 2FA is set up; nor, when their role requires
        // a passkey, until they have added one (their tokens wait, and work again as soon as they do).
        if ($this->app->auth()->requires2fa((string)$token['role']) && (int)$token['totp_enabled'] !== 1) {
            return false;
        }
        return !$this->app->auth()->requiresPasskey((string)$token['role']) || $this->app->passkeys()->count((int)$token['user_id']) > 0 || $this->app->passkeyGrace();
    }

    private function sameOrigin(string $origin, Request $request): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);
        $expected = $request->header('host', '') ?? '';
        return is_string($host) && strcasecmp($host . ($port !== null && $port !== false ? ':' . $port : ''), $expected) === 0;
    }

    /**
     * Whether the JSON holds more than MAX_VALUES values, counted cheaply before decoding: the separators outside
     * strings plus the strings themselves. Stops as soon as the limit is passed.
     */
    private static function tooManyValues(string $body): bool
    {
        $values = 0;
        $pos = 0;
        $len = strlen($body);
        while ($pos < $len) {
            $quote = strpos($body, '"', $pos);
            $end = $quote === false ? $len : $quote;
            foreach ([',', '[', '{'] as $c) {
                $values += substr_count($body, $c, $pos, $end - $pos);
            }
            if ($values > self::MAX_VALUES) {
                return true;
            }
            if ($quote === false) {
                return false;
            }
            // Skip the string: it ends at the first quote not escaped by an odd run of backslashes.
            $pos = $quote + 1;
            do {
                $close = strpos($body, '"', $pos);
                if ($close === false) {
                    return false; // broken JSON: json_decode reports it
                }
                $slashes = 0;
                while ($close - 1 - $slashes >= $pos && $body[$close - 1 - $slashes] === '\\') {
                    $slashes++;
                }
                $pos = $close + 1;
            } while ($slashes % 2 === 1);
            $values++;
        }
        return $values > self::MAX_VALUES;
    }

    /** Enough for the largest MCP upload in base64, and for a page with all four code fields full. */
    private function maxBodyBytes(): int
    {
        return max(10 * 1024 * 1024, intdiv(Tools::MAX_UPLOAD_BYTES * 4, 3) + 1024 * 1024);
    }

    /** @param array<string,mixed> $data */
    private static function json(array $data): Response
    {
        return self::noStore(Response::json($data));
    }

    private static function error(int $status, string $message): Response
    {
        return self::noStore(Response::json(Server::error(null, -32000, $message), $status));
    }

    private static function noStore(Response $r): Response
    {
        return $r->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex');
    }
}
