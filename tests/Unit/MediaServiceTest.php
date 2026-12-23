<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Media\MediaService;
use Aktora\Tests\AppTestCase;

final class MediaServiceTest extends AppTestCase
{
    private function tmpFile(string $content, string $ext): string
    {
        $p = $this->tmp . '/upload-' . bin2hex(random_bytes(3)) . '.' . $ext;
        file_put_contents($p, $content);
        return $p;
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(4, 4);
        ob_start();
        imagepng($im);
        return (string)ob_get_clean();
    }

    public function testPhpDisguisedAsImageIsRejected(): void
    {
        $tmp = $this->tmpFile('<?php system($_GET["c"]); ?>', 'jpg');
        $r = $this->app->media()->store(['name' => 'shell.jpg', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)], null);
        $this->assertArrayHasKey('error', $r);
    }

    public function testDisallowedExtensions(): void
    {
        $png = $this->png();
        foreach (['shell.php', 'shell.phtml', 'x.svg', 'x.html', 'x.htaccess', 'x', 'x.jpg.php'] as $name) {
            $tmp = $this->tmpFile($png, 'bin');
            $r = $this->app->media()->store(['name' => $name, 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)], null);
            $this->assertArrayHasKey('error', $r, $name);
        }
    }

    public function testValidPngIsReencodedAndStoredOutsideWebroot(): void
    {
        $png = $this->png();
        $tmp = $this->tmpFile($png . '<?php evil(); ?>', 'png'); // trailing payload must not survive
        $r = $this->app->media()->store(['name' => 'Foto Vacanze.PNG', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)], null);
        $this->assertArrayHasKey('id', $r, json_encode($r));
        $m = $this->app->mediaRepo()->find($r['id']);
        $this->assertSame('image/png', $m['mime']);
        $this->assertSame(4, (int)$m['width']);
        $path = $this->app->media()->absolutePath($m['filename']);
        $this->assertNotNull($path);
        $this->assertStringStartsWith(realpath($this->tmp) . '/storage/media/', $path);
        $this->assertStringNotContainsString('<?php', (string)file_get_contents($path));
        $this->assertSame('foto-vacanze.png', MediaService::publicFilename($m['original_name']));
    }

    public function testTextWithMarkupRejected(): void
    {
        $tmp = $this->tmpFile("hello\n<script>alert(1)</script>", 'txt');
        $r = $this->app->media()->store(['name' => 'notes.txt', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)], null);
        $this->assertArrayHasKey('error', $r);
    }

    public function testAbsolutePathRejectsTraversal(): void
    {
        $svc = $this->app->media();
        $this->assertNull($svc->absolutePath('../../config/config.php'));
        $this->assertNull($svc->absolutePath('2024/01/../../x.png'));
        $this->assertNull($svc->absolutePath('2024/01/zz.png'));
    }

    public function testSizeLimit(): void
    {
        $tmp = $this->tmpFile(str_repeat('a', 2 * 1024 * 1024), 'txt');
        $r = $this->app->media()->store(['name' => 'big.txt', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)], null);
        $this->assertArrayHasKey('error', $r);
    }

    public function testMoreTimeNeverLimitsAnUnlimitedRun(): void
    {
        $before = ini_get('max_execution_time');
        try {
            ini_set('max_execution_time', '0');
            \Aktora\Media\MediaService::moreTime();
            $this->assertSame('0', ini_get('max_execution_time'));
            set_time_limit(300);
            \Aktora\Media\MediaService::moreTime();
            $this->assertSame('60', ini_get('max_execution_time'));
        } finally {
            set_time_limit((int)$before);
        }
    }
}
