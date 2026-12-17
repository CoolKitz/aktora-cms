<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Update\Manifest;
use Aktora\Update\Package;
use Aktora\Update\Signing;
use Aktora\Update\UpdateClient;
use Aktora\Update\UpdateException;
use Aktora\Update\Updater;
use Aktora\Users\Roles;

/**
 * Updates from the panel: signed lists, package checks, the swap on a stand-in installation (never the real
 * project folder), and the way back through the rescue script.
 */
final class UpdateTest extends AppTestCase
{
    use UpdateFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUpdate();
    }

    // ---- signed lists ---------------------------------------------------------------------------------------

    public function testSignedListIsCheckedBeforeUse(): void
    {
        $v = [['version' => '1.2.0', 'sha256' => str_repeat('a', 64), 'size' => 10]];
        $ok = $this->signedList($v);
        $m = Manifest::parse($ok, [$this->public], 'stable', time());
        $this->assertSame('1.2.0', $m->newest('1.0.0')['version'] ?? null);
        $this->assertNull($m->newest('1.2.0'), 'never the same or an older version');

        $tampered = json_decode($ok, true);
        $tampered['payload'] = str_replace('1.2.0', '9.9.9', $tampered['payload']);
        $cases = [
            'altered list' => [(string)json_encode($tampered), 'stable', 0],
            'another key' => [$this->signedList($v), 'stable', 0, base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()))],
            'other channel' => [$this->signedList($v, 'preview'), 'stable', 0],
            'older than one seen' => [$this->signedList($v, 'stable', time() - 100), 'stable', time()],
            'expired' => [$this->signedList($v, 'stable', null, time() - 1), 'stable', 0],
            'bad entry' => [$this->signedList([['version' => '1.2.0; rm', 'sha256' => str_repeat('a', 64), 'size' => 10]]), 'stable', 0],
            'not json' => ['<html>', 'stable', 0],
        ];
        foreach ($cases as $name => $c) {
            try {
                Manifest::parse($c[0], [$c[3] ?? $this->public], $c[1], time(), $c[2]);
                $this->fail("accepted: $name");
            } catch (UpdateException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertTrue(Manifest::isPatch('0.32.1', '0.32.4'));
        $this->assertFalse(Manifest::isPatch('0.32.1', '0.33.0'));
    }

    public function testOnlyHttpsServers(): void
    {
        $this->assertTrue(UpdateClient::serverAllowed('https://updates.maurovallotti.it'));
        $this->assertTrue(UpdateClient::serverAllowed('http://127.0.0.1:8899'));
        $this->assertFalse(UpdateClient::serverAllowed('http://updates.maurovallotti.it'));
        $this->assertFalse(UpdateClient::serverAllowed('https://user:pw@updates.maurovallotti.it'));
        $this->assertFalse(UpdateClient::serverAllowed('file:///etc/passwd'));
    }

    // ---- packages -------------------------------------------------------------------------------------------

    public function testPackageEntriesAreChecked(): void
    {
        foreach (['src/a.php', 'vendor/x/y.php', 'public/index.php', 'public/assets/a.css', '.htaccess', 'public/'] as $ok) {
            $this->assertTrue(Package::allowedPath($ok), $ok);
        }
        foreach (['config/config.php', 'storage/x', '../x', 'src/../config/x', '/etc/passwd', 'public/evil.php', 'src\\a.php', 'C:/x', "src/a\0.php", 'src//a.php', 'tests/x.php'] as $bad) {
            $this->assertFalse(Package::allowedPath($bad), $bad);
        }
        $good = $this->zipOf('1.1.0');
        $this->assertGreaterThan(5, Package::check($good, '1.1.0'));
        $this->expectBad($good, '1.2.0', 'wrong version');
        $this->expectBad($this->zipOf('1.1.0', fn(\ZipArchive $z) => $z->addFromString('config/config.php', '<?php return [];')), '1.1.0', 'config');
        $this->expectBad($this->zipOf('1.1.0', fn(\ZipArchive $z) => $z->addFromString('public/shell.php', 'x')), '1.1.0', 'extra file in public');
        $this->expectBad($this->zipOf('1.1.0', function (\ZipArchive $z): void {
            $z->addFromString('src/link', '/etc/passwd');
            $z->setExternalAttributesName('src/link', \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }), '1.1.0', 'symlink');
        $this->expectBad($this->zipOf('1.1.0', fn(\ZipArchive $z) => $z->deleteName('vendor/autoload.php')), '1.1.0', 'incomplete');
    }

    private function expectBad(string $zip, string $version, string $why): void
    {
        try {
            Package::check($zip, $version);
            $this->fail("accepted: $why");
        } catch (UpdateException) {
            $this->addToAssertionCount(1);
        }
    }

    // ---- the whole run --------------------------------------------------------------------------------------

    public function testUpdateAndWayBack(): void
    {
        $this->publish($this->zipOf('1.1.0'), '1.1.0');
        file_put_contents($this->site . '/config/config.php', '<?php return ' . var_export($this->app->config(), true) . ';');
        file_put_contents($this->site . '/public/google123.html', 'verification file of the site owner');
        $u = $this->updater();
        $this->assertSame('1.1.0', $u->check()['newest']['version'] ?? null);
        $this->app->pages()->create(['title' => 'Prima', 'slug' => 'prima', 'html' => '<p>x</p>'], null);
        // A table of another application sharing the database: never saved, dropped or refilled by Aktora.
        $db = $this->app->db();
        $db->exec('CREATE TABLE other_app (id INTEGER)');
        $db->exec('INSERT INTO other_app (id) VALUES (1)');
        $editor = $this->createUser(Roles::EDITOR, 'redattore');
        $token = $this->app->tokens()->create($editor, 'ai', ['pages:read'], null);

        $this->assertSame('1.1.0', $u->start(null));
        $this->assertSame('extract', $u->step()['step']);
        $this->assertSame('backup', $u->step()['step']);
        $this->assertSame('swap', $u->step()['step']);
        $swap = $u->step();
        $this->assertSame('verify', $swap['step']);
        $this->assertNotSame('', $swap['rescue']['secret'] ?? '');
        $this->assertStringContainsString('new', (string)file_get_contents($this->site . '/src/Core/App.php'));
        $this->assertFileExists($this->site . '/src/Core/Added.php');
        $this->assertFileExists($this->site . '/public/' . Updater::LOCK, 'visitors wait during the swap');
        $this->assertSame('verification file of the site owner', file_get_contents($this->site . '/public/google123.html'), 'files of the site owner stay');
        $this->assertFileExists($this->site . '/config/config.php');

        // The new code runs: say it is 1.1.0 and that its migration added a table.
        $this->running = '1.1.0';
        $db->exec('CREATE TABLE {zz_update_test} (id INTEGER)');
        $db->insert('migrations', ['name' => '999_update_test', 'applied_at' => $db->now()]);
        $db->exec('ALTER TABLE other_app ADD COLUMN extra INTEGER');
        $db->exec('CREATE TABLE other_app2 (id INTEGER)');
        $this->assertSame('finish', $u->step()['step']);
        $done = $u->step();
        $this->assertSame('done', $done['status'], $done['message']);
        $this->assertFileDoesNotExist($this->site . '/public/' . Updater::LOCK);
        $this->assertSame([], glob($this->site . '/public/aktora-rescue-*.php'), 'no rescue script left behind');
        $this->assertTrue($u->canRollback());

        // After the update something changes, then the owner goes back.
        $this->app->pages()->create(['title' => 'Dopo', 'slug' => 'dopo', 'html' => '<p>y</p>'], null);
        $this->app->tokens()->revoke((int)$token['id']);
        $db->exec('INSERT INTO other_app (id) VALUES (2)');
        $rescue = $u->prepareRollback(null);
        $this->assertSame(['ok' => false], $this->rescue(['url' => $rescue['url'], 'secret' => 'wrong'], 'code'), 'the secret is required');
        $this->assertSame(['ok' => true, 'next' => 'db'], $this->rescue($rescue, 'code'));
        $this->assertStringContainsString('old', (string)file_get_contents($this->site . '/src/Core/App.php'));
        $this->assertFileDoesNotExist($this->site . '/src/Core/Added.php');
        $db = $this->rescue($rescue, 'db');
        $this->assertTrue($db['ok'], (string)($db['message'] ?? ''));
        $this->assertSame([], glob($this->site . '/public/aktora-rescue-*.php'), 'the rescue removes itself');
        $this->assertFileDoesNotExist($this->site . '/public/' . Updater::LOCK);

        $fresh = $this->makeApp($this->app->config());
        $slugs = array_column($fresh->db()->fetchAll('SELECT slug FROM {pages}'), 'slug');
        $this->assertContains('prima', $slugs);
        $this->assertNotContains('dopo', $slugs, 'the database is as it was before the update');
        $this->assertSame([], $fresh->db()->fetchAll("SELECT name FROM {migrations} WHERE name = '999_update_test'"));
        $tables = $fresh->db()->driver() === 'sqlite'
            ? array_column($fresh->db()->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"), 'name')
            : array_map(fn($r) => (string)array_values($r)[0], $fresh->db()->fetchAll('SHOW TABLES'));
        $this->assertNotContains('aktora_zz_update_test', $tables, 'tables of the new version are gone');
        $this->assertContains('other_app2', $tables, 'tables of other applications are not dropped');
        $this->assertSame(2, count($fresh->db()->fetchAll('SELECT id, extra FROM other_app')), 'nor recreated or refilled');
        $this->assertNull($fresh->tokens()->findUsable($token['token']), 'back from a finished update: a token revoked meanwhile stays revoked');
        $this->assertSame('rolledback', $u->state()['step'] ?? null);
    }

    public function testFailedCheckOfTheNewCodeAsksForTheWayBack(): void
    {
        $this->publish($this->zipOf('1.1.0'), '1.1.0');
        $u = $this->updater();
        $u->start(null);
        for ($i = 0; $i < 4; $i++) {
            $u->step();
        }
        // The new code runs, but its database changes failed: the check after the swap fails.
        $this->running = '1.1.0';
        touch($this->tmp . '/storage/cache/schema.failed');
        $r = $u->step();
        $this->assertSame('rescue', $r['status']);
        $this->assertSame('hold', file_get_contents($this->site . '/public/' . Updater::LOCK), 'visitors keep waiting: the new code failed its check');
        $this->assertTrue($u->canRollback(), 'a way back is offered even if the page lost the secret');
        try {
            $u->dismiss();
            $this->fail('dismissed with the new code in place');
        } catch (UpdateException) {
            $this->assertNotNull($u->state());
        }

        file_put_contents($this->site . '/config/config.php', '<?php return ' . var_export($this->app->config(), true) . ';');
        $rescue = $u->prepareRollback(null);
        $this->assertSame(409, $this->rescueStatus($rescue, 'db'), 'the database waits for the code');
        $this->assertDirectoryExists($this->tmp . '/storage/updates/previous', 'the copy of the old code is still there');
        $this->assertTrue($this->rescue($rescue, 'code')['ok']);
        // schema.json is SQL run by the rescue: a file not sealed by this installation is refused.
        $schema = $this->tmp . '/storage/updates/schema.json';
        $outer = json_decode((string)file_get_contents($schema), true);
        $outer['data'] = str_replace('CREATE TABLE', 'CREATE TABLE IF NOT EXISTS', (string)$outer['data']);
        file_put_contents($schema, (string)json_encode($outer));
        $db = $this->rescue($rescue, 'db');
        $this->assertFalse($db['ok']);
        $this->assertStringContainsString('Backup', (string)$db['message']);
    }

    public function testStepsNeverRunTogether(): void
    {
        $this->publish($this->zipOf('1.1.0'), '1.1.0');
        $u = $this->updater();
        $u->start(null);
        $held = fopen($this->tmp . '/storage/updates/step.lock', 'c');
        $this->assertTrue(flock($held, LOCK_EX));
        try {
            $this->assertSame('wait', $u->step()['status'], 'a second tab waits');
            $this->assertSame('download', $u->state()['step'] ?? null, 'and does nothing');
            $this->expectException(UpdateException::class);
            $u->dismiss();
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
    }

    public function testSeenMarkPerChannel(): void
    {
        $this->publish($this->zipOf('1.1.0'), '1.1.0');
        $this->app->settings()->set('update_seen_preview', (string)(time() + 3600));
        $this->assertSame('1.1.0', $this->updater()->check()['newest']['version'] ?? null, 'a newer preview list does not block the stable one');
    }

    /** @param array{url:string, secret:string} $rescue */
    private function rescueStatus(array $rescue, string $phase): int
    {
        $file = $this->site . '/public/' . basename((string)parse_url($rescue['url'], PHP_URL_PATH));
        $prepend = $this->tmp . '/prepend-status.php';
        file_put_contents($prepend, '<?php $_SERVER["REQUEST_METHOD"] = "POST"; $_POST = ["secret" => getenv("RS"), "phase" => getenv("RP")]; register_shutdown_function(static function () { fwrite(STDERR, "STATUS:" . http_response_code()); });');
        $out = shell_exec('RS=' . escapeshellarg($rescue['secret']) . ' RP=' . escapeshellarg($phase) . ' ' . escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($prepend) . ' ' . escapeshellarg($file) . ' 2>&1');
        preg_match('/STATUS:(\d+)/', (string)$out, $m);
        return (int)($m[1] ?? 0);
    }

    public function testAlteredDownloadStopsBeforeTouchingTheCode(): void
    {
        $zip = $this->zipOf('1.1.0');
        $this->publish($zip, '1.1.0');
        $this->server['/v1/package?version=1.1.0'] = (string)file_get_contents($this->zipOf('1.1.0', fn(\ZipArchive $z) => $z->addFromString('src/evil.php', 'x')));
        $u = $this->updater();
        $u->start(null);
        $r = $u->step();
        $this->assertSame('failed', $r['status']);
        $this->assertStringContainsString('non corrisponde', $r['message']);
        $this->assertStringContainsString('old', (string)file_get_contents($this->site . '/src/Core/App.php'));
        $this->assertFileDoesNotExist($this->site . '/public/' . Updater::LOCK);
        $u->dismiss();
        $this->assertNull($u->state());
    }

    public function testNothingNewer(): void
    {
        $this->publish($this->zipOf('1.0.0'), '1.0.0');
        $this->expectException(UpdateException::class);
        $this->updater()->start(null);
    }

    public function testLockedSiteAnswersWithAWaitPage(): void
    {
        $repo = dirname(__DIR__, 2);
        $lock = $repo . '/public/' . Updater::LOCK;
        $prepend = $this->tmp . '/prepend-lock.php';
        file_put_contents($prepend, '<?php $_SERVER["REQUEST_URI"] = getenv("RU"); $_SERVER["SCRIPT_NAME"] = "/public/index.php";');
        file_put_contents($lock, (string)time());
        try {
            // Only "/admin/updates|login|reauth" at the start of the path get through; anything else waits.
            foreach (['/chi-siamo', '/blog/admin/login', '/x/admin/updates/', '/admin/login/../pages', '/admin//updates', '/admin/updates/../../x'] as $path) {
                $out = shell_exec('RU=' . escapeshellarg($path) . ' ' . escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($prepend) . ' ' . escapeshellarg($repo . '/public/index.php') . ' 2>&1');
                $this->assertStringContainsString('Aggiornamento in corso', (string)$out, $path);
            }
        } finally {
            @unlink($lock);
        }
    }

    public function testStartIsSentAgainAfterThePassword(): void
    {
        $id = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($id, false);
        $this->assertSame(403, $this->post('/admin/updates/start', ['version' => '1.1.0'])->status());
        $pending = $this->app->session()->get('pending_form');
        $this->assertIsArray($pending);
        $this->assertTrue($pending['auto'], 'after the password the update starts by itself');
        $this->assertSame('/admin/updates/start', $pending['action']);

        $this->post('/admin/updates/settings', ['update_key' => 'another-key-0123456789ABCDEF', 'update_channel' => 'stable']);
        $pending = $this->app->session()->get('pending_form');
        $this->assertFalse($pending['auto'] ?? true);
        $this->assertStringNotContainsString('another-key', (string)($pending['fields'] ?? ''), 'the site key is never kept in the session');
    }

    public function testStartRefusesAnotherVersionThanShown(): void
    {
        $this->publish($this->zipOf('1.1.0'), '1.1.0');
        $this->expectExceptionMessage('è cambiata');
        $this->updater()->start(null, '1.0.5');
    }

    public function testPanelPage(): void
    {
        $id = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($id);
        $this->app->settings()->set('update_check', (string)json_encode(['checked' => time(), 'newest' => null, 'notes' => [], 'error' => '']));
        $html = $this->get('/admin/updates')->body();
        $this->assertStringContainsString('Aggiornamenti', $html);
        $this->assertStringContainsString('versione più recente', $html);
        $this->assertSame(303, $this->post('/admin/updates/settings', ['update_key' => 'bad key!', 'update_channel' => 'stable'])->status());
        $this->assertSame('k3y-of-this-site-0123456789', $this->app->crypto()->decrypt($this->app->settings()->get('update_key')), 'invalid key refused');
        $this->post('/admin/updates/settings', ['update_key' => 'another-key-0123456789ABCDEF', 'update_channel' => 'preview']);
        $this->assertSame('preview', $this->app->updater()->channel());
        $this->assertStringNotContainsString('another-key', $this->app->settings()->get('update_key'), 'stored encrypted');
        $this->logout();
        $editor = $this->createUser(Roles::EDITOR, 'redattore');
        $this->loginAs($editor);
        $this->assertSame(403, $this->get('/admin/updates')->status());
    }
}
