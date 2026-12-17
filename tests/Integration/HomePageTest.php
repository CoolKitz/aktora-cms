<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class HomePageTest extends AppTestCase
{
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
    }

    private function page(string $slug, string $status = 'published'): int
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', ['title' => ucfirst($slug), 'slug' => $slug, 'status' => $status, 'lang' => 'it', 'html' => "<p>Testo di $slug</p>"]);
        return (int)$this->app->pages()->findBySlug($slug)['id'];
    }

    private function rename(int $id, string $slug, string $status = 'published'): void
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id, ['title' => 'Pagina', 'slug' => $slug, 'status' => $status, 'lang' => 'it', 'html' => '<p>Nuovo testo</p>']);
    }

    public function testRenamingTheHomePageKeepsItAtTheRoot(): void
    {
        $id = $this->page('home');
        $this->rename($id, 'benvenuti');

        $this->assertSame('benvenuti', $this->app->settings()->get('home_slug', ''));
        $root = $this->get('/');
        $this->assertSame(200, $root->status());
        $this->assertStringContainsString('Nuovo testo', $root->body());
        $this->assertContains('settings.home_slug_followed', array_column($this->app->audit()->recent(10), 'action'));
    }

    public function testRenamingAnotherPageLeavesTheHomeAlone(): void
    {
        $this->page('home');
        $other = $this->page('servizi');
        $this->rename($other, 'servizi-web');
        $this->assertSame('home', $this->app->settings()->get('home_slug', 'home'));
        $this->assertSame(200, $this->get('/')->status());
    }

    public function testDraftRenamedByTheAssistantIsFollowedToo(): void
    {
        $id = $this->page('home', 'draft');
        $this->assertTrue($this->app->pages()->updateUnscheduledDraft($id, ['slug' => 'inizio'], null, 'ai'));
        $this->assertSame('inizio', $this->app->settings()->get('home_slug', ''));
    }

    public function testDashboardWarnsWhenTheRootWouldBeA404(): void
    {
        $this->loginAs($this->editorId);
        $this->assertStringContainsString('La pagina iniziale non esiste', $this->get('/admin')->body());

        $id = $this->page('home', 'draft');
        $this->loginAs($this->editorId);
        $this->assertStringContainsString('non è pubblicata', $this->get('/admin')->body());

        $this->rename($id, 'home', 'published');
        $body = $this->get('/admin')->body();
        $this->assertStringNotContainsString('La pagina iniziale non esiste', $body);
        $this->assertStringNotContainsString('non è pubblicata', $body);
    }

    public function testSettingsWarnAboutAHomeThatDoesNotExist(): void
    {
        $this->page('home');
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        $values = $this->app->settings();
        $this->post('/admin/settings', ['site_name' => 'Sito', 'site_url' => 'http://localhost', 'home_slug' => 'homee', 'timezone' => 'Europe/Rome']);
        $this->assertSame('homee', $values->get('home_slug', ''));
        $this->assertStringContainsString('Nessuna pagina ha lo slug &quot;homee&quot;', $this->get('/admin/settings')->body());
    }
}
