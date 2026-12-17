<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class PagesAndPublicTest extends AppTestCase
{
    public function testPublicSiteBeforeAnyPage(): void
    {
        $r = $this->get('/');
        $this->assertSame(404, $r->status());
        $this->assertSame('nosniff', $r->header('X-Content-Type-Options'));
        $this->assertNull($r->header('Content-Security-Policy'), 'no CSP on public pages by default');
    }

    public function testCreatePublishRenderCacheAndInvalidate(): void
    {
        $this->loginAs($this->createUser(Roles::EDITOR));
        $r = $this->post('/admin/pages', ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<h1>Benvenuti</h1>', 'css' => 'h1{color:red}', 'js' => '', 'head' => '']);
        $this->assertSame(303, $r->status());
        $id = $this->app->pages()->findBySlug('home')['id'];

        $pub = $this->get('/');
        $this->assertSame(200, $pub->status());
        $this->assertStringContainsString('<h1>Benvenuti</h1>', $pub->body());
        $this->assertSame('miss', $pub->header('X-Aktora-Cache'));
        $this->assertSame('hit', $this->get('/')->header('X-Aktora-Cache'));
        $this->assertSame(200, $this->get('/home')->status());

        $this->post('/admin/pages/' . $id, ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<h1>Nuovo</h1>', 'css' => '', 'js' => '', 'head' => '']);
        $pub = $this->get('/');
        $this->assertStringContainsString('<h1>Nuovo</h1>', $pub->body());
        $this->assertSame('miss', $pub->header('X-Aktora-Cache'));

        $this->assertCount(2, $this->app->pages()->revisions($id));

        $this->post('/admin/pages/' . $id, ['title' => 'Home', 'slug' => 'home', 'status' => 'draft', 'html' => '<h1>Nuovo</h1>', 'css' => '', 'js' => '', 'head' => '']);
        $this->assertSame(404, $this->get('/')->status(), 'draft is not public');
        $this->assertSame(200, $this->get('/admin/preview/' . $id)->status(), 'but editors can preview');
    }

    public function testInvalidSlugsRejected(): void
    {
        $this->loginAs($this->createUser(Roles::EDITOR));
        $r = $this->post('/admin/pages', ['title' => 'x', 'slug' => 'admin', 'status' => 'draft']);
        $this->assertSame(422, $r->status());
        $r = $this->post('/admin/pages', ['title' => 'x', 'slug' => 'Admin/Login', 'status' => 'draft']);
        $this->assertSame(422, $r->status());
        $this->assertSame(0, $this->app->pages()->count());
        // Traversal attempts are sanitised into a harmless slug.
        $this->post('/admin/pages', ['title' => 'x', 'slug' => '../../etc/passwd', 'status' => 'draft']);
        $this->assertSame('etc/passwd', $this->app->pages()->all()[0]['slug']);
    }

    public function testViewerCannotTouchPages(): void
    {
        $this->loginAs($this->createUser(Roles::VIEWER, 'viewer'));
        $this->assertSame(403, $this->get('/admin/pages')->status());
        $this->assertSame(403, $this->post('/admin/pages', ['title' => 'x', 'slug' => 'x'])->status());
    }

    public function testPublicPathTraversalAndWeirdPaths(): void
    {
        foreach (['/../config/config.php', '/..%2f..%2fetc/passwd', '/admin/../config', '/storage/media/x.png', '/%00', '/a%0d%0ab'] as $p) {
            $r = $this->get($p);
            $this->assertContains($r->status(), [404, 303], $p);
        }
    }

    public function testPublicCspSettingApplied(): void
    {
        $this->app->settings()->set('public_csp', "default-src 'self'");
        $this->assertSame("default-src 'self'", $this->get('/')->header('Content-Security-Policy'));
    }
}
