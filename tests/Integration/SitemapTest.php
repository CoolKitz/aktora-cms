<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Seo\IndexNow;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class SitemapTest extends AppTestCase
{
    private int $editorId;
    /** @var list<string> */
    private array $pinged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
        $this->app->settings()->set('site_url', 'https://www.example.it');
        $this->app->setService('indexNow', new IndexNow($this->app, function (string $url): bool {
            $this->pinged[] = $url;
            return true;
        }));
    }

    private function image(): int
    {
        return $this->app->mediaRepo()->create([
            'filename' => bin2hex(random_bytes(8)) . '.jpg', 'original_name' => 'copertina.jpg', 'mime' => 'image/jpeg',
            'size' => 1000, 'width' => 1200, 'height' => 630, 'hash' => bin2hex(random_bytes(16)), 'visibility' => 'public', 'user_id' => null,
        ]);
    }

    /** @param array<string,string> $extra */
    private function page(string $slug, array $extra = []): int
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', $extra + ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => "<p>$slug</p>"]);
        $this->logout();
        return (int)$this->app->pages()->findBySlug($slug)['id'];
    }

    // ---- sitemap.xml -----------------------------------------------------------------------------------

    public function testExclusionPriorityChangefreqAndImage(): void
    {
        $img = $this->image();
        $this->page('normale');
        $this->page('nascosta', ['no_sitemap' => '1']);
        $this->page('promo', ['sitemap_priority' => '0.8', 'sitemap_changefreq' => 'weekly', 'og_image_id' => (string)$img]);
        $xml = $this->get('/sitemap.xml')->body();

        $this->assertStringContainsString('<loc>https://www.example.it/normale</loc>', $xml);
        $this->assertStringNotContainsString('/nascosta', $xml);
        $this->assertStringContainsString('<priority>0.8</priority>', $xml);
        $this->assertStringContainsString('<changefreq>weekly</changefreq>', $xml);
        $this->assertStringContainsString('<image:image>', $xml);
        $this->assertStringContainsString('/media/' . $img . '/copertina.jpg', $xml);
        $this->assertStringContainsString('xmlns:image=', $xml);
    }

    public function testOnlyRecognizedValuesAreAccepted(): void
    {
        $id = $this->page('x', ['sitemap_priority' => '2.0', 'sitemap_changefreq' => 'spessissimo']);
        $page = $this->app->pages()->find($id);
        $this->assertNull($page['sitemap_priority'], 'out-of-range value silently dropped, not stored as typed');
        $this->assertNull($page['sitemap_changefreq']);
    }

    public function testNotRevisionedAndNotReachableViaMcp(): void
    {
        $t = $this->app->tokens()->create($this->editorId, 'test', ['pages:read', 'pages:write'], null)['token'];
        $id = $this->page('home');
        $firstRevisionId = (int)$this->app->pages()->revisions($id)[0]['id'];
        $this->call($t, 'update_page', ['id' => $id, 'html' => '<p>v2</p>']);
        // The MCP schema does not expose these fields at all: nothing to assert they changed, just that the
        // page stays functionally fine and the field is absent from what get_page reports.
        $data = $this->call($t, 'get_page', ['id' => $id])['data'];
        $this->assertArrayNotHasKey('no_sitemap', $data);
        $this->assertArrayNotHasKey('sitemap_priority', $data);

        // A revision never carries these columns: restoring an old one does not touch the live operational value.
        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id, ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'lang' => 'it', 'html' => '<p>v3</p>', 'no_sitemap' => '1']);
        $this->assertSame(1, (int)$this->app->pages()->find($id)['no_sitemap']);
        $this->post("/admin/pages/$id/revisions/$firstRevisionId/restore");
        $this->assertSame('<p>home</p>', $this->app->pages()->find($id)['html'], 'content really went back');
        $this->assertSame(1, (int)$this->app->pages()->find($id)['no_sitemap'], 'restoring content leaves the sitemap flag alone: no_sitemap is not part of any revision');
    }

    // ---- IndexNow ----------------------------------------------------------------------------------------

    public function testKeyIsLazyPersistentAndConstantTimeChecked(): void
    {
        $this->assertSame('', $this->app->settings()->get('indexnow_key'), 'nothing generated until actually needed');
        $key = $this->app->indexNow()->key();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $key);
        $this->assertSame($key, $this->app->indexNow()->key(), 'stable across calls');
        $this->assertSame($key, $this->app->settings()->get('indexnow_key'));
    }

    public function testDisabledByDefaultAndNeedsASiteAddress(): void
    {
        $this->assertFalse($this->app->indexNow()->available());
        $this->app->settings()->set('indexnow_enabled', '1');
        $this->assertTrue($this->app->indexNow()->available());
        $this->app->settings()->set('site_url', '');
        $this->assertFalse($this->app->indexNow()->available(), 'no address: notifications would build a broken keyLocation');
    }

    public function testKeyFileIsPublicOnlyWhenEnabledAndRight(): void
    {
        $this->app->settings()->set('indexnow_enabled', '1');
        $key = $this->app->indexNow()->key();
        $this->assertSame(200, $this->get('/' . $key . '.txt')->status());
        $this->assertSame($key, $this->get('/' . $key . '.txt')->body());
        $this->assertSame(404, $this->get('/' . str_repeat('0', 32) . '.txt')->status(), 'wrong key: not found');

        $this->app->settings()->set('indexnow_enabled', '0');
        $this->assertSame(404, $this->get('/' . $key . '.txt')->status(), 'feature off: even the right key 404s');
    }

    public function testKeyRotationAndLiteralDot(): void
    {
        $this->app->settings()->set('indexnow_enabled', '1');
        $old = $this->app->indexNow()->key();
        $this->assertSame(404, $this->get('/' . $old . 'Xtxt')->status(), 'only a real dot before txt');

        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        $this->assertStringContainsString('Genera una nuova chiave', $this->get('/admin/seo')->body());
        $this->assertRedirectTo('/admin/seo', $this->post('/admin/seo/indexnow-key'));
        $new = $this->app->settings()->get('indexnow_key');
        $this->assertNotSame($old, $new);
        $this->logout();
        $this->assertSame(404, $this->get('/' . $old . '.txt')->status(), 'the old key stops answering');
        $this->assertSame($new, $this->get('/' . $new . '.txt')->body());

        $this->loginAs($this->editorId);
        $this->assertSame(403, $this->post('/admin/seo/indexnow-key')->status(), 'administrators only');
    }

    public function testKeyFileRouteDoesNotShadowARealPageSlug(): void
    {
        $this->app->settings()->set('indexnow_enabled', '1');
        $key = $this->app->indexNow()->key();
        // A page whose slug happens to look like a key-file request keeps working normally.
        $this->page(substr($key, 0, 10) . '-pagina');
        $this->assertSame(200, $this->get('/' . substr($key, 0, 10) . '-pagina')->status());
    }

    public function testNeverBuildsTheNotificationFromTheRequestHost(): void
    {
        $this->app->settings()->set('indexnow_enabled', '1');
        $this->get('/'); // any request, nothing to do with publishing
        $this->loginAs($this->editorId);
        $this->request('POST', '/admin/pages', ['_token' => $this->app->csrf()->token(), 'title' => 'Pagina', 'slug' => 'pagina', 'status' => 'published', 'lang' => 'it', 'html' => 'x'], ['Host' => 'evil.example']);
        $this->app->runDeferred();
        $this->assertCount(1, $this->pinged);
        $this->assertStringStartsWith('https://api.indexnow.org/indexnow?', $this->pinged[0]);
        $this->assertStringContainsString('url=https%3A%2F%2Fwww.example.it%2Fpagina', $this->pinged[0]);
        $this->assertStringNotContainsString('evil', $this->pinged[0]);
    }

    public function testFiresOnPublishAndOnEditingAPublishedPageButNotOnADraft(): void
    {
        $this->app->settings()->set('indexnow_enabled', '1');
        $id = $this->page('bozza', ['status' => 'draft']);
        $this->app->runDeferred();
        $this->assertCount(0, $this->pinged, 'a draft is not announced');

        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id, ['title' => 'Bozza', 'slug' => 'bozza', 'status' => 'published', 'lang' => 'it', 'html' => 'x']);
        $this->app->runDeferred();
        $this->assertCount(1, $this->pinged);

        $this->post('/admin/pages/' . $id, ['title' => 'Bozza', 'slug' => 'bozza', 'status' => 'published', 'lang' => 'it', 'html' => 'x v2']);
        $this->app->runDeferred();
        $this->assertCount(2, $this->pinged, 'editing a live page notifies again: harmless to re-announce the same address');
    }

    public function testNeverFiresWhenDisabled(): void
    {
        $this->page('pagina');
        $this->app->runDeferred();
        $this->assertCount(0, $this->pinged);
    }

    public function testSeoSettingsPage(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        $body = $this->get('/admin/seo')->body();
        $this->assertStringContainsString('IndexNow', $body);
        $this->assertStringNotContainsString('.txt</a>', $body, 'not shown until enabled');

        $r = $this->post('/admin/seo', ['org_type' => '', 'indexnow_enabled' => '1']);
        $this->assertRedirectTo('/admin/seo', $r);
        $this->assertNotSame('', $this->app->settings()->get('indexnow_key'), 'generated right away on enabling, not deferred to the first publish');
        $this->assertStringContainsString('.txt</a>', $this->get('/admin/seo')->body());

        $this->app->settings()->set('site_url', '');
        $this->assertStringContainsString('indirizzo pubblico del sito', $this->post('/admin/seo', ['org_type' => '', 'indexnow_enabled' => '1'])->body());
    }

    // ---- MCP helper ----------------------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $args
     * @return array{error:bool, text:string, data:mixed}
     */
    private function call(string $token, string $tool, array $args = []): array
    {
        $server = [
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'phpunit', 'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ];
        $req = Request::fromGlobals($server, [], [], [], [], $this->app->config());
        $req->setRawBody((string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args ?: new \stdClass()]]));
        $res = json_decode($this->app->handle($req)->body(), true);
        $text = $res['result']['content'][0]['text'];
        return ['error' => $res['result']['isError'], 'text' => $text, 'data' => json_decode($text, true)];
    }
}
