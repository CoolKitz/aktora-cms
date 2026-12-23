<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Backup\ArchiveReader;
use Aktora\Backup\ArchiveWriter;
use Aktora\Backup\BackupException;
use Aktora\Backup\RecordParser;
use Aktora\Core\App;
use Aktora\Core\DomainChange;
use Aktora\Core\Request;
use Aktora\Security\Crypto;
use Aktora\Tests\AppTestCase;
use Aktora\Update\Manifest;
use Aktora\Update\Package;
use Aktora\Update\UpdateException;
use Aktora\Update\Updater;
use Aktora\Users\Roles;

/**
 * Global attack round, area "system" (0.60.0): backups and restore, updates (lists, packages, rescue script, Hub
 * commands), the web cron, the installer once installed, and the change of domain. Every case here is a defence
 * that held: kept as regression tests.
 */
final class AttackGlobalSystemTest extends AppTestCase
{
    use UpdateFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUpdate();
    }

    // ---- backups: hand-made archives --------------------------------------------------------------------------

    /**
     * A hand-made archive sealed with this site's key (as the panel makes them) whose decompressed record stream is
     * exactly $stream (lengths not recomputed), followed by $padMb MB of "x" (compressed as they are generated, so a
     * "bomb" never sits in memory here). Since 0.61 a restore refuses plain archives.
     */
    private function sealedArchive(string $stream, string $name, int $padMb = 0): string
    {
        $dir = $this->app->backups()->dir();
        $ctx = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        $this->assertNotFalse($ctx);
        $comp = (string)deflate_add($ctx, $stream, ZLIB_NO_FLUSH);
        $mb = str_repeat('x', 1048576);
        for ($i = 0; $i < $padMb; $i++) {
            $comp .= (string)deflate_add($ctx, $mb, ZLIB_NO_FLUSH);
        }
        $comp .= (string)deflate_add($ctx, '', ZLIB_FINISH);
        $raw = (string)base64_decode((string)$this->app->config()['app_key'], true);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push(ArchiveWriter::deriveFromKey($raw));
        $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($state, $comp, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $file = $dir . '/' . $name . '.aktorabak';
        file_put_contents($file, ArchiveWriter::MAGIC . chr(ArchiveWriter::MODE_KEY) . $header . pack('N', strlen($sealed)) . $sealed);
        return basename($file);
    }

    /** The same stream as a plain (unsealed) archive: no Aktora site makes these. */
    private function plainArchive(string $stream, string $name): string
    {
        $dir = $this->app->backups()->dir();
        $comp = (string)gzcompress($stream, 6, ZLIB_ENCODING_DEFLATE);
        $file = $dir . '/' . $name . '.aktorabak';
        file_put_contents($file, ArchiveWriter::MAGIC . chr(ArchiveWriter::MODE_PLAIN) . pack('N', strlen($comp)) . $comp . pack('N', 0));
        return basename($file);
    }

    private static function rec(array $head, string $data = ''): string
    {
        return json_encode($head + ['s' => strlen($data)], JSON_UNESCAPED_SLASHES) . "\n" . $data;
    }

    private function manifest(array $tables = [], array $migrations = []): string
    {
        return self::rec(['t' => 'manifest'], (string)json_encode(['format' => 1, 'table_names' => 'unprefixed', 'tables' => $tables, 'migrations' => $migrations]));
    }

    private function pageHtml(): ?string
    {
        return $this->app->pages()->findBySlug('casa')['html'] ?? null;
    }

    public function testMalformedRecordsAreRefusedWithoutTouchingTheSite(): void
    {
        $this->app->pages()->create(['slug' => 'casa', 'title' => 'Casa', 'status' => 'published', 'html' => '<p>intatta</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $m = $this->manifest(['pages']);
        $end = self::rec(['t' => 'end']);
        $cases = [
            'header not json' => $m . "{not json\n" . $end,
            'negative length' => $m . '{"t":"table","n":"pages","s":-5}' . "\n" . $end,
            'length as text' => $m . '{"t":"table","n":"pages","s":"10"}' . "\n[]" . $end,
            'length longer than the data' => $m . '{"t":"table","n":"pages","s":999999}' . "\n[]" . $end,
            'length shorter than the data' => $m . '{"t":"table","n":"pages","s":1}' . "\n[{\"id\":1}]" . $end,
            'record before the manifest' => self::rec(['t' => 'table', 'n' => 'pages'], '[]') . $m . $end,
            'two manifests' => $m . $m . $end,
            'manifest of another format' => self::rec(['t' => 'manifest'], '{"format":2}') . $end,
            'unknown record type' => $m . self::rec(['t' => 'exec'], 'rm -rf /') . $end,
            'end record with data' => $m . self::rec(['t' => 'end'], 'x'),
            'data after the end' => $m . $end . self::rec(['t' => 'table', 'n' => 'pages'], '[]'),
            'no end record' => $m . self::rec(['t' => 'table', 'n' => 'pages'], '[]'),
            'endless header' => $m . str_repeat('a', 10000),
            'table name with SQL' => self::rec(['t' => 'manifest'], (string)json_encode(['format' => 1, 'tables' => ['pages; DROP TABLE users'], 'migrations' => []]))
                . self::rec(['t' => 'table', 'n' => 'pages; DROP TABLE users'], '[]') . $end,
            'table name with a dot' => $m . self::rec(['t' => 'table', 'n' => '../pages'], '[]') . $end,
            'table chunk over 64 MB' => $m . '{"t":"table","n":"pages","s":70000000}' . "\n" . $end,
            'rows that are not a list' => $m . self::rec(['t' => 'table', 'n' => 'pages'], '"x"') . $end,
            'manifest over 1 MB' => '{"t":"manifest","s":2000000}' . "\n" . str_repeat(' ', 10) . $end,
        ];
        foreach ($cases as $why => $stream) {
            $name = $this->sealedArchive($stream, 'mal-' . md5($why));
            try {
                $this->app->backups()->restore($name, null);
                $this->fail("accepted: $why");
            } catch (BackupException) {
                $this->addToAssertionCount(1);
            }
            $this->assertSame('<p>intatta</p>', $this->pageHtml(), $why);
            $this->assertSame([], glob($this->tmp . '/storage/.restore-*') ?: [], "staging left behind: $why");
        }
        $this->assertNotNull($this->app->db()->fetch('SELECT id FROM {users} LIMIT 1') ?? true, 'users table still there');
    }

    public function testInventedTablesAndColumnsNeverReachTheDatabase(): void
    {
        $this->app->pages()->create(['slug' => 'casa', 'title' => 'Casa', 'status' => 'published', 'html' => '<p>vecchia</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $row = $this->app->db()->fetch("SELECT * FROM {pages} WHERE slug = 'casa'");
        $this->assertIsArray($row);
        $row['html'] = '<p>dal backup</p>';
        $row['is_admin'] = 1;
        $row['title" = 1; DROP TABLE {users}; --'] = 'x';
        $row['id) VALUES (1); DROP TABLE users; --'] = 'x';
        $migrations = array_column($this->app->db()->fetchAll('SELECT name FROM {migrations}'), 'name');
        $stream = $this->manifest(['pages', 'evil', 'sqlite_master', 'rate_limits'], $migrations)
            . self::rec(['t' => 'table', 'n' => 'pages'], (string)json_encode([$row, 'not a row', [['nested']]]))
            . self::rec(['t' => 'table', 'n' => 'evil'], '[{"a":1}]')
            . self::rec(['t' => 'table', 'n' => 'rate_limits'], '[{"bucket":"x"}]')
            . self::rec(['t' => 'end']);
        $this->app->backups()->restore($this->sealedArchive($stream, 'invented'), null);
        $this->assertSame('<p>dal backup</p>', $this->pageHtml());
        $db = $this->app->db();
        $tables = array_map('strtolower', $db->allTables());
        $this->assertNotContains('evil', $tables);
        $this->assertNotContains($db->table('evil'), $tables);
        $this->assertContains($db->table('users'), $tables, 'no column name reached the SQL');
        $this->assertNotContains('is_admin', array_map('strtolower', array_keys((array)$db->fetch("SELECT * FROM {pages} WHERE slug = 'casa'"))));
    }

    public function testUnsafeFilePathsAndSymlinks(): void
    {
        $bad = ['media/../config/config.php', '/etc/passwd', 'media', 'media/', 'media//x', 'media/./x', '../media/x', 'media/a\\..\\..\\x',
            'config/config.php', 'storage/install.key', 'plugins/../../public/x.php', "media/x\0.php", 'media/x y', 'Media/x', 'media/%2e%2e/x',
            'plugins-data/../plugins/x.php', str_repeat('media/' . str_repeat('a', 200), 6)];
        foreach ($bad as $p) {
            $this->assertFalse(RecordParser::isSafePath($p), $p);
        }
        $this->assertTrue(RecordParser::isSafePath('media/2026/11/a.png'));
        // A symbolic link in the media folder pointing at the configuration is never saved into a backup.
        file_put_contents($this->tmp . '/config/config.php', '<?php return ["segreto" => "SEGRETO-DI-CONFIG"];');
        symlink($this->tmp . '/config/config.php', $this->tmp . '/storage/media/link.png');
        symlink($this->tmp . '/config', $this->tmp . '/storage/media/dir');
        $path = $this->app->backups()->create('Password-Lunga-Del-Test');
        $out = $this->tmp . '/estratto';
        mkdir($out);
        ArchiveReader::extract($path, $out, 'Password-Lunga-Del-Test', null);
        $this->assertFileDoesNotExist($out . '/files/media/link.png');
        $this->assertDirectoryDoesNotExist($out . '/files/media/dir');
        $found = shell_exec('grep -rl SEGRETO-DI-CONFIG ' . escapeshellarg($out));
        $this->assertSame('', trim((string)$found));
    }

    public function testEncryptionDowngradesWrongKeysAndTruncation(): void
    {
        $this->app->pages()->create(['slug' => 'casa', 'title' => 'Casa', 'status' => 'published', 'html' => '<p>intatta</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $dir = $this->app->backups()->dir();
        $portable = (string)file_get_contents($this->app->backups()->create('Password-Lunga-Del-Test'));
        $local = (string)file_get_contents($this->app->backups()->create());
        $magic = strlen(ArchiveWriter::MAGIC);
        $other = $this->makeApp(['app_key' => Crypto::generateKey()] + $this->app->config());
        $foreign = (string)file_get_contents($other->backups()->create());
        $salt = SODIUM_CRYPTO_PWHASH_SALTBYTES;
        $cases = [
            'password archive read as plain' => [substr_replace($portable, chr(0), $magic, 1), 'Password-Lunga-Del-Test'],
            'password archive read as local' => [substr_replace($portable, chr(2), $magic, 1), null],
            'local archive read as plain' => [substr_replace($local, chr(0), $magic, 1), null],
            'unknown mode' => [substr_replace($local, chr(7), $magic, 1), null],
            'wrong password' => [$portable, 'Password-Sbagliata-123'],
            'no password' => [$portable, null],
            'local archive of another site' => [$foreign, null],
            'truncated in the middle' => [substr($local, 0, (int)(strlen($local) / 2)), null],
            'last bytes cut' => [substr($local, 0, -3), null],
            'final chunk dropped' => [substr($portable, 0, -20), 'Password-Lunga-Del-Test'],
            'one byte flipped' => [substr_replace($local, chr(ord($local[strlen($local) - 5]) ^ 1), -5, 1), null],
            // Attacker-chosen KDF cost: a huge memory limit must not be honoured (DoS on restore).
            'huge Argon2 memory' => [substr_replace($portable, pack('J', 1 << 40), $magic + 1 + $salt + 8, 8), 'Password-Lunga-Del-Test'],
            'huge Argon2 ops' => [substr_replace($portable, pack('J', 1000), $magic + 1 + $salt, 8), 'Password-Lunga-Del-Test'],
        ];
        foreach ($cases as $why => [$bytes, $password]) {
            $name = 'enc-' . md5($why) . '.aktorabak';
            file_put_contents($dir . '/' . $name, $bytes);
            $t = microtime(true);
            try {
                $this->app->backups()->restore($name, $password);
                $this->fail("accepted: $why");
            } catch (BackupException) {
                $this->addToAssertionCount(1);
            }
            $this->assertLessThan(10, microtime(true) - $t, $why);
            $this->assertSame('<p>intatta</p>', $this->pageHtml(), $why);
        }
    }

    public function testBackupOfANewerVersionIsRefused(): void
    {
        $this->app->pages()->create(['slug' => 'casa', 'title' => 'Casa', 'status' => 'published', 'html' => '<p>intatta</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $migrations = array_column($this->app->db()->fetchAll('SELECT name FROM {migrations}'), 'name');
        $stream = $this->manifest(['pages'], array_merge($migrations, ['999_dal_futuro'])) . self::rec(['t' => 'table', 'n' => 'pages'], '[]') . self::rec(['t' => 'end']);
        try {
            $this->app->backups()->restore($this->sealedArchive($stream, 'futuro'), null);
            $this->fail('a backup of a newer version was restored');
        } catch (BackupException $e) {
            $this->assertStringContainsString('più recente', $e->getMessage());
        }
        $this->assertSame('<p>intatta</p>', $this->pageHtml());
    }

    /**
     * FIXED (informative): the panel never makes plain archives (local key or password), yet a restore accepted them,
     * which made the authentication of local backups pointless against whoever can write into storage/backups.
     * The installer already required a password archive; the update rollback uses the local-key one.
     */
    public function testPlainArchivesAreNotRestored(): void
    {
        $this->app->pages()->create(['slug' => 'casa', 'title' => 'Casa', 'status' => 'published', 'html' => '<p>vecchia</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $row = $this->app->db()->fetch("SELECT * FROM {pages} WHERE slug = 'casa'");
        $this->assertIsArray($row);
        $row['html'] = '<p>dal backup in chiaro</p>';
        $migrations = array_column($this->app->db()->fetchAll('SELECT name FROM {migrations}'), 'name');
        $stream = $this->manifest(['pages'], $migrations) . self::rec(['t' => 'table', 'n' => 'pages'], (string)json_encode([$row])) . self::rec(['t' => 'end']);
        try {
            $this->app->backups()->restore($this->plainArchive($stream, 'in-chiaro'), null);
            $this->fail('a plain archive was restored');
        } catch (BackupException $e) {
            $this->assertStringContainsString('non è cifrato', $e->getMessage());
        }
        $this->assertSame('<p>vecchia</p>', $this->pageHtml());
        // The same content sealed with the site key goes in: only the plain form is refused.
        $this->app->backups()->restore($this->sealedArchive($stream, 'sigillato'), null);
        $this->assertSame('<p>dal backup in chiaro</p>', $this->pageHtml());
    }

    /**
     * FIXED (low): one compressed chunk (under the 1 MB limit) was inflated in a single call, so a "bomb" expanding
     * to hundreds of MB exhausted the memory (fatal error, staging folder left on disk). Now the chunk is inflated
     * a slice at a time and the parser sees a few MB at most: the malformed stream is refused with little memory.
     */
    public function testDecompressionBombIsRefusedWithLittleMemory(): void
    {
        $name = $this->sealedArchive($this->manifest(), 'bomba', 48);
        $this->assertLessThan(1048576, filesize($this->app->backups()->dir() . '/' . $name));
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        try {
            $this->app->backups()->restore($name, null);
            $this->fail('bomb accepted');
        } catch (BackupException $e) {
            $this->assertStringContainsString('intestazione', $e->getMessage());
        }
        $grown = (memory_get_peak_usage() - $before) / 1048576;
        fwrite(STDERR, sprintf("\n[backup bomb] 48 MB stream: peak +%.1f MB\n", $grown));
        $this->assertLessThan(24, $grown);
        $this->assertSame([], glob($this->tmp . '/storage/.restore-*') ?: []);
    }

    /** FIXED (low): staging folders left by a restore that died half-way are removed by the next restore (old ones only). */
    public function testStagingLeftByAKilledRestoreIsSwept(): void
    {
        $old = $this->tmp . '/storage/.restore-abandoned';
        $fresh = $this->tmp . '/storage/.restore-running';
        mkdir($old . '/files/media', 0700, true);
        file_put_contents($old . '/files/media/a.png', 'x');
        mkdir($fresh, 0700, true);
        touch($old, time() - 7200);
        $migrations = array_column($this->app->db()->fetchAll('SELECT name FROM {migrations}'), 'name');
        $this->app->backups()->restore($this->sealedArchive($this->manifest([], $migrations) . self::rec(['t' => 'end']), 'vuoto'), null);
        $this->assertDirectoryDoesNotExist($old);
        $this->assertDirectoryExists($fresh, 'a restore running in another request keeps its folder');
    }

    public function testBackupNamesFromTheAddressStayInTheFolder(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->loginAs($admin);
        foreach (['..%2Fconfig%2Fconfig.php', '..', '.aktorabak', '.htaccess', 'x.aktorabak%00.php'] as $name) {
            $r = $this->get('/admin/backups/' . $name . '/download');
            $this->assertNotSame(200, $r->status(), $name);
        }
        $this->assertNull($this->app->backups()->path('../../config/config.php'));
        $this->assertNull($this->app->backups()->path('.hidden.aktorabak'));
        // Without sudo nothing is downloaded or restored; editors never get there.
        $this->loginAs($admin, false);
        $name = basename($this->app->backups()->create());
        $this->assertNotSame(200, $this->get('/admin/backups/' . $name . '/download')->status());
        $this->logout();
        $this->loginAs($this->createUser(Roles::EDITOR, 'redattore'));
        $this->assertSame(403, $this->get('/admin/backups/' . $name . '/download')->status());
        $this->assertSame(403, $this->post('/admin/backups/' . $name . '/restore', ['confirm' => 'RIPRISTINA'])->status());
    }

    // ---- updates ------------------------------------------------------------------------------------------------

    /**
     * FIXED (low): the nudge of an automatic update (a request of the site to its own home) followed any redirect,
     * so a redirect rule on "/" could aim it at another host, and from there at the internal network (blind GET).
     * Now a redirect is followed only on the same site (same host or its www twin, same port). A local server on
     * 127.0.0.1:9520 plays the home: "localhost" and "127.0.0.1" are two different hosts for the check.
     */
    public function testNudgeFollowsRedirectsOnlyOnTheSameSite(): void
    {
        $www = $this->tmp . '/nudge-www';
        mkdir($www);
        $log = $www . '/hits.log';
        file_put_contents($www . '/router.php', '<?php
            $path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
            file_put_contents(' . var_export($log, true) . ', $path . "\n", FILE_APPEND);
            $to = (string)@file_get_contents(' . var_export($www . '/to.txt', true) . ');
            if ($path === "/" && $to !== "") { header("Location: " . $to, true, 302); exit; }
            echo "ok";');
        $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:9520', $www . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $www);
        $this->assertIsResource($proc);
        try {
            for ($i = 0; $i < 100 && ($s = @fsockopen('127.0.0.1', 9520, $errno, $errstr, 0.1)) === false; $i++) {
                usleep(50000);
            }
            $this->assertNotFalse($s ?? false, 'local server did not start');
            fclose($s);
            $run = function (string $siteUrl, string $to) use ($www, $log): array {
                file_put_contents($www . '/to.txt', $to);
                @unlink($log);
                $this->app->settings()->set('site_url', $siteUrl);
                $this->app->autoUpdater()->nudge();
                return array_values(array_filter(explode("\n", (string)@file_get_contents($log))));
            };
            // Another host (here the same server under another name): not followed.
            $this->assertSame(['/'], $run('http://127.0.0.1:9520', 'http://localhost:9520/interno'));
            // Another port of the same host: not followed.
            $this->assertSame(['/'], $run('http://127.0.0.1:9520', 'http://127.0.0.1:9521/interno'));
            // Credentials or a backslash in the target: not followed.
            $this->assertSame(['/'], $run('http://127.0.0.1:9520', 'http://x@127.0.0.1:9520/interno'));
            // The same site: followed.
            $this->assertSame(['/', '/seguito'], $run('http://127.0.0.1:9520', 'http://127.0.0.1:9520/seguito'));
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    public function testNoDowngradeByListCommandOrAutomaticUpdate(): void
    {
        $this->running = '1.5.0';
        $this->server['/v1/manifest?channel=stable'] = $this->signedList([
            ['version' => '1.4.9', 'sha256' => str_repeat('a', 64), 'size' => 10, 'listed' => 1],
            ['version' => '1.5.0', 'sha256' => str_repeat('b', 64), 'size' => 10, 'listed' => 1],
        ]);
        $u = $this->updater();
        foreach ([[null, ''], [null, '1.4.9']] as [$user, $expected]) {
            try {
                $u->start($user, $expected);
                $this->fail('started an update to an older or equal version');
            } catch (UpdateException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['1.4.9', '1.5.0'] as $v) {
            foreach ([[true, false], [false, true]] as [$auto, $command]) {
                try {
                    $u->start(null, $v, $auto, null, $command);
                    $this->fail("started $v (auto: $auto, command: $command)");
                } catch (UpdateException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
        // An automatic update never crosses to another minor version, even when listed and signed.
        $this->server['/v1/manifest?channel=stable'] = $this->signedList([['version' => '1.6.0', 'sha256' => str_repeat('a', 64), 'size' => 10, 'listed' => 1]], 'stable', time() + 5);
        try {
            $u->start(null, '1.6.0', true);
            $this->fail('automatic update to another minor version');
        } catch (UpdateException) {
            $this->assertNull($u->state());
        }
    }

    public function testSignedHashOfAnotherVersionIsRefused(): void
    {
        // The list says 1.1.0 with the hash of a real package of 1.0.5: the bytes match, the version inside does not.
        $zip = $this->zipOf('1.0.5');
        $this->server['/v1/manifest?channel=stable'] = $this->signedList([['version' => '1.1.0', 'sha256' => hash_file('sha256', $zip), 'size' => filesize($zip)]]);
        $this->server['/v1/package?version=1.1.0'] = (string)file_get_contents($zip);
        $u = $this->updater();
        $u->start(null);
        $this->assertSame('extract', $u->step()['step']);
        $r = $u->step();
        $this->assertSame('failed', $r['status']);
        $this->assertStringContainsString('1.1.0', $r['message']);
        $this->assertStringContainsString("'1.0.0'", (string)file_get_contents($this->site . '/src/Core/App.php'), 'the code was never touched');
    }

    public function testPackageZipSlipAndOversizedEntries(): void
    {
        foreach (
            ['src/../../x.php', 'public/assets/../../x.php', 'public/index.php/../x.php', 'public/x.php', 'publicx/a', 'public', 'srcx/a.php',
            'vendor/../config/config.php', 'composer.json.php', ' src/a.php', "src/a\n.php", 'src/a:b'] as $bad
        ) {
            $this->assertFalse(Package::allowedPath($bad), $bad);
        }
        $cases = [
            'case twin' => fn(\ZipArchive $z) => $z->addFromString('SRC/Core/App.php', 'x'),
            'storage' => fn(\ZipArchive $z) => $z->addFromString('storage/install.key', 'x'),
            'rescue-like file' => fn(\ZipArchive $z) => $z->addFromString('public/aktora-rescue-' . str_repeat('a', 32) . '.php', '<?php'),
            'big file' => function (\ZipArchive $z): void {
                $big = $this->tmp . '/big.bin';
                $fh = fopen($big, 'wb');
                ftruncate($fh, 65 * 1048576);
                fclose($fh);
                $z->addFile($big, 'vendor/big.bin');
            },
        ];
        foreach ($cases as $why => $tweak) {
            try {
                Package::check($this->zipOf('1.1.0', $tweak), '1.1.0');
                $this->fail("accepted: $why");
            } catch (UpdateException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRescueScriptAnswersOnlyToItsSecretAndExpires(): void
    {
        $this->publish($this->zipOf('1.1.0'), '1.1.0');
        $u = $this->updater();
        $u->start(null);
        for ($i = 0; $i < 3; $i++) {
            $u->step();
        }
        $swap = $u->step();
        $rescue = $swap['rescue'];
        $file = $this->site . '/public/' . basename((string)parse_url($rescue['url'], PHP_URL_PATH));
        $this->assertMatchesRegularExpression('#/aktora-rescue-[a-f0-9]{32}\.php$#', $file);
        $this->assertStringNotContainsString($rescue['secret'], (string)file_get_contents($file), 'only the hash of the secret is on disk');
        $run = function (string $method, array $post) use ($file): string {
            $prepend = $this->tmp . '/prepend-attack.php';
            file_put_contents($prepend, '<?php $_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . '; $_POST = ' . var_export($post, true) . ';');
            return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($prepend) . ' ' . escapeshellarg($file) . ' 2>/dev/null');
        };
        $this->assertSame('{"ok":false}', $run('GET', ['secret' => $rescue['secret'], 'phase' => 'code']), 'GET is refused');
        foreach ([['secret' => ''], ['secret' => hash('sha256', $rescue['secret'])], ['secret' => strtoupper($rescue['secret'])], ['secret' => [$rescue['secret']]], []] as $post) {
            $this->assertSame('{"ok":false}', $run('POST', $post + ['phase' => 'code']));
        }
        $this->assertStringContainsString('new', (string)file_get_contents($this->site . '/src/Core/App.php'), 'nothing moved');
        // Unknown phase with the secret: nothing done.
        $this->assertSame('{"ok":false}', $run('POST', ['secret' => $rescue['secret'], 'phase' => '../x']));
        // Once expired it removes itself, whatever is sent.
        file_put_contents($file, (string)preg_replace('/\$expires = \d+;/', '$expires = 1;', (string)file_get_contents($file)));
        $this->assertStringContainsString('scaduto', $run('POST', ['secret' => $rescue['secret'], 'phase' => 'code']));
        $this->assertFileDoesNotExist($file);
    }

    public function testFakeHubCommandsAndAHoldThatIsNotConfirmed(): void
    {
        $u = $this->updater();
        foreach (
            [
            '{"hold":false,"update":{"id":"../../x","version":"1.1.0"}}',
            '{"hold":false,"update":{"id":"0123456789abcdef","version":"1.1.0; rm"}}',
            '{"hold":false,"update":{"id":"0123456789ABCDEF","version":"1.1.0"}}',
            '{"hold":false,"update":"1.1.0"}',
            ] as $body
        ) {
            $this->server['/v1/commands'] = $body;
            $this->assertNull($u->commands()['update'], $body);
        }
        foreach (['<html>proxy</html>', '{"hold":"yes"}', '[]'] as $body) {
            $this->server['/v1/commands'] = $body;
            try {
                $u->commands();
                $this->fail("accepted: $body");
            } catch (UpdateException) {
                $this->addToAssertionCount(1);
            }
        }
        // A commanded version that is not in the signed list never starts.
        $this->server['/v1/manifest?channel=stable'] = $this->signedList([['version' => '1.0.1', 'sha256' => str_repeat('a', 64), 'size' => 10]]);
        try {
            $u->start(null, '7.0.0', false, null, true);
            $this->fail('commanded version outside the signed list');
        } catch (UpdateException) {
            $this->assertNull($u->state());
        }
        // A hold the server stops confirming runs out.
        $this->app->settings()->set('update_hold', '1');
        $this->app->settings()->set('update_hold_at', (string)(time() - Updater::HOLD_LASTS - 1));
        $this->assertFalse($u->held());
    }

    // ---- web cron ------------------------------------------------------------------------------------------------

    public function testWebCronKey(): void
    {
        $this->assertSame(404, $this->get('/aktora/cron/' . str_repeat('a', 32))->status(), 'no key yet: nothing answers, nothing is made');
        $this->assertSame('', $this->app->settings()->get('update_cron_key', ''));
        $key = $this->app->autoUpdater()->cronKey();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $key);
        $this->assertNotSame($key, $this->app->settings()->get('update_cron_key'), 'stored encrypted');
        foreach ([strtoupper($key), substr($key, 0, 31), $key . '0', substr($key, 0, 31) . ($key[31] === 'a' ? 'b' : 'a'), str_repeat('0', 32)] as $wrong) {
            $this->assertSame(404, $this->get('/aktora/cron/' . $wrong, '10.0.0.1')->status(), $wrong);
        }
        $this->assertSame(200, $this->get('/aktora/cron/' . $key)->status());
        $this->assertSame(200, $this->get('/aktora/cron/' . $key)->status());
        $this->assertSame(200, $this->get('/aktora/cron/' . $key)->status());
        $this->assertSame(429, $this->get('/aktora/cron/' . $key)->status(), 'at most three runs a minute');
        // Someone guessing from one address is turned away there only: the real cron elsewhere is not blocked.
        for ($i = 0; $i < 30; $i++) {
            $this->get('/aktora/cron/' . bin2hex(random_bytes(16)), '10.0.0.9');
        }
        $this->assertSame(404, $this->get('/aktora/cron/' . $key, '10.0.0.9')->status());
        $this->assertSame(429, $this->get('/aktora/cron/' . $key, '10.0.0.3')->status(), 'the right key elsewhere still reaches the (busy) cron');
        // A new key: the old address stops working.
        $this->app->autoUpdater()->rotateCronKey();
        $this->assertSame(404, $this->get('/aktora/cron/' . $key, '10.0.0.2')->status());
    }

    // ---- installer -----------------------------------------------------------------------------------------------

    public function testInstallerIsClosedOnceInstalled(): void
    {
        $this->assertSame(404, $this->get('/install')->status());
        foreach ([[], ['mode' => 'restore', 'backup_name' => 'x.aktorabak'], ['install_key' => 'X', 'username' => 'evil', 'password' => 'x']] as $post) {
            $this->assertSame(404, $this->request('POST', '/install', $post)->status());
        }
        $this->assertSame(404, $this->get('/install?mode=restore')->status());
        $this->assertSame(0, (int)$this->app->db()->value("SELECT COUNT(*) FROM {users} WHERE username = 'evil'"));
    }

    public function testInstallerWithoutItsKeyConnectsNowhereAndImportsNothing(): void
    {
        $root = sys_get_temp_dir() . '/aktora-inst-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0750, true);
        mkdir($root . '/storage', 0750, true);
        symlink(dirname(__DIR__, 2) . '/migrations', $root . '/migrations');
        symlink(dirname(__DIR__, 2) . '/templates', $root . '/templates');
        $server = @stream_socket_server('tcp://127.0.0.1:9451');
        try {
            $hit = function (array $post, array $files = []) use ($root) {
                $app = new App(App::loadConfig($root) ?? [], $root);
                $app->useTestSession();
                return $app->handle(Request::fromGlobals(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/install', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '203.0.113.5', 'HTTP_HOST' => 'evil.example'], [], $post, [], $files));
            };
            $upload = $this->tmp . '/upload.aktorabak';
            copy($this->app->backups()->create('Password-Lunga-Del-Test'), $upload);
            foreach (['', 'ABCDEF0123456789', '0'] as $key) {
                $r = $hit(['install_key' => $key, 'driver' => 'mysql', 'db_host' => '127.0.0.1', 'db_port' => '9451', 'db_name' => 'x', 'db_user' => 'x', 'db_pass' => 'x',
                    'site_name' => 'x', 'email' => 'evil@example.com', 'username' => 'evil', 'password' => 'Una-Password-Lunga-2026!']);
                $this->assertSame(422, $r->status());
                $r = $hit(
                    ['mode' => 'restore', 'install_key' => $key, 'driver' => 'sqlite', 'backup_password' => 'Password-Lunga-Del-Test'],
                    ['backup' => ['name' => 'evil.aktorabak', 'tmp_name' => $upload, 'error' => UPLOAD_ERR_OK, 'size' => filesize($upload), 'type' => 'application/octet-stream']]
                );
                $this->assertSame(422, $r->status());
            }
            if ($server !== false) {
                stream_set_blocking($server, false);
                $this->assertFalse(@stream_socket_accept($server, 0), 'no connection to the database host given by a stranger');
            }
            $this->assertFileDoesNotExist($root . '/config/config.php');
            $this->assertSame([], glob($root . '/storage/backups/*.aktorabak') ?: [], 'the upload is not kept without the key');
            $this->assertFileDoesNotExist($root . '/storage/aktora.sqlite');
        } finally {
            if ($server !== false) {
                fclose($server);
            }
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    // ---- change of domain ----------------------------------------------------------------------------------------

    public function testHostHeaderNeverMovesTheSite(): void
    {
        $this->app->settings()->set('site_url', 'https://vero.example');
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>ciao</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        foreach (['evil.example', 'vero.example.evil', 'evil.example:443', "vero.example\r\nX: y"] as $host) {
            $r = $this->request('GET', '/', [], ['Host' => $host]);
            $this->assertStringNotContainsString('evil', $r->body(), $host);
        }
        $this->assertSame('https://vero.example', $this->app->settings()->get('site_url'));
        // An editor never sees the move proposal; the move itself needs manage_settings and sudo.
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->loginAs($admin, false);
        $r = $this->post('/admin/domain', ['from' => 'https://vero.example', 'to' => 'https://evil.example']);
        $this->assertNotSame(200, $r->status());
        $this->assertSame('https://vero.example', $this->app->settings()->get('site_url'));
        $this->logout();
        $this->loginAs($admin);
        // From https to http, or with a stale "from", nothing moves.
        $this->post('/admin/domain', ['from' => 'https://vero.example', 'to' => 'http://nuovo.example']);
        $this->post('/admin/domain', ['from' => 'https://altro.example', 'to' => 'https://nuovo.example']);
        $this->post('/admin/domain', ['from' => 'https://vero.example', 'to' => 'https://nuovo.example/"><script>']);
        $this->assertSame('https://vero.example', $this->app->settings()->get('site_url'));
        $this->assertNull(DomainChange::normalize('https://evil.example@vero.example'));
        $this->assertNull(DomainChange::normalize('javascript://vero.example'));
    }

    public function testRewriteTouchesOnlyTheOldHost(): void
    {
        $this->app->settings()->set('site_url', 'https://vero.example');
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $html = '<a href="https://vero.example/a">1</a> <a href="https://vero.example.evil/b">2</a> <a href="https://sub.vero.example/c">3</a>'
            . ' <a href="https://evilvero.example/d">4</a> <a href="//vero.example">5</a> <a href="https://vero.example:8443/e">6</a> "https:\/\/vero.example\/f"';
        $id = $this->app->pages()->create(['slug' => 'p', 'title' => 'P', 'status' => 'published', 'html' => $html, 'css' => '', 'js' => '', 'head' => ''], $admin);
        $this->app->domainChange()->apply('https://vero.example', 'https://nuovo.example', $admin);
        $out = (string)($this->app->pages()->find($id)['html'] ?? '');
        $this->assertStringContainsString('https://nuovo.example/a', $out);
        $this->assertStringContainsString('https://vero.example.evil/b', $out);
        $this->assertStringContainsString('https://sub.vero.example/c', $out);
        $this->assertStringContainsString('https://evilvero.example/d', $out);
        $this->assertStringContainsString('href="https://nuovo.example"', $out);
        $this->assertStringContainsString('https://vero.example:8443/e', $out, 'another port is another origin');
        $this->assertStringContainsString('https:\/\/nuovo.example\/f', $out);
        $this->assertSame(0, $this->app->domainChange()->graceUntil(), 'no passkeys: no grace period for password-only sign-in');
    }
}
