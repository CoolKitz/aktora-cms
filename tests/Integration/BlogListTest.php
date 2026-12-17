<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class BlogListTest extends AppTestCase
{
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
        $this->app->settings()->set('site_url', 'https://www.example.it');
    }

    /** @param array<string,string> $extra */
    private function page(string $slug, string $html = '', array $extra = []): int
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', $extra + ['title' => ucfirst(basename($slug)), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => $html !== '' ? $html : "<p>$slug</p>"]);
        $this->logout();
        return (int)$this->app->pages()->findBySlug($slug)['id'];
    }

    private function dated(int $id, string $date): void
    {
        $this->app->db()->update('pages', ['published_at' => $date], ['id' => $id]);
        $this->app->pageCache()->clear();
    }

    public function testListsTheSectionNewestFirst(): void
    {
        $this->page('blog', '<h1>Blog</h1><!--elenco:blog 2-->');
        $this->dated($this->page('blog/vecchio', '', ['meta_description' => 'Il primo.']), '2023-01-10 10:00:00');
        $this->dated($this->page('blog/nuovo', '', ['title' => 'Nuovo <b>&</b>']), '2024-06-01 10:00:00');
        $this->dated($this->page('blog/medio'), '2023-08-20 23:30:00');
        $this->page('blog/bozza', '', ['status' => 'draft']);
        $this->page('blog/nascosto', '', ['no_index' => '1']);
        $this->page('altro/pagina');

        $html = $this->get('/blog')->body();
        $this->assertStringContainsString('<ul class="aktora-list aktora-list--blog">', $html);
        $this->assertSame(2, substr_count($html, '<li class="aktora-list__item">'), 'limit');
        $this->assertLessThan(strpos($html, '/blog/medio'), strpos($html, '/blog/nuovo'));
        $this->assertStringNotContainsString('/blog/vecchio', $html);
        $this->assertStringContainsString('Nuovo &lt;b&gt;&amp;&lt;/b&gt;', $html, 'titles are escaped');
        $this->assertStringContainsString('<time class="aktora-list__date" datetime="2023-08-21">21 agosto 2023</time>', $html, 'dates in the site time zone');
        $this->assertStringNotContainsString('bozza', $html);
        $this->assertStringNotContainsString('nascosto', $html, 'pages kept out of search engines stay out of lists too');
        $this->assertStringNotContainsString('altro/pagina', $html);
        $this->assertStringNotContainsString('<!--elenco', $html);
    }

    public function testAllAndDefaultAndEmpty(): void
    {
        $this->page('news', '<!--elenco:news tutti--><!--elenco:progetti-->');
        foreach (range(1, 25) as $n) {
            $this->page('news/n' . $n);
        }
        $html = $this->get('/news')->body();
        $this->assertSame(25, substr_count($html, 'aktora-list__item'));
        $this->assertStringContainsString('Nessun contenuto pubblicato.', $html);

        $this->page('archivio', '<!--elenco:news-->');
        $this->assertSame(20, substr_count($this->get('/archivio')->body(), 'aktora-list__item'), 'default 20');
    }

    public function testListFollowsPublications(): void
    {
        $this->page('blog', '<!--elenco:blog-->');
        $this->assertStringContainsString('Nessun contenuto pubblicato.', $this->get('/blog')->body());
        $this->page('blog/arrivato');
        $this->assertStringContainsString('/blog/arrivato', $this->get('/blog')->body(), 'the cached section page was refreshed');
    }

    public function testFeed(): void
    {
        $this->assertSame(404, $this->get('/blog/feed.xml')->status(), 'no section page');
        $this->page('blog', '<!--elenco:blog-->', ['meta_description' => 'Notizie dello studio']);
        $this->dated($this->page('blog/primo', '', ['meta_description' => 'Primo & unico']), '2024-03-05 08:00:00');

        $r = $this->get('/blog/feed.xml');
        $this->assertSame(200, $r->status());
        $this->assertStringStartsWith('application/rss+xml', (string)$r->header('Content-Type'));
        $xml = simplexml_load_string($r->body());
        $this->assertNotFalse($xml);
        $this->assertSame('Notizie dello studio', (string)$xml->channel->description);
        $this->assertSame('https://www.example.it/blog/primo', (string)$xml->channel->item[0]->link);
        $this->assertSame('Primo & unico', (string)$xml->channel->item[0]->description);
        $this->assertSame('Tue, 05 Mar 2024 08:00:00 +0000', (string)$xml->channel->item[0]->pubDate);

        $this->assertStringContainsString('<link rel="alternate" type="application/rss+xml" title="Blog" href="https://www.example.it/blog/feed.xml">', $this->get('/blog')->body());

        $this->page('altro', '<p>senza elenco</p>');
        $this->assertSame(404, $this->get('/altro/feed.xml')->status(), 'only sections that list themselves');
        $this->app->settings()->set('site_url', '');
        $this->assertSame(404, $this->get('/blog/feed.xml')->status(), 'feeds need absolute links');
    }

    public function testMarkerInsideAFragmentIsNotExpanded(): void
    {
        $this->page('blog/x');
        $this->app->db()->insert('snippets', ['snippet_key' => 'lista', 'name' => 'Lista', 'html' => '<!--elenco:blog-->', 'css' => '', 'js' => '', 'created_at' => $this->app->db()->now(), 'updated_at' => $this->app->db()->now()]);
        $html = $this->app->composer()->render(['html' => '<!--snippet:lista-->', 'title' => 't', 'lang' => 'it']);
        $this->assertStringNotContainsString('aktora-list__item', $html, 'one level only, like every marker');
    }
}
