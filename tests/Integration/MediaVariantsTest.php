<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Media\MediaMarkup;
use Aktora\Media\MediaVariants;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Reduced copies of the media images (?w=), versions in the addresses (?v=), srcset/sizes/width/height in pages. */
final class MediaVariantsTest extends AppTestCase
{
    private function photo(int $w, int $h, string $kind = 'jpg', string $visibility = 'public'): int
    {
        $small = imagecreatetruecolor(40, 24);
        for ($x = 0; $x < 40; $x++) {
            for ($y = 0; $y < 24; $y++) {
                imagesetpixel($small, $x, $y, (int)imagecolorallocate($small, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        $im = imagecreatetruecolor($w, $h);
        imagecopyresampled($im, $small, 0, 0, 0, 0, $w, $h, 40, 24);
        $p = $this->tmp . '/' . bin2hex(random_bytes(4)) . '.' . $kind;
        $kind === 'png' ? imagepng($im, $p) : imagejpeg($im, $p, 95);
        $r = $this->app->media()->store(['name' => 'foto.' . $kind, 'type' => '', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)], null, $visibility);
        $this->assertArrayHasKey('id', $r);
        return (int)$r['id'];
    }

    /** @return array<string,mixed> */
    private function row(int $id): array
    {
        $m = $this->app->mediaRepo()->find($id);
        $this->assertNotNull($m);
        return $m;
    }

    private function version(int $id): string
    {
        return $this->app->mediaVariants()->version($this->row($id));
    }

    private function variantsDir(int $id): string
    {
        return $this->tmp . '/storage/cache/media/' . $id;
    }

    private function publish(string $html): string
    {
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => $html, 'css' => '', 'js' => '', 'lang' => 'it'], null);
        return $this->get('/')->body();
    }

    public function testWidthsArePickedFromTheList(): void
    {
        $m = ['mime' => 'image/jpeg', 'width' => 1700, 'height' => 900];
        $this->assertSame([320, 480, 640, 800, 1024, 1280, 1600], MediaVariants::widthsFor($m));
        $this->assertSame(800, MediaVariants::pick($m, 700));
        $this->assertSame(320, MediaVariants::pick($m, 1));
        $this->assertNull(MediaVariants::pick($m, 1601), 'above the largest copy: the original');
        $this->assertSame([], MediaVariants::widthsFor(['mime' => 'image/gif', 'width' => 1700, 'height' => 900]), 'GIF: never decoded');
        $this->assertSame([], MediaVariants::widthsFor(['mime' => 'image/jpeg', 'width' => 300, 'height' => 200]));
    }

    private function browserDocument(string $html): \Dom\HTMLDocument
    {
        return \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    public function testATagTheBrowserSeesIsNeverRewrittenFromInside(): void
    {
        if (!class_exists(\Dom\HTMLDocument::class)) {
            $this->markTestSkipped('Dom\\HTMLDocument (the HTML5 parser of the browsers) arrives with PHP 8.4.');
        }
        require_once dirname(__DIR__, 2) . '/src/Wp/functions.php';
        $id = $this->photo(1700, 900);
        // Text a plugin may show from a visitor: wp_kses_post lets it through as it is.
        $visitor = '<a =x title="<a href=\'/media/' . $id . '/foto.jpg#&#32;onmouseover=alert(1)&#32;style=position:fixed\'>">ciao</a>';
        $this->assertSame($visitor, \wp_kses_post($visitor));
        $out = $this->app->mediaMarkup()->apply('<html><head></head><body><p>' . $visitor . '<img src="/media/' . $id . '/foto.jpg"></p></body></html>');
        $a = $this->browserDocument($out)->querySelector('a');
        $this->assertNotNull($a);
        $this->assertFalse($a->hasAttribute('onmouseover'));
        $this->assertFalse($a->hasAttribute('style'));
        $this->assertStringContainsString('foto.jpg#&#32;onmouseover', $out, 'the title is left as it was written');
        $this->assertStringContainsString('srcset=', $out, 'the real image after it is still rewritten');

        $html = $this->app->mediaMarkup()->apply('<p><a =x title="<img src=\'/media/' . $id . '/foto.jpg\'>">testo</a></p>');
        $a = $this->browserDocument($html)->querySelector('a');
        $this->assertNotNull($a);
        $this->assertSame(['=x', 'title'], array_values(array_map(static fn($at) => $at->name, iterator_to_array($a->attributes))));
    }

    public function testAddressesSpelledWithReferencesAreLeftAlone(): void
    {
        $id = $this->photo(1700, 900);
        $out = $this->app->mediaMarkup()->apply('<img src="/media/' . $id . '/foto.jpg#x&quot;y" alt="a"><a href=\'/media/' . $id . '/foto.jpg?w=800\'>b</a>');
        $this->assertStringContainsString('src="/media/' . $id . '/foto.jpg#x&quot;y"', $out);
        $this->assertStringContainsString('href=\'/media/' . $id . '/foto.jpg?w=800&amp;v=' . $this->version($id) . '\'', $out, 'single quotes kept');
    }

    public function testScriptsAreReadAsTheBrowserReadsThem(): void
    {
        $id = $this->photo(1700, 900);
        $js = "// <!--<script>\nvar a = \"</script>\"; var t = '<img src=\"/media/$id/foto.jpg\">';\n";
        $out = $this->app->mediaMarkup()->apply('<p>x</p><script>' . $js . '</script>');
        $this->assertStringContainsString($js, $out, 'the script is not touched');
    }

    public function testSrcsetIsReadAsTheStandardSays(): void
    {
        $id = $this->photo(1700, 900);
        $v = $this->version($id);
        $out = $this->app->mediaMarkup()->apply('<img src="/media/' . $id . '/foto.jpg" srcset="data:image/gif;base64,R0lGODlhAQABAAAAACw= 1x,/media/' . $id . '/foto.jpg?w=800 2x">');
        $this->assertStringContainsString('srcset="data:image/gif;base64,R0lGODlhAQABAAAAACw= 1x,/media/' . $id . '/foto.jpg?w=800&amp;v=' . $v . ' 2x"', $out);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testLargePagesDoNotRunOutOfMemory(): void
    {
        ini_set('memory_limit', '128M');
        $id = $this->photo(1700, 900);
        $body = '<img src="/media/' . $id . '/foto.jpg" alt="a">' . str_repeat('<p>testo <b>x</b></p>', 60000);
        $this->app->pages()->create(['slug' => 'big', 'title' => 'Big', 'status' => 'published', 'html' => $body, 'css' => '', 'js' => '', 'lang' => 'it'], null);
        $r = $this->get('/big');
        $this->assertSame(200, $r->status());
        $this->assertStringContainsString('srcset=', $r->body());
    }

    public function testPagesGetSrcsetSizesDimensionsAndVersions(): void
    {
        $id = $this->photo(1700, 900);
        $v = $this->version($id);
        $html = $this->publish('<img src="/media/' . $id . '/foto.jpg" alt="Foto" loading="lazy" />'
            . '<img src="/media/' . $id . '/foto.jpg" alt="B" sizes="50vw" width="10">'
            . '<a href="/media/' . $id . '/foto.jpg">scarica</a>');
        $this->assertStringContainsString('src="/media/' . $id . '/foto.jpg?v=' . $v . '"', $html);
        $this->assertStringContainsString('srcset="/media/' . $id . '/foto.jpg?w=320&amp;v=' . $v . ' 320w, ', $html);
        $this->assertStringContainsString('/media/' . $id . '/foto.jpg?w=1600&amp;v=' . $v . ' 1600w, /media/' . $id . '/foto.jpg?v=' . $v . ' 1700w"', $html);
        $this->assertStringContainsString('sizes="auto, 100vw" width="1700" height="900" data-aktora-dim />', $html, 'before the closing slash');
        $this->assertStringContainsString('sizes="50vw" width="10" srcset=', $html, 'the page\'s own sizes and width are kept');
        $this->assertSame(1, substr_count($html, ' data-aktora-dim'), 'dimensions only where both are missing');
        $this->assertStringContainsString('href="/media/' . $id . '/foto.jpg?v=' . $v . '"', $html);
        $this->assertLessThan(strpos($html, '</head>'), strpos($html, MediaMarkup::DIM_CSS), 'the rule that keeps the ratio is in the head');
    }

    public function testWhatIsLeftAlone(): void
    {
        $id = $this->photo(1700, 900);
        $private = $this->photo(1700, 900, 'jpg', 'private');
        $this->app->settings()->set('site_url', 'https://sito.it');
        $v = $this->version($id);
        $html = $this->publish(
            '<picture><source srcset="/media/' . $id . '/foto.jpg?w=800"><img src="/media/' . $id . '/foto.jpg"></picture>'
            . '<img src="/media/' . $id . '/foto.jpg" srcset="/media/' . $id . '/foto.jpg?w=480 480w">'
            . '<img src="/media/' . $private . '/foto.jpg">'
            . '<img src="https://altro.it/media/' . $id . '/foto.jpg">'
            . '<img src="https://sito.it/media/' . $id . '/foto.jpg?x=1">'
            . '<div style="background:url(\'https://sito.it/media/' . $id . '/foto.jpg\')"></div>'
            . '<script>var u = "/media/' . $id . '/foto.jpg";</script>'
            . '<!-- <img src="/media/' . $id . '/foto.jpg"> -->'
        );
        $this->assertStringContainsString('<source srcset="/media/' . $id . '/foto.jpg?w=800&amp;v=' . $v . '">', $html);
        $this->assertStringContainsString('<img src="/media/' . $id . '/foto.jpg?v=' . $v . '" width="1700"', $html, 'in a <picture>: no srcset, the sources choose');
        $this->assertStringContainsString('srcset="/media/' . $id . '/foto.jpg?w=480&amp;v=' . $v . ' 480w" width="1700"', $html, 'the page\'s srcset is kept, only versioned');
        $this->assertStringContainsString('<img src="/media/' . $private . '/foto.jpg">', $html, 'private files: untouched');
        $this->assertStringContainsString('<img src="https://altro.it/media/' . $id . '/foto.jpg">', $html);
        $this->assertStringContainsString('<img src="https://sito.it/media/' . $id . '/foto.jpg?x=1">', $html, 'a query of someone else: untouched');
        $this->assertStringContainsString('url(\'https://sito.it/media/' . $id . '/foto.jpg?v=' . $v . '\')', $html, 'the quotes as written');
        $this->assertStringContainsString('var u = "/media/' . $id . '/foto.jpg";', $html, 'scripts are never touched');
        $this->assertStringContainsString('<!-- <img src="/media/' . $id . '/foto.jpg"> -->', $html);
    }

    public function testStyleBlocksAreVersioned(): void
    {
        $id = $this->photo(1700, 900);
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>x</p>', 'css' => '.h{background:url(/media/' . $id . '/foto.jpg?w=800)}', 'js' => '', 'lang' => 'it'], null);
        $this->assertStringContainsString('url(/media/' . $id . '/foto.jpg?w=800&v=' . $this->version($id) . ')', $this->get('/')->body(), 'raw CSS: no entities');
    }

    public function testVariantsAreServedAndKept(): void
    {
        $id = $this->photo(1700, 900);
        $v = $this->version($id);
        $r = $this->get('/media/' . $id . '/foto.jpg?w=700&v=' . $v);
        $this->assertSame(200, $r->status());
        $this->assertSame('private, max-age=31536000, immutable', $r->header('Cache-Control'));
        $path = (string)$r->filePath();
        $this->assertStringStartsWith($this->variantsDir($id) . '/', $path);
        $info = getimagesize($path);
        $this->assertNotFalse($info);
        $this->assertSame(800, $info[0], 'rounded up to a width of the list');
        $this->assertSame(424, $info[1]);
        $this->assertSame(MediaVariants::webp() ? 'image/webp' : 'image/jpeg', $r->header('Content-Type'));
        $this->assertLessThan((int)$this->row($id)['size'], filesize($path));
        $this->assertStringContainsString('foto-800.', (string)$r->header('Content-Disposition'));
        $etag = (string)$r->header('ETag');

        $again = $this->get('/media/' . $id . '/foto.jpg?w=800&v=' . $v);
        $this->assertSame($path, $again->filePath(), 'made once');
        $this->assertSame(304, $this->request('GET', '/media/' . $id . '/foto.jpg?w=800&v=' . $v, [], ['If-None-Match' => $etag])->status());

        $this->assertSame('public, no-cache', $this->get('/media/' . $id . '/foto.jpg?w=800')->header('Cache-Control'), 'without the version: checked again');
        $this->assertSame('public, no-cache', $this->get('/media/' . $id . '/foto.jpg?w=800&v=000000000000')->header('Cache-Control'), 'an old version: checked again');
        $original = $this->get('/media/' . $id . '/foto.jpg?w=5000&v=' . $v);
        $this->assertStringNotContainsString('/cache/media/', (string)$original->filePath(), 'larger than the original: the original');
        $this->assertSame('private, max-age=31536000, immutable', $original->header('Cache-Control'));
        $this->assertSame('private, max-age=31536000, immutable', $this->get('/media/' . $id . '/foto.jpg?v=' . $v)->header('Cache-Control'));
        $this->assertStringNotContainsString('/cache/media/', (string)$this->get('/media/' . $id . '/foto.jpg?w=abc')->filePath());
    }

    public function testPngCopiesKeepTheirWidthEvenWhenNotLighter(): void
    {
        $id = $this->photo(1700, 900, 'png');
        $r = $this->get('/media/' . $id . '/foto.png?w=640');
        $path = (string)$r->filePath();
        $this->assertStringStartsWith($this->variantsDir($id) . '/', $path);
        $this->assertSame(640, (getimagesize($path) ?: [0])[0]);
        if (str_ends_with($path, '.webp')) {
            $this->assertStringContainsString('VP8L', (string)file_get_contents($path, false, null, 0, 40), 'lossless WebP');
        }

        // A flat drawing: its PNG is already tiny, a copy may not be lighter, yet the width must match the srcset.
        $p = $this->tmp . '/flat.png';
        $im = imagecreatetruecolor(1700, 900);
        imagefill($im, 0, 0, (int)imagecolorallocate($im, 200, 30, 90));
        imagepng($im, $p, 9);
        $flat = $this->app->media()->store(['name' => 'piatto.png', 'type' => '', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)], null);
        $this->assertArrayHasKey('id', $flat);
        $copy = (string)$this->get('/media/' . $flat['id'] . '/piatto.png?w=800')->filePath();
        $this->assertStringStartsWith($this->variantsDir((int)$flat['id']) . '/', $copy);
        $this->assertSame(800, (getimagesize($copy) ?: [0])[0]);
    }

    public function testNoisyPngCopiesAreLighterAndHeavyOnesLeaveTheSrcset(): void
    {
        $p = $this->tmp . '/noisy.png';
        $im = imagecreatetruecolor(1700, 900);
        for ($y = 0; $y < 900; $y += 3) {
            for ($x = 0; $x < 1700; $x += 3) {
                imagefilledrectangle($im, $x, $y, $x + 2, $y + 2, (int)imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        imagepng($im, $p);
        $stored = $this->app->media()->store(['name' => 'rumore.png', 'type' => '', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)], null);
        $this->assertArrayHasKey('id', $stored);
        $id = (int)$stored['id'];
        $variants = $this->app->mediaVariants();
        foreach ([800, 1600] as $w) {
            $copy = (string)$this->get('/media/' . $id . '/rumore.png?w=' . $w)->filePath();
            $this->assertStringStartsWith($this->variantsDir($id) . '/', $copy);
            $this->assertSame($w, (getimagesize($copy) ?: [0])[0], 'the width the srcset says, even when heavy');
            $this->assertSame(filesize($copy) >= (int)$this->row($id)['size'], $variants->heavy($this->row($id), $w), "copy $w marked heavy exactly when it is");
        }
        $this->assertFalse($variants->heavy($this->row($id), 800), 'lossy WebP keeps a smaller copy lighter than a noisy PNG');
        $offered = $this->app->mediaMarkup()->apply('<img src="/media/' . $id . '/rumore.png">');
        $this->assertSame(!$variants->heavy($this->row($id), 1600), str_contains($offered, 'w=1600'));

        $photo = $this->photo(1700, 900);
        @mkdir($this->variantsDir($photo), 0750, true);
        touch($this->variantsDir($photo) . '/' . $this->version($photo) . '-1280.heavy');
        $this->assertTrue($this->app->mediaVariants()->heavy($this->row($photo), 1280));
        $out = $this->app->mediaMarkup()->apply('<img src="/media/' . $photo . '/foto.jpg">');
        $this->assertStringNotContainsString('w=1280', $out, 'a copy heavier than the original is not offered');
        $this->assertStringContainsString('w=1600', $out);
    }

    public function testBusyServerGivesTheOriginalWithoutLongCache(): void
    {
        $id = $this->photo(1700, 900);
        $dir = $this->tmp . '/storage/cache/media';
        @mkdir($dir, 0750, true);
        $lock = fopen($dir . '/.making', 'c');
        $this->assertNotFalse($lock);
        flock($lock, LOCK_EX);
        try {
            $t = microtime(true);
            $r = $this->get('/media/' . $id . '/foto.jpg?w=800&v=' . $this->version($id));
            $this->assertLessThan(0.5, microtime(true) - $t, 'a PHP process is not kept waiting');
            $this->assertSame(200, $r->status());
            $this->assertStringNotContainsString('/cache/media/', (string)$r->filePath());
            $this->assertSame('public, no-cache', $r->header('Cache-Control'), 'the original standing in must not be kept as the copy');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->assertStringContainsString('/cache/media/', (string)$this->get('/media/' . $id . '/foto.jpg?w=800')->filePath(), 'made the next time');
    }

    public function testPrivateFilesStayPrivate(): void
    {
        $id = $this->photo(1700, 900, 'jpg', 'private');
        $this->assertSame(404, $this->get('/media/' . $id . '/foto.jpg?w=800')->status());
        $this->assertDirectoryDoesNotExist($this->variantsDir($id));
        $this->loginAs($this->createUser(Roles::EDITOR, 'editor'));
        $r = $this->get('/media/' . $id . '/foto.jpg?w=800&v=' . $this->version($id));
        $this->assertSame('private, no-store', $r->header('Cache-Control'));
    }

    public function testVariantsGoWithTheirFile(): void
    {
        $deleted = $this->photo(1700, 900);
        $replaced = $this->photo(1700, 900);
        foreach ([$deleted, $replaced] as $id) {
            $this->get('/media/' . $id . '/foto.jpg?w=800');
            $this->assertDirectoryExists($this->variantsDir($id));
        }
        $this->app->media()->delete($deleted);
        $this->assertDirectoryDoesNotExist($this->variantsDir($deleted));

        $before = $this->version($replaced);
        $p = $this->tmp . '/new.png';
        imagepng(imagecreatetruecolor(1500, 800), $p);
        $this->assertSame(['ok' => true], $this->app->media()->replace($replaced, ['name' => 'nuova.png', 'type' => '', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)], null));
        $this->assertDirectoryDoesNotExist($this->variantsDir($replaced));
        $this->assertNotSame($before, $this->version($replaced), 'a new address for the browsers');
        $this->get('/media/' . $replaced . '/foto.jpg?w=800');
        $this->assertTrue($this->app->media()->restorePrevious($replaced));
        $this->assertDirectoryDoesNotExist($this->variantsDir($replaced));
        $this->assertSame($before, $this->version($replaced));
    }

    public function testQualityChangeClearsEveryVariant(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $id = $this->photo(1700, 900);
        $this->get('/media/' . $id . '/foto.jpg?w=800');
        $this->assertDirectoryExists($this->variantsDir($id));
        $this->loginAs($admin);
        $base = ['site_name' => 'Sito', 'home_slug' => 'home', 'smtp_port' => '587', 'smtp_encryption' => 'tls', 'media_max_dimension' => '2560'];
        $this->assertRedirectTo('/admin/settings', $this->post('/admin/settings', $base + ['media_quality' => (string)\Aktora\Media\MediaService::DEFAULT_QUALITY]));
        $this->assertDirectoryExists($this->variantsDir($id), 'same quality: kept');
        $this->assertRedirectTo('/admin/settings', $this->post('/admin/settings', $base + ['media_quality' => '70']));
        $this->assertSame('70', $this->app->settings()->get('media_quality'));
        $this->assertDirectoryDoesNotExist($this->variantsDir($id));
    }

    public function testMaintenanceRemovesWhatIsLeftOver(): void
    {
        $id = $this->photo(1700, 900);
        $this->get('/media/' . $id . '/foto.jpg?w=800');
        $dir = $this->tmp . '/storage/cache/media';
        @mkdir($dir . '/99999', 0750, true);
        touch($dir . '/99999/abc-800.webp');
        touch($this->variantsDir($id) . '/000000000000-800.webp');
        $current = glob($this->variantsDir($id) . '/' . $this->version($id) . '-800.*') ?: [];
        $this->assertCount(1, $current);

        $removed = $this->app->mediaVariants()->prune($this->app->mediaRepo()->versions());
        $this->assertSame(2, $removed);
        $this->assertDirectoryDoesNotExist($dir . '/99999');
        $this->assertFileDoesNotExist($this->variantsDir($id) . '/000000000000-800.webp');
        $this->assertFileExists($current[0]);
    }
}
