<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class SnippetsTest extends AppTestCase
{
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
    }

    public function testPanelCreateIncludeAndEditAffectsPublishedPage(): void
    {
        $this->loginAs($this->editorId);
        $r = $this->post('/admin/snippets', ['name' => 'Intestazione', 'key' => 'header', 'html' => '<header>Sito</header>', 'css' => 'header{color:red}', 'js' => 'console.log("h")']);
        $this->assertSame(303, $r->status());
        $snippet = $this->app->snippets()->findByKey('header');
        $this->assertNotNull($snippet);

        $this->post('/admin/pages', ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<!--snippet:header--><p>Corpo</p>', 'css' => 'p{color:blue}', 'js' => '', 'head' => '']);
        $id = $this->app->pages()->findBySlug('home')['id'];

        $pub = $this->get('/');
        $this->assertSame(200, $pub->status());
        $this->assertStringContainsString('<header>Sito</header>', $pub->body());
        $this->assertStringContainsString('<p>Corpo</p>', $pub->body());
        // Snippet CSS/JS are merged in, snippet CSS first so the page's own CSS can still override it.
        $this->assertStringContainsString('header{color:red}', $pub->body());
        $this->assertStringContainsString('console.log("h")', $pub->body());
        $this->assertMatchesRegularExpression('/header\{color:red\}.*p\{color:blue\}/s', $pub->body());
        $this->assertSame('miss', $pub->header('X-Aktora-Cache'));
        $this->assertSame('hit', $this->get('/')->header('X-Aktora-Cache'));

        // Editing the snippet in the panel applies directly (informed action) and busts the whole page cache.
        $this->post('/admin/snippets/' . $snippet['id'], ['name' => 'Intestazione', 'key' => 'header', 'html' => '<header>Nuovo</header>', 'css' => '', 'js' => '']);
        $pub = $this->get('/');
        $this->assertStringContainsString('<header>Nuovo</header>', $pub->body());
        $this->assertSame('miss', $pub->header('X-Aktora-Cache'), 'snippet change invalidates the cache of pages that use it');

        // The listing and the page editor both report the relationship.
        $this->assertStringContainsString('Home', $this->get('/admin/snippets')->body());
        $this->assertStringContainsString('header', $this->get('/admin/pages/' . $id . '/edit')->body());
    }

    public function testMissingSnippetRendersInertPlaceholderNotError(): void
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<!--snippet:ghost--><p>x</p>', 'css' => '', 'js' => '', 'head' => '']);
        $r = $this->get('/');
        $this->assertSame(200, $r->status());
        $this->assertStringContainsString('<!-- frammento "ghost" non trovato -->', $r->body());
        $this->assertStringContainsString('<p>x</p>', $r->body());
    }

    public function testSnippetMarkersAreNotResolvedRecursively(): void
    {
        $this->loginAs($this->editorId);
        $a = $this->app->snippets()->create(['name' => 'A', 'snippet_key' => 'a', 'html' => '<!--snippet:b-->', 'css' => '', 'js' => ''], $this->editorId);
        $this->app->snippets()->create(['name' => 'B', 'snippet_key' => 'b', 'html' => '<span>B</span>', 'css' => '', 'js' => ''], $this->editorId);
        $this->post('/admin/pages', ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<!--snippet:a-->', 'css' => '', 'js' => '', 'head' => '']);
        $body = $this->get('/')->body();
        // "a" resolves to the literal text "<!--snippet:b-->" (left inert), never to B's own markup.
        $this->assertStringNotContainsString('<span>B</span>', $body);
        $this->assertStringContainsString('<!--snippet:b-->', $body);
    }

    public function testKeyValidationAndCollisions(): void
    {
        $this->loginAs($this->editorId);
        foreach ([['name' => ''], ['name' => 'Valido', 'key' => '!!!'], ['name' => 'x', 'key' => str_repeat('a', 61)]] as $bad) {
            $r = $this->post('/admin/snippets', $bad + ['html' => '', 'css' => '', 'js' => '']);
            $this->assertSame(422, $r->status(), (string)json_encode($bad));
        }
        $this->post('/admin/snippets', ['name' => 'Uno', 'key' => 'nav', 'html' => '', 'css' => '', 'js' => '']);
        $r = $this->post('/admin/snippets', ['name' => 'Due', 'key' => 'nav', 'html' => '', 'css' => '', 'js' => '']);
        $this->assertSame(422, $r->status(), 'duplicate key');
        $this->assertSame(1, $this->app->snippets()->count());
    }

    public function testDeleteLeavesInertPlaceholderAndRevisionsAreVersioned(): void
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/snippets', ['name' => 'Nav', 'key' => 'nav', 'html' => '<nav>v1</nav>', 'css' => '', 'js' => '']);
        $id = $this->app->snippets()->findByKey('nav')['id'];
        $this->post('/admin/snippets/' . $id, ['name' => 'Nav', 'key' => 'nav', 'html' => '<nav>v2</nav>', 'css' => '', 'js' => '']);
        $this->assertCount(2, $this->app->snippets()->revisions($id));

        $this->post('/admin/pages', ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<!--snippet:nav-->', 'css' => '', 'js' => '', 'head' => '']);
        $this->assertStringContainsString('<nav>v2</nav>', $this->get('/')->body());

        $this->post('/admin/snippets/' . $id . '/delete');
        $this->assertSame(404, $this->get('/admin/snippets/' . $id . '/edit')->status());
        $this->assertStringContainsString('non trovato', $this->get('/')->body());
    }

    /**
     * A marker for a large snippet, repeated many times, must not make the renderer build an output sized
     * marker-count × snippet-size (a ~2 MB page of markers for a ~2 MB snippet would ask for ~200 GB and
     * crash the worker — found in review; see PageRenderer::MAX_SNIPPET_EXPANSION).
     */
    public function testSnippetExpansionIsBoundedAgainstAmplification(): void
    {
        $big = str_repeat('x', 100_000);
        $this->app->snippets()->create(['name' => 'Big', 'snippet_key' => 'big', 'html' => $big, 'css' => '', 'js' => ''], $this->editorId);
        $this->app->pages()->create(['title' => 'Bomb', 'slug' => 'bomb', 'status' => 'published', 'html' => str_repeat('<!--snippet:big-->', 200), 'lang' => 'it'], $this->editorId);

        $r = $this->get('/bomb');
        $this->assertSame(200, $r->status(), 'renders instead of crashing');
        $body = $r->body();
        // 200 copies would be ~20 MB; the budget (8 MB) stops substitution well before that.
        $this->assertLessThan(16_000_000, strlen($body));
        $this->assertStringContainsString('troppi frammenti', $body, 'markers past the budget are left as an inert placeholder');
        $this->assertStringContainsString($big, $body, 'markers within the budget still resolve normally');
    }

    public function testOnlyReferencedSnippetsAreFetchedForRendering(): void
    {
        $this->app->snippets()->create(['name' => 'Header', 'snippet_key' => 'header', 'html' => '<h>H</h>', 'css' => '', 'js' => ''], $this->editorId);
        $this->app->snippets()->create(['name' => 'Unused', 'snippet_key' => 'unused', 'html' => '<u>U</u>', 'css' => '', 'js' => ''], $this->editorId);
        $map = $this->app->snippets()->indexedByKeysReferencedIn('<!--snippet:header--><p>x</p>');
        $this->assertArrayHasKey('header', $map);
        $this->assertArrayNotHasKey('unused', $map);
        $this->assertSame([], $this->app->snippets()->indexedByKeysReferencedIn('<p>niente frammenti qui</p>'));
    }

    public function testAutomaticPlacementWholeSiteWithExclusionsAndPositions(): void
    {
        $this->loginAs($this->editorId);
        $home = $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<p>corpo</p>', 'lang' => 'it'], $this->editorId);
        $full = $this->app->pages()->create(['title' => 'Doc', 'slug' => 'doc', 'status' => 'published', 'html' => "<!DOCTYPE html><html><head><title>D</title></head><body class=\"x\"><p>doc</p></body></html>", 'lang' => 'it'], $this->editorId);
        $landing = $this->app->pages()->create(['title' => 'Landing', 'slug' => 'landing', 'status' => 'published', 'html' => '<p>landing</p>', 'lang' => 'it'], $this->editorId);

        $r = $this->post('/admin/snippets', ['name' => 'Header', 'key' => 'header', 'html' => '<header>H</header>', 'css' => 'header{color:red}', 'js' => '', 'placement' => 'all', 'position' => 'top', 'pages' => [(string)$landing]]);
        $this->assertSame(303, $r->status());
        $this->post('/admin/snippets', ['name' => 'Footer', 'key' => 'footer', 'html' => '<footer>F</footer>', 'css' => '', 'js' => '', 'placement' => 'all', 'position' => 'bottom', 'pages' => []]);

        $body = $this->get('/')->body();
        $this->assertMatchesRegularExpression('#<body>\s*<header>H</header><p>corpo</p><footer>F</footer>#', $body);
        $this->assertStringContainsString('header{color:red}', $body, 'snippet CSS comes along');

        // Full HTML documents: right after <body ...> and right before </body>.
        $doc = $this->get('/doc')->body();
        $this->assertStringContainsString('<body class="x"><header>H</header><p>doc</p><footer>F</footer></body>', $doc);

        // Excluded page: no header, footer still there.
        $l = $this->get('/landing')->body();
        $this->assertStringNotContainsString('<header>H</header>', $l);
        $this->assertStringContainsString('<footer>F</footer>', $l);

        // A page that already writes the marker does not get it twice.
        $this->app->pages()->update($home, ['title' => 'Home', 'html' => '<p>corpo</p><!--snippet:header-->'], $this->editorId);
        $this->app->pageCache()->clear();
        $this->assertSame(1, substr_count($this->get('/')->body(), '<header>H</header>'));

        // The page editor tells what is inserted on its own; the snippet list shows the mode.
        $this->assertStringContainsString('compare già automaticamente', $this->get('/admin/pages/' . $home . '/edit')->body());
        $this->assertStringContainsString('tutto il sito', $this->get('/admin/snippets')->body());
        // Previews show it too.
        $this->assertStringContainsString('<footer>F</footer>', $this->get('/admin/preview/' . $full . '/pagina')->body());
    }

    public function testAutomaticPlacementOnChosenPagesAndCleanup(): void
    {
        $this->loginAs($this->editorId);
        $a = $this->app->pages()->create(['title' => 'A', 'slug' => 'a', 'status' => 'published', 'html' => '<p>a</p>', 'lang' => 'it'], $this->editorId);
        $b = $this->app->pages()->create(['title' => 'B', 'slug' => 'b', 'status' => 'published', 'html' => '<p>b</p>', 'lang' => 'it'], $this->editorId);
        $this->post('/admin/snippets', ['name' => 'Avviso', 'key' => 'avviso', 'html' => '<div>Saldi</div>', 'css' => '', 'js' => '', 'placement' => 'pages', 'position' => 'top', 'pages' => [(string)$a, '99999', 'x']]);
        $id = (int)$this->app->snippets()->findByKey('avviso')['id'];
        $this->assertSame([$a], $this->app->snippets()->pageIds($id), 'unknown or invalid page ids are dropped');
        $this->assertStringContainsString('<div>Saldi</div>', $this->get('/a')->body());
        $this->assertStringNotContainsString('<div>Saldi</div>', $this->get('/b')->body());

        // Switching to "only where the tag is written" removes it at once (cache cleared).
        $this->post('/admin/snippets/' . $id, ['name' => 'Avviso', 'key' => 'avviso', 'html' => '<div>Saldi</div>', 'css' => '', 'js' => '', 'placement' => 'none', 'position' => 'top', 'pages' => [(string)$a]]);
        $this->assertStringNotContainsString('<div>Saldi</div>', $this->get('/a')->body());

        $this->assertSame(422, $this->post('/admin/snippets/' . $id, ['name' => 'Avviso', 'key' => 'avviso', 'html' => '', 'css' => '', 'js' => '', 'placement' => 'ovunque', 'position' => 'top'])->status());

        // Deleting a page or the snippet removes the links.
        $this->post('/admin/pages/' . $a . '/delete');
        $this->assertSame([], $this->app->snippets()->pageIds($id));
        $this->app->snippets()->setPageIds($id, [$b]);
        $this->post('/admin/snippets/' . $id . '/delete');
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {snippet_pages}'));
    }

    public function testViewerCannotTouchSnippets(): void
    {
        $this->loginAs($this->createUser(Roles::VIEWER, 'viewer'));
        $this->assertSame(403, $this->get('/admin/snippets')->status());
        $this->assertSame(403, $this->post('/admin/snippets', ['name' => 'x', 'key' => 'x'])->status());
    }
}
