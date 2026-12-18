<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Tools\Tools;
use Aktora\Users\Roles;

/** The "Strumenti" overview (tiles with a switch) and the page of each tool. */
final class ToolsCatalogTest extends AppTestCase
{
    private int $adminId;
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->editorId = $this->createUser(Roles::EDITOR);
    }

    public function testOverviewListsEveryToolWithItsSwitchAndPage(): void
    {
        $this->loginAs($this->adminId);
        $body = $this->get('/admin/tools')->body();
        foreach (array_keys(Tools::LIST) as $key) {
            $this->assertStringContainsString('action="/admin/tools/' . $key . '/toggle"', $body);
            $this->assertStringContainsString('href="/admin/tools/' . $key . '"', $body);
        }
        $this->assertStringNotContainsString('name="quick_max"', $body, 'settings live on the tool\'s own page');
        $this->assertStringContainsString('<strong class="ok-text">0</strong><span>accesi</span>', $body);
        foreach (\Aktora\Tools\Catalog::GROUPS as $group) {
            $this->assertStringContainsString('data-group="' . $group . '"', $body);
        }
        // The translatable names and descriptions repeat the Italian of Tools::LIST: they must not drift apart.
        foreach (Tools::LIST as $key => [$name, $description]) {
            $this->assertSame($name, \Aktora\Tools\Catalog::name($key));
            $this->assertSame($description, \Aktora\Tools\Catalog::description($key));
        }
    }

    public function testToolPage(): void
    {
        $this->loginAs($this->adminId);
        $page = $this->get('/admin/tools/contact');
        $this->assertSame(200, $page->status());
        $body = $page->body();
        $this->assertStringContainsString('action="/admin/tools/contact"', $body);
        $this->assertStringContainsString('name="whatsapp"', $body);
        $this->assertStringContainsString('data-tab-label="Orari"', $body);
        $this->assertStringNotContainsString('name="quick_max"', $body, 'only this tool');
        $this->assertSame(404, $this->get('/admin/tools/nessuno')->status());
        $this->assertSame(404, $this->post('/admin/tools/nessuno/toggle', ['enabled' => '1'])->status());
        $this->logout();
        $this->loginAs($this->editorId);
        $this->assertSame(403, $this->get('/admin/tools/contact')->status());
        $this->assertSame(403, $this->post('/admin/tools/stats/toggle', ['enabled' => '1'])->status());
        $this->assertFalse($this->app->tools()->enabled('stats'));
    }

    public function testSavingStaysOnTheToolPageAndErrorsShowThere(): void
    {
        $this->loginAs($this->adminId);
        $this->assertRedirectTo('/admin/tools/search', $this->post('/admin/tools/search', ['enabled' => '1', 'quick_max' => '7']));
        $this->assertSame(7, $this->app->tools()->config('search')['quick_max']);
        $r = $this->post('/admin/tools/notice', ['enabled' => '1', 'text' => 'Ciao', 'start' => '2030-02-31T10:00']);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('action="/admin/tools/notice"', $r->body());
        $this->assertStringContainsString('class="errors"', $r->body());
    }

    public function testSwitchKeepsTheSettings(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/tools/contact', ['enabled' => '0', 'whatsapp' => '+39 340 1234567', 'color_wa' => '#112233', 'days' => ['1', '2']]);
        $this->assertRedirectTo('/admin/tools#contact', $this->post('/admin/tools/contact/toggle', ['enabled' => '1']));
        $this->assertTrue($this->app->tools()->enabled('contact'));
        $c = $this->app->tools()->config('contact');
        $this->assertSame('393401234567', $c['whatsapp']);
        $this->assertSame('#112233', $c['color_wa']);
        $this->assertSame([1, 2], $c['days']);

        $this->post('/admin/tools/contact/toggle', ['enabled' => '0']);
        $this->assertFalse($this->app->tools()->enabled('contact'));
        $this->assertSame('393401234567', $this->app->tools()->config('contact')['whatsapp'], 'switching off forgets nothing');
        // The same state again (double click, back button): nothing changes and nothing is logged.
        $this->assertRedirectTo('/admin/tools#contact', $this->post('/admin/tools/contact/toggle', ['enabled' => '0']));
        $this->assertFalse($this->app->tools()->enabled('contact'));
    }

    public function testSwitchingOnSomethingUnfinishedLeadsToItsPage(): void
    {
        $this->loginAs($this->adminId);
        $this->assertRedirectTo('/admin/tools/notice', $this->post('/admin/tools/notice/toggle', ['enabled' => '1']));
        $this->assertTrue($this->app->tools()->enabled('notice'), 'on all the same');
        $page = $this->get('/admin/tools/notice')->body();
        $this->assertStringContainsString('Manca il testo dell&apos;avviso', $page);
        $this->assertRedirectTo('/admin/tools#duplicate', $this->post('/admin/tools/duplicate/toggle', ['enabled' => '1']));
    }

    public function testProtectedPagesKeepTheToolOn(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/tools/protected/toggle', ['enabled' => '1']);
        $this->post('/admin/pages', ['title' => 'Listino', 'slug' => 'listino', 'status' => 'published', 'lang' => 'it', 'html' => '<p>x</p>', 'access_password' => 'segreta-123']);
        $this->assertSame(['listino'], $this->app->pageAccess()->protectedSlugs());
        $this->assertRedirectTo('/admin/tools/protected', $this->post('/admin/tools/protected/toggle', ['enabled' => '0']));
        $this->assertTrue($this->app->tools()->enabled('protected'), 'the page would open to everyone');
        $this->assertStringContainsString('/listino', $this->get('/admin/tools/protected')->body());
    }

    public function testStatusLines(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/tools/search/toggle', ['enabled' => '1']);
        $catalog = new \Aktora\Tools\Catalog($this->app);
        $this->assertSame(['Non ancora usato nelle pagine', 'warn'], $catalog->status('search'));
        $this->post('/admin/snippets', ['name' => 'Menu', 'snippet_key' => 'menu', 'html' => '<nav><!--strumento:ricerca--></nav>']);
        $this->post('/admin/pages', ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'lang' => 'it', 'html' => '<!--strumento:ricerca-->']);
        $this->assertSame(['Nel frammento Menu · 1 pagina', 'ok'], $catalog->status('search'));
        $this->post('/admin/tools/contact', ['enabled' => '1', 'phone' => '+39 011 1234567', 'email' => 'a@b.it']);
        $this->assertSame(['Telefono, email', 'ok'], $catalog->status('contact'));
        $body = $this->get('/admin/tools')->body();
        $this->assertStringContainsString('Nel frammento Menu · 1 pagina', $body);
        $this->assertStringContainsString('<strong class="ok-text">2</strong>', $body);
    }

    public function testLivePreviewShowsUnsavedSettingsSandboxed(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/pages', ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'lang' => 'it', 'html' => '<p>Pagina iniziale</p>']);
        $this->post('/admin/pages', ['title' => 'Altra', 'slug' => 'altra', 'status' => 'draft', 'lang' => 'it', 'html' => '<p>Bozza scelta</p>']);
        $other = (int)$this->app->pages()->findBySlug('altra')['id'];

        $page = $this->get('/admin/tools/contact')->body();
        $this->assertStringContainsString('data-preview-url="/admin/tools/contact/preview"', $page);
        $this->assertStringContainsString('sandbox="allow-scripts"', $page);
        $this->assertStringNotContainsString('data-preview-url', $this->get('/admin/tools/search')->body(), 'only where it helps');

        $r = $this->post('/admin/tools/contact/preview', ['whatsapp' => '+39 340 1234567', 'days' => ['1'], 'from' => '09:00', 'to' => '10:00', 'excluded' => ['1']]);
        $this->assertSame(200, $r->status());
        $this->assertStringContainsString('Pagina iniziale', $r->body(), 'the home by default');
        $this->assertStringContainsString('id="aktora-contact"', $r->body());
        $this->assertStringNotContainsString('data-hours="', $r->body(), 'always visible in the preview');
        $this->assertStringContainsString('sandbox allow-scripts', (string)$r->header('Content-Security-Policy'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string)$r->header('Content-Security-Policy'));
        $this->assertSame('SAMEORIGIN', $r->header('X-Frame-Options'));
        $this->assertStringContainsString('document.addEventListener("click"', $r->body(), 'links do not leave the preview');
        $this->assertFalse($this->app->tools()->enabled('contact'), 'nothing saved');
        $this->assertSame('', $this->app->tools()->config('contact')['whatsapp']);

        $r = $this->post('/admin/tools/notice/preview', ['text' => '', 'mode' => 'popup', 'delay' => '30', 'start' => '2035-01-01T10:00', 'preview_page' => (string)$other]);
        $this->assertStringContainsString('Bozza scelta', $r->body(), 'the page chosen, even a draft');
        $this->assertStringContainsString('Qui compare il testo dell&#039;avviso.', $r->body());
        $this->assertStringContainsString('data-start="" data-end=""', $r->body());
        $this->assertStringContainsString('data-delay="0"', $r->body());
        $this->assertStringNotContainsString('/aktora/v', $r->body(), 'no visit counted');

        $this->assertSame(404, $this->post('/admin/tools/search/preview')->status());
        $this->assertSame("DENY", $this->get('/admin/tools')->header('X-Frame-Options'), 'the panel itself is never framed');
        $this->assertStringContainsString("frame-src 'self'", (string)$this->get('/admin/tools/contact')->header('Content-Security-Policy'));
        $this->logout();
        $this->loginAs($this->editorId);
        $this->assertSame(403, $this->post('/admin/tools/contact/preview', ['whatsapp' => '+39 340 1234567'])->status());
    }

    public function testLinksFromOtherPagesLeadToTheToolPage(): void
    {
        $this->loginAs($this->adminId);
        $this->assertStringContainsString('href="/admin/tools/stats"', $this->get('/admin/stats')->body());
        $this->assertStringContainsString('href="/admin/tools/links"', $this->get('/admin/links')->body());
    }
}
