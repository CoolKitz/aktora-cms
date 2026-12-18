<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** "Elimina i selezionati" from any view; files the site uses need a second step with ELIMINA (0.44.0). */
final class MediaBulkDeleteTest extends AppTestCase
{
    private function upload(string $name): int
    {
        $im = imagecreatetruecolor(20, 20);
        $p = $this->tmp . '/' . $name;
        imagepng($im, $p);
        $r = $this->app->media()->store(['name' => $name, 'type' => 'image/png', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)], null);
        return (int)$r['id'];
    }

    public function testUsedFilesAskForASecondConfirmation(): void
    {
        $id = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($id, true);
        $free = $this->upload('libera.png');
        $used = $this->upload('usata.png');
        $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'html' => '<img src="/media/' . $used . '/usata.png">', 'css' => '', 'js' => '', 'head' => '', 'status' => 'draft', 'lang' => 'it'], null);

        $r = $this->post('/admin/media/delete-selected', ['ids' => [(string)$free, (string)$used]]);
        $this->assertSame(200, $r->status(), 'a confirmation page, nothing deleted yet');
        $this->assertStringContainsString('usata.png', $r->body());
        $this->assertStringContainsString('Home', $r->body());
        $this->assertNotNull($this->app->mediaRepo()->find($free));
        $this->assertNotNull($this->app->mediaRepo()->find($used));

        $wrong = $this->post('/admin/media/delete-selected', ['ids' => [(string)$free, (string)$used], 'confirm' => 'cancella']);
        $this->assertStringContainsString('Scrivi esattamente ELIMINA', $wrong->body());
        $this->assertNotNull($this->app->mediaRepo()->find($used));

        $ok = $this->post('/admin/media/delete-selected', ['ids' => [(string)$free, (string)$used], 'confirm' => 'ELIMINA']);
        $this->assertRedirectTo('/admin/media', $ok);
        $this->assertNull($this->app->mediaRepo()->find($free));
        $this->assertNull($this->app->mediaRepo()->find($used));
        $this->assertContains('media.delete_selected', array_column($this->app->audit()->recent(5), 'action'));
    }

    public function testUnusedFilesGoAtOnceAndOthersNeedThePermission(): void
    {
        $a = $this->upload('a.png');
        $b = $this->upload('b.png');
        $viewer = $this->createUser(Roles::VIEWER, 'viewer');
        $this->loginAs($viewer, true);
        $this->post('/admin/media/delete-selected', ['ids' => [(string)$a]]);
        $this->assertNotNull($this->app->mediaRepo()->find($a), 'no manage_media, nothing deleted');

        $id = $this->createUser(Roles::EDITOR, 'ed');
        $this->loginAs($id, true);
        $r = $this->post('/admin/media/delete-selected', ['ids' => [(string)$a, (string)$b]]);
        $this->assertRedirectTo('/admin/media', $r);
        $this->assertNull($this->app->mediaRepo()->find($a));
        $this->assertNull($this->app->mediaRepo()->find($b));
    }
}
