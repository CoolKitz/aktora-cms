<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\App;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;
use Aktora\Wp\PluginManager;
use Aktora\Core\Brand;

/** Plugins declare global functions: each test needs a fresh PHP process. */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class PluginRoutesTest extends AppTestCase
{
    private const PASS = 'CorrectHorse-Battery-9';
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $dst = $this->tmp . '/storage/plugins';
        mkdir($dst, 0750, true);
        exec('cp -R ' . escapeshellarg(dirname(__DIR__) . '/fixtures/plugins/route-probe') . ' ' . escapeshellarg("$dst/route-probe"));
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>home</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $this->app->pages()->create(['slug' => 'chi-siamo', 'title' => 'Chi siamo', 'status' => 'published', 'html' => '<p>pagina di aktora</p>', 'css' => '', 'js' => '', 'head' => ''], null);
    }

    private function enable(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/route-probe/scan');
        $this->post('/admin/plugins/route-probe/enable', ['acknowledge' => '1']);
        $this->logout();
    }

    public function testScanAsksForRoutesAndTheCardShowsTheAddress(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/route-probe/scan');
        $scan = json_decode((string)$this->app->db()->value('SELECT scan FROM {plugins} WHERE slug = ?', ['route-probe']), true);
        $this->assertContains('routes', $scan['permissions']);
        $this->assertContains('public', $scan['permissions']);
        $this->post('/admin/plugins/route-probe/enable', ['acknowledge' => '1']);
        $page = $this->get('/admin/plugins')->body();
        $this->assertStringContainsString('/probe-app/', $page);
        $this->assertStringContainsString('Occupato da ' . Brand::NAME . ' (/chi-siamo)', $page);
    }

    public function testFullPageWithSignInAndReturn(): void
    {
        $this->enable();
        $r = $this->get('/probe-app/');
        $this->assertSame(302, $r->status(), substr($r->body(), 0, 200));
        $this->assertStringEndsWith('/admin/login?ritorno=%2Fprobe-app%2F', (string)$r->header('Location'));
        $this->assertSame('private, no-store', $r->header('Cache-Control'));

        $editor = $this->createUser(Roles::EDITOR, 'editor', self::PASS);
        $this->assertSame(200, $this->get('/admin/login?ritorno=' . rawurlencode('/probe-app/'))->status());
        $login = $this->post('/admin/login', ['login' => 'editor', 'password' => self::PASS]);
        $this->assertStringEndsWith('/probe-app/', (string)$login->header('Location'), 'back to the plugin page after signing in');

        $this->loginAs($editor);
        $page = $this->get('/probe-app');
        $this->assertSame(200, $page->status());
        $this->assertStringContainsString('<html lang="it"><body class="probe">probe-app-ok</body></html>', $page->body(), 'output before exit/die is kept');
        $this->assertSame('private, no-store', $page->header('Cache-Control'));
        $this->assertSame('noindex', $page->header('X-Robots-Tag'));
        $this->assertSame('SAMEORIGIN', $page->header('X-Frame-Options'));
        $this->assertNull($page->header('X-Aktora-Plugin-Page'), 'internal marker never sent');
        $this->assertNull($page->header('Content-Security-Policy'), 'public CSP off: none');

        $this->app->settings()->set('csp_mode', 'enforce');
        $csp = (string)$this->get('/probe-app')->header('Content-Security-Policy');
        $this->assertStringContainsString("'wasm-unsafe-eval'", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringNotContainsString('sha256-', $csp, 'not the hash policy of the pages');
    }

    public function testMatchesAndPrecedence(): void
    {
        $this->enable();
        $this->assertSame('item 42', $this->get('/probe-item/42')->body(), '$matches[1] becomes the query variable');
        $chi = $this->get('/chi-siamo');
        $this->assertStringContainsString('pagina di aktora', $chi->body(), 'an Aktora page wins');
        $this->assertSame(404, $this->get('/probe-item/abc')->status());
        $this->assertSame(404, $this->get('/nessuno')->status());
        [$rid, $err] = $this->app->redirects()->save(['source' => '/probe-item/7', 'match_type' => 'exact', 'target_type' => 'path', 'target' => '/', 'code' => '301'], null, $this->adminId, 'manual');
        $this->assertNotNull($rid, implode(' ', $err));
        $this->assertSame(301, $this->get('/probe-item/7')->status(), 'a redirect of Aktora wins');
    }

    public function testNoRoutesWithoutPermission(): void
    {
        $this->enable();
        $this->app->db()->update('plugins', ['granted' => json_encode(['permissions' => ['public'], 'hosts' => []])], ['slug' => 'route-probe']);
        $rt = $this->app->wp('public');
        $this->assertNotNull($rt);
        (new \ReflectionProperty($rt, 'grants'))->setValue($rt, ['route-probe' => ['permissions' => ['public'], 'hosts' => []]]);
        $this->assertSame(404, $this->get('/probe-item/42')->status());
        $this->assertContains('routes', PluginManager::grantOf($this->app->db()->value('SELECT denied FROM {plugins} WHERE slug = ?', ['route-probe']))['permissions']);
    }

    public function testPublicReturnPath(): void
    {
        $this->assertSame('/converto/', App::publicReturnPath('/converto/'));
        $this->assertSame('/a?x=1&y=2', App::publicReturnPath('/a?x=1&y=2'));
        foreach (['//evil.example', '/\\evil.example', 'https://evil.example/', '/admin', '/admin/users', '/a/../admin', "/a\t/b", '/a//b', 'converto', ''] as $bad) {
            $this->assertNull(App::publicReturnPath($bad), $bad);
        }
    }

    public function testPathologicalPatternFailsFast(): void
    {
        $this->enable();
        $before = ini_get('pcre.backtrack_limit');
        $start = microtime(true);
        $r = $this->get('/' . str_repeat('a', 60) . 'b');
        $this->assertSame(404, $r->status());
        $this->assertLessThan(1.0, microtime(true) - $start, 'a plugin pattern cannot hold a "page not found" request');
        $this->assertSame($before, ini_get('pcre.backtrack_limit'), 'limit restored');
    }
}
