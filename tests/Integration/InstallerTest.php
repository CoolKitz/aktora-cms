<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\App;
use Aktora\Core\Request;
use PHPUnit\Framework\TestCase;

final class InstallerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/aktora-install-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0750, true);
        mkdir($this->root . '/storage', 0750, true);
        symlink(dirname(__DIR__, 2) . '/migrations', $this->root . '/migrations');
        symlink(dirname(__DIR__, 2) . '/templates', $this->root . '/templates');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function hit(string $method, array $post = []): \Aktora\Core\Response
    {
        $app = new App(App::loadConfig($this->root) ?? [], $this->root);
        $app->useTestSession();
        $req = Request::fromGlobals(['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/install', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'], [], $post, [], []);
        return $app->handle($req);
    }

    public function testInstallFromTheReleasePackageWithoutConfigAndStorage(): void
    {
        // The release zip has no config/ and no storage/: the installer makes them.
        exec('rm -rf ' . escapeshellarg($this->root . '/config') . ' ' . escapeshellarg($this->root . '/storage'));
        $page = $this->hit('GET');
        $this->assertSame(200, $page->status());
        $this->assertDirectoryExists($this->root . '/config');
        $this->assertSame('0750', substr(sprintf('%o', fileperms($this->root . '/config')), -4));
        $this->assertFileExists($this->root . '/storage/install.key');
        $this->assertStringNotContainsString('class="dot "', $page->body(), 'no required check fails');
        $key = trim((string)file_get_contents($this->root . '/storage/install.key'));
        $ok = $this->hit('POST', ['install_key' => $key, 'driver' => 'sqlite', 'site_name' => 'Test', 'email' => 'admin@example.com', 'username' => 'admin', 'password' => 'Install-Passw0rd-OK']);
        $this->assertSame(200, $ok->status(), strip_tags($ok->body()));
        $this->assertFileExists($this->root . '/config/config.php');
    }

    public function testInstallFlow(): void
    {
        $app = new App([], $this->root);
        $app->useTestSession();
        $r = $app->handle(Request::fromGlobals(['REQUEST_URI' => '/admin', 'SCRIPT_NAME' => '/index.php'], [], [], [], []));
        $this->assertSame('/install', $r->header('Location'), 'everything redirects to installer when not installed');

        $this->assertSame(200, $this->hit('GET')->status());
        $this->assertFileExists($this->root . '/storage/install.key');
        $key = trim((string)file_get_contents($this->root . '/storage/install.key'));
        $this->assertMatchesRegularExpression('/^[A-F0-9]{16}$/', $key);

        $good = ['driver' => 'sqlite', 'site_name' => 'Test', 'email' => 'admin@example.com', 'username' => 'admin', 'password' => 'Install-Passw0rd-OK'];
        $noKey = $this->hit('POST', $good);
        $this->assertSame(422, $noKey->status(), 'cannot install without the key read from disk');
        $this->assertSame(422, $this->hit('POST', $good + ['install_key' => 'AAAAAAAAAAAAAAAA'])->status());
        $this->assertFileDoesNotExist($this->root . '/config/config.php');

        $bad = $this->hit('POST', ['install_key' => $key, 'driver' => 'sqlite', 'site_name' => 'Test', 'email' => 'nope', 'username' => 'a', 'password' => 'short']);
        $this->assertSame(422, $bad->status());
        $this->assertFileDoesNotExist($this->root . '/config/config.php');

        $ok = $this->hit('POST', $good + ['install_key' => strtolower($key)]);
        $this->assertSame(200, $ok->status(), strip_tags($ok->body()));
        $this->assertFileExists($this->root . '/config/config.php');
        $this->assertFileDoesNotExist($this->root . '/storage/install.key');
        $this->assertFileExists($this->root . '/storage/.htaccess');
        $cfg = require $this->root . '/config/config.php';
        $this->assertNotEmpty($cfg['app_key']);
        $this->assertSame('sqlite', $cfg['db']['driver']);

        $app2 = new App($cfg, $this->root);
        $app2->useTestSession();
        $this->assertSame(1, $app2->users()->count());
        $this->assertSame('admin', $app2->users()->findByLogin('admin')['role']);
        $this->assertSame('Test', $app2->settings()->get('site_name'));

        $this->assertSame(404, $this->hit('GET')->status(), 'installer locked after install');
        $this->assertSame(404, $this->hit('POST', ['driver' => 'sqlite'])->status(), 'cannot re-run installer');
    }
}
