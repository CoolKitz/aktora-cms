<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Pages\PageCache;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class CacheTest extends AppTestCase
{
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
    }

    /** @param array<string,string> $extra */
    private function page(string $slug, array $extra = []): int
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', $extra + ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => "<p>$slug v1</p>"]);
        $this->logout();
        return (int)$this->app->pages()->findBySlug($slug)['id'];
    }

    public function testPageCacheTtlAndStats(): void
    {
        $dir = $this->app->storageDir() . '/cache/pages-test';
        $cache = new PageCache($dir);
        $this->assertNull($cache->get('x'));
        $cache->put('x', '<p>a</p>');
        $this->assertSame('<p>a</p>', $cache->get('x'));
        $this->assertTrue($cache->has('x'));
        $this->assertSame('<p>a</p>', $cache->get('x', 10), 'within TTL');
        touch($dir . '/' . hash('sha256', 'x') . '.html', time() - 700);
        $this->assertNull($cache->get('x', 10), 'older than 10 minutes');
        $this->assertFalse($cache->has('x'), 'expired entry removed itself');

        $cache->put('home', str_repeat('a', 100));
        $cache->put('other', str_repeat('b', 50));
        $stats = $cache->stats();
        $this->assertSame(2, $stats['count']);
        $this->assertSame(150, $stats['bytes']);
        $this->assertNotNull($stats['oldest']);
        $cache->forget('home');
        $this->assertSame(1, $cache->stats()['count']);
        $cache->clear();
        $this->assertSame(['count' => 0, 'bytes' => 0, 'oldest' => null, 'newest' => null], $cache->stats());
        $this->assertSame('', PageCache::keyFor('home', 'home'));
        $this->assertSame('chi-siamo', PageCache::keyFor('chi-siamo', 'home'));
    }

    public function testPagesAreCachedByDefault(): void
    {
        $this->page('servizi');
        $this->assertSame('miss', $this->get('/servizi')->header('X-Aktora-Cache'));
        $this->assertSame('hit', $this->get('/servizi')->header('X-Aktora-Cache'));
        $this->assertNull($this->get('/servizi')->header('Cache-Control'), 'no browser caching unless configured');
    }

    public function testDisablingCacheStopsBothReadingAndWriting(): void
    {
        $this->page('servizi');
        $this->get('/servizi'); // warms the cache
        $this->assertSame('hit', $this->get('/servizi')->header('X-Aktora-Cache'));

        $this->app->settings()->set('page_cache_enabled', '0');
        $this->assertSame('bypass', $this->get('/servizi')->header('X-Aktora-Cache'), 'stale cache file is ignored while off');
        $this->app->settings()->set('page_cache_enabled', '1');
        $this->assertSame('hit', $this->get('/servizi')->header('X-Aktora-Cache'), 'the old file is still there: off never wrote anything new, but never deleted it either');
    }

    public function testPageMarkedNoCacheIsNeverWrittenToDisk(): void
    {
        $id = $this->page('promo', ['no_cache' => '1']);
        $this->assertSame(1, (int)$this->app->pages()->find($id)['no_cache']);
        $first = $this->get('/promo');
        $this->assertSame('bypass', $first->header('X-Aktora-Cache'));
        $this->assertSame('no-store', $first->header('Cache-Control'));
        $this->assertSame('bypass', $this->get('/promo')->header('X-Aktora-Cache'), 'still never cached on the next request');

        // Turning it off lets the page start caching normally.
        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id, ['title' => 'Promo', 'slug' => 'promo', 'status' => 'published', 'lang' => 'it', 'html' => '<p>promo v2</p>']);
        $this->logout();
        $this->assertSame('miss', $this->get('/promo')->header('X-Aktora-Cache'));
        $this->assertSame('hit', $this->get('/promo')->header('X-Aktora-Cache'));
    }

    public function testBrowserCacheHeaderIsOptIn(): void
    {
        $this->page('servizi');
        $this->app->settings()->set('page_cache_browser_seconds', '300');
        $miss = $this->get('/servizi');
        $this->assertSame('public, max-age=300', $miss->header('Cache-Control'));
        $hit = $this->get('/servizi');
        $this->assertSame('hit', $hit->header('X-Aktora-Cache'));
        $this->assertSame('public, max-age=300', $hit->header('Cache-Control'), 'applies on a cache hit too');
    }

    public function testTtlExpiresServerSideCache(): void
    {
        $this->page('servizi');
        $this->app->settings()->set('page_cache_ttl_minutes', '5');
        $this->get('/servizi');
        $file = $this->app->storageDir() . '/cache/pages/' . hash('sha256', 'servizi') . '.html';
        $this->assertTrue(is_file($file));
        touch($file, time() - 301 * 60);
        $this->assertSame('miss', $this->get('/servizi')->header('X-Aktora-Cache'), 'expired: regenerated');
    }

    private function admin(string $username = 'admin'): int
    {
        $id = $this->createUser(Roles::ADMIN, $username);
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        return $id;
    }

    public function testAdminPanel(): void
    {
        $admin = $this->admin();
        $id = $this->page('servizi');
        $this->get('/servizi'); // warm the cache

        $this->loginAs($this->editorId);
        $this->assertSame(403, $this->get('/admin/cache')->status(), 'editors cannot manage cache settings');
        $this->logout();

        $this->loginAs($admin);
        $body = $this->get('/admin/cache')->body();
        $this->assertStringContainsString('1 / 1', $body, 'one of one pages cached');
        $this->assertStringContainsString('Svuota', $body);

        $save = $this->post('/admin/cache', ['page_cache_enabled' => '1', 'page_cache_ttl_minutes' => '15', 'page_cache_browser_seconds' => '60']);
        $this->assertRedirectTo('/admin/cache', $save);
        $this->assertSame('15', $this->app->settings()->get('page_cache_ttl_minutes'));

        $this->post('/admin/cache/pages/' . $id . '/forget');
        $this->logout();
        $this->assertSame('miss', $this->get('/servizi')->header('X-Aktora-Cache'), 'forgotten by the admin action');

        $this->loginAs($admin);
        $this->post('/admin/cache/clear');
        $this->assertSame(404, $this->post('/admin/cache/pages/999999/forget')->status());
        $this->logout();
        $this->assertSame('miss', $this->get('/servizi')->header('X-Aktora-Cache'));
    }

    public function testSettingsAreBounded(): void
    {
        $this->loginAs($this->admin());
        $this->post('/admin/cache', ['page_cache_enabled' => '1', 'page_cache_ttl_minutes' => '999999', 'page_cache_browser_seconds' => '-5']);
        $this->assertSame('10080', $this->app->settings()->get('page_cache_ttl_minutes'), 'capped at a week');
        $this->assertSame('0', $this->app->settings()->get('page_cache_browser_seconds'), 'negative clamped to 0');
    }
}
