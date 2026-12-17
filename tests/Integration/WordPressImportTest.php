<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Import\SafeFetcher;
use Aktora\Import\WordPressImport;
use Aktora\Import\WpContent;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class WordPressImportTest extends AppTestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/wordpress-export.xml';
    private int $adminId;
    /** @var list<string> */
    private array $fetched = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->settings()->set('site_url', 'https://www.nuovo.example');
        $jpeg = self::jpeg();
        $this->app->setService('wpImport', new WordPressImport($this->app, function (string $host) use ($jpeg): SafeFetcher {
            return new SafeFetcher($host, 5 * 1024 * 1024, static fn(string $h): array => ['93.184.216.34'], function (string $url, string $ip, int $max) use ($jpeg): array {
                $this->fetched[] = $url;
                return str_ends_with($url, '/team.jpg')
                    ? ['status' => 200, 'body' => $jpeg, 'location' => null, 'error' => null]
                    : ['status' => 404, 'body' => '', 'location' => null, 'error' => null];
            });
        }));
    }

    private static function jpeg(): string
    {
        $img = imagecreatetruecolor(80, 60);
        imagefilledrectangle($img, 0, 0, 79, 59, (int)imagecolorallocate($img, 120, 80, 200));
        ob_start();
        imagejpeg($img, null, 100);
        return (string)ob_get_clean();
    }

    private function read(string $file = self::FIXTURE): int
    {
        [$id, $error] = $this->app->wpImport()->createFromFile($file, 'export.xml', $this->adminId);
        $this->assertNull($error);
        return (int)$id;
    }

    /** @return array<string, array<string,mixed>> content items by slug */
    private function itemsBySlug(int $id): array
    {
        return array_column($this->app->wpImport()->contentItems($id), null, 'slug');
    }

    private function runToEnd(int $id): void
    {
        for ($i = 0; $i < 50; $i++) {
            $res = $this->app->wpImport()->step($id);
            if ($res['status'] !== 'running') {
                return;
            }
        }
        $this->fail('import did not finish');
    }

    // ---- reading ------------------------------------------------------------------------------------------

    public function testReadsPagesPostsAndTheirNewAddresses(): void
    {
        $id = $this->read();
        $job = $this->app->wpImport()->find($id);
        $this->assertSame('Studio Vecchio & Figli', $job['site_title']);
        $this->assertSame('https://www.vecchio.example', $job['base_url']);
        $this->assertSame(['nav_menu_item' => 1], $job['options']['ignored'], 'menus are not content; trash and attachments are handled apart');

        $items = $this->itemsBySlug($id);
        $this->assertSame(['blog/articolo-in-bozza', 'blog/primo-articolo', 'chi-siamo', 'servizi', 'servizi/web'], array_keys(array_sort($items)));
        $this->assertSame('Il primo articolo: perché Aktora', $items['blog/primo-articolo']['title']);
        $this->assertSame(1, (int)$items['chi-siamo']['selected']);
        $this->assertSame(0, (int)$items['blog/articolo-in-bozza']['selected'], 'drafts are not ticked by default');
        $this->assertSame(['contact-form-7'], $items['servizi/web']['meta']['shortcodes']);
        $this->assertCount(1, $items['chi-siamo']['meta']['files'], 'the size variants of team.jpg are one file');
        $this->assertCount(1, $items['blog/primo-articolo']['meta']['files']);
    }

    public function testAddressesAlreadyUsedAreRenamed(): void
    {
        $this->app->pages()->create(['slug' => 'chi-siamo', 'title' => 'Esistente', 'status' => 'published', 'lang' => 'it', 'html' => ''], null);
        $items = $this->itemsBySlug($this->read());
        $this->assertArrayHasKey('chi-siamo-2', $items);
        $this->assertTrue($items['chi-siamo-2']['meta']['renamed']);
    }

    public function testRefusesFilesThatAreNotWordPressExports(): void
    {
        $dir = $this->tmp . '/wxr';
        mkdir($dir);
        $cases = [
            'doctype' => '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss><channel><title>&x;</title></channel></rss>',
            'laughs' => '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;&lol;&lol;">]><rss>&lol2;</rss>',
            'not rss' => '<?xml version="1.0"?><feed><entry/></feed>',
            'no site' => '<?xml version="1.0"?><rss><channel><title>x</title></channel></rss>',
            'html' => '<html><body>ciao</body></html>',
            'broken' => '<?xml version="1.0"?><rss><channel><wp:base_site_url xmlns:wp="http://wordpress.org/export/1.2/">https://a.example</wp:base_site_url><item>',
        ];
        foreach ($cases as $name => $xml) {
            file_put_contents("$dir/f.xml", $xml);
            [$id, $error] = $this->app->wpImport()->createFromFile("$dir/f.xml", 'f.xml', $this->adminId);
            $this->assertNull($id, $name);
            $this->assertIsString($error, $name);
        }
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {imports}'), 'nothing is left behind');
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {import_items}'));
    }

    // ---- running ------------------------------------------------------------------------------------------

    public function testFullImport(): void
    {
        $id = $this->read();
        $items = $this->itemsBySlug($id);
        $chosen = [$items['chi-siamo']['id'], $items['servizi']['id'], $items['servizi/web']['id'], $items['blog/primo-articolo']['id']];
        $this->assertTrue($this->app->wpImport()->start($id, $chosen, ['download' => true, 'redirects' => true, 'blog_page' => true], $this->adminId));
        $this->runToEnd($id);

        $job = $this->app->wpImport()->find($id);
        $this->assertSame('done', $job['status']);
        $this->assertSame(3, $job['report']['pages']);
        $this->assertSame(1, $job['report']['posts']);
        $this->assertSame(1, $job['report']['media']);
        $this->assertSame(1, $job['report']['media_failed'], 'vecchia.png answered 404');
        $this->assertNotContains('https://www.vecchio.example/wp-content/uploads/2023/01/listino.pdf', $this->fetched, 'files no page uses are not downloaded');
        foreach ($this->fetched as $url) {
            $this->assertStringStartsWith('https://', $url);
        }

        $pages = $this->app->pages();
        $about = $pages->findBySlug('chi-siamo');
        $this->assertSame('draft', $about['status']);
        $mediaId = (int)$this->app->db()->value("SELECT id FROM {media} WHERE original_name = 'team.jpg'");
        $html = (string)$about['html'];
        $this->assertStringContainsString('src="/media/' . $mediaId . '/team.jpg"', $html);
        $this->assertStringNotContainsString('srcset', $html);
        $this->assertStringNotContainsString('vecchio.example', $html);
        $this->assertStringContainsString('<a href="/servizi">nostri servizi</a>', $html);
        $this->assertStringContainsString('<a href="/blog/primo-articolo">primo articolo</a>', $html);
        $this->assertStringContainsString("<p>Siamo uno studio di <strong>Torino</strong>.<br>\nLavoriamo dal 1990.</p>", $html);
        $this->assertStringNotContainsString('<!--more', $html);

        $web = $pages->findBySlug('servizi/web');
        $this->assertStringContainsString('<p>Blocco riutilizzabile.</p>', (string)$web['html'], 'reusable block inlined');
        $this->assertStringNotContainsString('<!-- wp:', (string)$web['html']);
        $this->assertStringContainsString('[contact-form-7', (string)$web['html'], 'shortcodes stay as text');

        $post = $pages->findBySlug('blog/primo-articolo');
        $this->assertSame('Il primo articolo: perché Aktora', $post['title']);
        $this->assertSame('Perché abbiamo scelto un CMS leggero.', $post['meta_description']);
        $this->assertSame('', $post['meta_title'], 'Yoast %%variables%% are dropped');
        $this->assertSame($mediaId, (int)$post['og_image_id'], 'featured image');
        $this->assertSame('article', $post['og_type']);
        $this->assertSame('2023-05-04 08:30:00', $post['published_at']);
        $this->assertStringContainsString('href="/chi-siamo#storia"', (string)$post['html']);
        $this->assertStringContainsString('/wp-content/uploads/2022/01/vecchia.png', (string)$post['html'], 'a file that failed keeps its old address');

        $media = $this->app->mediaRepo()->find($mediaId);
        $this->assertSame(strlen(self::jpeg()), (int)$media['original_size']);

        // Redirects: the old permalink and ?p=/?page_id=, but none where the address did not change.
        $sources = array_column($this->app->redirects()->all(), 'source');
        sort($sources);
        $this->assertSame(['/2023/05/primo-articolo', '/?p=20', '/?page_id=10', '/?page_id=11', '/?page_id=12'], $sources);

        $blog = $pages->findBySlug('blog');
        $this->assertSame((int)$blog['id'], $job['report']['blog_page']);
        $this->assertStringContainsString('<!--elenco:blog 20-->', (string)$blog['html']);
        $this->assertContains('import.wordpress', array_column($this->app->audit()->recent(10), 'action'));
    }

    public function testOriginalDateSurvivesPublishing(): void
    {
        $id = $this->read();
        $items = $this->itemsBySlug($id);
        $this->app->wpImport()->start($id, [$items['blog/primo-articolo']['id']], ['download' => false, 'redirects' => false, 'blog_page' => false], $this->adminId);
        $this->runToEnd($id);
        $post = $this->app->pages()->findBySlug('blog/primo-articolo');
        $this->app->pages()->update((int)$post['id'], ['status' => 'published'], $this->adminId);
        $this->assertSame('2023-05-04 08:30:00', $this->app->pages()->find((int)$post['id'])['published_at']);
        $this->assertSame([], $this->fetched, 'no download when not asked');
    }

    public function testStepsDoNotOverlap(): void
    {
        $id = $this->read();
        $this->app->wpImport()->start($id, [(int)$this->itemsBySlug($id)['chi-siamo']['id']], ['download' => true, 'redirects' => true, 'blog_page' => false], $this->adminId);
        $lock = fopen($this->tmp . '/storage/cache/import-' . $id . '.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX));
        $res = $this->app->wpImport()->step($id);
        $this->assertTrue($res['busy']);
        $this->assertSame([], $this->fetched);
        flock($lock, LOCK_UN);
    }

    // ---- panel --------------------------------------------------------------------------------------------

    public function testPanelFlowAndPermissions(): void
    {
        $editor = $this->createUser(Roles::EDITOR);
        $this->loginAs($editor);
        $this->assertSame(403, $this->get('/admin/import')->status());

        $this->loginAs($this->adminId, false);
        $this->assertSame(200, $this->get('/admin/import')->status());
        $upload = ['tmp_name' => self::FIXTURE, 'name' => 'export.xml', 'error' => UPLOAD_ERR_OK, 'size' => filesize(self::FIXTURE), 'type' => 'text/xml'];
        $this->assertSame(403, $this->post('/admin/import', [], true, ['wxr' => $upload])->status(), 'reading a file needs the password');

        $this->loginAs($this->adminId);
        $r = $this->post('/admin/import', [], true, ['wxr' => $upload]);
        $this->assertSame(303, $r->status());
        $id = (int)$this->app->db()->value('SELECT MAX(id) FROM {imports}');
        $page = $this->get('/admin/import/' . $id)->body();
        $this->assertStringContainsString('Studio Vecchio &amp; Figli', $page);
        $this->assertStringContainsString('shortcode: contact-form-7', $page);

        $items = $this->itemsBySlug($id);
        $this->assertSame(303, $this->post('/admin/import/' . $id . '/start', ['items' => [(string)$items['servizi']['id']], 'redirects' => '1'])->status());
        $step = $this->request('POST', '/admin/import/' . $id . '/step', ['_token' => $this->app->csrf()->token()], ['Origin' => 'http://localhost', 'X-Aktora-Step' => '1']);
        $this->assertSame('application/json; charset=utf-8', $step->header('Content-Type'));
        $this->runToEnd($id);
        $this->assertStringContainsString('pagine create', $this->get('/admin/import/' . $id)->body());
        $this->assertSame(419, $this->post('/admin/import/' . $id . '/step', [], false)->status());
    }

    // ---- pieces -------------------------------------------------------------------------------------------

    public function testSafeFetcherStaysOnTheOldSite(): void
    {
        $calls = 0;
        $transport = function (string $url, string $ip, int $max) use (&$calls): array {
            $calls++;
            return str_contains($url, 'redirect')
                ? ['status' => 302, 'body' => '', 'location' => 'https://evil.example/x.jpg', 'error' => null]
                : ['status' => 200, 'body' => 'ok', 'location' => null, 'error' => null];
        };
        $public = new SafeFetcher('www.vecchio.example', 1000, static fn(string $h): array => ['93.184.216.34'], $transport);
        $this->assertSame(['ok', null], $public->fetch('https://vecchio.example/a.jpg'), 'www and bare host are the same site');
        $this->assertNull($public->fetch('http://www.vecchio.example/a.jpg')[0], 'https only');
        $this->assertNull($public->fetch('https://evil.example/a.jpg')[0]);
        $this->assertNull($public->fetch('https://user:pw@www.vecchio.example/a.jpg')[0]);
        $this->assertNull($public->fetch('https://www.vecchio.example:8443/a.jpg')[0]);
        $this->assertNull($public->fetch('https://www.vecchio.example/redirect')[0], 'a redirect elsewhere is not followed');

        foreach (['127.0.0.1', '10.0.0.5', '192.168.1.1', '169.254.169.254', '100.64.0.1', '::1', 'fd00::1', '::ffff:127.0.0.1', '0.0.0.0', '64:ff9b::a00:1', '2002:7f00:1::', 'fec0::1', 'ff02::1', '224.0.0.1', '192.0.2.1'] as $ip) {
            $internal = new SafeFetcher('www.vecchio.example', 1000, static fn(string $h): array => [$ip], $transport);
            $before = $calls;
            $this->assertNull($internal->fetch('https://www.vecchio.example/a.jpg')[0], $ip);
            $this->assertSame($before, $calls, "no connection to $ip");
        }
        $mixed = new SafeFetcher('www.vecchio.example', 1000, static fn(string $h): array => ['93.184.216.34', '10.0.0.1'], $transport);
        $this->assertNull($mixed->fetch('https://www.vecchio.example/a.jpg')[0], 'every address the name resolves to must be public');
    }

    /** A minimal export: one site, the given items (raw XML), no whitespace between them if $compact. */
    private function export(string $items): string
    {
        $file = $this->tmp . '/export-' . bin2hex(random_bytes(4)) . '.xml';
        file_put_contents($file, '<?xml version="1.0" encoding="UTF-8"?><rss xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>T</title><wp:base_site_url>https://www.vecchio.example</wp:base_site_url>' . $items . '</channel></rss>');
        return $file;
    }

    private static function wpPage(int $id, string $name, string $content = 'x', string $date = '2023-01-01 10:00:00'): string
    {
        return '<item><title>P' . $id . '</title><link>https://www.vecchio.example/' . $name . '/</link><content:encoded><![CDATA[' . $content . ']]></content:encoded>'
            . '<wp:post_id>' . $id . '</wp:post_id><wp:post_name>' . $name . '</wp:post_name><wp:status>publish</wp:status><wp:post_type>page</wp:post_type>'
            . '<wp:post_date_gmt>' . $date . '</wp:post_date_gmt></item>';
    }

    public function testAdjacentItemsAreAllRead(): void
    {
        $items = '';
        foreach (range(1, 6) as $n) {
            $items .= self::wpPage($n, 'pagina-' . $n);
        }
        $this->assertCount(6, $this->app->wpImport()->contentItems($this->read($this->export($items))));
    }

    public function testReusableBlocksCannotInflateAPage(): void
    {
        $block = '<item><title>B</title><content:encoded><![CDATA[<p>' . str_repeat('x', 300000) . '</p>]]></content:encoded><wp:post_id>9</wp:post_id><wp:status>publish</wp:status><wp:post_type>wp_block</wp:post_type></item>';
        $id = $this->read($this->export($block . self::wpPage(1, 'gonfia', '<!-- wp:paragraph --><p>a</p><!-- /wp:paragraph -->' . str_repeat('<!-- wp:block {"ref":9} /-->', 10))));
        $item = $this->itemsBySlug($id)['gonfia'];
        $this->assertTrue($item['meta']['too_big']);
        $this->app->wpImport()->start($id, [(int)$item['id']], ['download' => false, 'redirects' => false, 'blog_page' => false], $this->adminId);
        $this->runToEnd($id);
        $this->assertSame('', $this->app->pages()->findBySlug('gonfia')['html']);
    }

    public function testPathologicalContentIsHandledQuickly(): void
    {
        $t = microtime(true);
        $this->assertIsString(\Aktora\Import\WpContent::autop(str_repeat("<pre>x\n\n", 50000)));
        $this->assertIsString(\Aktora\Import\WpContent::toHtml('<!-- wp:paragraph -->' . str_repeat('<!-- wp:block {', 50000)));
        $this->assertLessThan(5.0, microtime(true) - $t);
    }

    public function testAFailingElementDoesNotStopTheImport(): void
    {
        $this->app->setService('wpImport', new WordPressImport($this->app, static fn(string $host): SafeFetcher => new SafeFetcher($host, 1000, static fn(string $h): array => ['93.184.216.34'], static function (): array {
            throw new \RuntimeException('connessione esplosa');
        })));
        $id = $this->read();
        $items = $this->itemsBySlug($id);
        $this->app->wpImport()->start($id, [(int)$items['chi-siamo']['id']], ['download' => true, 'redirects' => false, 'blog_page' => false], $this->adminId);
        $this->runToEnd($id);
        $job = $this->app->wpImport()->find($id);
        $this->assertSame('done', $job['status']);
        $this->assertSame(1, $job['report']['media_failed']);
        $this->assertSame(1, $job['report']['pages'], 'the page is still created');
    }

    public function testLongAddressesStayValidAndFutureDatesAreDropped(): void
    {
        $long = str_repeat('a', 185);
        $this->app->pages()->create(['slug' => $long, 'title' => 'x', 'status' => 'draft', 'lang' => 'it', 'html' => ''], null);
        $id = $this->read($this->export(self::wpPage(1, $long, 'x', '2099-01-01 00:00:00') . self::wpPage(2, $long)));
        foreach ($this->app->wpImport()->contentItems($id) as $item) {
            $this->assertTrue(\Aktora\Pages\PageRepository::isValidSlug($item['slug']), $item['slug']);
            $this->assertLessThanOrEqual(191, strlen($item['slug']));
        }
        $this->assertNull($this->app->db()->value("SELECT date_gmt FROM {import_items} WHERE import_id = ? AND wp_id = 1", [$id]));
    }

    public function testAnImportCanBeStoppedWhileRunning(): void
    {
        $id = $this->read();
        $this->app->wpImport()->start($id, [(int)$this->itemsBySlug($id)['servizi']['id']], ['download' => false, 'redirects' => false, 'blog_page' => false], $this->adminId);
        $this->loginAs($this->adminId);
        $this->assertSame(303, $this->post('/admin/import/' . $id . '/delete')->status());
        $this->assertNull($this->app->wpImport()->find($id));
        $this->assertSame(404, $this->request('POST', '/admin/import/' . $id . '/step', ['_token' => $this->app->csrf()->token()], ['Origin' => 'http://localhost', 'X-Aktora-Step' => '1'])->status());
    }

    public function testFeedAndKeyAddressesAreReservedForRedirects(): void
    {
        foreach (['/blog/feed.xml', '/0123abcd.txt', '/plugins/x/y.js'] as $source) {
            [$rid] = $this->app->redirects()->save(['source' => $source, 'match_type' => 'exact', 'target_type' => 'path', 'target' => '/', 'code' => '301'], null, null, 'manual');
            $this->assertNull($rid, $source);
        }
    }

    public function testAutopKeepsBlocksAndPreformattedText(): void
    {
        $html = WpContent::autop("Uno\ndue\n\n<ul>\n<li>a</li>\n</ul>\n\n<pre>x\n\ny</pre>\n\nFine");
        $this->assertSame("<p>Uno<br>\ndue</p>\n\n<ul>\n\n<li>a</li>\n\n</ul>\n\n<pre>x\n\ny</pre>\n\n<p>Fine</p>", $html);
    }
}

/**
 * @param array<string,mixed> $a
 * @return array<string,mixed>
 */
function array_sort(array $a): array
{
    ksort($a);
    return $a;
}
