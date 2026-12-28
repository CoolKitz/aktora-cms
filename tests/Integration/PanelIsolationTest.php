<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Response;
use Aktora\Security\PanelAddress;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class PanelIsolationTest extends AppTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>home</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $this->app->pages()->create(['slug' => 'chi-siamo', 'title' => 'Chi siamo', 'status' => 'published', 'html' => '<p>chi</p>', 'css' => '', 'js' => '', 'head' => ''], null);
    }

    /**
     * A request to one of the two https addresses. The test requests are plain http: the forwarded header stands
     * for the https the browser used, so the panel's address does not send them to https (tested on its own in
     * AttackGlobalProductionTest).
     * @param array<string,string> $headers @param array<string,mixed> $post
     */
    private function on(string $host, string $method, string $path, array $headers = [], array $post = []): Response
    {
        return $this->request($method, $path, $post, ['Host' => $host, 'X-Forwarded-Proto' => 'https'] + $headers);
    }

    public function testScriptsOfPublicPagesCannotUseThePanel(): void
    {
        $this->loginAs($this->adminId);
        $script = ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'];
        $this->assertSame(403, $this->request('GET', '/admin/users', [], $script + ['Referer' => 'http://localhost/chi-siamo'])->status(), 'fetch() of a panel page');
        $this->assertSame(403, $this->request('GET', '/admin/users', [], $script + ['Referer' => 'http://localhost/admin/'])->status(), 'a forged referrer does not help a GET: the panel never fetches its pages');
        $this->assertSame(403, $this->request('POST', '/admin/users', ['_token' => $this->app->csrf()->token()], $script + ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/chi-siamo'])->status(), 'POST from a public page');
        $this->assertNotSame(403, $this->request('POST', '/admin/links/check', ['_token' => $this->app->csrf()->token()], $script + ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/admin/links'])->status(), 'the panel\'s own script');
        $this->assertSame(403, $this->request('GET', '/admin/users', [], ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'no-cors', 'Sec-Fetch-Dest' => 'empty'])->status(), 'fetch(…, {mode: "no-cors"}): same-origin answers are readable');
        $this->assertSame(200, $this->request('GET', '/admin/users', [], ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'no-cors', 'Sec-Fetch-Dest' => 'image'])->status(), 'an image is not a script request');
        $nav = ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'];
        $this->assertSame(200, $this->request('GET', '/admin/users', [], $nav)->status(), 'opening the page');
        $this->assertSame(200, $this->get('/admin/users')->status(), 'browsers without Sec-Fetch-*');
        $this->assertSame(200, $this->request('GET', '/chi-siamo', [], $script)->status(), 'public addresses are not concerned');
        $this->assertSame(403, $this->request('GET', '/sw.js', [], ['Service-Worker' => 'script'])->status(), 'no service workers');
        // Addresses whose answer a plugin shapes (its content type too, with the "headers" permission): /wp-ajax sits at
        // the root, where a service worker would control the whole site, panel included.
        foreach (['/wp-ajax?action=x', '/plugins/demo/sw.js', '/converto/sw.js', '/admin/plugins/post?action=x', '/media/1/x.js'] as $path) {
            $this->assertSame(403, $this->request('GET', $path, [], ['Service-Worker' => 'script'])->status(), 'no service worker from ' . $path);
        }
    }

    public function testPanelAndPagesLiveInDifferentWindowGroups(): void
    {
        $this->assertSame('same-origin-allow-popups', $this->get('/chi-siamo')->header('Cross-Origin-Opener-Policy'));
        $this->assertSame('same-origin', $this->get('/admin/login')->header('Cross-Origin-Opener-Policy'));
        $this->assertSame('DENY', $this->get('/admin/login')->header('X-Frame-Options'));
    }

    public function testNormalize(): void
    {
        $this->assertSame('https://gestione.sito.it', PanelAddress::normalize(' https://Gestione.Sito.it/ '));
        $this->assertSame('https://gestione.sito.it:8443', PanelAddress::normalize('https://gestione.sito.it:8443'));
        $this->assertSame('http://pannello.localhost', PanelAddress::normalize('http://pannello.localhost'));
        foreach (['http://gestione.sito.it', 'https://gestione.sito.it/admin', 'https://u@gestione.sito.it', 'https://gestione.sito.it?x', 'javascript:alert(1)', 'gestione.sito.it', 'https://ges tione.it', "https://a.it\\@b.it", ''] as $bad) {
            $this->assertNull(PanelAddress::normalize($bad), $bad);
        }
    }

    public function testMovingThePanelToItsOwnAddress(): void
    {
        $this->app->settings()->set('site_url', 'https://sito.test');
        $old = $this->app->db()->insert('passkeys', ['user_id' => $this->adminId, 'name' => 'vecchia', 'cred_hash' => str_repeat('a', 64), 'credential_id' => 'x', 'alg' => -7, 'public_key' => 'k', 'sign_count' => 0, 'backed_up' => 0, 'created_at' => $this->app->db()->now(), 'rp_id' => 'sito.test']);
        $this->assertGreaterThan(0, $old);

        $this->loginAs($this->adminId, sudo: false);
        $this->assertSame(403, $this->post('/admin/settings/panel-address', ['panel_url' => 'https://gestione.sito.test'])->status(), 'needs the password again');
        $this->loginAs($this->adminId);
        $this->post('/admin/settings/panel-address', ['panel_url' => 'https://sito.test']);
        $this->assertSame('', $this->app->settings()->get(PanelAddress::PENDING), 'same address as the site: refused');
        $this->post('/admin/settings/panel-address', ['panel_url' => 'https://gestione.sito.test']);
        $page = $this->get('/admin/settings')->body();
        $this->assertSame(1, preg_match('#https://gestione\.sito\.test(/aktora/panel-check/[0-9a-f]{48})#', $page, $m), 'the link to open on the new address');
        $check = $m[1];
        $this->assertSame('', $this->app->panelAddress()->url(), 'nothing changes yet');

        $this->assertSame(404, $this->on('sito.test', 'GET', $check)->status(), 'opened on the old address: no proof');
        $this->assertSame(404, $this->on('gestione.sito.test', 'GET', '/aktora/panel-check/' . str_repeat('0', 48))->status(), 'wrong code');
        $confirm = $this->on('gestione.sito.test', 'GET', $check);
        $this->assertSame(200, $confirm->status());
        $this->assertStringContainsString('Sposta il pannello qui', $confirm->body());
        $this->assertSame(419, $this->on('gestione.sito.test', 'POST', $check, ['Origin' => 'https://gestione.sito.test'])->status(), 'a POST with the CSRF token only');
        $done = $this->on('gestione.sito.test', 'POST', $check, ['Origin' => 'https://gestione.sito.test'], ['_token' => $this->app->csrf()->token()]);
        $this->assertSame(303, $done->status());
        $this->assertSame('https://gestione.sito.test/admin/login?pannello=1', $done->header('Location'));
        $this->assertSame('https://gestione.sito.test', $this->app->settings()->get(PanelAddress::SETTING));
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'panel_url.activate'"));

        // The site's address sends the panel over; the panel's address shows no public pages.
        $r = $this->on('sito.test', 'GET', '/admin/users?q=1');
        $this->assertSame(302, $r->status());
        $this->assertSame('https://gestione.sito.test/admin/users?q=1', $r->header('Location'));
        $this->assertSame(403, $this->on('sito.test', 'POST', '/admin/users', ['Origin' => 'https://sito.test'], ['_token' => $this->app->csrf()->token()])->status());
        $this->assertSame(302, $this->on('sito.test', 'GET', '/oauth/authorize?client_id=x')->status());
        $this->assertSame(200, $this->on('sito.test', 'GET', '/chi-siamo')->status());
        $pub = $this->on('gestione.sito.test', 'GET', '/chi-siamo');
        $this->assertSame(302, $pub->status());
        $this->assertSame('https://sito.test/chi-siamo', $pub->header('Location'));
        $this->assertSame(200, $this->on('gestione.sito.test', 'GET', '/admin/users')->status());

        // Links and passkeys follow the panel.
        $this->assertSame('https://gestione.sito.test/admin/updates', $this->app->panelLink('/admin/updates'));
        $this->assertSame('https://gestione.sito.test/oauth/google/callback', $this->app->googleLogin()->redirectUri());
        $this->on('gestione.sito.test', 'GET', '/admin');
        $this->assertSame(['https://gestione.sito.test', 'gestione.sito.test'], $this->app->passkeys()->expected($this->app->request()));
        $this->assertSame(0, $this->app->passkeys()->count($this->adminId), 'the passkey of the old address does not count: a new one is asked');

        // Way back, from the panel or from config.php.
        $this->on('gestione.sito.test', 'POST', '/admin/settings/panel-address/off', ['Origin' => 'https://gestione.sito.test'], ['_token' => $this->app->csrf()->token()]);
        $this->assertSame('', $this->app->panelAddress()->url());
        $this->app->settings()->set(PanelAddress::SETTING, 'https://gestione.sito.test');
        $config = new \ReflectionProperty($this->app, 'config');
        $config->setValue($this->app, ['panel_url_disabled' => true] + $config->getValue($this->app));
        $this->assertFalse($this->app->panelAddress()->active());
        $this->assertSame(200, $this->on('sito.test', 'GET', '/admin/users')->status());
    }

    public function testLinkExpires(): void
    {
        $this->app->settings()->set('site_url', 'https://sito.test');
        $result = $this->app->panelAddress()->prepare('https://gestione.sito.test', $this->adminId);
        $path = (string)parse_url($result['link'] ?? '', PHP_URL_PATH);
        $p = json_decode($this->app->settings()->get(PanelAddress::PENDING), true);
        $p['expires'] = time() - 1;
        $this->app->settings()->set(PanelAddress::PENDING, (string)json_encode($p));
        $this->assertSame(404, $this->on('gestione.sito.test', 'GET', $path)->status());
    }

    public function testSessionCookieAndReservedAddresses(): void
    {
        $request = new \ReflectionProperty($this->app, 'request');
        $request->setValue($this->app, \Aktora\Core\Request::fromGlobals(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'HTTP_HOST' => 'sito.test', 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'], [], [], [], [], $this->app->config()));
        $this->assertSame('__Host-aktora_test', $this->app->sessionCookieName(), 'on https the cookie cannot be shadowed by a page script');
        $request->setValue($this->app, \Aktora\Core\Request::fromGlobals(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/updates/step', 'SCRIPT_NAME' => '/index.php', 'HTTP_HOST' => 'sito.test', 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'], [], [], ['aktora_test' => 'abc'], [], $this->app->config()));
        $this->assertSame('aktora_test', $this->app->sessionCookieName(), 'a session opened by the previous version (or before the update swapped the code) is kept: nobody is signed out halfway through an update');
        $request->setValue($this->app, \Aktora\Core\Request::fromGlobals(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1'], [], [], [], [], $this->app->config()));
        $this->assertSame('aktora_test', $this->app->sessionCookieName());
        foreach (['aktora/info', 'oauth/x', 'plugins/x', 'wp-ajax', 'cerca'] as $slug) {
            $this->assertFalse(\Aktora\Pages\PageRepository::isValidSlug($slug), $slug);
        }
        $this->assertTrue(\Aktora\Pages\PageRepository::isValidSlug('mcp-strumenti'));
        $this->assertFalse(PanelAddress::isSharedPath('/mcp-strumenti'));
        $this->assertTrue(PanelAddress::isSharedPath('/mcp'));
    }

    public function testStaleHostCookieDoesNotHideTheLiveSession(): void
    {
        $dir = $this->tmp . '/storage/sessions';
        @mkdir($dir, 0700, true);
        $live = str_repeat('a', 32);
        file_put_contents($dir . '/sess_' . $live, 'user_id|i:1;');
        $request = new \ReflectionProperty($this->app, 'request');
        $https = fn(array $cookies) => \Aktora\Core\Request::fromGlobals(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/updates/step', 'SCRIPT_NAME' => '/index.php', 'HTTP_HOST' => 'sito.test', 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'], [], [], $cookies, [], $this->app->config());
        $request->setValue($this->app, $https(['aktora_test' => $live, '__Host-aktora_test' => str_repeat('b', 32)]));
        $this->assertSame('aktora_test', $this->app->sessionCookieName(), 'a "__Host-" cookie whose session is gone (an earlier attempt, undone) never hides the live one (incident of 14/12)');
        file_put_contents($dir . '/sess_' . str_repeat('b', 32), 'user_id|i:1;');
        $this->assertSame('__Host-aktora_test', $this->app->sessionCookieName(), 'both alive: the new name');
    }

    public function testSigningInDuringAnUpdateLeadsToTheUpdatePage(): void
    {
        $lock = dirname(__DIR__, 2) . '/public/.aktora-updating';
        $root = new \ReflectionProperty($this->app, 'rootDir');
        $fake = $this->tmp . '/root';
        @mkdir($fake . '/public', 0750, true);
        $root->setValue($this->app, $fake);
        $this->assertFalse($this->app->updateInProgress());
        touch($fake . '/public/.aktora-updating');
        $this->assertTrue($this->app->updateInProgress());
        $this->app->session()->set('intended', '/admin/users');
        $this->assertSame('/admin/updates', $this->app->afterLoginPath(), 'the dashboard is closed during an update: straight to the update page');
        $this->assertFalse(is_file($lock), 'the real lock is never touched');
    }
}
