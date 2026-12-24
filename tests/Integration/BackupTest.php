<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Backup\ArchiveReader;
use Aktora\Backup\ArchiveWriter;
use Aktora\Backup\BackupException;
use Aktora\Security\Crypto;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class BackupTest extends AppTestCase
{
    private function seed(): int
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('JBSWY3DPEHPK3PXP')]);
        $this->app->settings()->set('turnstile_secret', $this->app->crypto()->encrypt('turnstile-secret-value'));
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<h1>Originale</h1>', 'css' => '', 'js' => ''], $admin);
        @mkdir($this->tmp . '/storage/media/2026/11', 0750, true);
        file_put_contents($this->tmp . '/storage/media/2026/11/' . str_repeat('a', 32) . '.png', random_bytes(200000));
        @mkdir($this->tmp . '/storage/plugins/demo', 0750, true);
        file_put_contents($this->tmp . '/storage/plugins/demo/demo.php', "<?php\n/* Plugin Name: Demo */\n");
        return $admin;
    }

    public function testLocalBackupRoundTrip(): void
    {
        $this->seed();
        $path = $this->app->backups()->create();
        $this->assertSame(ArchiveWriter::MODE_KEY, ArchiveReader::mode($path));
        $this->assertStringNotContainsString('Originale', (string)file_get_contents($path), 'archive is encrypted');

        // Damage the site, then restore.
        $this->app->pages()->update(1, ['html' => '<h1>Rovinata</h1>'], null);
        $this->app->db()->delete('users', ['username' => 'admin']);
        unlink($this->tmp . '/storage/media/2026/11/' . str_repeat('a', 32) . '.png');
        file_put_contents($this->tmp . '/storage/media/intruso.txt', 'x');

        $summary = $this->app->backups()->restore(basename($path), null);
        $this->assertGreaterThan(0, $summary['rows']);
        $this->assertSame('<h1>Originale</h1>', $this->app->pages()->findBySlug('home')['html']);
        $this->assertNotNull($this->app->users()->findByLogin('admin'));
        $this->assertFileExists($this->tmp . '/storage/media/2026/11/' . str_repeat('a', 32) . '.png');
        $this->assertFileDoesNotExist($this->tmp . '/storage/media/intruso.txt', 'folders are replaced, not merged');
        $this->assertFileExists($this->tmp . '/storage/plugins/demo/demo.php');
        $this->assertSame([], glob($this->tmp . '/storage/.restore-*') ?: [], 'staging cleaned up');
    }

    public function testPortableBackupMovesToAnotherInstallation(): void
    {
        $this->seed();
        $path = $this->app->backups()->create('Password-Backup-Lunga!');
        $this->assertSame(ArchiveWriter::MODE_PASSWORD, ArchiveReader::mode($path));

        // A brand new installation with a different app key.
        $other = $this->tmp . '/other';
        foreach (['storage/backups', 'storage/cache/pages', 'storage/logs', 'storage/sessions'] as $d) {
            mkdir($other . '/' . $d, 0750, true);
        }
        $cfg = $this->config();
        $cfg['app_key'] = Crypto::generateKey();
        $cfg['storage_dir'] = $other . '/storage';
        $cfg['db']['sqlite_path'] = $other . '/storage/other.sqlite';
        $app2 = $this->makeApp($cfg);
        $app2->migrator()->migrate();
        copy($path, $other . '/storage/backups/' . basename($path));

        try {
            $app2->backups()->restore(basename($path), 'password-sbagliata');
            $this->fail('wrong password accepted');
        } catch (BackupException $e) {
            $this->assertStringContainsString('Password errata', $e->getMessage());
        }
        try {
            $app2->backups()->restore(basename($path), null);
            $this->fail('missing password accepted');
        } catch (BackupException) {
        }
        $this->assertSame(0, $app2->users()->count(), 'nothing applied on failure');

        $app2->backups()->restore(basename($path), 'Password-Backup-Lunga!');
        $admin = $app2->users()->findByLogin('admin');
        $this->assertNotNull($admin);
        $this->assertSame('JBSWY3DPEHPK3PXP', $app2->crypto()->decrypt((string)$admin['totp_secret']), 'TOTP secret re-encrypted with the new key');
        $this->assertSame('turnstile-secret-value', $app2->turnstileSecret());
        $this->assertFileExists($other . '/storage/media/2026/11/' . str_repeat('a', 32) . '.png');
    }

    public function testTamperedOrTruncatedArchiveIsRejectedWithoutChanges(): void
    {
        $this->seed();
        $path = $this->app->backups()->create();
        $name = basename($path);
        $bytes = (string)file_get_contents($path);

        $flipped = $bytes;
        $flipped[intdiv(strlen($bytes), 2)] = chr(ord($flipped[intdiv(strlen($bytes), 2)]) ^ 0x01);
        file_put_contents($path, $flipped);
        $this->app->pages()->update(1, ['html' => 'attuale'], null);
        try {
            $this->app->backups()->restore($name, null);
            $this->fail('tampered archive accepted');
        } catch (BackupException) {
        }
        $this->assertSame('attuale', $this->app->pages()->findBySlug('home')['html']);

        file_put_contents($path, substr($bytes, 0, strlen($bytes) - 40));
        $this->expectException(BackupException::class);
        $this->app->backups()->restore($name, null);
    }

    public function testMaliciousPathsInArchiveAreRejected(): void
    {
        foreach (['media/../../config/config.php', 'config/config.php', '/etc/passwd', 'media/./x', 'plugins/a/../../../x.php'] as $bad) {
            $file = $this->tmp . '/evil-' . md5($bad) . '.aktorabak';
            $w = new ArchiveWriter($file, ArchiveWriter::MODE_PLAIN, null);
            $w->record(['t' => 'manifest'], (string)json_encode(['format' => 1, 'tables' => [], 'migrations' => []]));
            $w->record(['t' => 'file', 'p' => $bad], '<?php echo 1;');
            $w->close();
            $dir = $this->tmp . '/x-' . md5($bad);
            mkdir($dir);
            try {
                ArchiveReader::extract($file, $dir, null, null);
                $this->fail("path accepted: $bad");
            } catch (BackupException $e) {
                $this->assertStringContainsString('Percorso non sicuro', $e->getMessage());
            }
        }
        $this->assertFileDoesNotExist($this->tmp . '/config/config.php');
    }

    public function testAdminUiFlowRequiresSudoAndConfirmation(): void
    {
        $admin = $this->seed();
        $this->loginAs($admin, sudo: false);
        $this->assertSame(200, $this->get('/admin/backups')->status());
        $this->assertSame(403, $this->post('/admin/backups', ['portable' => '0'])->status());
        $this->assertSame(0, count($this->app->backups()->list()));

        $this->loginAs($admin);
        $this->post('/admin/backups', ['portable' => '1', 'password' => 'corta', 'password_confirm' => 'corta']);
        $this->assertCount(0, $this->app->backups()->list(), 'short password refused');
        $this->assertSame(303, $this->post('/admin/backups', ['portable' => '1', 'password' => 'Password-Backup-Lunga!', 'password_confirm' => 'Password-Backup-Lunga!'])->status());
        $list = $this->app->backups()->list();
        $this->assertCount(1, $list);
        $this->assertTrue($list[0]['portable']);

        $dl = $this->get('/admin/backups/' . $list[0]['name'] . '/download');
        $this->assertSame(200, $dl->status());
        $this->assertNotNull($dl->filePath());
        $this->assertSame(404, $this->get('/admin/backups/..%2f..%2fconfig%2fconfig.php/download')->status());

        $this->post('/admin/backups/' . $list[0]['name'] . '/restore', ['password' => 'Password-Backup-Lunga!', 'confirm' => 'no']);
        $this->assertNotNull($this->app->auth()->user(), 'no confirmation → no restore');
        $this->app->pages()->update(1, ['html' => 'modificata'], null);
        $r = $this->post('/admin/backups/' . $list[0]['name'] . '/restore', ['password' => 'Password-Backup-Lunga!', 'confirm' => 'RIPRISTINA']);
        $this->assertRedirectTo('/admin/login', $r);
        $this->assertSame('<h1>Originale</h1>', $this->app->pages()->findBySlug('home')['html']);

        $this->loginAs($this->createUser(Roles::EDITOR, 'editor2'));
        $this->assertSame(403, $this->get('/admin/backups')->status());
    }

    public function testMaintenanceTakesAutomaticBackupAndPrunes(): void
    {
        $this->seed();
        $this->app->settings()->set('backup_auto', '1');
        $this->app->settings()->set('backup_keep', '2');
        for ($i = 0; $i < 3; $i++) {
            $this->app->settings()->set('backup_auto_last', '1'); // a day long gone
            $summary = $this->app->maintenance()->run();
            $this->assertSame(1, $summary['backup']);
            sleep(1);
        }
        $this->assertCount(2, $this->app->backups()->list());
        $this->app->maintenance()->runIfDue();
        $this->app->maintenance()->runIfDue();
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {settings} WHERE " . $this->app->db()->quoteIdent('key') . " = 'maintenance_last'"));
    }
}
