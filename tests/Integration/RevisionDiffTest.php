<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class RevisionDiffTest extends AppTestCase
{
    public function testPageProposalDiffShowsOnlyWhatChanges(): void
    {
        $editor = $this->createUser(Roles::EDITOR);
        $html = '<header><nav><a href="/">Home</a></nav></header><main><h1>Benvenuti</h1><p>Testo di esempio abbastanza lungo da superare la soglia delle righe.</p></main>';
        $id = $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => $html, 'css' => 'h1{color:red}', 'lang' => 'it'], $editor);
        $rid = $this->app->pages()->propose($id, ['title' => 'Home', 'html' => str_replace('Benvenuti', 'Benvenuti <script>x</script>', $html), 'css' => 'h1{color:red}', 'js' => '', 'head' => ''], $editor, 'ai');

        $this->loginAs($editor);
        $r = $this->get('/admin/pages/' . $id . '/revisions/' . $rid . '/diff');
        $this->assertSame(200, $r->status());
        $body = $r->body();
        $this->assertStringContainsString('proposta AI #' . $rid, $body);
        // Only the changed lines, every piece escaped.
        $this->assertStringContainsString('&lt;h1&gt;Benvenuti &lt;script&gt;x&lt;/script&gt;', $body);
        $this->assertStringNotContainsString('&lt;nav&gt;', $body, 'unchanged lines far from the change are not shown');
        $this->assertStringNotContainsString('<script>x</script>', $body);
        $this->assertStringContainsString('Invariati: Titolo, &lt;head&gt;, CSS, JS', $body);
        $this->assertStringContainsString('Applica la proposta', $body);
        $this->assertStringContainsString('Va online', $body);
        $this->assertStringContainsString('/revisions/' . $rid . '/diff', $this->get('/admin/pages/' . $id . '/revisions')->body());

        // A revision of another page, an unknown one, or a viewer: refused.
        $other = $this->app->pages()->create(['title' => 'Altra', 'slug' => 'altra', 'status' => 'draft', 'html' => 'x', 'lang' => 'it'], $editor);
        $this->assertSame(404, $this->get('/admin/pages/' . $other . '/revisions/' . $rid . '/diff')->status());
        $this->assertSame(404, $this->get('/admin/pages/' . $id . '/revisions/99999/diff')->status());
        $this->loginAs($this->createUser(Roles::VIEWER, 'viewer'));
        $this->assertSame(403, $this->get('/admin/pages/' . $id . '/revisions/' . $rid . '/diff')->status());
    }

    public function testHistoricalRevisionDiffAndMetaKeptWhenNull(): void
    {
        $editor = $this->createUser(Roles::EDITOR);
        $id = $this->app->pages()->create(['title' => 'Vecchio', 'slug' => 'p', 'status' => 'draft', 'html' => '<p>uno</p>', 'lang' => 'it', 'meta_title' => 'M'], $editor);
        $first = (int)$this->app->pages()->revisions($id)[0]['id'];
        $this->app->pages()->update($id, ['title' => 'Nuovo', 'html' => '<p>due</p>', 'meta_title' => 'M'], $editor);
        // A revision saved before meta tags were versioned: applying it keeps the current meta, so no meta diff.
        $this->app->db()->update('page_revisions', ['meta_title' => null], ['id' => $first]);

        $this->loginAs($editor);
        $body = $this->get('/admin/pages/' . $id . '/revisions/' . $first . '/diff')->body();
        $this->assertStringContainsString('cosa cambierebbe ripristinandola', $body);
        $this->assertStringContainsString('Ripristina questa revisione', $body);
        $this->assertStringNotContainsString('Meta title', $body);
        // Title "Nuovo" -> "Vecchio" share only a trailing "o": shown as whole lines, nothing marked inside.
        $this->assertMatchesRegularExpression('#diff-del">\s*<td[^>]*>1</td>\s*<td[^>]*></td>\s*<td class="diff-text"><span class="diff-sign">−</span>Nuovo</td>#', $body);
        $this->assertStringContainsString('<span class="diff-sign">+</span>Vecchio</td>', $body);
    }

    public function testSnippetDiffAndNoDifference(): void
    {
        $editor = $this->createUser(Roles::EDITOR);
        $sid = $this->app->snippets()->create(['name' => 'Nav', 'snippet_key' => 'nav', 'html' => "<nav>\n<a>uno</a>\n</nav>", 'css' => '', 'js' => ''], $editor);
        $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<!--snippet:nav-->', 'lang' => 'it'], $editor);
        $rid = $this->app->snippets()->propose($sid, ['name' => 'Nav', 'html' => "<nav>\n<a>uno</a>\n<a>due</a>\n</nav>", 'css' => '', 'js' => ''], $editor, 'ai');
        $same = $this->app->snippets()->propose($sid, ['name' => 'Nav', 'html' => "<nav>\n<a>uno</a>\n</nav>", 'css' => '', 'js' => ''], $editor, 'ai');

        $this->loginAs($editor);
        $body = $this->get('/admin/snippets/' . $sid . '/revisions/' . $rid . '/diff')->body();
        $this->assertStringContainsString('&lt;a&gt;due&lt;/a&gt;', $body);
        $this->assertStringContainsString('Usato da Home', $body);
        $this->assertStringContainsString('Nessuna differenza', $this->get('/admin/snippets/' . $sid . '/revisions/' . $same . '/diff')->body());
        $this->assertStringContainsString('/diff', $this->get('/admin/snippets/' . $sid . '/revisions')->body());
    }
}
