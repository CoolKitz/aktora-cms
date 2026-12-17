<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Look of the panel: Vetro / Lavanda, automatic / light / dark, per user with a site default. */
final class PanelThemeTest extends AppTestCase
{
    private int $adminId;
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->editorId = $this->createUser(Roles::EDITOR, 'redattore');
    }

    private static function look(string $html): string
    {
        preg_match('/<html lang="it" data-theme="([a-z]+)" data-appearance="([a-z]+)">/', $html, $m);
        return ($m[1] ?? '?') . '/' . ($m[2] ?? '?');
    }

    public function testDefaultsAndUserChoice(): void
    {
        $this->assertSame('glass/auto', self::look($this->get('/admin/login')->body()), 'before sign-in: site style, follows the computer');
        $this->loginAs($this->editorId);
        $this->assertSame('glass/auto', self::look($this->get('/admin')->body()), 'Vetro + Automatico by default');
        $profile = $this->get('/admin/profile')->body();
        $this->assertStringContainsString('action="/admin/profile/appearance"', $profile);
        $this->assertStringContainsString('class="logo-on-dark"', $profile);

        $this->assertRedirectTo('/admin/profile#appearance', $this->post('/admin/profile/appearance', ['theme' => 'lavanda', 'appearance' => 'dark']));
        $this->assertSame('lavanda/dark', self::look($this->get('/admin')->body()));
        $this->assertStringContainsString('<meta name="theme-color" content="#12102A">', $this->get('/admin')->body());

        // From the profile page, in the background: 204.
        $r = $this->request('POST', '/admin/profile/appearance', ['_token' => $this->app->csrf()->token(), 'theme' => 'glass', 'appearance' => 'light'], ['X-Aktora-Step' => '1']);
        $this->assertSame(204, $r->status());
        $this->assertSame('glass/light', self::look($this->get('/admin')->body()));

        foreach ([['theme' => 'x" onload="', 'appearance' => 'dark'], ['theme' => 'glass', 'appearance' => '<b>'], []] as $bad) {
            $this->assertSame(422, $this->post('/admin/profile/appearance', $bad)->status());
        }
        $this->assertSame('glass/light', self::look($this->get('/admin')->body()), 'nothing changed');
        $this->logout();
        $this->assertSame(303, $this->post('/admin/profile/appearance', ['theme' => 'glass', 'appearance' => 'dark'])->status(), 'signed in only');
    }

    public function testSiteDefault(): void
    {
        $this->loginAs($this->adminId);
        $settings = $this->get('/admin/settings')->body();
        $this->assertStringContainsString('name="panel_theme"', $settings);
        $form = ['site_name' => 'Sito Prova', 'home_slug' => 'home', 'smtp_port' => '587', 'smtp_encryption' => 'tls', 'panel_theme' => 'lavanda', 'panel_appearance' => 'light'];
        $r = $this->post('/admin/settings', $form);
        $this->assertSame(303, $r->status(), substr(strip_tags($r->body()), 0, 600));
        $this->assertSame('lavanda', $this->app->settings()->get('panel_theme'));
        $this->assertSame('light', $this->app->settings()->get('panel_appearance'));
        $this->logout();
        $this->assertSame('lavanda/auto', self::look($this->get('/admin/login')->body()), 'sign-in pages still follow the computer');
        $this->loginAs($this->editorId);
        $this->assertSame('lavanda/light', self::look($this->get('/admin')->body()), 'who has not chosen gets the site default');
        $this->post('/admin/profile/appearance', ['theme' => 'glass', 'appearance' => 'dark']);
        $this->assertSame('glass/dark', self::look($this->get('/admin')->body()), 'a choice wins over the default');

        $this->app->settings()->set('panel_theme', 'inesistente');
        $this->app->users()->update($this->editorId, ['theme' => 'bogus', 'appearance' => 'bogus']);
        $this->assertSame('glass/light', self::look($this->get('/admin')->body()), 'unknown values fall back to known ones');
    }
}
