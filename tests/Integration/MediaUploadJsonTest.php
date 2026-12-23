<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Several files at once: the media page sends one per request and reads each outcome as JSON (0.43.1). */
final class MediaUploadJsonTest extends AppTestCase
{
    private function upload(array $file, string $folder = '0'): array
    {
        $r = $this->request(
            'POST',
            '/admin/media/upload',
            ['_token' => $this->app->csrf()->token(), 'visibility' => 'public', 'folder_id' => $folder],
            ['Origin' => 'http://localhost', 'Accept' => 'application/json'],
            $file === [] ? [] : ['file' => $file]
        );
        return [$r->status(), json_decode($r->body(), true)];
    }

    private function png(string $name): array
    {
        $im = imagecreatetruecolor(40, 30);
        $p = $this->tmp . '/' . $name;
        imagepng($im, $p);
        return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)];
    }

    public function testEachFileAnswersWithItsOutcome(): void
    {
        $id = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($id, true);
        $folder = (int)($this->app->mediaFolders()->create('Foto', null)['id'] ?? 0);

        [$status, $json] = $this->upload($this->png('a.png'), (string)$folder);
        $this->assertSame(200, $status);
        $this->assertTrue($json['ok']);
        $this->assertStringStartsWith('Caricato', $json['message']);
        [, $json2] = $this->upload($this->png('b.png'), (string)$folder);
        $this->assertTrue($json2['ok']);
        $inFolder = array_column($this->app->db()->fetchAll('SELECT id FROM {media} WHERE folder_id = ?', [$folder]), 'id');
        $this->assertCount(2, $inFolder, 'both into the open folder');

        $p = $this->tmp . '/evil.php';
        file_put_contents($p, '<?php echo 1;');
        [$status, $json] = $this->upload(['name' => 'evil.php', 'type' => 'image/png', 'tmp_name' => $p, 'error' => 0, 'size' => 13]);
        $this->assertSame(422, $status);
        $this->assertFalse($json['ok']);
        $this->assertNotSame('', $json['error']);

        [$status, $json] = $this->upload([]);
        $this->assertSame(422, $status);
        $this->assertStringContainsString('Nessun file', $json['error']);
    }
}
