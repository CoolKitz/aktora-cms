<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class MediaAndUsersTest extends AppTestCase
{
    private function pngUpload(string $name = 'pic.png'): array
    {
        $im = imagecreatetruecolor(2, 2);
        $p = $this->tmp . '/' . bin2hex(random_bytes(3)) . '.png';
        imagepng($im, $p);
        return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)];
    }

    public function testUploadServeAndPrivateMedia(): void
    {
        $editor = $this->createUser(Roles::EDITOR);
        $this->loginAs($editor);
        $this->assertSame(303, $this->post('/admin/media/upload', ['visibility' => 'public'], files: ['file' => $this->pngUpload()])->status());
        $m = $this->app->mediaRepo()->all()[0];
        $url = '/media/' . $m['id'] . '/pic.png';

        $r = $this->get($url);
        $this->assertSame(200, $r->status());
        $this->assertSame('image/png', $r->header('Content-Type'));
        $this->assertSame('nosniff', $r->header('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string)$r->header('Content-Security-Policy'));
        $this->assertNotNull($r->filePath());

        $this->assertSame(404, $this->get('/media/' . $m['id'] . '/../../config/config.php')->status());
        $this->assertSame(404, $this->get('/media/999/x.png')->status());

        $this->post('/admin/media/' . $m['id'] . '/visibility');
        $this->logout();
        $this->assertSame(404, $this->get($url)->status(), 'private media hidden from anonymous');
        $this->loginAs($editor);
        $this->assertSame(200, $this->get($url)->status());
        $this->assertSame('private, no-store', $this->get($url)->header('Cache-Control'));

        $this->post('/admin/media/' . $m['id'] . '/delete');
        $this->assertSame(0, $this->app->mediaRepo()->count());
        $this->assertSame(404, $this->get($url)->status());
    }

    public function testRejectedUploadIsAudited(): void
    {
        $this->loginAs($this->createUser(Roles::EDITOR));
        $p = $this->tmp . '/evil.php';
        file_put_contents($p, '<?php phpinfo();');
        $this->post('/admin/media/upload', [], files: ['file' => ['name' => 'evil.php', 'tmp_name' => $p, 'error' => 0, 'size' => 16]]);
        $this->assertSame(0, $this->app->mediaRepo()->count());
        $actions = array_column($this->app->audit()->recent(5), 'action');
        $this->assertContains('media.upload_rejected', $actions);
        $this->assertSame([], glob($this->tmp . '/storage/media/*/*/*') ?: []);
    }

    public function testUserManagementGuards(): void
    {
        $adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($adminId);

        $r = $this->post('/admin/users', ['email' => 'new@example.com', 'username' => 'newuser', 'role' => 'editor', 'password' => 'Another-Str0ng-Pass!']);
        $this->assertSame(303, $r->status());
        $this->assertSame(2, $this->app->users()->count());

        $r = $this->post('/admin/users', ['email' => 'bad', 'username' => 'x', 'role' => 'superadmin', 'password' => 'short']);
        $this->assertSame(422, $r->status());

        // Cannot demote or delete self / last admin.
        $r = $this->post('/admin/users/' . $adminId, ['email' => 'admin@example.com', 'username' => 'admin', 'role' => 'editor', 'status' => 'active']);
        $this->assertSame(422, $r->status());
        $this->assertSame(303, $this->post('/admin/users/' . $adminId . '/delete')->status());
        $this->assertNotNull($this->app->users()->find($adminId));

        // Privilege escalation via role param by an editor.
        $newId = $this->app->users()->findByLogin('newuser')['id'];
        $this->logout();
        $this->loginAs($newId);
        $this->assertSame(403, $this->post('/admin/users/' . $newId, ['email' => 'new@example.com', 'username' => 'newuser', 'role' => 'admin', 'status' => 'active'])->status());
        $this->assertSame('editor', $this->app->users()->find($newId)['role']);
    }

    public function testPasswordChangeRequiresCurrent(): void
    {
        $id = $this->createUser(Roles::EDITOR);
        $this->loginAs($id);
        $r = $this->post('/admin/profile/password', ['current_password' => 'nope', 'new_password' => 'Brand-New-Passw0rd!', 'confirm_password' => 'Brand-New-Passw0rd!']);
        $this->assertSame(422, $r->status());
        $r = $this->post('/admin/profile/password', ['current_password' => 'CorrectHorse-Battery-9', 'new_password' => 'Brand-New-Passw0rd!', 'confirm_password' => 'Brand-New-Passw0rd!']);
        $this->assertSame(303, $r->status());
        $this->assertTrue($this->app->hasher()->verify('Brand-New-Passw0rd!', $this->app->users()->find($id)['password_hash']));
    }
}
