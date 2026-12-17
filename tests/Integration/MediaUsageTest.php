<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Where a media file is used, deleting the unused ones, replacing a file in place and going back. */
final class MediaUsageTest extends AppTestCase
{
    /** @return array<string,mixed> an uploaded file */
    private function upload(string $name, int $w = 4, int $h = 3, string $kind = 'png'): array
    {
        $p = $this->tmp . '/' . bin2hex(random_bytes(4)) . '.' . $kind;
        if ($kind === 'pdf') {
            file_put_contents($p, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        } else {
            $im = imagecreatetruecolor($w, $h);
            imagepng($im, $p);
        }
        return ['name' => $name, 'type' => '', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)];
    }

    private function stored(string $name, int $w = 4): int
    {
        $r = $this->app->media()->store($this->upload($name, $w), null);
        $this->assertArrayHasKey('id', $r);
        return (int)$r['id'];
    }

    public function testWhereFilesAreUsed(): void
    {
        $logo = $this->stored('logo.png');
        $hero = $this->stored('hero.png');
        $share = $this->stored('share.png');
        $alone = $this->stored('solo.png');
        $pageId = $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'html' => '<img src="/media/' . $hero . '/hero.png"><img src="https://sito.it/media/' . $hero . '/hero.png">', 'css' => '', 'js' => '', 'head' => '', 'status' => 'draft', 'lang' => 'it', 'og_image_id' => $share], null);
        $this->app->snippets()->create(['snippet_key' => 'menu', 'name' => 'Menu', 'html' => '<img src="/media/' . $logo . '/logo.png">', 'css' => '', 'js' => ''], null);
        $this->app->settings()->set('org_logo', (string)$logo);
        $this->app->settings()->set('tools', '{"notice":{"text":"<img src=\"/media/' . $share . '/x.png\">"}}');

        $map = $this->app->mediaUsage()->map();
        $this->assertSame(['Pagina «Home» (bozza)'], array_column($map[$hero], 'label'), 'twice in one page: one place');
        $this->assertSame('/admin/pages/' . $pageId . '/edit', $map[$hero][0]['url']);
        $this->assertEqualsCanonicalizing(['Frammento «Menu»', 'SEO e condivisione — logo'], array_column($map[$logo], 'label'));
        $this->assertEqualsCanonicalizing(['Pagina «Home» (bozza) — immagine di condivisione', 'Strumenti'], array_column($map[$share], 'label'));
        $this->assertArrayNotHasKey($alone, $map);

        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->loginAs($editor);
        $page = $this->get('/admin/media')->body();
        $this->assertStringContainsString('2 punti', $page);
        $this->assertStringContainsString('Frammento «Menu»', $page);
        $this->assertStringNotContainsString('Usato in 2 punti: elimina?', $page, 'a used file is not deleted by a browser dialog alone');
        $unused = $this->get('/admin/media?uso=no')->body();
        $this->assertStringContainsString('solo.png', $unused);
        $this->assertStringNotContainsString('hero.png', $unused);
        $this->assertStringContainsString('Elimina i selezionati', $unused);

        // Only the files still unused are deleted.
        $this->post('/admin/media/delete-unused', ['ids' => [(string)$alone, (string)$hero], 'from' => '']);
        $this->assertNull($this->app->mediaRepo()->find($alone));
        $this->assertNotNull($this->app->mediaRepo()->find($hero), 'a used file is kept');

        // Deleting it on its own asks the same question as many at once: where it is used, then ELIMINA.
        $ask = $this->post('/admin/media/' . $hero . '/delete', ['from' => '']);
        $this->assertSame(200, $ask->status());
        $this->assertStringContainsString('Per confermare scrivi', $ask->body());
        $this->assertNotNull($this->app->mediaRepo()->find($hero));
        $this->post('/admin/media/' . $hero . '/delete', ['from' => '', 'confirm' => 'ELIMINA']);
        $this->assertNull($this->app->mediaRepo()->find($hero));
    }

    public function testReplaceInPlaceAndGoBack(): void
    {
        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->loginAs($editor);
        $id = $this->stored('logo.png', 4);
        $before = $this->app->mediaRepo()->find($id);
        $oldPath = $this->app->media()->absolutePath((string)$before['filename']);
        $first = $this->get('/media/' . $id . '/logo.png');
        $this->assertSame('public, no-cache', $first->header('Cache-Control'), 'checked again at every view');
        $etag = (string)$first->header('ETag');

        $r = $this->post('/admin/media/' . $id . '/replace', ['from' => ''], files: ['file' => $this->upload('logo-nuovo.png', 8)]);
        $this->assertSame(303, $r->status());
        $after = $this->app->mediaRepo()->find($id);
        $this->assertSame([8, 'logo-nuovo.png'], [(int)$after['width'], $after['original_name']]);
        $this->assertSame(1, (int)$this->app->db()->value('SELECT COUNT(*) FROM {media}'), 'no second file');
        $this->assertTrue(is_file((string)$oldPath), 'the previous version is kept');
        $again = $this->get('/media/' . $id . '/logo.png');
        $this->assertSame(200, $again->status(), 'the old address works');
        $this->assertNotSame($etag, $again->header('ETag'), 'browsers see the change');
        $this->assertStringContainsString('Ripristina la precedente', $this->get('/admin/media')->body());

        // Only within the same family.
        $this->post('/admin/media/' . $id . '/replace', ['from' => ''], files: ['file' => $this->upload('doc.pdf', kind: 'pdf')]);
        $this->assertSame('logo-nuovo.png', $this->app->mediaRepo()->find($id)['original_name']);
        $this->assertSame(1, (int)$this->app->db()->value('SELECT COUNT(*) FROM {media}'), 'the refused file is not kept');

        // Back, and back again.
        $this->post('/admin/media/' . $id . '/restore', ['from' => '']);
        $this->assertSame([4, 'logo.png'], [(int)$this->app->mediaRepo()->find($id)['width'], $this->app->mediaRepo()->find($id)['original_name']]);
        $this->post('/admin/media/' . $id . '/restore', ['from' => '']);
        $this->assertSame('logo-nuovo.png', $this->app->mediaRepo()->find($id)['original_name']);

        // One level only: a further replacement deletes the oldest file; deleting the file deletes both.
        $middle = $this->app->media()->absolutePath((string)$this->app->mediaRepo()->find($id)['filename']);
        $this->post('/admin/media/' . $id . '/replace', ['from' => ''], files: ['file' => $this->upload('terzo.png', 6)]);
        $this->assertFalse(is_file((string)$oldPath), 'the oldest version is gone');
        $this->assertTrue(is_file((string)$middle));
        $current = $this->app->media()->absolutePath((string)$this->app->mediaRepo()->find($id)['filename']);
        $this->app->media()->delete($id);
        $this->assertFalse(is_file((string)$middle));
        $this->assertFalse(is_file((string)$current));

        $this->assertSame(419, $this->post('/admin/media/1/replace', [], false)->status());
    }
}
