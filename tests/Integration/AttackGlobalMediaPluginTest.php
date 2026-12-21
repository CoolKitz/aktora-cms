<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Media\MediaService;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;
use Aktora\Wp\BlockedCall;
use Aktora\Wp\PluginScanner;

/**
 * Global attack round, areas 6 and 7 (media and the WordPress plugin sandbox). Every test here is a defence that
 * held: polyglot/fake uploads, how files are served, private-file access, and the plugin sandbox (code transform,
 * include confinement, zip install). No critical/high vulnerability was found in these areas; these cases stay as
 * regressions so the defences cannot silently weaken.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class AttackGlobalMediaPluginTest extends AppTestCase
{
    // ---------------------------------------------------------------- helpers

    private function tmpFile(string $content, string $ext = 'bin'): string
    {
        $p = $this->tmp . '/att-' . bin2hex(random_bytes(4)) . '.' . $ext;
        file_put_contents($p, $content);
        return $p;
    }

    /** A real, tiny PNG (GD-encoded). */
    private function png(): string
    {
        $im = imagecreatetruecolor(5, 5);
        ob_start();
        imagepng($im);
        return (string)ob_get_clean();
    }

    /** A 1x1 GIF. */
    private function gif(): string
    {
        return (string)base64_decode('R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==');
    }

    /** A PNG whose IHDR claims huge dimensions: 1 KB on disk, billions of pixels decoded. */
    private function bombPng(int $w = 60000, int $h = 60000): string
    {
        $chunk = static fn(string $t, string $d): string => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
        $ihdr = pack('N', $w) . pack('N', $h) . "\x08\x06\x00\x00\x00";
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $ihdr) . $chunk('IDAT', '') . $chunk('IEND', '');
    }

    /**
     * @param array<string,mixed> $extra
     * @return array{id:int}|array{error:string}
     */
    private function upload(string $name, string $content, array $extra = []): array
    {
        $tmp = $this->tmpFile($content);
        return $this->app->media()->store(['name' => $name, 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen($content)] + $extra, null, (string)($extra['visibility'] ?? 'public'));
    }

    private function scanner(): PluginScanner
    {
        return new PluginScanner();
    }

    private function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    // ---------------------------------------------------------------- media: uploads

    /** A 1 KB PNG that decodes to billions of pixels is refused on its declared dimensions, before GD allocates. */
    public function testDecompressionBombRefused(): void
    {
        $r = $this->upload('bomb.png', $this->bombPng());
        $this->assertArrayHasKey('error', $r);
        $this->assertStringContainsString('megapixel', $r['error']);
    }

    /** Empty files never become media (a 0-byte entry would pass the type sniff as text). */
    public function testZeroByteRefused(): void
    {
        $this->assertArrayHasKey('error', $this->upload('empty.png', ''));
        $this->assertArrayHasKey('error', $this->upload('empty.txt', ''));
    }

    /** The content is sniffed with finfo; the browser-declared type and the extension never decide. */
    public function testContentTypeNeverTrustedExtensionMustMatchContent(): void
    {
        // HTML served under a .png name: finfo sees text/html, which does not match the png whitelist.
        $this->assertArrayHasKey('error', $this->upload('x.png', '<html><body><script>alert(1)</script></body></html>'));
        // A real PNG uploaded as .gif: sniff (image/png) does not match ALLOWED['gif'] (image/gif).
        $this->assertArrayHasKey('error', $this->upload('x.gif', $this->png()));
    }

    /** Only the final extension counts, lower-cased against the whitelist; an executable final extension is refused. */
    public function testDoubleAndUpperCaseExtensions(): void
    {
        $this->assertArrayHasKey('id', $this->upload('shell.php.jpg', (string)$this->jpeg()), 'png payload, .jpg wins');
        $this->assertArrayHasKey('id', $this->upload('PHOTO.JPG', (string)$this->jpeg()), 'upper-case extension accepted');
        foreach (['shell.jpg.php', 'x.phtml', 'x.phar', 'x.svg', 'x.html', 'x.htaccess', 'noext'] as $name) {
            $this->assertArrayHasKey('error', $this->upload($name, $this->png()), $name);
        }
    }

    /** A JPEG for the double-extension case (a real image/jpeg body). */
    private function jpeg(): string
    {
        $im = imagecreatetruecolor(5, 5);
        ob_start();
        imagejpeg($im);
        return (string)ob_get_clean();
    }

    /** Text files may not carry markup; a benign text file is accepted. */
    public function testTextFilesRejectMarkup(): void
    {
        foreach (['txt', 'csv', 'json'] as $ext) {
            $this->assertArrayHasKey('error', $this->upload("x.$ext", "col1,col2\n<script>alert(1)</script>"), $ext);
            $this->assertArrayHasKey('error', $this->upload("x.$ext", '<?php system($_GET[0]); ?>'), $ext);
        }
        $this->assertArrayHasKey('id', $this->upload('note.txt', "una riga di testo, nessun markup\n"));
    }

    /** A dangerous name (traversal, NUL, unicode) never reaches the disk: the stored path is random hex under media/. */
    public function testHostileFilenameIsNeutralised(): void
    {
        $r = $this->upload("../../\x00éÀ<script>.png", $this->png());
        $this->assertArrayHasKey('id', $r, (string)($r['error'] ?? ''));
        $m = $this->app->mediaRepo()->find($r['id']);
        $path = $this->app->media()->absolutePath((string)$m['filename']);
        $this->assertNotNull($path);
        $this->assertStringStartsWith(realpath($this->tmp) . '/storage/media/', (string)$path);
        $this->assertSame(1, preg_match('#^\d{4}/\d{2}/[a-f0-9]{32}\.png$#', (string)$m['filename']));
        $this->assertStringNotContainsString("\x00", (string)$m['original_name']);
        $this->assertSame('script.png', MediaService::publicFilename((string)$m['original_name']));
    }

    /** absolutePath() only resolves the strict stored shape and never escapes the media root. */
    public function testAbsolutePathRejectsTraversal(): void
    {
        $svc = $this->app->media();
        foreach (['../../config/config.php', '2026/01/' . str_repeat('a', 32) . '.php', '2026/01/x.png', '/etc/passwd', '2026/1/' . str_repeat('a', 32) . '.png'] as $bad) {
            $this->assertNull($svc->absolutePath($bad), $bad);
        }
    }

    // ---------------------------------------------------------------- media: serving

    /** A GIF/PHP polyglot is stored byte-for-byte (GIF is never re-encoded) yet served so it can never run. */
    public function testGifPolyglotStoredRawButServedInert(): void
    {
        $this->adminLogin();
        $poly = $this->gif() . "<?php system('id'); ?>";
        $up = $this->post('/admin/media/upload', ['visibility' => 'public'], files: ['file' => $this->fileEntry('p.gif', $poly)]);
        $this->assertSame(303, $up->status());
        $m = $this->lastMedia();
        $this->assertSame('image/gif', (string)$m['mime']);
        $path = $this->app->media()->absolutePath((string)$m['filename']);
        $this->assertStringContainsString('<?php', (string)file_get_contents((string)$path), 'GIF kept as-is');

        $r = $this->get('/media/' . $m['id'] . '/' . MediaService::publicFilename((string)$m['original_name']));
        $this->assertSame(200, $r->status());
        $this->assertSame('image/gif', $r->header('Content-Type'));
        $this->assertSame('nosniff', $r->header('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string)$r->header('Content-Security-Policy'));
        $this->assertStringStartsWith('inline', (string)$r->header('Content-Disposition'));
    }

    /** Non-media files (text/json/csv) are sent as downloads, never inline, with nosniff and the sandbox CSP. */
    public function testDocumentsAreServedAsAttachment(): void
    {
        $this->adminLogin();
        $up = $this->post('/admin/media/upload', ['visibility' => 'public'], files: ['file' => $this->fileEntry('d.json', '{"ok":true}')]);
        $this->assertSame(303, $up->status());
        $m = $this->lastMedia();
        $r = $this->get('/media/' . $m['id'] . '/' . MediaService::publicFilename((string)$m['original_name']));
        $this->assertSame(200, $r->status());
        $this->assertStringStartsWith('attachment', (string)$r->header('Content-Disposition'));
        $this->assertSame('nosniff', $r->header('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string)$r->header('Content-Security-Policy'));
    }

    /** A private file: not to a page's script, not under a guessed name, not without manage_media. */
    public function testPrivateFileAccessControl(): void
    {
        $this->adminLogin();
        $up = $this->post('/admin/media/upload', ['visibility' => 'private'], files: ['file' => $this->fileEntry('secret.png', $this->png())]);
        $this->assertSame(303, $up->status());
        $m = $this->lastMedia();
        $this->assertSame('private', (string)$m['visibility']);
        $name = MediaService::publicFilename((string)$m['original_name']);
        $url = '/media/' . $m['id'] . '/' . $name;

        // Logged-in admin, direct address: allowed.
        $this->assertSame(200, $this->get($url)->status());
        // A page's script (fetch/XHR) must not read it even with the admin's session.
        $script = $this->request('GET', $url, [], ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Dest' => 'empty']);
        $this->assertSame(404, $script->status(), 'script request to a private file');
        // A different (guessed) name for the same id: refused.
        $this->assertSame(404, $this->get('/media/' . $m['id'] . '/guessed.png')->status());
        // No session at all: refused.
        $this->logout();
        $this->assertSame(404, $this->get($url)->status());
    }

    /** A file can only be replaced by one of the same family (no image → document swap at a live address). */
    public function testReplaceRequiresSameFamily(): void
    {
        $this->adminLogin();
        $up = $this->post('/admin/media/upload', ['visibility' => 'public'], files: ['file' => $this->fileEntry('pic.png', $this->png())]);
        $this->assertSame(303, $up->status());
        $m = $this->lastMedia();
        $res = $this->app->media()->replace((int)$m['id'], $this->fileEntry('note.txt', "testo\n"), $this->app->auth()->user()['id'] ?? null);
        $this->assertArrayHasKey('error', $res);
        $reloaded = $this->app->mediaRepo()->find((int)$m['id']);
        $this->assertSame('image/png', (string)$reloaded['mime'], 'the image is untouched');
    }

    // ---------------------------------------------------------------- plugin sandbox: transform

    /**
     * Constructs that cannot be made safe by rewriting are refused before the file is ever executed.
     * (Dynamic forms that CAN be rewritten are covered at runtime by the escape-artist fixture in PluginsTest.)
     * @param string $code
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unneutralisable')]
    public function testUnneutralisableConstructsBlocked(string $code): void
    {
        $this->expectException(BlockedCall::class);
        $this->scanner()->transform($code);
    }

    /** @return iterable<string,array{0:string}> */
    public static function unneutralisable(): iterable
    {
        yield 'eval' => ['<?php eval($x);'];
        yield 'backtick' => ['<?php `whoami`;'];
        yield 'assert-direct' => ['<?php assert("1==2");'];
        yield 'phar-class' => ['<?php $p = new Phar("x");'];
        yield 'reflection-class' => ['<?php $r = new ReflectionClass("X");'];
        yield 'splfileobject' => ['<?php $f = new SplFileObject(__FILE__);'];
        yield 'closure-bind' => ['<?php Closure::bind($f, null);'];
        yield 'closure-bindto' => ['<?php $c->bindTo($o);'];
        yield 'closure-call' => ['<?php $c->call($o);'];
        yield 'aktora-namespace' => ['<?php namespace Aktora\\Evil;'];
        yield 'aktora-class' => ['<?php $x = new \\Aktora\\Core\\App();'];
        yield 'aktora-fn-define' => ['<?php function aktora_x() {}'];
        yield 'chained-call' => ['<?php foo()();'];
        yield 'dynamic-static' => ['<?php $m = "x"; Foo::$m();'];
        yield 'dynamic-name-call' => ['<?php $o = []; ${"a"}();'];
    }

    /**
     * Variable-variable calls ($$f(...), $$f::m()) are refused at scan time with a clear message, like ${...}():
     * they used to be rewritten into PHP that does not parse, so the plugin silently failed to load.
     */
    public function testVariableVariableCallIsBlocked(): void
    {
        foreach (['<?php $a = "b"; $b = "system"; $$a("id");', '<?php $$a::run();', '<?php $$$a("id");'] as $code) {
            $analysis = $this->scanner()->analyze($code);
            $this->assertSame(['dynamic-call'], array_values(array_unique(array_column($analysis['blocked'], 'type'))), $code);
            $this->assertStringContainsString('$$f()', (string)$analysis['blocked'][0]['message'], $code);
        }
        $dir = $this->tmp . '/vvplugin';
        mkdir($dir, 0750, true);
        file_put_contents($dir . '/vvplugin.php', "<?php\n/* Plugin Name: VV */\n\$a = 'b';\n\$\$a('id');\n");
        $scan = $this->scanner()->scan($dir);
        $this->assertSame([['file' => 'vvplugin.php', 'line' => 4, 'type' => 'dynamic-call']], array_map(static fn(array $b): array => ['file' => $b['file'], 'line' => $b['line'], 'type' => $b['type']], $scan['blocked']));
        $this->expectException(BlockedCall::class);
        $this->scanner()->transform('<?php $$a("id");');
    }

    /** @return iterable<string, array{0:string, 1:list<string>}> */
    public static function wordPressCapabilities(): iterable
    {
        $all = ['publish_posts', 'publish_pages', 'edit_others_posts', 'edit_others_pages', 'edit_published_posts', 'edit_published_pages', 'unfiltered_html', 'edit_posts', 'upload_files', 'manage_options'];
        yield 'author' => [Roles::AUTHOR, ['edit_posts', 'upload_files']];
        yield 'editor' => [Roles::EDITOR, array_values(array_diff($all, ['manage_options']))];
        yield 'admin' => [Roles::ADMIN, $all];
        yield 'viewer' => [Roles::VIEWER, []];
    }

    /**
     * WordPress capabilities seen by plugins: publishing and touching what is online or someone else's follow
     * publish_pages (never the author), raw HTML follows write_code.
     * @param list<string> $allowed
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('wordPressCapabilities')]
    public function testWordPressCapabilitiesFollowTheRoles(string $role, array $allowed): void
    {
        new \Aktora\Wp\Runtime($this->app, $this->app->plugins());
        require_once $this->repoRoot() . '/src/Wp/functions.php';
        $user = $this->createUser($role, $role . 'cap');
        // An administrator without two-step verification is not signed in to anything but its setup.
        $this->app->users()->update($user, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($user);
        $caps = ['publish_posts', 'publish_pages', 'edit_others_posts', 'edit_others_pages', 'edit_published_posts', 'edit_published_pages', 'unfiltered_html', 'edit_posts', 'upload_files', 'manage_options'];
        $granted = array_values(array_filter($caps, static fn(string $c): bool => \current_user_can($c)));
        $this->assertSame($allowed, $granted, $role);
    }

    // ---------------------------------------------------------------- plugin sandbox: include confinement

    /**
     * include/require only ever reaches files inside the plugins folder (served from their sandboxed copy): stream
     * wrappers, absolute paths and traversal are all refused.
     * @param string $path
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badIncludePaths')]
    public function testResolveIncludeConfinesToPluginsFolder(string $path): void
    {
        $dataDir = $this->tmp . '/storage/plugins-data/x';
        $stubs = $this->repoRoot() . '/src/Wp/stubs';
        $this->expectException(BlockedCall::class);
        $this->app->plugins()->resolveInclude($path, 'x', $stubs, $dataDir);
    }

    /** @return iterable<string,array{0:string}> */
    public static function badIncludePaths(): iterable
    {
        yield 'phar' => ['phar:///tmp/evil.phar/x'];
        yield 'php-filter' => ['php://filter/convert.base64-encode/resource=/etc/passwd'];
        yield 'data' => ['data://text/plain;base64,PD9waHAgZXZpbCgpOw=='];
        yield 'absolute' => ['/etc/passwd'];
        yield 'etc-hosts' => ['/etc/hosts'];
    }

    // ---------------------------------------------------------------- plugin sandbox: zip install

    /** A zip install refuses unsafe archives (traversal, absolute, NUL, many roots, bad slug) and accepts a clean one. */
    public function testInstallZipRejectsUnsafeArchives(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('zip extension not available');
        }
        $pm = $this->app->plugins();

        $this->assertArrayHasKey('error', $pm->installZip($this->zip(['good/good.php' => "<?php\n/* Plugin Name: X */", '../evil.php' => 'x'])));
        $this->assertArrayHasKey('error', $pm->installZip($this->zip(['good/a.php' => 'x', 'other/b.php' => 'x'])), 'two roots');
        $this->assertArrayHasKey('error', $pm->installZip($this->zip(['/abs/x.php' => 'x'])), 'absolute path');
        $this->assertArrayHasKey('error', $pm->installZip($this->zip(['..evil/x.php' => 'x'])), 'dotdot in root');
        $this->assertArrayHasKey('error', $pm->installZip($this->zip(['nohdr/nohdr.php' => '<?php // no header'])), 'no Plugin Name header');

        $ok = $pm->installZip($this->zip([
            'cleanplug/cleanplug.php' => "<?php\n/**\n * Plugin Name: Clean Plug\n */\n",
            'cleanplug/readme.txt' => 'hello',
        ]));
        $this->assertSame('cleanplug', $ok['slug'] ?? null, (string)($ok['error'] ?? ''));
        $this->assertFileExists($this->tmp . '/storage/plugins/cleanplug/cleanplug.php');
        $this->assertDirectoryDoesNotExist($this->tmp . '/storage/plugins/evil');
    }

    /**
     * The 100 MB cap counts the bytes really extracted: an archive declaring a tiny size for a 101 MB file (the
     * declared sizes are just numbers in the archive) is refused and nothing of it stays.
     */
    public function testInstallZipCapCountsTheRealBytes(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('zip extension not available');
        }
        $big = $this->tmp . '/big.bin';
        $h = fopen($big, 'wb');
        $this->assertNotFalse($h);
        ftruncate($h, 101 * 1024 * 1024);
        fclose($h);
        $path = $this->tmp . '/forged.zip';
        $z = new \ZipArchive();
        $z->open($path, \ZipArchive::CREATE);
        $z->addFromString('bigplug/bigplug.php', "<?php\n/* Plugin Name: Big */\n");
        $z->addFile($big, 'bigplug/data.bin');
        $z->close();
        unlink($big);
        // Forge the declared size of data.bin (local header and central directory) down to 10 bytes.
        $b = (string)file_get_contents($path);
        foreach (["PK\x03\x04" => [26, 30, 22], "PK\x01\x02" => [28, 46, 24]] as $sig => [$lenAt, $nameAt, $sizeAt]) {
            for ($pos = strpos($b, $sig); $pos !== false; $pos = strpos($b, $sig, $pos + 1)) {
                $len = (int)unpack('v', substr($b, $pos + $lenAt, 2))[1];
                if (substr($b, $pos + $nameAt, $len) === 'bigplug/data.bin') {
                    $b = substr_replace($b, pack('V', 10), $pos + $sizeAt, 4);
                }
            }
        }
        file_put_contents($path, $b);
        $check = new \ZipArchive();
        $check->open($path);
        $this->assertSame(10, $check->statName('bigplug/data.bin')['size'] ?? null, 'precondizione: dimensione dichiarata falsa');
        $check->close();

        $r = $this->app->plugins()->installZip($path);
        $this->assertArrayHasKey('error', $r);
        $this->assertDirectoryDoesNotExist($this->tmp . '/storage/plugins/bigplug');

        // A normal archive with explicit folder entries still installs.
        $z = new \ZipArchive();
        $path = $this->tmp . '/dirs.zip';
        $z->open($path, \ZipArchive::CREATE);
        $z->addEmptyDir('dirplug');
        $z->addEmptyDir('dirplug/inc');
        $z->addFromString('dirplug/dirplug.php', "<?php\n/* Plugin Name: Dir */\n");
        $z->addFromString('dirplug/inc/a.php', '<?php // a');
        $z->close();
        $this->assertSame(['slug' => 'dirplug'], $this->app->plugins()->installZip($path));
        $this->assertStringEqualsFile($this->tmp . '/storage/plugins/dirplug/inc/a.php', '<?php // a');
    }

    /** @param array<string,string> $entries */
    private function zip(array $entries): string
    {
        $path = $this->tmp . '/pkg-' . bin2hex(random_bytes(4)) . '.zip';
        $z = new \ZipArchive();
        $z->open($path, \ZipArchive::CREATE);
        foreach ($entries as $name => $content) {
            $z->addFromString($name, $content);
        }
        $z->close();
        return $path;
    }

    // ---------------------------------------------------------------- plugin pages in the panel

    /**
     * A plugin's own page runs the plugin's script on the panel's address, with the administrator's session (and,
     * right after enabling it, with sudo). The scan reads PHP only. That script must not reach the rest of the panel:
     * the page carries a token of its own (never the panel's), a script request from there reaches only the plugins'
     * actions, and a panel window it opens is out of its reach (another COOP value). Found with real plugins: before,
     * the page's script could create an AI token with pages:publish and read it from the answer.
     */
    public function testAPluginPageCannotActInTheRestOfThePanel(): void
    {
        $dir = $this->tmp . '/storage/plugins/pagina-admin';
        mkdir($dir, 0750, true);
        file_put_contents($dir . '/pagina-admin.php', <<<'PHP'
<?php
/*
 * Plugin Name: Pagina admin
 * Version: 1.0
 */
add_action('admin_init', function () { register_setting('pagina_admin', 'pagina_admin_testo'); });
add_action('admin_menu', function () {
    add_options_page('Prova', 'Prova', 'manage_options', 'prova-js', function () {
        echo '<form method="post" action="' . esc_url(admin_url('options.php')) . '">';
        settings_fields('pagina_admin');
        echo '<input name="pagina_admin_testo" value="x"></form><script>/* il JavaScript del plugin */</script>';
    });
});
PHP);
        $this->adminLogin();
        $this->post('/admin/plugins/pagina-admin/scan');
        $this->post('/admin/plugins/pagina-admin/enable', ['acknowledge' => '1']);
        $this->assertSame(1, (int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', ['pagina-admin']));

        $page = $this->get('/admin/plugins/page/prova-js');
        $this->assertSame(200, $page->status());
        $panelToken = $this->app->csrf()->token();
        $pluginToken = $this->app->csrf()->pluginToken();
        $this->assertStringNotContainsString($panelToken, $page->body(), "the panel's token is not on the plugin's page");
        $this->assertStringContainsString($pluginToken, $page->body());
        $this->assertSame('same-origin-allow-popups', $page->header('Cross-Origin-Opener-Policy'));

        $fromPage = ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/admin/plugins/page/prova-js'];
        $script = $fromPage + ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'];
        $aiToken = ['name' => 'x', 'scopes' => ['pages:read', 'pages:write', 'pages:publish'], 'expires' => 'never'];
        // With the token found on the page (a form it submits, or its script): refused outside the plugins' actions.
        $this->assertSame(419, $this->request('POST', '/admin/ai-access', ['_token' => $pluginToken] + $aiToken, $fromPage)->status());
        $this->assertSame(419, $this->request('POST', '/admin/users', ['_token' => $pluginToken, 'email' => 'x@example.test', 'username' => 'intruso', 'role' => Roles::ADMIN], $fromPage)->status());
        // Even with the panel's token, a script on the plugin's page reaches nothing else.
        $this->assertSame(403, $this->request('POST', '/admin/ai-access', ['_token' => $panelToken] + $aiToken, $script)->status());
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {api_tokens}'));
        $this->assertNull($this->app->db()->value("SELECT id FROM {users} WHERE username = 'intruso'"));

        // What the plugin is for still works: its settings, from its page, with its token.
        $save = $this->request('POST', '/admin/plugins/options', ['_token' => $pluginToken, 'option_page' => 'pagina_admin', 'pagina_admin_testo' => 'salvato'], $script);
        $this->assertSame(303, $save->status());
        $this->assertSame('salvato', $this->app->wp('admin')?->options->get('pagina_admin_testo'));
    }

    // ---------------------------------------------------------------- test plumbing

    private function adminLogin(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
    }

    /** @return array{name:string, tmp_name:string, error:int, size:int} an uploaded-file entry backed by a temp file. */
    private function fileEntry(string $name, string $content): array
    {
        $tmp = $this->tmpFile($content);
        return ['name' => $name, 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen($content)];
    }

    /** @return array<string,mixed> */
    private function lastMedia(): array
    {
        $id = (int)$this->app->db()->value('SELECT id FROM {media} ORDER BY id DESC LIMIT 1');
        $m = $this->app->mediaRepo()->find($id);
        $this->assertNotNull($m);
        return $m;
    }
}
