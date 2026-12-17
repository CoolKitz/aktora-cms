<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Media\MediaService;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class MediaOptimizationTest extends AppTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
    }

    private static function photo(int $w, int $h, int $quality = 100): string
    {
        $img = imagecreatetruecolor($w, $h);
        for ($x = 0; $x < $w; $x += 10) {
            imagefilledrectangle($img, $x, 0, $x + 9, $h - 1, (int)imagecolorallocate($img, ($x * 7) % 256, ($x * 3) % 256, 120));
        }
        ob_start();
        imagejpeg($img, null, $quality);
        return (string)ob_get_clean();
    }

    /** A JPEG carrying an EXIF orientation tag, as phones write them. */
    private static function withOrientation(string $jpeg, int $orientation): string
    {
        $tiff = "II*\x00" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
        $app1 = "Exif\x00\x00" . $tiff;
        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpeg, 2);
    }

    private function media(?int $maxDimension = null, ?int $quality = null): MediaService
    {
        $this->app->settings()->set('media_max_dimension', (string)($maxDimension ?? MediaService::DEFAULT_MAX_DIMENSION));
        $this->app->settings()->set('media_quality', (string)($quality ?? MediaService::DEFAULT_QUALITY));
        $service = new MediaService($this->app->mediaRepo(), $this->tmp . '/storage/media', 20 * 1024 * 1024, (int)$this->app->settings()->get('media_max_dimension', ''), (int)$this->app->settings()->get('media_quality', ''));
        $this->app->setService('media', $service);
        return $service;
    }

    /** @return array<string,mixed> */
    private function stored(array $result): array
    {
        $this->assertArrayHasKey('id', $result, (string)($result['error'] ?? ''));
        return (array)$this->app->mediaRepo()->find($result['id']);
    }

    public function testLargePhotosAreScaledDownAndTheOriginalSizeKept(): void
    {
        $bytes = self::photo(3200, 2000);
        $m = $this->stored($this->media()->storeBytes($bytes, 'foto.jpg', null));
        $this->assertSame(2560, (int)$m['width']);
        $this->assertSame(1600, (int)$m['height']);
        $this->assertSame(strlen($bytes), (int)$m['original_size']);
        $this->assertLessThan(strlen($bytes), (int)$m['size']);

        $kept = $this->stored($this->media(0)->storeBytes($bytes, 'foto.jpg', null));
        $this->assertSame(3200, (int)$kept['width'], '0 = no limit');
    }

    public function testQualitySettingChangesTheWeight(): void
    {
        $bytes = self::photo(800, 600);
        $high = $this->stored($this->media(null, 95)->storeBytes($bytes, 'a.jpg', null));
        $low = $this->stored($this->media(null, 60)->storeBytes($bytes, 'b.jpg', null));
        $this->assertLessThan((int)$high['size'], (int)$low['size']);
    }

    public function testTransparencySurvivesScaling(): void
    {
        $img = imagecreatetruecolor(3000, 100);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, (int)imagecolorallocatealpha($img, 255, 0, 0, 127));
        ob_start();
        imagepng($img);
        $png = (string)ob_get_clean();
        $m = $this->stored($this->media()->storeBytes($png, 'logo.png', null));
        $this->assertSame(2560, (int)$m['width']);
        $out = imagecreatefromstring((string)file_get_contents((string)$this->app->media()->absolutePath((string)$m['filename'])));
        $this->assertSame(127, (imagecolorat($out, 10, 10) >> 24) & 0x7F, 'still transparent');
    }

    public function testPhonePhotosAreTurnedUpright(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('exif not available');
        }
        $m = $this->stored($this->media()->storeBytes(self::withOrientation(self::photo(400, 200), 6), 'verticale.jpg', null));
        $this->assertSame(200, (int)$m['width']);
        $this->assertSame(400, (int)$m['height']);
    }

    public function testHeicWithoutServerSupportExplainsWhatToDo(): void
    {
        if (MediaService::heicSupported()) {
            $this->markTestSkipped('this server converts HEIC itself');
        }
        $heic = "\0\0\0\x18ftypheic\0\0\0\0mif1heic" . str_repeat("\0", 200);
        $r = $this->media()->storeBytes($heic, 'IMG_2041.HEIC', null);
        $this->assertArrayHasKey('error', $r);
        $this->assertStringContainsString('Più compatibile', $r['error']);
        $this->assertSame(0, $this->app->mediaRepo()->count());
    }

    public function testPanelUploadReportsTheSavingAndAcceptsTheBrowserConversionSize(): void
    {
        $this->loginAs($this->adminId);
        $tmp = $this->tmp . '/up.jpg';
        file_put_contents($tmp, self::photo(1200, 800, 80));
        $file = ['tmp_name' => $tmp, 'name' => 'IMG_2041.jpg', 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp), 'type' => 'image/jpeg'];
        $this->post('/admin/media/upload', ['visibility' => 'public', 'converted_from_bytes' => '4800000', 'converted_from_name' => 'IMG_2041.HEIC'], true, ['file' => $file]);
        $m = $this->app->mediaRepo()->all(1)[0];
        $this->assertSame(4800000, (int)$m['original_size'], 'the HEIC the browser converted');
        $page = $this->get('/admin/media')->body();
        $this->assertStringContainsString('File caricato: 4,6 MB →', $page);
        $this->assertStringContainsString('Spazio per tipo di file', $page);
        $this->assertMatchesRegularExpression('/badge badge-ok[^>]*>−\d+%/', $page);
    }

    public function testDeclaredSizeOnlyForBrowserConvertedHeicAndOnlyIfLarger(): void
    {
        $this->loginAs($this->adminId);
        $send = function (array $fields): array {
            $tmp = $this->tmp . '/d' . bin2hex(random_bytes(3)) . '.jpg';
            file_put_contents($tmp, self::photo(300, 200, 80));
            $this->post('/admin/media/upload', $fields + ['visibility' => 'public'], true, ['file' => ['tmp_name' => $tmp, 'name' => 'x.jpg', 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp), 'type' => 'image/jpeg']]);
            return $this->app->mediaRepo()->all(1)[0];
        };
        $plain = $send(['converted_from_bytes' => '9000000']);
        $this->assertNotSame(9000000, (int)$plain['original_size'], 'not a HEIC conversion');
        $tiny = $send(['converted_from_bytes' => '1', 'converted_from_name' => 'a.heic']);
        $this->assertGreaterThan(1, (int)$tiny['original_size'], 'smaller than the stored file: not believed');
        $real = $send(['converted_from_bytes' => '2500000', 'converted_from_name' => 'a.heic']);
        $this->assertSame(2500000, (int)$real['original_size']);
    }

    public function testMemoryIsEstimatedForTheWorkActuallyDone(): void
    {
        $need = new \ReflectionMethod(MediaService::class, 'memoryNeeded');
        $service = $this->media(2560);
        $this->assertSame(4032 * 3024 * 5 + 2560 * 1920 * 5, $need->invoke($service, 4032, 3024, 1), 'decode + scaled copy, no rotation');
        $this->assertSame(4032 * 3024 * 10 + 2560 * 1920 * 5, $need->invoke($service, 4032, 3024, 6), 'rotation doubles the decoded image');
        $this->assertSame(800 * 600 * 5, $need->invoke($service, 800, 600, 1), 'small photo: decode only');
        $this->assertSame(4032 * 3024 * 5, $need->invoke($this->media(0), 4032, 3024, 2), 'a flip is done in place');
    }

    public function testFiltersGivenAsArraysAreIgnoredQuietly(): void
    {
        $this->loginAs($this->adminId);
        $this->assertSame(200, $this->get('/admin/media?tipo[]=x&ordine[]=y')->status());
    }

    public function testDashboardFiltersAndFilesWithoutOriginalSize(): void
    {
        $this->media()->storeBytes(self::photo(200, 100), 'nuova.jpg', null);
        $this->app->mediaRepo()->create(['filename' => '2020/01/' . str_repeat('a', 32) . '.pdf', 'original_name' => 'vecchio.pdf', 'mime' => 'application/pdf', 'size' => 5000, 'width' => null, 'height' => null, 'hash' => 'x', 'visibility' => 'public', 'user_id' => null]);
        $this->loginAs($this->adminId);
        $all = $this->get('/admin/media')->body();
        $this->assertStringContainsString('non hanno il peso originale', $all);
        $docs = $this->get('/admin/media?tipo=docs&ordine=saved')->body();
        $this->assertStringContainsString('vecchio.pdf', $docs);
        $this->assertStringNotContainsString('nuova.jpg', $docs);
        $this->assertSame(200, $this->get('/admin/media?tipo=%3Cscript%3E&ordine=x')->status(), 'unknown filters fall back to all');
    }

    public function testImageSettingsAreValidated(): void
    {
        $this->loginAs($this->adminId);
        $base = ['site_name' => 'Sito', 'home_slug' => 'home', 'timezone' => 'Europe/Rome'];
        $this->post('/admin/settings', $base + ['media_max_dimension' => '100', 'media_quality' => '88']);
        $this->assertSame('', $this->app->settings()->get('media_max_dimension', ''));
        $this->post('/admin/settings', $base + ['media_max_dimension' => '1920', 'media_quality' => '40']);
        $this->assertSame('', $this->app->settings()->get('media_quality', ''));
        $this->post('/admin/settings', $base + ['media_max_dimension' => '0000400', 'media_quality' => '080']);
        $this->assertSame('400', $this->app->settings()->get('media_max_dimension', ''));
        $this->assertSame('80', $this->app->settings()->get('media_quality', ''));
        $this->post('/admin/settings', $base + ['media_max_dimension' => '0', 'media_quality' => '80']);
        $this->assertSame('0', $this->app->settings()->get('media_max_dimension', ''));
        $this->assertSame('80', $this->app->settings()->get('media_quality', ''));
    }
}
