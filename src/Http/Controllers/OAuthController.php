<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Mcp\Endpoint;
use Aktora\Mcp\Scopes;
use Aktora\OAuth\OAuthServer;
use Aktora\Security\SecurityHeaders;
use Aktora\I18n\PanelText;

/**
 * OAuth 2.1 for remote MCP clients (claude.ai, Claude Desktop/mobile, Claude Code): discovery metadata,
 * Dynamic Client Registration, authorization with consent, token and revocation endpoints.
 */
final class OAuthController extends BaseController
{
    private const REGISTER_PER_HOUR = 20;
    private const AUTHORIZE_PER_10_MIN = 60;
    private const TOKEN_FAILURES = 30;

    // ---- discovery ---------------------------------------------------------

    /**
     * RFC 9728 protected resource metadata.
     * @param array<string,string> $params
     */
    public function protectedResource(Request $request, array $params): Response
    {
        if (!$this->enabled()) {
            return $this->notFound();
        }
        return self::json([
            'resource' => Endpoint::resource($request),
            'authorization_servers' => [Endpoint::base($request)],
            'scopes_supported' => Scopes::all(),
            'bearer_methods_supported' => ['header'],
            'resource_name' => $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME),
        ])->withHeader('Access-Control-Allow-Origin', '*');
    }

    /**
     * RFC 8414 authorization server metadata.
     * @param array<string,string> $params
     */
    public function serverMetadata(Request $request, array $params): Response
    {
        if (!$this->enabled()) {
            return $this->notFound();
        }
        $base = Endpoint::base($request);
        return self::json([
            'issuer' => $base,
            // The consent page needs the panel session: on the panel's own address when it has one.
            'authorization_endpoint' => ($this->app->panelAddress()->active() ? $this->app->panelAddress()->url() : $base) . '/oauth/authorize',
            'token_endpoint' => $base . '/oauth/token',
            'registration_endpoint' => $base . '/oauth/register',
            'revocation_endpoint' => $base . '/oauth/revoke',
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => Scopes::all(),
            'authorization_response_iss_parameter_supported' => true,
        ])->withHeader('Access-Control-Allow-Origin', '*');
    }

    // ---- registration ------------------------------------------------------

    /**
     * RFC 7591 Dynamic Client Registration (public clients only).
     * @param array<string,string> $params
     */
    public function register(Request $request, array $params): Response
    {
        if (($guard = $this->guard($request)) !== null) {
            return $guard;
        }
        $limiter = $this->app->limiter();
        $net = OAuthServer::clientNetwork($request->ip);
        if ($limiter->retryAfter('oauth-register', $net, self::REGISTER_PER_HOUR, 3600, 3600) > 0) {
            return self::oauthError('slow_down', 'Troppe registrazioni da questo indirizzo.', 429);
        }
        $limiter->hit('oauth-register', $net, 3600);
        $body = $request->rawBody(16 * 1024);
        $meta = $body !== null ? json_decode($body, true) : null;
        if (!is_array($meta) || array_is_list($meta)) {
            return self::oauthError('invalid_client_metadata', 'Il corpo deve essere un oggetto JSON (max 16 KB).');
        }
        $uris = $meta['redirect_uris'] ?? null;
        if (!is_array($uris) || $uris === [] || count($uris) > 5 || !array_is_list($uris)) {
            return self::oauthError('invalid_redirect_uri', 'Servono da 1 a 5 redirect_uris.');
        }
        foreach ($uris as $u) {
            if (!is_string($u) || !$this->oauth()->redirectAllowed($u)) {
                return self::oauthError('invalid_redirect_uri', 'redirect_uri non consentito da questo sito: ' . (is_string($u) ? mb_substr($u, 0, 200) : ''));
            }
        }
        // Only public clients exist here: any other requested auth method is overridden to "none" (RFC 7591 §3.2.1).
        foreach (['grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code']] as $field => $allowed) {
            if (!isset($meta[$field])) {
                continue;
            }
            $values = $meta[$field];
            if (!is_array($values) || array_filter($values, fn($v) => !is_string($v)) !== [] || array_diff($values, $allowed) !== []) {
                return self::oauthError('invalid_client_metadata', "$field non supportato.");
            }
        }
        if (!$this->oauth()->makeRoomForClient()) {
            return self::oauthError('temporarily_unavailable', 'Troppi client registrati: riprova più tardi.', 503);
        }
        $name = self::cleanName(is_string($meta['client_name'] ?? null) ? $meta['client_name'] : '');
        /** @var list<string> $uris */
        $clientId = $this->oauth()->registerClient($name, $uris, $request->ip);
        $this->app->audit()->record(null, 'oauth.client_register', 'oauth_client', $clientId, $request->ip, $request->userAgent(), ['name' => $name, 'redirect_uris' => $uris]);
        return self::json([
            'client_id' => $clientId,
            'client_id_issued_at' => time(),
            'client_name' => $name,
            'redirect_uris' => $uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], 201);
    }

    // ---- authorization -----------------------------------------------------

    /**
     * Validates the request, stores it and shows a page on our own origin from which the user continues to
     * login and consent (cookies are SameSite=Strict: they only come along on a same-site navigation).
     * @param array<string,string> $params
     */
    public function authorize(Request $request, array $params): Response
    {
        if (($guard = $this->guard($request)) !== null) {
            return $guard;
        }
        $limiter = $this->app->limiter();
        $net = OAuthServer::clientNetwork($request->ip);
        if ($limiter->retryAfter('oauth-authorize', $net, self::AUTHORIZE_PER_10_MIN, 600, 600) > 0) {
            return $this->page('admin/oauth_error', ['message' => PanelText::t('Troppe richieste di autorizzazione: riprova tra qualche minuto.')], 429);
        }
        $limiter->hit('oauth-authorize', $net, 600);
        $q = static fn(string $k): string => $request->queryString($k);
        $client = $this->oauth()->client($q('client_id'));
        $redirect = $q('redirect_uri');
        // Without a trustworthy redirect target the error is shown here, never sent anywhere (RFC 6749 §4.1.2.1).
        if ($client === null) {
            return $this->page('admin/oauth_error', ['message' => PanelText::t('Applicazione sconosciuta: ricollega il connettore da Claude.')], 400);
        }
        if ($redirect === '' || !$this->oauth()->redirectMatches($client, $redirect)) {
            return $this->page('admin/oauth_error', ['message' => PanelText::t('Indirizzo di ritorno non registrato per questa applicazione.')], 400);
        }
        $state = $q('state');
        $fail = fn(string $error, string $description): Response => $this->redirectToClient($redirect, ['error' => $error, 'error_description' => $description, 'state' => $state], $request);
        if (strlen($state) > 500) {
            return $this->page('admin/oauth_error', ['message' => PanelText::t('Parametro state troppo lungo.')], 400);
        }
        if ($q('response_type') !== 'code') {
            return $fail('unsupported_response_type', 'Solo response_type=code.');
        }
        $challenge = $q('code_challenge');
        if ($q('code_challenge_method') !== 'S256' || preg_match('/^[A-Za-z0-9\-_]{43}$/', $challenge) !== 1) {
            return $fail('invalid_request', 'PKCE S256 obbligatorio.');
        }
        $resource = Endpoint::resource($request);
        if ($q('resource') !== '' && Endpoint::normalize($q('resource')) !== Endpoint::normalize($resource)) {
            return $fail('invalid_target', 'Questo server rilascia token solo per ' . $resource . '.');
        }
        $scopes = Scopes::all();
        if ($q('scope') !== '') {
            $scopes = array_values(array_intersect(Scopes::all(), preg_split('/\s+/', trim($q('scope'))) ?: []));
            if ($scopes === []) {
                return $fail('invalid_scope', 'Nessun permesso riconosciuto.');
            }
        }
        $id = $this->oauth()->storeRequest((string)$client['client_id'], $redirect, $state !== '' ? $state : null, $challenge, $scopes, $resource);
        if ($id === null) {
            return $fail('temporarily_unavailable', 'Troppe richieste in sospeso per questa applicazione.');
        }
        return $this->page('admin/oauth_continue', [
            'clientName' => (string)$client['name'],
            'redirectHost' => self::host($redirect),
            'continueUrl' => '/admin/oauth/consent/' . $id,
        ]);
    }

    /** @param array<string,string> $params */
    public function consent(Request $request, array $params): Response
    {
        $req = $this->oauth()->request($params['id']);
        $client = $req !== null ? $this->oauth()->client((string)$req['client_id']) : null;
        if ($req === null || $client === null) {
            return $this->page('admin/oauth_error', ['message' => PanelText::t('Richiesta di autorizzazione scaduta o già usata: riprova da Claude.')], 410);
        }
        $user = $this->app->auth()->user() ?? [];
        $offered = array_values(array_intersect(explode(' ', (string)$req['scopes']), Scopes::forRole((string)($user['role'] ?? ''))));
        $redirect = (string)$req['redirect_uri'];
        $response = $this->render('admin/oauth_consent', [
            'requestId' => (string)$req['id'],
            'clientName' => (string)$client['name'],
            'clientId' => (string)$client['client_id'],
            'redirectHost' => self::host($redirect),
            'loopback' => OAuthServer::isLoopbackHost(self::host($redirect)),
            'offered' => $offered,
            'scopeLabel' => fn(string $s) => Scopes::label($s),
            'tooMany' => $this->oauth()->countActiveGrants((int)($user['id'] ?? 0)) >= OAuthServer::MAX_GRANTS_PER_USER,
        ]);
        // The decision redirects to the client: the form's CSP must allow that origin as a navigation target.
        return $response->withHeader('Content-Security-Policy', SecurityHeaders::adminCsp($this->app->nonce(), [], [self::origin($redirect)]));
    }

    /** @param array<string,string> $params */
    public function decide(Request $request, array $params): Response
    {
        $req = $this->oauth()->request($params['id']);
        if ($req === null || !$this->oauth()->consumeRequest((string)$req['id'])) {
            return $this->page('admin/oauth_error', ['message' => PanelText::t('Richiesta di autorizzazione scaduta o già usata: riprova da Claude.')], 410);
        }
        $redirect = (string)$req['redirect_uri'];
        $state = $req['state'] !== null ? (string)$req['state'] : '';
        $user = $this->app->auth()->user() ?? [];
        $userId = (int)($user['id'] ?? 0);
        $client = $this->oauth()->client((string)$req['client_id']);
        if ($client === null || !$this->oauth()->redirectMatches($client, $redirect)) {
            return $this->page('admin/oauth_error', ['message' => PanelText::t('Applicazione non più valida.')], 400);
        }
        $posted = $request->post['scopes'] ?? [];
        $chosen = is_array($posted) ? array_values(array_filter($posted, 'is_string')) : [];
        $scopes = array_values(array_intersect(explode(' ', (string)$req['scopes']), Scopes::forRole((string)($user['role'] ?? '')), $chosen));

        if ($request->postString('decision') === 'approve' && $this->oauth()->countActiveGrants($userId) >= OAuthServer::MAX_GRANTS_PER_USER) {
            $this->audit($request, 'oauth.deny', 'oauth_client', (string)$req['client_id'], ['client' => $client['name'], 'reason' => 'max_grants']);
            return $this->redirectToClient($redirect, ['error' => 'access_denied', 'error_description' => ('Limite di applicazioni collegate raggiunto: scollegane una in ' . \Aktora\Core\Brand::NAME . '.'), 'state' => $state], $request);
        }
        if ($request->postString('decision') !== 'approve' || $scopes === []) {
            $this->audit($request, 'oauth.deny', 'oauth_client', (string)$req['client_id'], ['client' => $client['name']]);
            return $this->redirectToClient($redirect, ['error' => 'access_denied', 'error_description' => 'Accesso negato dall\'utente.', 'state' => $state], $request);
        }
        $code = $this->oauth()->approve($req, $userId, $scopes);
        $this->audit($request, 'oauth.approve', 'oauth_client', (string)$req['client_id'], ['client' => $client['name'], 'scopes' => $scopes, 'redirect_host' => self::host($redirect)]);
        return $this->redirectToClient($redirect, ['code' => $code, 'state' => $state], $request);
    }

    // ---- token and revocation ----------------------------------------------

    /** @param array<string,string> $params */
    public function token(Request $request, array $params): Response
    {
        if (($guard = $this->guard($request)) !== null) {
            return $guard;
        }
        if (!str_starts_with(strtolower($request->header('content-type', '') ?? ''), 'application/x-www-form-urlencoded')) {
            return self::oauthError('invalid_request', 'Usa application/x-www-form-urlencoded.');
        }
        $p = static fn(string $k): string => $request->postString($k);
        $clientId = $p('client_id');
        // Failures are counted per client and network: Claude's servers are shared by many users, and one
        // user's garbage must not block everybody else's refreshes.
        $limiter = $this->app->limiter();
        $bucket = OAuthServer::clientNetwork($request->ip) . '|' . mb_substr($clientId, 0, 64);
        if ($limiter->retryAfter('oauth-token', $bucket, self::TOKEN_FAILURES, 900, 900) > 0) {
            return self::oauthError('slow_down', 'Troppe richieste non valide.', 429);
        }
        if ($this->oauth()->client($clientId) === null) {
            $limiter->hit('oauth-token', $bucket, 900);
            return self::oauthError('invalid_client', 'Client sconosciuto.', 401);
        }
        $resource = $p('resource') !== '' ? $p('resource') : null;
        $result = match ($p('grant_type')) {
            'authorization_code' => $this->oauth()->exchangeCode($p('code'), $clientId, $p('redirect_uri'), $p('code_verifier'), $resource),
            'refresh_token' => $this->oauth()->refresh($p('refresh_token'), $clientId, $resource, $request->postString('scope') !== '' ? $p('scope') : null),
            default => ['error' => 'unsupported_grant_type', 'error_description' => 'Solo authorization_code e refresh_token.'],
        };
        if (isset($result['error'])) {
            $limiter->hit('oauth-token', $bucket, 900);
            $this->app->audit()->record(null, 'oauth.token_rejected', 'oauth_client', $clientId, $request->ip, $request->userAgent(), ['grant_type' => mb_substr($p('grant_type'), 0, 30), 'error' => $result['error'], 'reason' => $result['error_description'] ?? '']);
            return self::oauthError((string)$result['error'], (string)($result['error_description'] ?? ''));
        }
        if ($p('grant_type') === 'authorization_code') {
            $this->app->audit()->record(null, 'oauth.token_issue', 'oauth_client', $clientId, $request->ip, $request->userAgent());
        }
        return self::json($result);
    }

    /**
     * RFC 7009. Always 200, so it reveals nothing about the token.
     * @param array<string,string> $params
     */
    public function revoke(Request $request, array $params): Response
    {
        if (($guard = $this->guard($request)) !== null) {
            return $guard;
        }
        $token = $request->postString('token');
        if ($token !== '' && strlen($token) < 200) {
            $this->oauth()->revokeToken($token, $request->postString('client_id'));
        }
        return (new Response('', 200))->withHeader('Cache-Control', 'no-store');
    }

    // ---- helpers -----------------------------------------------------------

    private function oauth(): OAuthServer
    {
        return $this->app->oauth();
    }

    private function enabled(): bool
    {
        return (bool)($this->app->config()['oauth']['enabled'] ?? true);
    }

    private function guard(Request $request): ?Response
    {
        if (!$this->enabled()) {
            return $this->notFound();
        }
        if (!Endpoint::transportAllowed($request)) {
            return self::oauthError('invalid_request', 'HTTPS richiesto.', 403);
        }
        return null;
    }

    /** @param array<string,string> $params */
    private function redirectToClient(string $redirect, array $params, Request $request): Response
    {
        $params = array_filter($params, fn($v) => $v !== '');
        $params['iss'] = Endpoint::base($request);
        return Response::redirect($redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }

    /** @param array<string,mixed> $data */
    private function page(string $template, array $data, int $status = 200): Response
    {
        return $this->render($template, $data, $status);
    }

    /**
     * The name is chosen by whoever registers the client: drop invisible/format characters and normalise
     * look-alike forms so it cannot hide text or pose as something else (the redirect host is shown anyway).
     */
    private static function cleanName(string $raw): string
    {
        $name = preg_replace('/[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}]/u', '', $raw) ?? '';
        if (class_exists(\Normalizer::class)) {
            $name = \Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name;
        }
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        return mb_substr($name, 0, 100) ?: 'Client MCP';
    }

    private static function host(string $uri): string
    {
        return strtolower((string)parse_url($uri, PHP_URL_HOST));
    }

    private static function origin(string $uri): string
    {
        $p = parse_url($uri);
        return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    /** @param array<string,mixed> $data */
    private static function json(array $data, int $status = 200): Response
    {
        return Response::json($data, $status)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Pragma', 'no-cache');
    }

    private static function oauthError(string $error, string $description, int $status = 400): Response
    {
        return self::json(['error' => $error, 'error_description' => $description], $status);
    }
}
