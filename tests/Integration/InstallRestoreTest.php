<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Security\Crypto;
use Aktora\Users\Roles;
use PHPUnit\Framework\TestCase;

/** Migrazione guidata: a site moves to another hosting by installing it from its backup. */
final class InstallRestoreTest extends TestCase
{
    private string $old;
    private string $root;
    private string $backup;

    private function folder(string $name): string
    {
        $dir = sys_get_temp_dir() . '/aktora-' . $name . '-' . bin2hex(random_bytes(6));
        mkdir($dir . '/config', 0750, true);
        mkdir($dir . '/storage', 0750, true);
        symlink(dirname(__DIR__, 2) . '/migrations', $dir . '/migrations');
        symlink(dirname(__DIR__, 2) . '/templates', $dir . '/templates');
        return $dir;
    }

    protected function setUp(): void
    {
        // The site on the old hosting, with a page, a person with 2FA, an AI token and the panel on its own address.
        $this->old = $this->folder('old');
        $old = new App(['app_key' => Crypto::generateKey(), 'storage_dir' => $this->old . '/storage', 'db' => ['driver' => 'sqlite', 'sqlite_path' => $this->old . '/storage/aktora.sqlite']], $this->old);
        $old->useTestSession();
        $old->migrator()->migrate();
        $id = $old->users()->create('anna@example.com', 'anna', $old->hasher()->hash('Prova-Lunga-2026!'), Roles::ADMIN);
        $old->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $old->crypto()->encrypt('JBSWY3DPEHPK3PXP')]);
        $old->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<a href="https://vecchio.example/chi-siamo">x</a>', 'css' => '', 'js' => '', 'head' => ''], null);
        $old->tokens()->create($id, 'Claude', ['pages:read'], null);
        $old->settings()->set('site_name', 'Vecchio sito');
        $old->settings()->set('site_url', 'https://vecchio.example');
        $old->settings()->set('panel_url', 'https://gestione.vecchio.example');
        $this->backup = $old->backups()->create('Password-Del-Backup-1');
        $this->root = $this->folder('new');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->old) . ' ' . escapeshellarg($this->root));
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed> $files
     */
    private function hit(string $method, array $post = [], array $files = []): Response
    {
        $app = new App(App::loadConfig($this->root) ?? [], $this->root);
        $app->useTestSession();
        return $app->handle(Request::fromGlobals(['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/install', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'nuovo.example', 'HTTPS' => 'on'], [], $post, [], $files));
    }

    private function key(): string
    {
        $this->hit('GET');
        return trim((string)file_get_contents($this->root . '/storage/install.key'));
    }

    private function onTheServer(): string
    {
        @mkdir($this->root . '/storage/backups', 0700, true);
        copy($this->backup, $this->root . '/storage/backups/' . basename($this->backup));
        return basename($this->backup);
    }

    private function restored(): App
    {
        $cfg = require $this->root . '/config/config.php';
        $app = new App($cfg, $this->root);
        $app->useTestSession();
        return $app;
    }

    public function testRestoreFromABackupPutOnTheServer(): void
    {
        $name = $this->onTheServer();
        $key = $this->key();
        $page = $this->hit('GET')->body();
        $this->assertStringContainsString('Ripristinalo da un backup', $page);
        // Before the installation anyone can open this page: no backup names and no path on the server (global
        // attack round, sistema I2): the folders are shown as the owner finds them via FTP.
        $this->assertStringNotContainsString($name, $page, 'backups are listed only with the installation code');
        $this->assertStringNotContainsString($this->root, $page, 'no absolute path of the server');
        $this->assertStringContainsString('<code>storage/install.key</code>', $page);
        $this->assertStringContainsString('<code>storage/backups</code>', $page);
        $this->assertStringNotContainsString($name, $this->hit('POST', ['mode' => 'restore', 'install_key' => 'AAAAAAAAAAAAAAAA', 'driver' => 'sqlite', 'backup_password' => 'x'])->body(), 'a wrong code does not list them');
        $listed = $this->hit('POST', ['mode' => 'restore', 'install_key' => $key, 'driver' => 'sqlite', 'backup_password' => 'x'])->body();
        $this->assertStringContainsString($name, $listed, 'backups put there by FTP are listed once the code is given');
        $this->assertStringNotContainsString($this->root, $listed);

        $post = ['mode' => 'restore', 'install_key' => $key, 'driver' => 'sqlite', 'backup_name' => $name];
        $this->assertSame(422, $this->hit('POST', $post + ['backup_password' => 'sbagliata-sbagliata'])->status());
        $this->assertFileDoesNotExist($this->root . '/config/config.php', 'nothing is written before the backup is read');
        $this->assertFileDoesNotExist($this->root . '/storage/aktora.sqlite');
        $this->assertSame(422, $this->hit('POST', ['install_key' => 'AAAAAAAAAAAAAAAA', 'backup_password' => 'Password-Del-Backup-1'] + $post)->status(), 'the key read from disk is needed');
        $this->assertSame(422, $this->hit('POST', ['backup_name' => '../../old/storage/aktora.sqlite', 'backup_password' => 'Password-Del-Backup-1'] + $post)->status(), 'only files of the backups folder');

        $ok = $this->hit('POST', $post + ['backup_password' => 'Password-Del-Backup-1']);
        $this->assertSame(200, $ok->status(), strip_tags($ok->body()));
        $this->assertStringContainsString('Sito ripristinato', $ok->body());
        $this->assertStringContainsString('cambio di dominio', $ok->body(), 'the backup came from another domain');
        $this->assertFileDoesNotExist($this->root . '/storage/install.key');

        $app = $this->restored();
        $this->assertSame('Vecchio sito', $app->settings()->get('site_name'));
        $anna = $app->users()->findByLogin('anna');
        $this->assertSame(1, $app->users()->count(), 'people come from the backup, no new administrator');
        $this->assertSame('JBSWY3DPEHPK3PXP', $app->crypto()->decrypt((string)$anna['totp_secret']), 'secrets re-encrypted with the new key');
        $this->assertSame('', $app->settings()->get('panel_url'), 'the old panel address would send everyone to the old hosting');
        $this->assertSame(0, (int)$app->db()->value('SELECT COUNT(*) FROM {api_tokens} WHERE revoked_at IS NULL'), 'AI tokens are connected again');
        $this->assertSame(1, (int)$app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'install.restore'"));
        $this->assertSame(404, $this->hit('GET')->status(), 'installer locked afterwards');
    }

    public function testRestoreFromAnUploadedFile(): void
    {
        $key = $this->key();
        $tmp = $this->root . '/upload.tmp';
        copy($this->backup, $tmp);
        $ok = $this->hit(
            'POST',
            ['mode' => 'restore', 'install_key' => $key, 'driver' => 'sqlite', 'backup_password' => 'Password-Del-Backup-1'],
            ['backup' => ['name' => 'sito.aktorabak', 'type' => 'application/octet-stream', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)]]
        );
        $this->assertSame(200, $ok->status(), strip_tags($ok->body()));
        $this->assertSame('Vecchio sito', $this->restored()->settings()->get('site_name'));
    }

    public function testBackupsThatCannotMoveAreRefused(): void
    {
        // A backup sealed with the old site's key (no password) cannot be opened here.
        $old = new App(App::loadConfig($this->old) ?? ['app_key' => Crypto::generateKey(), 'storage_dir' => $this->old . '/storage', 'db' => ['driver' => 'sqlite', 'sqlite_path' => $this->old . '/storage/aktora.sqlite']], $this->old);
        $sealed = $old->backups()->create(null);
        @mkdir($this->root . '/storage/backups', 0700, true);
        copy($sealed, $this->root . '/storage/backups/' . basename($sealed));
        $r = $this->hit('POST', ['mode' => 'restore', 'install_key' => $this->key(), 'driver' => 'sqlite', 'backup_name' => basename($sealed), 'backup_password' => 'qualcosa']);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('si ripristina solo lì', html_entity_decode($r->body(), ENT_QUOTES));
        $this->assertFileDoesNotExist($this->root . '/config/config.php');
    }

    public function testRestoreIntoAnotherPrefixBesideAnotherApplication(): void
    {
        $name = $this->onTheServer();
        // The database already holds another application with tables named like ours, without a prefix.
        $pdo = new \PDO('sqlite:' . $this->root . '/storage/aktora.sqlite');
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT)');
        $pdo->exec("INSERT INTO users (email) VALUES ('altro@example.com')");
        $post = ['mode' => 'restore', 'install_key' => $this->key(), 'driver' => 'sqlite', 'backup_name' => $name, 'backup_password' => 'Password-Del-Backup-1'];
        $this->assertStringContainsString('Prefisso delle tabelle', html_entity_decode($this->hit('POST', $post + ['db_prefix' => 'wp_'])->body(), ENT_QUOTES));
        $ok = $this->hit('POST', $post + ['db_prefix' => 'nuovo']);
        $this->assertSame(200, $ok->status(), strip_tags($ok->body()));
        $cfg = require $this->root . '/config/config.php';
        $this->assertSame('nuovo_', $cfg['db']['prefix'], 'the final underscore is added');
        $app = $this->restored();
        $this->assertSame('Vecchio sito', $app->settings()->get('site_name'));
        $this->assertContains('nuovo_pages', $app->db()->allTables());
        $this->assertSame(['altro@example.com'], array_column($app->db()->raw()->fetchAll('SELECT email FROM users'), 'email'), 'the other application is untouched');
    }

    public function testFreshInstallWithAPrefix(): void
    {
        $post = ['install_key' => $this->key(), 'driver' => 'sqlite', 'site_name' => 'Nuovo', 'email' => 'luca@example.com', 'username' => 'luca', 'password' => 'Quercia-Rossa-Sul-Lago-77'];
        $bad = $this->hit('POST', $post + ['db_prefix' => 'aeg_']);
        $this->assertSame(422, $bad->status());
        $this->assertFileDoesNotExist($this->root . '/config/config.php');
        $ok = $this->hit('POST', $post + ['db_prefix' => 'sito2_']);
        $this->assertSame(200, $ok->status(), strip_tags($ok->body()));
        $app = $this->restored();
        $this->assertSame('sito2_', $app->config()['db']['prefix']);
        $this->assertFalse($app->db()->legacyNames());
        foreach ($app->db()->allTables() as $t) {
            $this->assertStringStartsWith('sito2_', $t);
        }
        $this->assertNotNull($app->users()->findByLogin('luca'));
    }

    public function testADatabaseWithTablesOfAktoraIsNotOverwritten(): void
    {
        $name = $this->onTheServer();
        $pdo = new \PDO('sqlite:' . $this->root . '/storage/aktora.sqlite');
        $pdo->exec('CREATE TABLE aktora_pages (id INTEGER)');
        $r = $this->hit('POST', ['mode' => 'restore', 'install_key' => $this->key(), 'driver' => 'sqlite', 'backup_name' => $name, 'backup_password' => 'Password-Del-Backup-1']);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('scegli un altro prefisso', html_entity_decode($r->body(), ENT_QUOTES));
        // The same holds for a new installation.
        $r = $this->hit('POST', ['mode' => 'new', 'install_key' => $this->key(), 'driver' => 'sqlite', 'site_name' => 'X', 'email' => 'a@example.com', 'username' => 'admin', 'password' => 'Install-Passw0rd-OK']);
        $this->assertSame(422, $r->status());
        $this->assertFileDoesNotExist($this->root . '/config/config.php');
    }
}
