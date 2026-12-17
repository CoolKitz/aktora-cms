<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Media\MediaFolders;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Folders of the media library: a label in the database, never part of a file's address. */
final class MediaFoldersTest extends AppTestCase
{
    private function png(string $name): int
    {
        $im = imagecreatetruecolor(3, 2);
        ob_start();
        imagepng($im);
        $r = $this->app->media()->storeBytes((string)ob_get_clean(), $name, null);
        $this->assertArrayHasKey('id', $r);
        return (int)$r['id'];
    }

    public function testTreeNamesAndDepth(): void
    {
        $f = $this->app->mediaFolders();
        $a = (int)$f->create('  Prodotti ', null)['id'];
        $b = (int)$f->create('Scarpe', $a)['id'];
        $c = (int)$f->create('Estate/2026', $b)['id'];
        $this->assertSame('Le cartelle arrivano al massimo a 3 livelli.', $f->create('Quarto', $c)['error'] ?? null);
        $this->assertSame('C\'è già una cartella con questo nome qui.', $f->create('prodotti', null)['error'] ?? null);
        $this->assertArrayHasKey('id', $f->create('Prodotti', $a), 'the same name under another parent');
        $this->assertSame('Scrivi un nome per la cartella.', $f->create("\u{200B}\u{202E} ", null)['error'] ?? null, 'invisible characters only');
        $this->assertArrayHasKey('error', $f->create('x', 9999), 'a parent that does not exist');
        $this->assertArrayHasKey('error', $f->create(str_repeat('a', MediaFolders::MAX_NAME + 1), null));

        $tree = array_column($f->tree(), null, 'id');
        $this->assertSame(['Prodotti / Scarpe / Estate-2026', 3], [$tree[$c]['path'], $tree[$c]['depth']], 'a slash is not a path separator');
        $this->assertNull($f->rename($b, 'Calzature'));
        $this->assertSame('Prodotti / Calzature / Estate-2026', $f->paths()[$c]);
        $under = $f->withDescendants($a);
        $this->assertCount(4, $under, 'itself, Calzature, its subfolder and the second "Prodotti"');
        $this->assertContains($c, $under);
        $this->assertSame([$b, $c], $f->withDescendants($b));
    }

    public function testMoveAndDeleteKeepOrDeleteFiles(): void
    {
        $f = $this->app->mediaFolders();
        $a = (int)$f->create('Foto', null)['id'];
        $b = (int)$f->create('Vecchie', $a)['id'];
        $one = $this->png('uno.png');
        $two = $this->png('due.png');
        $three = $this->png('tre.png');
        $this->assertSame(2, $f->move([$one, $two, 999], $b), 'unknown ids ignored');
        $this->assertSame(1, $f->move([$three], $a));
        $this->assertSame(0, $f->move([$three], 4242), 'not into a folder that does not exist');
        $this->assertSame(3, $f->fileCount($a), 'subfolders counted');

        // Without the confirmation the files go back to "Senza cartella", with their addresses.
        $this->assertSame(2, $f->delete($b, false));
        $this->assertNull($this->app->mediaRepo()->find($one)['folder_id'] ?? null);
        $this->assertNotNull($this->app->mediaRepo()->find($one));

        // With it, the files go too (database and disk).
        $f->move([$one], $a);
        $path = $this->app->media()->absolutePath((string)$this->app->mediaRepo()->find($one)['filename']);
        $this->assertTrue(is_string($path) && is_file($path));
        $this->assertSame(2, $f->delete($a, true));
        $this->assertNull($this->app->mediaRepo()->find($one));
        $this->assertNull($this->app->mediaRepo()->find($three));
        $this->assertFalse(is_file((string)$path));
        $this->assertNotNull($this->app->mediaRepo()->find($two), 'files elsewhere untouched');
        $this->assertSame([], $f->tree());
    }

    public function testThePanel(): void
    {
        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->loginAs($editor);
        $r = $this->post('/admin/media/folders', ['name' => 'Logo <b>', 'parent_id' => '0']);
        $this->assertSame(303, $r->status());
        $id = (int)array_column($this->app->mediaFolders()->tree(), 'id')[0];
        $page = $this->get('/admin/media?cartella=' . $id)->body();
        $this->assertStringContainsString('Logo &lt;b&gt;', $page);
        $this->assertStringNotContainsString('Logo <b>', $page);
        $this->assertStringContainsString('data-folder-drop="' . $id . '"', $page);
        $this->assertStringContainsString('name="folder_id" value="' . $id . '"', $page, 'uploads go into the open folder');

        $img = $this->png('a.png');
        $this->post('/admin/media/move', ['ids' => [(string)$img, 'x', '../1'], 'folder_id' => (string)$id, 'from' => '0']);
        $this->assertSame($id, (int)$this->app->mediaRepo()->find($img)['folder_id']);
        $this->assertStringContainsString('a.png', $this->get('/admin/media?cartella=' . $id)->body());
        $this->assertStringNotContainsString('>a.png<', $this->get('/admin/media?cartella=0')->body(), 'not in "Senza cartella"');
        $this->assertStringContainsString('Logo &lt;b&gt; · ', $this->get('/admin/media')->body(), 'the folder shown in the full list');

        $this->post('/admin/media/folders/' . $id . '/rename', ['name' => 'Loghi']);
        $this->assertSame('Loghi', $this->app->mediaFolders()->find($id)['name'] ?? null);

        // The image picker of the page editor groups by folder.
        $pageId = $this->app->pages()->create(['title' => 'P', 'slug' => 'p', 'html' => '', 'css' => '', 'js' => '', 'head' => '', 'status' => 'draft', 'lang' => 'it'], $editor);
        $this->assertStringContainsString('<optgroup label="Loghi">', $this->get("/admin/pages/$pageId/edit")->body());

        $this->assertSame(419, $this->post('/admin/media/folders/' . $id . '/delete', ['files' => '1'], false)->status(), 'form token needed');
        $this->post('/admin/media/folders/' . $id . '/delete', ['files' => '0']);
        $this->assertNull($this->app->mediaFolders()->find($id));
        $this->assertNotNull($this->app->mediaRepo()->find($img), 'kept without the confirmation');
        $this->assertSame(200, $this->get('/media/' . $img . '/a.png')->status(), 'same address as before');

        $this->logout();
        $this->post('/admin/media/folders', ['name' => 'X']);
        $this->assertSame([], $this->app->mediaFolders()->tree(), 'not without logging in');
    }
}
