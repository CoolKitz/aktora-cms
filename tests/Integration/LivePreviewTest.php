<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Live preview in the page and snippet editors: unsaved content, sandboxed, framed only by the panel. */
final class LivePreviewTest extends AppTestCase
{
    public function testPagePreviewShowsWhatIsInTheEditorAndSavesNothing(): void
    {
        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $id = $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'html' => '<h1>Salvata</h1>', 'css' => '', 'js' => '', 'head' => '', 'status' => 'published', 'lang' => 'it'], $editor);
        $this->app->snippets()->create(['snippet_key' => 'menu', 'name' => 'Menu', 'html' => '<nav>Il menu del sito</nav>', 'css' => '', 'js' => '', 'placement' => 'all', 'position' => 'top'], $editor);
        $this->loginAs($editor);

        $r = $this->post("/admin/pages/$id/live", ['title' => 'Nuovo titolo', 'html' => '<h1>Non ancora salvata</h1><!--snippet:menu-->', 'css' => 'h1{color:#123456}', 'js' => 'var x=1;', 'head' => '', 'lang' => 'it', '_preview_scroll' => '420abc']);
        $this->assertSame(200, $r->status());
        $body = $r->body();
        $this->assertStringContainsString('Non ancora salvata', $body);
        $this->assertStringContainsString('Il menu del sito', $body, 'snippets as on the site');
        $this->assertStringContainsString('#123456', $body);
        $this->assertStringContainsString('<title>Nuovo titolo', $body);
        $this->assertStringContainsString('var y=420,', $body, 'scroll position as a number only');
        $this->assertStringContainsString('e.preventDefault()', $body, 'links and forms stay put');
        $csp = (string)$r->header('Content-Security-Policy');
        $this->assertStringContainsString('sandbox allow-scripts', $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringNotContainsString('allow-same-origin', $csp);
        $this->assertSame('SAMEORIGIN', $r->header('X-Frame-Options'));
        $this->assertSame('<h1>Salvata</h1>', $this->app->pages()->find($id)['html'] ?? null, 'nothing saved');

        // A page not created yet, and an unknown one.
        $this->assertStringContainsString('Bozza nuova', $this->post('/admin/pages/0/live', ['title' => 'X', 'html' => '<p>Bozza nuova</p>', 'lang' => 'xx-<script>'])->body());
        $gone = $this->post('/admin/pages/999/live', ['html' => 'x']);
        $this->assertSame(404, $gone->status());
        $this->assertStringContainsString('non esiste più', $gone->body());
        $this->assertStringContainsString("frame-ancestors 'self'", (string)$gone->header('Content-Security-Policy'), 'shown in the frame');

        // A snippet alone.
        $s = $this->post('/admin/snippets/live', ['name' => 'Footer', 'html' => '<footer>Piede nuovo</footer>', 'css' => '', 'js' => '']);
        $this->assertStringContainsString('Piede nuovo', $s->body());
        $this->assertStringContainsString('sandbox allow-scripts', (string)$s->header('Content-Security-Policy'));
    }

    public function testOnlyEditorsWithTheFormToken(): void
    {
        $id = $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'html' => '<p>x</p>', 'css' => '', 'js' => '', 'head' => '', 'status' => 'draft', 'lang' => 'it'], null);
        $this->assertNotSame(200, $this->post("/admin/pages/$id/live", ['html' => '<p>anonimo</p>'])->status(), 'not without logging in');
        $this->loginAs($this->createUser(Roles::EDITOR, 'editor'));
        $this->assertSame(419, $this->post("/admin/pages/$id/live", ['html' => '<p>x</p>'], false)->status(), 'not without the form token');
        $this->assertSame(419, $this->post('/admin/snippets/live', ['html' => '<p>x</p>'], false)->status());
        $this->assertNotSame(200, $this->get("/admin/pages/$id/live")->status(), 'only by POST');
    }

    public function testRefusalsShowInTheFrame(): void
    {
        $id = $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'html' => '<p>x</p>', 'css' => '', 'js' => '', 'head' => '', 'status' => 'draft', 'lang' => 'it'], null);
        $anon = $this->post("/admin/pages/$id/live", ['html' => '<p>anonimo</p>']);
        $this->assertSame(401, $anon->status());
        $this->assertStringContainsString('la sessione è scaduta', $anon->body());
        $this->assertStringNotContainsString('anonimo', $anon->body());
        $this->assertStringContainsString("frame-ancestors 'self'", (string)$anon->header('Content-Security-Policy'), 'the frame may show it');
        $this->assertStringContainsString('sandbox', (string)$anon->header('Content-Security-Policy'));

        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->loginAs($editor);
        $bad = $this->post("/admin/pages/$id/live", ['html' => '<p>x</p>'], false);
        $this->assertSame(419, $bad->status());
        $this->assertStringContainsString("frame-ancestors 'self'", (string)$bad->header('Content-Security-Policy'));

        $big = $this->post("/admin/pages/$id/live", ['html' => str_repeat('a', 2_000_001)]);
        $this->assertSame(413, $big->status());

        // Its scroll position goes only to the panel's origin.
        $ok = $this->post("/admin/pages/$id/live", ['html' => '<p>y</p>']);
        $this->assertStringContainsString('"http://localhost"', $ok->body());
        $this->assertStringNotContainsString('"*"', $ok->body());

        // Behind an HTTPS proxy the site was not told about, the browser's own Origin is the panel's origin.
        $proxied = $this->request('POST', "/admin/pages/$id/live", ['html' => '<p>p</p>', '_token' => $this->app->csrf()->token()], ['Origin' => 'https://localhost']);
        $this->assertStringContainsString('"https://localhost"', $proxied->body());
        $other = $this->request('POST', "/admin/pages/$id/live", ['html' => '<p>p</p>', '_token' => $this->app->csrf()->token()], ['Origin' => 'https://evil.example']);
        $this->assertSame(419, $other->status(), 'another site is refused before any of this');

        // At most PER_MINUTE previews a minute for a user.
        $this->app->limiter()->consume('live-preview', (string)$editor, \Aktora\Http\LivePreview::PER_MINUTE, 60);
        $this->assertSame(429, $this->post("/admin/pages/$id/live", ['html' => '<p>z</p>'])->status());
    }

    public function testListsSnippetsAndFormsHaveACeiling(): void
    {
        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->loginAs($editor);
        $lists = '';
        for ($i = 0; $i < 25; $i++) {
            $lists .= "<!--elenco:sezione-$i-->";
        }
        $html = $this->post('/admin/pages/0/live', ['html' => $lists])->body();
        $this->assertStringContainsString('<!-- elenco "sezione-24" non trovato -->', $html, 'beyond the ceiling the marker stays an inert comment');
        $this->assertSame(20, substr_count($html, 'class="aktora-list '));
        $this->assertStringNotContainsString('<!--elenco:sezione-3-->', $html, 'within it the list is rendered');

        [, $errors] = $this->app->pageValidator()->validate(['title' => 'Molti elenchi', 'slug' => 'molti', 'html' => $lists], null);
        $this->assertStringContainsString('al massimo 20 diversi per pagina, qui ce ne sono 25', implode(' ', $errors));
        [, $errors] = $this->app->pageValidator()->validate(['title' => 'Venti', 'slug' => 'venti', 'html' => str_repeat('<!--elenco:blog-->', 300) . substr($lists, 0, (int)strpos($lists, '<!--elenco:sezione-19-->'))], null);
        $this->assertSame([], $errors, 'the same list many times counts once');
        $snips = '';
        for ($i = 0; $i < 51; $i++) {
            $snips .= "<!--snippet:s$i-->";
        }
        [, $errors] = $this->app->snippetValidator()->validate(['name' => 'Tanti', 'snippet_key' => 'tanti', 'html' => $snips], null);
        $this->assertStringContainsString('Troppi frammenti diversi', implode(' ', $errors));
    }

    public function testThePreviewWindow(): void
    {
        $this->loginAs($this->createUser(Roles::EDITOR, 'editor'));
        $r = $this->get('/admin/live-window');
        $this->assertSame(200, $r->status());
        $this->assertStringContainsString('data-live-window-frame', $r->body());
        $this->assertStringNotContainsString('class="sidebar"', $r->body(), 'only the frame');
        $this->assertStringContainsString('data-live-window-url="/admin/live-window"', $this->get('/admin/pages/new')->body());
        $this->logout();
        $this->assertSame(303, $this->get('/admin/live-window')->status());
    }

    public function testTheEditorsHaveThePreview(): void
    {
        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $id = $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'html' => '<p>x</p>', 'css' => '', 'js' => '', 'head' => '', 'status' => 'draft', 'lang' => 'it'], $editor);
        $this->loginAs($editor);
        $page = $this->get("/admin/pages/$id/edit")->body();
        $this->assertStringContainsString('data-preview-url="/admin/pages/' . $id . '/live"', $page);
        $this->assertStringContainsString('sandbox="allow-scripts"', $page);
        $this->assertStringContainsString('data-preview-url="/admin/pages/0/live"', $this->get('/admin/pages/new')->body());
        $this->assertStringContainsString('data-preview-url="/admin/snippets/live"', $this->get('/admin/snippets/new')->body());
    }
}
