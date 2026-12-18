<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Auth;

use Aktora\Core\App;
use Aktora\I18n\PanelText;

/**
 * Sign-in with Google (OpenID Connect, authorization code with PKCE, state and nonce). Accounts are linked by
 * Google's subject id ("sub"), never by email, and only by the user themselves (profile, or the invitation page,
 * which proves they own the mailbox). Google never replaces Aktora's own second factor.
 *
 * The ID token comes straight from Google's token endpoint over HTTPS, authenticated with the client secret:
 * as Google's documentation states, its signature need not be checked again; issuer, audience, expiry and
 * nonce are.
 *
 * Google sends the browser back to /oauth/google/callback, outside /admin and without touching the session:
 * the session cookie is SameSite=Strict, so it is not sent on that cross-site navigation (and a new session
 * started there would replace it). That page moves on to /admin/login/google/finish with a same-site
 * navigation, where the session — and the state stored in it — is available again.
 */
final class GoogleLogin
{
    public const ORIGIN = 'https://accounts.google.com';
    public const AUTH_URL = self::ORIGIN . '/o/oauth2/v2/auth';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];
    public const PURPOSES = ['login', 'link', 'reauth', 'invite'];
    private const FLOW_TTL = 600;

    /** @var (callable(string, array<string,string>): (string|false))|null replaced in tests */
    private $http = null;

    public function __construct(private App $app)
    {
    }

    /** @param callable(string, array<string,string>): (string|false) $http */
    public function useHttp(callable $http): void
    {
        $this->http = $http;
    }

    public function clientId(): string
    {
        return $this->app->settings()->get('google_client_id', '');
    }

    /** Needs the Google credentials and the site address (the return address registered at Google). */
    public function configured(): bool
    {
        return $this->clientId() !== '' && $this->app->decryptSetting('google_client_secret') !== '' && $this->app->settings()->get('site_url', '') !== '';
    }

    /** The address to register in Google Cloud Console ("URI di reindirizzamento autorizzati"). */
    public function redirectUri(): string
    {
        return $this->app->panelLink('/oauth/google/callback');
    }

    /** A client id as Google issues them, or ''. */
    public static function validClientId(string $id): bool
    {
        return preg_match('/^[0-9]{6,30}-[a-z0-9]{10,64}\.apps\.googleusercontent\.com$/D', $id) === 1;
    }

    /**
     * Starts a round trip to Google for $purpose and returns the address to send the browser to.
     * @param array<string,int|string> $context what the purpose needs back (user id, invitation token)
     */
    public function start(string $purpose, array $context = []): string
    {
        $state = self::random();
        $nonce = self::random();
        $verifier = self::random() . self::random();
        $this->app->session()->set('google_flow', [
            'state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'purpose' => $purpose, 'context' => $context, 'at' => time(),
        ]);
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Completes the round trip: the state must match the one in this session (one use, 10 minutes), then the code
     * is exchanged and the ID token checked.
     * A wrong state leaves the flow in place: another site sending the browser here with made-up parameters must
     * not cancel a sign-in the user has under way ("state" is then false: not a failed attempt by this user).
     * @return array{ok: true, purpose: string, context: array<string,int|string>, sub: string, email: string}|array{ok: false, error: string, state: bool}
     */
    public function finish(string $state, string $code, string $error = ''): array
    {
        $flow = $this->app->session()->get('google_flow');
        if (!is_array($flow) || !is_string($flow['state'] ?? null) || $state === '' || !hash_equals($flow['state'], $state)) {
            return ['ok' => false, 'error' => PanelText::t('La richiesta è scaduta o non è partita da questa finestra. Riprova.'), 'state' => false];
        }
        $this->app->session()->remove('google_flow');
        if (time() - (int)($flow['at'] ?? 0) > self::FLOW_TTL || !in_array($flow['purpose'] ?? '', self::PURPOSES, true)) {
            return ['ok' => false, 'error' => PanelText::t('La richiesta è scaduta. Riprova.'), 'state' => true];
        }
        if ($error !== '') {
            return ['ok' => false, 'error' => $error === 'access_denied' ? PanelText::t('Accesso con Google annullato.') : PanelText::t('Google non ha completato l\'accesso. Riprova.'), 'state' => true];
        }
        if ($code === '' || strlen($code) > 2048 || !$this->configured()) {
            return ['ok' => false, 'error' => PanelText::t('Google non ha completato l\'accesso. Riprova.'), 'state' => true];
        }
        $body = $this->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => $this->clientId(),
            'client_secret' => $this->app->decryptSetting('google_client_secret'),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
            'code_verifier' => (string)$flow['verifier'],
        ]);
        $json = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($json) || !is_string($json['id_token'] ?? null)) {
            $this->app->logger()->warning('Google token exchange failed', ['error' => is_array($json) && is_string($json['error'] ?? null) ? mb_substr($json['error'], 0, 60) : 'no response']);
            return ['ok' => false, 'error' => PanelText::t('Non è stato possibile completare l\'accesso con Google. Controlla le credenziali in Impostazioni e riprova.'), 'state' => true];
        }
        $claims = self::claims($json['id_token']);
        $problem = $claims === null ? 'malformed' : self::problem($claims, $this->clientId(), (string)$flow['nonce'], time());
        if ($problem !== null || $claims === null) {
            $this->app->logger()->warning('Google ID token rejected', ['reason' => $problem]);
            return ['ok' => false, 'error' => PanelText::t('Google ha risposto con dati non validi. Riprova.'), 'state' => true];
        }
        /** @var array<string,int|string> $context */
        $context = is_array($flow['context'] ?? null) ? $flow['context'] : [];
        return ['ok' => true, 'purpose' => (string)$flow['purpose'], 'context' => $context, 'sub' => (string)$claims['sub'], 'email' => mb_substr((string)($claims['email'] ?? ''), 0, 191)];
    }

    /**
     * The payload of a JWT (no signature check: see the class comment), or null.
     * @return array<string,mixed>|null
     */
    public static function claims(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3 || strlen($jwt) > 16384) {
            return null;
        }
        $header = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        $payload = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'RS256' || !is_array($payload)) {
            return null;
        }
        return $payload;
    }

    /**
     * Why these claims cannot be accepted, or null when they can.
     * @param array<string,mixed> $c
     */
    public static function problem(array $c, string $clientId, string $nonce, int $now): ?string
    {
        $aud = $c['aud'] ?? null;
        return match (true) {
            !in_array($c['iss'] ?? null, self::ISSUERS, true) => 'issuer',
            !(is_string($aud) ? $aud === $clientId : (is_array($aud) && in_array($clientId, $aud, true) && ($c['azp'] ?? null) === $clientId)) => 'audience',
            !is_int($c['exp'] ?? null) || $c['exp'] < $now - 60 => 'expired',
            !is_int($c['iat'] ?? null) || $c['iat'] > $now + 300 => 'issued_at',
            !is_string($c['nonce'] ?? null) || !hash_equals($nonce, $c['nonce']) => 'nonce',
            !is_string($c['sub'] ?? null) || preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $c['sub']) !== 1 => 'subject',
            ($c['email_verified'] ?? false) !== true || !is_string($c['email'] ?? null) => 'email_not_verified',
            default => null,
        };
    }

    /** @param array<string,string> $fields */
    private function post(string $url, array $fields): string|false
    {
        return $this->http !== null ? ($this->http)($url, $fields) : \Aktora\Forms\Turnstile::httpPost($url, $fields);
    }

    private static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
