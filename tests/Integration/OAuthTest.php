<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class OAuthTest extends AppTestCase
{
    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private int $editorId;
    private string $verifier;
    private string $challenge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
        $this->verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $this->challenge = rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=');
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,string> $headers
     */
    private function raw(string $method, string $uri, array $post = [], ?string $body = null, array $headers = [], string $host = 'localhost'): Response
    {
        $server = [
            'REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => $host,
            'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => $host, 'HTTP_USER_AGENT' => 'Claude-User',
        ];
        foreach ($headers as $k => $v) {
            $key = strtoupper(str_replace('-', '_', $k));
            $server[$key === 'CONTENT_TYPE' ? $key : 'HTTP_' . $key] = $v;
        }
        $query = [];
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
        $req = Request::fromGlobals($server, $query, $post, [], [], $this->app->config());
        if ($body !== null) {
            $req->setRawBody($body);
        }
        return $this->app->handle($req);
    }

    /** @param list<string> $redirects */
    private function registerClient(array $redirects = [self::CALLBACK], string $name = 'Claude'): string
    {
        $r = $this->raw('POST', '/oauth/register', [], (string)json_encode(['client_name' => $name, 'redirect_uris' => $redirects, 'token_endpoint_auth_method' => 'none', 'grant_types' => ['authorization_code', 'refresh_token']]), ['Content-Type' => 'application/json']);
        $this->assertSame(201, $r->status(), $r->body());
        return json_decode($r->body(), true)['client_id'];
    }

    /** @param array<string,string> $over */
    private function authorizeUrl(string $clientId, array $over = []): string
    {
        return '/oauth/authorize?' . http_build_query($over + [
            'response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => self::CALLBACK, 'state' => 'st4te',
            'code_challenge' => $this->challenge, 'code_challenge_method' => 'S256', 'resource' => 'http://localhost/mcp',
            'scope' => 'pages:read pages:write pages:publish offline_access',
        ]);
    }

    /** Runs authorize + consent as the logged-in editor and returns the authorization code. @param list<string> $scopes */
    private function obtainCode(string $clientId, array $scopes = ['pages:read', 'pages:write']): string
    {
        $r = $this->raw('GET', $this->authorizeUrl($clientId));
        $this->assertSame(200, $r->status(), $r->body());
        $this->assertSame(1, preg_match('#/admin/oauth/consent/([a-f0-9]{32})#', $r->body(), $m));
        $this->loginAs($this->editorId);
        $this->assertSame(200, $this->get('/admin/oauth/consent/' . $m[1])->status());
        $r = $this->post('/admin/oauth/consent/' . $m[1], ['decision' => 'approve', 'scopes' => $scopes]);
        $this->assertSame(303, $r->status(), $r->body());
        $loc = (string)$r->header('Location');
        $this->assertStringStartsWith(self::CALLBACK . '?', $loc);
        parse_str((string)parse_url($loc, PHP_URL_QUERY), $q);
        $this->assertSame('st4te', $q['state']);
        $this->assertSame('http://localhost', $q['iss']);
        return (string)$q['code'];
    }

    /**
     * @param array<string,string> $params
     * @return array{0:int, 1:array<string,mixed>}
     */
    private function tokenRequest(array $params): array
    {
        $r = $this->raw('POST', '/oauth/token', $params, null, ['Content-Type' => 'application/x-www-form-urlencoded']);
        $this->assertStringStartsWith('no-store', (string)$r->header('Cache-Control'));
        return [$r->status(), json_decode($r->body(), true) ?? []];
    }

    /** @return array<string,mixed> */
    private function exchange(string $clientId, string $code): array
    {
        [$status, $body] = $this->tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::CALLBACK, 'client_id' => $clientId, 'code_verifier' => $this->verifier, 'resource' => 'http://localhost/mcp']);
        $this->assertSame(200, $status, (string)json_encode($body));
        return $body;
    }

    private function mcp(string $token, string $host = 'localhost'): Response
    {
        return $this->raw('POST', '/mcp', [], '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"site_info","arguments":{}}}', ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token], $host);
    }

    public function testDiscoveryMetadata(): void
    {
        $r = $this->raw('POST', '/mcp', [], '{"jsonrpc":"2.0","id":1,"method":"ping"}', ['Content-Type' => 'application/json']);
        $this->assertSame(401, $r->status());
        $this->assertStringContainsString('resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"', (string)$r->header('WWW-Authenticate'));
        $this->assertStringNotContainsString('invalid_token', (string)$r->header('WWW-Authenticate'), 'no token was sent');

        $pr = json_decode($this->raw('GET', '/.well-known/oauth-protected-resource/mcp')->body(), true);
        $this->assertSame('http://localhost/mcp', $pr['resource']);
        $this->assertSame(['http://localhost'], $pr['authorization_servers']);
        $this->assertContains('pages:read', $pr['scopes_supported']);
        $this->assertSame($pr, json_decode($this->raw('GET', '/.well-known/oauth-protected-resource')->body(), true));

        $as = json_decode($this->raw('GET', '/.well-known/oauth-authorization-server')->body(), true);
        $this->assertSame('http://localhost', $as['issuer']);
        $this->assertSame(['S256'], $as['code_challenge_methods_supported']);
        $this->assertSame(['none'], $as['token_endpoint_auth_methods_supported']);
        $this->assertSame('http://localhost/oauth/register', $as['registration_endpoint']);
        $this->assertArrayNotHasKey('client_id_metadata_document_supported', $as);
    }

    public function testFullFlowRefreshRotationAndRevocation(): void
    {
        $client = $this->registerClient();
        $code = $this->obtainCode($client);
        $tok = $this->exchange($client, $code);
        $this->assertSame('Bearer', $tok['token_type']);
        $this->assertSame(3600, $tok['expires_in']);
        $this->assertSame('pages:read pages:write', $tok['scope'], 'pages:publish was requested but not approved');

        $r = $this->mcp($tok['access_token']);
        $this->assertSame(200, $r->status(), $r->body());
        $info = json_decode(json_decode($r->body(), true)['result']['content'][0]['text'], true);
        $this->assertSame(['pages:read', 'pages:write'], $info['token']['scopes']);

        // The token is bound to this resource: presented to the same app under another host it is refused.
        $this->assertSame(401, $this->mcp($tok['access_token'], '127.0.0.1')->status());

        // Refresh rotates: new pair, the old refresh token is spent.
        [$s, $tok2] = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'], 'client_id' => $client, 'resource' => 'http://localhost/mcp']);
        $this->assertSame(200, $s);
        $this->assertNotSame($tok['refresh_token'], $tok2['refresh_token']);
        $this->assertSame(200, $this->mcp($tok2['access_token'])->status());

        // Reusing a spent refresh token is treated as theft: the whole connection dies.
        [$s, $err] = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'], 'client_id' => $client]);
        $this->assertSame(400, $s);
        $this->assertSame('invalid_grant', $err['error']);
        $this->assertSame(401, $this->mcp($tok2['access_token'])->status());
        [$s] = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tok2['refresh_token'], 'client_id' => $client]);
        $this->assertSame(400, $s);

        $actions = array_column($this->app->audit()->recent(100), 'action');
        foreach (['oauth.client_register', 'oauth.approve', 'oauth.token_issue', 'oauth.token_rejected', 'mcp.site_info'] as $a) {
            $this->assertContains($a, $actions);
        }
    }

    public function testCodeIsSingleUseAndBoundToClientRedirectAndVerifier(): void
    {
        $client = $this->registerClient();
        $other = $this->registerClient([self::CALLBACK], 'Altro');

        $bad = [
            ['client_id' => $other],
            ['redirect_uri' => self::CALLBACK . '?x=1'],
            ['code_verifier' => str_repeat('a', 43)],
            ['resource' => 'https://evil.example/mcp'],
        ];
        foreach ($bad as $override) {
            $code = $this->obtainCode($client);
            [$s, $err] = $this->tokenRequest($override + ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::CALLBACK, 'client_id' => $client, 'code_verifier' => $this->verifier, 'resource' => 'http://localhost/mcp']);
            $this->assertSame(400, $s, (string)json_encode($override));
            $this->assertContains($err['error'], ['invalid_grant', 'invalid_target']);
            // A code that failed once cannot be retried with the right values.
            [$s] = $this->tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::CALLBACK, 'client_id' => $client, 'code_verifier' => $this->verifier]);
            $this->assertSame(400, $s);
        }

        // Replay of a good code revokes the tokens obtained with it.
        $code = $this->obtainCode($client);
        $tok = $this->exchange($client, $code);
        [$s] = $this->tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::CALLBACK, 'client_id' => $client, 'code_verifier' => $this->verifier]);
        $this->assertSame(400, $s);
        $this->assertSame(401, $this->mcp($tok['access_token'])->status());

        [$s, $err] = $this->tokenRequest(['grant_type' => 'password', 'client_id' => $client]);
        $this->assertSame('unsupported_grant_type', $err['error']);
        [$s, $err] = $this->tokenRequest(['grant_type' => 'authorization_code', 'client_id' => 'aktc_' . str_repeat('0', 32)]);
        $this->assertSame(401, $s);
        $this->assertSame('invalid_client', $err['error']);
        $r = $this->raw('POST', '/oauth/token', [], '{"grant_type":"authorization_code"}', ['Content-Type' => 'application/json']);
        $this->assertSame(400, $r->status());
    }

    public function testRegistrationPolicy(): void
    {
        $reg = fn(array $meta): Response => $this->raw('POST', '/oauth/register', [], (string)json_encode($meta), ['Content-Type' => 'application/json']);
        foreach (
            [
            ['redirect_uris' => ['https://evil.example/cb']],
            ['redirect_uris' => ['http://claude.ai/api/mcp/auth_callback']],
            ['redirect_uris' => ['https://claude.ai.evil.example/cb']],
            ['redirect_uris' => ['https://user@claude.ai/cb']],
            ['redirect_uris' => ['https://claude.ai/cb#frag']],
            ['redirect_uris' => ['javascript:alert(1)']],
            ['redirect_uris' => []],
            ['redirect_uris' => self::CALLBACK],
            ['redirect_uris' => [self::CALLBACK], 'grant_types' => ['client_credentials']],
            ['redirect_uris' => [self::CALLBACK], 'grant_types' => [['x']]],
            ['redirect_uris' => ['https://claude.ai/other/path']],
            ['redirect_uris' => ['https://claude.ai:8443/api/mcp/auth_callback']],
            ['redirect_uris' => [self::CALLBACK . '?a=b']],
            ] as $meta
        ) {
            $this->assertSame(400, $reg($meta)->status(), (string)json_encode($meta));
        }
        $this->assertSame(201, $reg(['redirect_uris' => ['http://localhost:3118/callback', 'http://127.0.0.1/callback'], 'client_name' => "Claude\u{202E}\u{061C}\u{FEFF}\u{2060} Code"])->status());
        $this->assertSame('Claude Code', $this->app->db()->value('SELECT name FROM {oauth_clients} ORDER BY id DESC LIMIT 1'), 'invisible and bidi characters stripped');
        // A confidential auth method is overridden to "none", not refused (RFC 7591).
        $r = $reg(['redirect_uris' => [self::CALLBACK], 'token_endpoint_auth_method' => 'client_secret_basic']);
        $this->assertSame(201, $r->status());
        $this->assertSame('none', json_decode($r->body(), true)['token_endpoint_auth_method']);

        // Per-IP registration limit.
        for ($i = 0; $i < 25; $i++) {
            $last = $reg(['redirect_uris' => [self::CALLBACK]]);
        }
        $this->assertSame(429, $last->status());
    }

    public function testAuthorizeErrorsAndLoopbackPortAgnostic(): void
    {
        $client = $this->registerClient([self::CALLBACK, 'http://localhost/callback']);
        // Unknown client or unregistered redirect: error page, never a redirect.
        $r = $this->raw('GET', $this->authorizeUrl('aktc_' . str_repeat('1', 32)));
        $this->assertSame(400, $r->status());
        $this->assertNull($r->header('Location'));
        $r = $this->raw('GET', $this->authorizeUrl($client, ['redirect_uri' => 'https://claude.ai/other']));
        $this->assertSame(400, $r->status());
        $this->assertNull($r->header('Location'));

        // Other errors go back to the client with error + state.
        foreach (
            [
            [['code_challenge_method' => 'plain'], 'invalid_request'],
            [['code_challenge' => ''], 'invalid_request'],
            [['response_type' => 'token'], 'unsupported_response_type'],
            [['resource' => 'https://evil.example/mcp'], 'invalid_target'],
            [['scope' => 'admin'], 'invalid_scope'],
            ] as [$over, $error]
        ) {
            $r = $this->raw('GET', $this->authorizeUrl($client, $over));
            $this->assertSame(303, $r->status(), (string)json_encode($over));
            $this->assertStringContainsString('error=' . $error, (string)$r->header('Location'));
            $this->assertStringContainsString('state=st4te', (string)$r->header('Location'));
        }

        // Claude Code: loopback redirect on a random port matches the registered port-less URI.
        $r = $this->raw('GET', $this->authorizeUrl($client, ['redirect_uri' => 'http://localhost:51234/callback']));
        $this->assertSame(200, $r->status());
        $this->assertStringContainsString('localhost', $r->body());
        $r = $this->raw('GET', $this->authorizeUrl($client, ['redirect_uri' => 'http://localhost:51234/other']));
        $this->assertSame(400, $r->status());
        $r = $this->raw('GET', $this->authorizeUrl($client, ['redirect_uri' => 'http://localhost:51234/CALLBACK']));
        $this->assertSame(400, $r->status(), 'only the port may differ');
        $r = $this->raw('GET', $this->authorizeUrl($client, ['redirect_uri' => 'http://127.0.0.1:51234/callback']));
        $this->assertSame(400, $r->status(), 'localhost and 127.0.0.1 are different registrations');
    }

    public function testConsentLeavesEveryPublishingScopeOff(): void
    {
        $client = $this->registerClient();
        $scope = 'pages:read pages:write pages:publish snippets:read snippets:write snippets:publish offline_access';
        $r = $this->raw('GET', $this->authorizeUrl($client, ['scope' => $scope]));
        $this->assertSame(1, preg_match('#/admin/oauth/consent/([a-f0-9]{32})#', $r->body(), $m));
        $this->loginAs($this->editorId);
        $page = $this->get('/admin/oauth/consent/' . $m[1])->body();
        foreach (['pages:read', 'pages:write', 'snippets:read', 'snippets:write'] as $on) {
            $this->assertMatchesRegularExpression('#value="' . preg_quote($on, '#') . '" checked#', $page, $on);
        }
        foreach (['pages:publish', 'snippets:publish'] as $off) {
            $this->assertStringContainsString('value="' . $off . '"', $page, $off . ' offered');
            $this->assertDoesNotMatchRegularExpression('#value="' . preg_quote($off, '#') . '" checked#', $page, $off . ' not preselected');
        }
        $this->assertStringContainsString('per le pagine e per i frammenti', $page);
    }

    public function testConsentWithoutPublishingScopesHasNoPublishingNote(): void
    {
        $client = $this->registerClient();
        $r = $this->raw('GET', $this->authorizeUrl($client, ['scope' => 'pages:read snippets:read']));
        preg_match('#/admin/oauth/consent/([a-f0-9]{32})#', $r->body(), $m);
        $this->loginAs($this->editorId);
        $this->assertStringNotContainsString('disattivato di proposito', $this->get('/admin/oauth/consent/' . $m[1])->body());
    }

    public function testEveryScopeThatPublishesIsInThePublishingList(): void
    {
        // A scope added later with the publish_pages capability must not be preselected by mistake.
        /** @var array<string, array{capability:string}> $all */
        $all = (new \ReflectionClassConstant(\Aktora\Mcp\Scopes::class, 'SCOPES'))->getValue();
        $publishing = array_keys(array_filter($all, static fn(array $d): bool => $d['capability'] === 'publish_pages'));
        sort($publishing);
        $list = \Aktora\Mcp\Scopes::PUBLISHING;
        sort($list);
        $this->assertSame($list, $publishing);
    }

    public function testNewTokenFormPreselectsNoPublishingScope(): void
    {
        $this->loginAs($this->editorId);
        $page = $this->get('/admin/ai-access')->body();
        foreach (\Aktora\Mcp\Scopes::PUBLISHING as $s) {
            $this->assertStringContainsString('value="' . $s . '"', $page);
            $this->assertDoesNotMatchRegularExpression('#value="' . preg_quote($s, '#') . '" checked#', $page, $s);
        }
    }

    public function testConsentNeedsLoginSudoCsrfAndIsSingleUse(): void
    {
        $client = $this->registerClient();
        $r = $this->raw('GET', $this->authorizeUrl($client));
        preg_match('#/admin/oauth/consent/([a-f0-9]{32})#', $r->body(), $m);
        $path = '/admin/oauth/consent/' . $m[1];

        $this->assertRedirectTo('/admin/login', $this->get($path));
        $this->loginAs($this->editorId, false);
        $this->assertRedirectTo('/admin/reauth', $this->get($path));
        $this->loginAs($this->editorId, true);
        $page = $this->get($path);
        $this->assertSame(200, $page->status());
        $this->assertStringContainsString('claude.ai', $page->body());
        $this->assertStringContainsString("form-action 'self' https://claude.ai", (string)$page->header('Content-Security-Policy'));
        $this->assertSame(419, $this->post($path, ['decision' => 'approve', 'scopes' => ['pages:read']], false)->status());

        $r = $this->post($path, ['decision' => 'deny']);
        $this->assertStringContainsString('error=access_denied', (string)$r->header('Location'));
        $this->assertSame(410, $this->post($path, ['decision' => 'approve', 'scopes' => ['pages:read']])->status(), 'single use');
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {oauth_grants}'));
    }

    public function testScopesLimitedByRoleAndPanelRevocation(): void
    {
        $client = $this->registerClient();
        // An editor cannot obtain scopes outside the request or the role, whatever the form posts.
        $code = $this->obtainCode($client, ['pages:read', 'users:admin', 'forms:read']);
        $tok = $this->exchange($client, $code);
        $this->assertSame('pages:read', $tok['scope'], 'forms:read was not requested');

        $viewer = $this->createUser(Roles::VIEWER, 'viewer');
        $r = $this->raw('GET', $this->authorizeUrl($client));
        preg_match('#/admin/oauth/consent/([a-f0-9]{32})#', $r->body(), $m);
        $this->loginAs($viewer);
        $this->assertStringContainsString('non può concedere', $this->get('/admin/oauth/consent/' . $m[1])->body());
        $this->assertStringContainsString('error=access_denied', (string)$this->post('/admin/oauth/consent/' . $m[1], ['decision' => 'approve', 'scopes' => ['pages:read']])->header('Location'));

        // The panel lists the connection and its owner can cut it off.
        $grant = $this->app->db()->fetch('SELECT * FROM {oauth_grants} WHERE revoked_at IS NULL');
        $other = $this->createUser(Roles::EDITOR, 'other');
        $this->loginAs($other);
        $this->assertSame(404, $this->post('/admin/ai-access/grants/' . $grant['id'] . '/revoke')->status());
        $this->loginAs($this->editorId);
        $this->assertStringContainsString('Applicazioni collegate', $this->get('/admin/ai-access')->body());
        $this->assertRedirectTo('/admin/ai-access', $this->post('/admin/ai-access/grants/' . $grant['id'] . '/revoke'));
        $this->assertSame(401, $this->mcp($tok['access_token'])->status());
        [$s] = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'], 'client_id' => $client]);
        $this->assertSame(400, $s);
        // OAuth access tokens do not show up (or count) as personal tokens.
        $this->assertSame([], $this->app->tokens()->forUser($this->editorId));
    }

    public function testPasswordChangeAndBackupRestoreEndConnections(): void
    {
        $client = $this->registerClient();
        $tok = $this->exchange($client, $this->obtainCode($client));
        $this->app->users()->update($this->editorId, ['auth_changed_at' => gmdate('Y-m-d H:i:s', time() + 2)]);
        $this->assertSame(401, $this->mcp($tok['access_token'])->status());
        [$s] = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'], 'client_id' => $client]);
        $this->assertSame(400, $s);

        $this->app->users()->update($this->editorId, ['auth_changed_at' => null]);
        $tok = $this->exchange($client, $this->obtainCode($client));
        $path = $this->app->backups()->create();
        $this->app->backups()->restore(basename($path), null);
        [$s] = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'], 'client_id' => $client]);
        $this->assertSame(400, $s, 'restore revokes OAuth connections too');
    }

    public function testRevocationEndpointAndHttpsRequirement(): void
    {
        $client = $this->registerClient();
        $tok = $this->exchange($client, $this->obtainCode($client));
        $r = $this->raw('POST', '/oauth/revoke', ['token' => $tok['refresh_token'], 'client_id' => 'aktc_' . str_repeat('2', 32)], null, ['Content-Type' => 'application/x-www-form-urlencoded']);
        $this->assertSame(200, $r->status());
        $this->assertSame(200, $this->mcp($tok['access_token'])->status(), 'another client cannot revoke it');
        $this->raw('POST', '/oauth/revoke', ['token' => $tok['refresh_token'], 'client_id' => $client], null, ['Content-Type' => 'application/x-www-form-urlencoded']);
        $this->assertSame(401, $this->mcp($tok['access_token'])->status());

        $r = $this->raw('POST', '/oauth/register', [], '{"redirect_uris":["' . self::CALLBACK . '"]}', ['Content-Type' => 'application/json'], 'www.example.com');
        $this->assertSame(403, $r->status(), 'plain HTTP with a public Host');
    }

    public function testAbuseLimits(): void
    {
        $reg = fn(string $ip): Response => $this->app->handle((function () use ($ip): Request {
            $req = Request::fromGlobals(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/oauth/register', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => $ip, 'HTTP_HOST' => 'localhost', 'HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json'], [], [], [], [], $this->app->config());
            $req->setRawBody('{"redirect_uris":["' . self::CALLBACK . '"]}');
            return $req;
        })());
        // IPv6: one /64 is one network.
        for ($i = 1; $i <= 21; $i++) {
            $last = $reg('2001:db8:0:1::' . dechex($i));
        }
        $this->assertSame(429, $last->status());
        $this->assertSame(201, $reg('2001:db8:0:2::1')->status());

        // At the cap, unused clients are evicted instead of locking out new registrations.
        $client = $this->registerClient();
        $this->exchange($client, $this->obtainCode($client));
        $db = $this->app->db();
        for ($i = $db->value('SELECT COUNT(*) FROM {oauth_clients}'); $i < \Aktora\OAuth\OAuthServer::MAX_CLIENTS; $i++) {
            $db->insert('oauth_clients', ['client_id' => 'aktc_' . bin2hex(random_bytes(16)), 'name' => 'spam', 'redirect_uris' => '[]', 'created_at' => $db->now()]);
        }
        $this->assertSame(201, $reg('198.51.100.7')->status());
        $this->assertNotNull($this->app->oauth()->client($client), 'a client in use is never evicted');

        // Pending authorization requests per client are capped.
        $statuses = [];
        for ($i = 0; $i < 22; $i++) {
            $statuses[] = $this->raw('GET', $this->authorizeUrl($client))->status();
        }
        $this->assertSame(200, $statuses[19]);
        $this->assertSame(303, $statuses[21]);
    }

    public function testDeadConnectionsDoNotCountTowardsTheLimit(): void
    {
        $client = $this->registerClient();
        $this->exchange($client, $this->obtainCode($client));
        $this->assertSame(1, $this->app->oauth()->countActiveGrants($this->editorId));
        $this->app->users()->update($this->editorId, ['auth_changed_at' => gmdate('Y-m-d H:i:s', time() + 2)]);
        $this->assertSame(0, $this->app->oauth()->countActiveGrants($this->editorId));
        $this->assertSame(0, (int)$this->app->oauth()->grants($this->editorId)[0]['usable']);
    }

    public function testMetadataForSubfolderInstall(): void
    {
        $req = Request::fromGlobals(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/sub/mcp', 'SCRIPT_NAME' => '/sub/index.php', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'site.example', 'HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json'], [], [], [], [], $this->app->config());
        $req->setRawBody('{"jsonrpc":"2.0","id":1,"method":"ping"}');
        $r = $this->app->handle($req);
        $this->assertStringContainsString('resource_metadata="https://site.example/sub/.well-known/oauth-protected-resource/mcp"', (string)$r->header('WWW-Authenticate'));
        $req = Request::fromGlobals(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/sub/.well-known/openid-configuration', 'SCRIPT_NAME' => '/sub/index.php', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'site.example', 'HTTPS' => 'on'], [], [], [], [], $this->app->config());
        $meta = json_decode($this->app->handle($req)->body(), true);
        $this->assertSame('https://site.example/sub', $meta['issuer']);
        $this->assertSame(['S256'], $meta['code_challenge_methods_supported']);
    }

    /** @return list<string> scopes the MCP endpoint currently grants to this access token */
    private function liveScopes(string $accessToken): array
    {
        $r = $this->mcp($accessToken);
        $this->assertSame(200, $r->status(), $r->body());
        return json_decode(json_decode($r->body(), true)['result']['content'][0]['text'], true)['token']['scopes'];
    }

    public function testEditConnectedAppScopes(): void
    {
        $client = $this->registerClient();
        $tok = $this->exchange($client, $this->obtainCode($client, ['pages:read', 'pages:write']));
        $grant = (int)$this->app->db()->value('SELECT id FROM {oauth_grants} ORDER BY id DESC LIMIT 1');
        $path = '/admin/ai-access/grants/' . $grant . '/scopes';
        $this->assertSame(['pages:read', 'pages:write'], $this->liveScopes($tok['access_token']));

        // Removing: no password, effective on the access token already issued, and on later refreshes.
        $this->loginAs($this->editorId, false);
        $this->assertRedirectTo('/admin/ai-access', $this->post($path, ['scopes' => ['pages:read']]));
        $this->assertSame(['pages:read'], $this->liveScopes($tok['access_token']));
        [, $tok2] = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token'], 'client_id' => $client]);
        $this->assertSame('pages:read', $tok2['scope']);

        // Adding: password in the same form; without it the selection is kept and nothing changes.
        $this->post($path, ['scopes' => ['pages:read', 'media:write']]);
        $this->assertSame(['pages:read'], $this->liveScopes($tok2['access_token']));
        $this->assertStringContainsString('<details class="scope-edit" open>', $this->get('/admin/ai-access')->body());
        $this->post($path, ['scopes' => ['pages:read', 'media:write', 'users:admin'], 'password' => 'CorrectHorse-Battery-9']);
        $this->assertSame(['pages:read', 'media:write'], $this->liveScopes($tok2['access_token']));
        $this->assertContains('oauth.grant_scopes', array_column($this->app->audit()->recent(30), 'action'));

        // Another editor: 404. An administrator on someone else's app: may only remove.
        $this->loginAs($this->createUser(Roles::EDITOR, 'other'));
        $this->assertSame(404, $this->post($path, ['scopes' => ['pages:read']])->status());
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1]);
        $this->loginAs($admin);
        $this->post($path, ['scopes' => ['pages:read', 'media:write', 'pages:publish']]);
        $this->assertSame('pages:read media:write', $this->app->oauth()->grant($grant)['scopes']);
        $this->post($path, ['scopes' => ['media:write']]);
        $this->assertSame(['media:write'], $this->liveScopes($tok2['access_token']));

        // Disconnected apps are not editable.
        $this->app->oauth()->revokeGrant($grant);
        $this->loginAs($this->editorId);
        $this->post($path, ['scopes' => ['pages:read', 'media:write'], 'password' => 'CorrectHorse-Battery-9']);
        $this->assertSame('media:write', $this->app->oauth()->grant($grant)['scopes']);
    }

    public function testDisabledByConfig(): void
    {
        $cfg = $this->app->config();
        $cfg['oauth'] = ['enabled' => false];
        $this->app = $this->makeApp($cfg);
        $this->assertSame(404, $this->raw('GET', '/.well-known/oauth-authorization-server')->status());
        $this->assertSame(404, $this->raw('POST', '/oauth/register', [], '{}', ['Content-Type' => 'application/json'])->status());
    }
}
