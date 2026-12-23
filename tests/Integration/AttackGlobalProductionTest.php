<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Security\PanelAddress;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/**
 * Global attack round, area 11: the configuration of a real hosting (Apache, https, a subfolder, the panel on its own
 * address). What Apache itself serves was checked on a container built like the hosting; here the application's side.
 */
final class AttackGlobalProductionTest extends AppTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>home</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $this->app->pages()->create(['slug' => 'chi-siamo', 'title' => 'Chi siamo', 'status' => 'published', 'html' => '<p>chi</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $this->app->pages()->create(['slug' => 'bozza', 'title' => 'Bozza', 'status' => 'draft', 'html' => '<p>SEGRETO</p>', 'css' => '', 'js' => '', 'head' => ''], null);
    }

    /**
     * A request as Apache passes it for a site in a folder ("/sito", the project folder uploaded there, its .htaccess
     * rewriting to public/index.php), over https unless told otherwise.
     * @param array<string,string> $headers
     * @param array<string,mixed> $post
     */
    private function at(string $method, string $uri, array $headers = [], array $post = [], string $base = '/sito', bool $https = true, string $host = 'esempio.test'): Response
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'SCRIPT_NAME' => $base . '/public/index.php',
            'SERVER_NAME' => $host,
            'SERVER_PORT' => $https ? '443' : '80',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => $host,
            'HTTP_USER_AGENT' => 'phpunit',
        ];
        if ($https) {
            $server['HTTPS'] = 'on';
        }
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $query = [];
        $q = parse_url($uri, PHP_URL_QUERY);
        if (is_string($q)) {
            parse_str($q, $query);
        }
        return $this->app->handle(Request::fromGlobals($server, $query, $post, [], [], $this->app->config()));
    }

    /** @return array<string,string> */
    private static function script(string $referer): array
    {
        return ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty', 'Origin' => 'https://esempio.test', 'Referer' => $referer];
    }

    /**
     * Found on the container: in a site installed in a subfolder, over https, every script request of the panel was
     * refused (the referrer "/sito/admin/…" was compared without the folder), so the passkey an administrator must
     * add could not be created and the panel stayed closed. The protection against public pages still holds.
     */
    public function testPanelScriptsWorkInASubfolderAndPublicPagesStillCannotUseThePanel(): void
    {
        $this->loginAs($this->adminId);
        $token = $this->app->csrf()->token();
        $options = $this->at('POST', '/sito/admin/passkey/options', self::script('https://esempio.test/sito/admin/passkey/setup'), ['_token' => $token]);
        $this->assertNotSame(403, $options->status(), 'the panel\'s own script, in a subfolder: ' . substr($options->body(), 0, 120));
        $this->assertNotSame(403, $this->at('POST', '/sito/admin/links/check', self::script('https://esempio.test/sito/admin/links'), ['_token' => $token])->status());

        foreach (
            [
            'https://esempio.test/sito/chi-siamo' => 'a public page of the site',
            'https://esempio.test/admin/x' => 'a page outside the folder (another application on the same host)',
            'https://esempio.test/altro/sito/admin/x' => 'a folder that only contains the name',
            'https://esempio.test/sitoadmin/x' => 'a folder whose name starts like the site\'s',
            'https://esempio.test/sito/chi-siamo/../admin/x' => 'a referrer with dot segments',
            '' => 'no referrer',
            ] as $referer => $why
        ) {
            $this->assertSame(403, $this->at('POST', '/sito/admin/users', self::script($referer), ['_token' => $token])->status(), $why);
        }
        $this->assertSame(403, $this->at('GET', '/sito/admin/users', self::script('https://esempio.test/sito/admin/'))->status(), 'a GET from a script never passes');
        // At the root of a domain nothing changes.
        $this->assertNotSame(403, $this->at('POST', '/admin/links/check', self::script('https://esempio.test/admin/links'), ['_token' => $token], '')->status());
        $this->assertSame(403, $this->at('POST', '/admin/users', self::script('https://esempio.test/chi-siamo'), ['_token' => $token], '')->status());
    }

    /** Security headers as a browser receives them over https, on the panel and on the site. */
    public function testSecurityHeadersOverHttps(): void
    {
        $panel = $this->at('GET', '/sito/admin/login');
        $this->assertSame(200, $panel->status());
        $this->assertSame('max-age=31536000; includeSubDomains', $panel->header('Strict-Transport-Security'));
        $csp = (string)$panel->header('Content-Security-Policy');
        foreach (["default-src 'self'", "frame-ancestors 'none'", "base-uri 'none'", "object-src 'none'", "form-action 'self'"] as $directive) {
            $this->assertStringContainsString($directive, $csp);
        }
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $this->assertSame('DENY', $panel->header('X-Frame-Options'));
        $this->assertSame('same-origin', $panel->header('Cross-Origin-Opener-Policy'));
        $this->assertSame('nosniff', $panel->header('X-Content-Type-Options'));
        $this->assertSame('strict-origin-when-cross-origin', $panel->header('Referrer-Policy'));
        $this->assertStringContainsString('camera=()', (string)$panel->header('Permissions-Policy'));
        $this->assertStringContainsString('no-store', (string)$panel->header('Cache-Control'));
        // I1: the panel is never a resource of another origin; the site's media may be (other sites, previews).
        $this->assertSame('same-origin', $panel->header('Cross-Origin-Resource-Policy'));
        $this->assertSame('same-origin', $this->at('POST', '/sito/oauth/token')->header('Cross-Origin-Resource-Policy'));

        $site = $this->at('GET', '/sito/chi-siamo');
        $this->assertSame(200, $site->status());
        $this->assertSame('max-age=31536000; includeSubDomains', $site->header('Strict-Transport-Security'));
        $this->assertSame('SAMEORIGIN', $site->header('X-Frame-Options'));
        $this->assertSame('same-origin-allow-popups', $site->header('Cross-Origin-Opener-Policy'));
        $this->assertSame('nosniff', $site->header('X-Content-Type-Options'));
        $this->assertNull($site->header('Cross-Origin-Resource-Policy'));

        // Over plain http no HSTS (browsers ignore it there) and no "__Host-" cookie name (it needs Secure).
        $this->assertNull($this->at('GET', '/sito/chi-siamo', [], [], '/sito', false)->header('Strict-Transport-Security'));
        $this->assertSame('aktora_test', $this->app->sessionCookieName());
        $this->at('GET', '/sito/admin/login');
        $this->assertSame('__Host-aktora_test', $this->app->sessionCookieName(), 'over https the session cookie is bound to this host');
    }

    /** Dot segments, double slashes and "index.php/…" in a subfolder never reach the panel without signing in. */
    public function testPathTricksInASubfolder(): void
    {
        foreach (['/sito/admin/users', '/sito//admin//users', '/sito/%61dmin/users', '/sito/public/admin/users'] as $uri) {
            $r = $this->at('GET', $uri);
            $this->assertSame(303, $r->status(), $uri);
            $this->assertSame('/sito/admin/login', $r->header('Location'), $uri);
        }
        foreach (
            ['/sito/admin/./users', '/sito/chi-siamo/../admin/users', '/sito/index.php/admin/users', '/sito/public/index.php/admin/users', '/sito/../sito/admin/users',
            '/sito/admin%2f..%2fusers', '/sito/bozza', '/sito/chi-siamo/..%2fbozza', '/sito/..;/admin/users'] as $uri
        ) {
            $r = $this->at('GET', $uri);
            $this->assertContains($r->status(), [303, 404], $uri);
            if ($r->status() === 303) {
                $this->assertSame('/sito/admin/login', $r->header('Location'), $uri);
            }
            $this->assertStringNotContainsString('SEGRETO', $r->body(), $uri);
        }
        // Links of the panel keep the folder, never a path built from the request ("//evil" is one segment).
        $login = $this->at('GET', '//sito///admin/login');
        $this->assertStringNotContainsString('action="//', $login->body());
    }

    /** The panel on its own address: pages of the site go back to the site, never to another host. */
    public function testPanelAddressRedirectsStayOnTheSite(): void
    {
        $this->app->settings()->set('site_url', 'https://esempio.test');
        $this->app->settings()->set(PanelAddress::SETTING, 'https://pannello.esempio.test');
        foreach (['//evil.example/x', '/%2f%2fevil.example', '/\\evil.example', '/chi-siamo?next=//evil.example'] as $uri) {
            $r = $this->at('GET', $uri, [], [], '', true, 'pannello.esempio.test');
            $location = (string)$r->header('Location');
            if ($location !== '') {
                $this->assertStringStartsWith('https://esempio.test/', $location, $uri);
            }
        }
        $r = $this->at('GET', '/admin/login', [], [], '', true, 'esempio.test');
        $this->assertSame('https://pannello.esempio.test/admin/login', $r->header('Location'));
        $this->assertSame(200, $this->at('GET', '/admin/login', [], [], '', true, 'pannello.esempio.test')->status());
        $this->loginAs($this->adminId);
        $this->assertSame(403, $this->at('POST', '/admin/users', [], ['_token' => $this->app->csrf()->token()], '', true, 'esempio.test')->status(), 'panel forms are not answered on the site\'s address');
    }

    /**
     * B1: the panel on its own https address also answered over plain http (sign-in form and cookie in clear). Now a
     * GET goes to https and a form sent in clear is refused; a proxy that already speaks https (forwarded header) is
     * not sent round in a loop.
     */
    public function testPanelOnItsOwnAddressGoesToHttps(): void
    {
        $this->app->settings()->set('site_url', 'https://esempio.test');
        $this->app->settings()->set(PanelAddress::SETTING, 'https://pannello.esempio.test');

        $r = $this->at('GET', '/admin/login?next=%2Fadmin', [], [], '', false, 'pannello.esempio.test');
        $this->assertSame(301, $r->status());
        $this->assertSame('https://pannello.esempio.test/admin/login?next=%2Fadmin', $r->header('Location'));
        $this->assertStringNotContainsString('password', $r->body());
        $odd = $this->at('GET', '//evil.example/x', [], [], '', false, 'pannello.esempio.test');
        $this->assertStringStartsWith('https://pannello.esempio.test/', (string)$odd->header('Location'), 'the redirect never leaves the panel\'s host');

        $post = $this->at('POST', '/admin/login', ['Origin' => 'http://pannello.esempio.test'], ['login' => 'admin', 'password' => 'x'], '', false, 'pannello.esempio.test');
        $this->assertSame(403, $post->status());

        $this->assertSame(200, $this->at('GET', '/admin/login', [], [], '', true, 'pannello.esempio.test')->status());
        $this->assertSame(200, $this->at('GET', '/admin/login', ['X-Forwarded-Proto' => 'https'], [], '', false, 'pannello.esempio.test')->status());
    }

    /**
     * B3 (found by ZAP): an administrator resetting their own two-factor authentication is signed out by it, and the
     * audit record had no author. The author is read before the reset.
     */
    public function testOwnTwoFactorResetKeepsItsAuthorInTheAudit(): void
    {
        $this->loginAs($this->adminId);
        $r = $this->post('/admin/users/' . $this->adminId . '/reset-2fa');
        $this->assertSame(303, $r->status());
        $this->assertSame(0, (int)$this->app->users()->find($this->adminId)['totp_enabled']);
        $row = $this->app->db()->fetch("SELECT user_id, target_id FROM {audit_log} WHERE action = 'user.2fa_reset'");
        $this->assertNotNull($row);
        $this->assertSame($this->adminId, (int)$row['user_id'], 'the administrator who acted');
        $this->assertSame((string)$this->adminId, (string)$row['target_id']);
    }

    /** What the repository ships for Apache keeps the private folders and files out of reach. */
    public function testApacheRulesShippedWithTheCode(): void
    {
        $root = dirname(__DIR__, 2);
        $top = (string)file_get_contents($root . '/.htaccess');
        $this->assertMatchesRegularExpression('#RewriteRule \^\(src\|config\|storage\|templates\|migrations\|vendor\|tests\|bin\|\\\\\.git\)\(/\|\$\) - \[R=404,L\]#', $top);
        $this->assertStringContainsString('composer\.(json|lock)', $top);
        $this->assertMatchesRegularExpression('#RewriteRule \^\(\.\*\)\$ %\{ENV:BASE\}/public/\$1 \[L\]#', $top, 'everything else goes to public/');
        // B2: update-server/ has its own .htaccess with the rewrite engine on, so the rules above do not reach it: a
        // rule outside mod_rewrite answers 404 there (checked on Apache 2.4, at the root and in a subfolder).
        $this->assertFileExists($root . '/update-server/.htaccess');
        $this->assertStringContainsString("<If \"%{REQUEST_FILENAME} =~ m#^(.*/update-server)(/|$)#i && -d '\$1'\">\n    Redirect 404\n</If>", $top);
        $this->assertStringNotContainsString('RewriteOptions', (string)file_get_contents($root . '/update-server/.htaccess'));
        $public = (string)file_get_contents($root . '/public/.htaccess');
        $this->assertStringContainsString('Header always unset X-Powered-By', $public);
        $this->assertStringContainsString('RewriteRule ^\.aktora-updating$ - [F,L]', $public);
        // I1: HSTS also on the static files Apache serves itself, over https only, replacing (not doubling) PHP's.
        $this->assertStringContainsString("    Header set Strict-Transport-Security \"max-age=31536000; includeSubDomains\" \"expr=%{HTTPS} == 'on'\"\n", $public);
        // public/ holds only the front controller and the static assets: nothing else PHP Apache could run.
        $php = array_merge(glob($root . '/public/*.php') ?: [], glob($root . '/public/assets/*.php') ?: [], glob($root . '/public/assets/*/*.php') ?: []);
        $this->assertSame([$root . '/public/index.php'], $php);
    }
}
