<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class ToolsTest extends AppTestCase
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

    private function page(string $slug, string $html = '<h1>Ciao</h1>'): int
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => $html, 'css' => 'h1{color:red}', 'meta_title' => 'SEO ' . $slug]);
        $this->logout();
        return (int)$this->app->pages()->findBySlug($slug)['id'];
    }

    /** @param array<string,mixed> $data */
    private function saveTool(string $key, array $data): \Aktora\Core\Response
    {
        $this->loginAs($this->adminId);
        $r = $this->post('/admin/tools/' . $key, $data);
        $this->logout();
        return $r;
    }

    public function testToolsAreOffByDefaultAndLeaveNoTrace(): void
    {
        $id = $this->page('home');
        $html = $this->get('/')->body();
        $this->assertStringNotContainsString('aktora-contact', $html);
        $this->assertStringNotContainsString('aktora-notice', $html);
        $this->loginAs($this->editorId);
        $this->assertStringNotContainsString('/duplicate', $this->get('/admin/pages')->body());
        $this->assertSame(404, $this->post('/admin/pages/' . $id . '/duplicate')->status());
        $this->assertSame(403, $this->get('/admin/tools')->status(), 'administrators only');
    }

    public function testDuplicatePage(): void
    {
        $id = $this->page('servizi');
        $this->saveTool('duplicate', ['enabled' => '1']);
        $this->loginAs($this->editorId);
        $this->assertStringContainsString('/admin/pages/' . $id . '/duplicate', $this->get('/admin/pages')->body());
        $r = $this->post('/admin/pages/' . $id . '/duplicate');
        $copy = $this->app->pages()->findBySlug('servizi-copia');
        $this->assertNotNull($copy);
        $this->assertRedirectTo('/admin/pages/' . $copy['id'] . '/edit', $r);
        $this->assertSame('draft', $copy['status']);
        $this->assertSame('Servizi (copia)', $copy['title']);
        $this->assertSame('<h1>Ciao</h1>', $copy['html']);
        $this->assertSame('h1{color:red}', $copy['css']);
        $this->assertSame('SEO servizi', $copy['meta_title']);
        $this->post('/admin/pages/' . $id . '/duplicate');
        $this->assertNotNull($this->app->pages()->findBySlug('servizi-copia-2'));
        $this->assertSame(404, $this->get('/servizi-copia')->status(), 'a draft is not online');
    }

    public function testMaintenanceHidesTheSiteFromVisitorsOnly(): void
    {
        $this->page('home');
        $this->get('/');
        $this->saveTool('maintenance', ['enabled' => '1', 'title' => 'Lavori in corso', 'message' => "Torniamo lunedì.\n<b>grazie</b>"]);
        $r = $this->get('/');
        $this->assertSame(503, $r->status());
        $this->assertSame('3600', $r->header('Retry-After'));
        $this->assertSame('no-store', $r->header('Cache-Control'));
        $this->assertStringContainsString('Lavori in corso', $r->body());
        $this->assertStringContainsString('&lt;b&gt;grazie&lt;/b&gt;', $r->body());
        $this->assertStringNotContainsString('<h1>Ciao</h1>', $r->body(), 'not the cached page either');

        $this->loginAs($this->editorId);
        $this->assertSame(200, $this->get('/')->status(), 'signed-in users see the site');
        $this->assertStringContainsString('modalità manutenzione', $this->get('/admin')->body());
        $this->logout();

        $mp = $this->page('presto', '<h1>Sito in arrivo</h1>');
        $this->saveTool('maintenance', ['enabled' => '1', 'page_id' => (string)$mp, 'until' => $this->app->time()->input(gmdate('Y-m-d H:i:s', time() + 7200))]);
        $r = $this->get('/');
        $this->assertSame(503, $r->status());
        $this->assertStringContainsString('Sito in arrivo', $r->body());
        $this->assertGreaterThan(3600, (int)$r->header('Retry-After'));

        $this->app->settings()->set('tools', (string)json_encode(['enabled' => ['maintenance' => true], 'config' => ['maintenance' => ['until' => gmdate('Y-m-d H:i:s', time() - 60)]]]));
        $this->app->setService('tools', new \Aktora\Tools\Tools($this->app));
        $this->assertSame(200, $this->get('/')->status(), 'past its end the site is back by itself');
    }

    public function testContactButton(): void
    {
        $id = $this->page('home');
        $other = $this->page('privacy');
        $this->assertSame(422, $this->saveTool('contact', ['enabled' => '1', 'whatsapp' => 'abc'])->status());
        $this->saveTool('contact', ['enabled' => '1', 'whatsapp' => '+39 340 123 4567', 'message' => 'Ciao & "benvenuti"', 'email' => 'info@example.it', 'excluded' => [(string)$other]]);
        $html = $this->get('/')->body();
        $this->assertStringContainsString('href="https://wa.me/393401234567?text=Ciao%20%26%20%22benvenuti%22"', $html);
        $this->assertStringContainsString('href="mailto:info@example.it"', $html);
        $this->assertStringNotContainsString('tel:', $html);
        $this->assertStringNotContainsString('data-hours="', $html, 'always visible without hours');
        $this->assertStringNotContainsString('aktora-contact', $this->get('/privacy')->body());
        $this->assertSame(422, $this->saveTool('contact', ['enabled' => '1', 'phone' => '011 1234567', 'from' => '18:00', 'to' => '09:00'])->status());
        $this->saveTool('contact', ['enabled' => '1', 'phone' => '011 1234567', 'days' => ['1', '2', '9'], 'from' => '09:00', 'to' => '18:00']);
        $html = $this->get('/')->body();
        $this->assertStringContainsString('href="tel:0111234567"', $html);
        $this->assertStringContainsString('&quot;days&quot;:[1,2]', $html);
        $this->assertStringContainsString('Europe\/Rome', html_entity_decode($html));
        unset($id);
    }

    public function testNotice(): void
    {
        $id = $this->page('home');
        $this->page('altra');
        $this->assertSame(422, $this->saveTool('notice', ['enabled' => '1', 'text' => 'x', 'link' => 'javascript:alert(1)'])->status());
        $this->saveTool('notice', ['enabled' => '1', 'text' => 'Chiusi per <ferie>', 'link' => '/contatti', 'mode' => 'popup', 'dismissible' => '1', 'pages' => 'selected', 'page_ids' => [(string)$id]]);
        $html = $this->get('/')->body();
        $this->assertStringContainsString('Chiusi per &lt;ferie&gt;', $html);
        $this->assertStringContainsString('class="an-popup an-center"', $html);
        $this->assertStringContainsString('href="/contatti"', $html);
        $this->assertStringContainsString('data-remember="1"', $html);
        $this->assertStringNotContainsString('aktora-notice', $this->get('/altra')->body());
        $this->saveTool('notice', ['enabled' => '1', 'text' => 'Finito', 'end' => $this->app->time()->input(gmdate('Y-m-d H:i:s', time() - 120)), 'start' => $this->app->time()->input(gmdate('Y-m-d H:i:s', time() - 7200))]);
        $this->assertStringNotContainsString('aktora-notice', $this->get('/')->body(), 'past its end');
        $this->saveTool('notice', ['enabled' => '0', 'text' => 'Spento']);
        $this->assertStringNotContainsString('aktora-notice', $this->get('/')->body());
    }

    public function testToolsNeverInPreviewsAndSavingNeedsAConfirmation(): void
    {
        $id = $this->page('home');
        $this->saveTool('contact', ['enabled' => '1', 'email' => 'info@example.it']);
        $this->loginAs($this->adminId);
        $this->assertStringNotContainsString('aktora-contact', $this->get('/admin/preview/' . $id . '/pagina')->body());
        $this->loginAs($this->adminId, false);
        $this->assertSame(403, $this->post('/admin/tools/contact', ['enabled' => '0'])->status());
        $this->assertTrue($this->app->tools()->enabled('contact'));
    }

    public function testAppearanceOptions(): void
    {
        $this->page('home');
        $this->assertSame(422, $this->saveTool('contact', ['enabled' => '1', 'email' => 'a@b.it', 'color_tel' => 'red;}body{display:none'])->status());
        $this->saveTool('contact', ['enabled' => '1', 'phone' => '0111234567', 'email' => 'a@b.it', 'color_tel' => '#FF0000', 'color_icon' => '#000000',
            'size' => 'large', 'shape' => 'rounded', 'label_tel' => 'Chiamaci <ora>', 'grouped' => '1', 'group_label' => 'Contattaci', 'offset_x' => '40', 'offset_y' => '9999', 'position' => 'left']);
        $html = $this->get('/')->body();
        $this->assertStringContainsString('class="ac-left ac-large ac-rounded ac-grouped"', $html);
        $this->assertStringContainsString('<div class="ac-list" id="aktora-contact-list" hidden>', $html);
        $this->assertStringContainsString('aria-expanded="false"', $html);
        $this->assertStringContainsString('<span class="ac-label">Chiamaci &lt;ora&gt;</span>', $html);
        $this->assertStringContainsString('#aktora-contact .ac-tel{background:#ff0000}', $html);
        $this->assertStringContainsString('color:#000000', $html);
        $this->assertStringContainsString('bottom:200px;left:40px', $html, 'offsets are capped');
        $this->assertStringContainsString('min-width:3.9rem', $html);

        $this->assertSame(422, $this->saveTool('notice', ['enabled' => '1', 'text' => 'x', 'bg' => 'url(x)'])->status());
        $this->saveTool('notice', ['enabled' => '1', 'text' => 'Saldi', 'title' => 'Novità', 'link' => '/saldi', 'link_label' => 'Vai', 'link_style' => 'button',
            'bg' => '#0b1026', 'fg' => '#ffffff', 'align' => 'left', 'mode' => 'popup', 'delay' => '5']);
        $html = $this->get('/')->body();
        $this->assertStringContainsString('<p class="an-title">Novità</p>', $html);
        $this->assertStringContainsString('<a class="an-button" href="/saldi">Vai</a>', $html);
        $this->assertStringContainsString('background:#0b1026;color:#ffffff', $html);
        $this->assertStringContainsString('class="an-popup an-left"', $html);
        $this->assertStringContainsString('data-delay="5"', $html);
        $this->saveTool('notice', ['enabled' => '1', 'text' => 'Barra', 'sticky' => '1', 'title' => 'ignorato nella barra']);
        $html = $this->get('/')->body();
        $this->assertStringContainsString('class="an-bar an-sticky an-center"', $html);
        $this->assertStringNotContainsString('an-title"', $html);

        $this->loginAs($this->adminId);
        $panel = $this->get('/admin/tools/contact')->body();
        $this->assertStringContainsString('Personalizzare con il CSS', $panel);
        $this->assertStringContainsString('#aktora-contact .ac-wa / .ac-tel / .ac-mail', $panel);
        $this->assertStringContainsString('#aktora-notice .an-button', $this->get('/admin/tools/notice')->body());
    }

    public function testContentTools(): void
    {
        $html = '<!--strumento:indice--><h2>Prima</h2><p>x</p><h3>Sotto</h3><div data-aktora-galleria><img src="/a.jpg" alt="A"></div>'
            . '<div data-aktora-slider><img src="/1.jpg" alt=""><img src="/2.jpg" alt=""></div>'
            . '<iframe width="560" height="315" src="https://www.youtube.com/embed/abcDEF12345" title="Video" allowfullscreen></iframe>'
            . '<iframe src="https://www.google.com/maps/embed?pb=!1m18"></iframe><iframe src="https://www.openstreetmap.org/export/embed.html"></iframe>';
        $id = $this->page('home', $html);
        $off = $this->get('/')->body();
        $this->assertStringContainsString('<!--strumento:indice-->', $off, 'tools off: nothing changes');
        $this->assertStringContainsString('src="https://www.youtube.com/embed/abcDEF12345"', $off);
        $this->assertStringNotContainsString('aktora-lightbox', $off);

        foreach (['toc' => ['levels' => 'h2h3', 'title' => 'In questa pagina'], 'gallery' => ['columns' => '4', 'captions' => '1'], 'slider' => ['autoplay' => '6', 'arrows' => '1'], 'embeds' => ['youtube' => '1', 'maps' => '1', 'remember' => '1']] as $key => $cfg) {
            $this->saveTool($key, ['enabled' => '1'] + $cfg);
        }
        $on = $this->get('/')->body();
        $this->assertStringContainsString('<nav class="aktora-toc" aria-label="In questa pagina" data-levels="h2,h3" hidden>', $on);
        $this->assertStringNotContainsString('<!--strumento:indice-->', $on);
        $this->assertStringContainsString('grid-template-columns:repeat(4,minmax(0,1fr))', $on);
        $this->assertStringContainsString('aktora-lightbox', $on);
        $this->assertStringContainsString('"autoplay":6,"arrows":true,"dots":false', $on);
        // The YouTube player waits, inert, in a template, from the no-cookie domain; OpenStreetMap is untouched.
        $this->assertStringContainsString('<div class="aktora-embed" data-provider="youtube" style="aspect-ratio:560 / 315"><template class="ae-frame"><iframe width="560" height="315" src="https://www.youtube-nocookie.com/embed/abcDEF12345"', $on);
        $this->assertStringContainsString('href="https://www.youtube.com/watch?v=abcDEF12345"', $on);
        $this->assertStringContainsString('data-provider="maps" style="aspect-ratio:4 / 3"', $on);
        $this->assertStringContainsString('<iframe src="https://www.openstreetmap.org/export/embed.html"></iframe>', $on);
        $this->assertSame(2, substr_count($on, 'class="aktora-embed"'));
        $this->assertStringNotContainsString('<iframe width="560" height="315" src="https://www.youtube', preg_replace('#<template class="ae-frame">.*?</template>#s', '', $on));
        $this->assertLessThan(strrpos($on, '</body>'), strrpos($on, 'aktora-embed-'), 'assets before </body>');

        $this->loginAs($this->editorId);
        $this->assertStringContainsString('class="aktora-embed"', $this->get('/admin/preview/' . $id . '/pagina')->body(), 'previews look like the site');
        $this->logout();

        $this->page('semplice');
        $plain = $this->get('/semplice')->body();
        $this->assertStringNotContainsString('aktora-lightbox', $plain, 'no assets where the tools are not used');
        $this->assertStringNotContainsString('aktora-toc', $plain);
    }
}
