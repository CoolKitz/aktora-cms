<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Security\Crypto;
use Aktora\Users\Roles;
use PHPUnit\Framework\TestCase;

abstract class AppTestCase extends TestCase
{
    protected App $app;
    protected string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/aktora-test-' . bin2hex(random_bytes(6));
        foreach (['storage/media', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'config'] as $d) {
            mkdir($this->tmp . '/' . $d, 0750, true);
        }
        $this->app = $this->makeApp($this->config());
        $this->app->migrator()->migrate();
        // As the installer does: the site address is known (pages are only cached when it is).
        $this->app->settings()->set('site_url', 'http://localhost');
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tmp);
        foreach ($this->mysqlDatabases as $name) {
            self::mysqlServer()->exec('DROP DATABASE IF EXISTS `' . $name . '`');
        }
        $this->mysqlDatabases = [];
    }

    /** @var list<string> databases created on MySQL/MariaDB for this test, dropped at the end */
    private array $mysqlDatabases = [];

    /**
     * The tests run on SQLite unless AKTORA_TEST_DB names a MySQL/MariaDB server
     * (mysql://user:password@host:port): then every test gets a database of its own, as in production.
     * @return array<string,mixed>
     */
    private function testDatabase(): array
    {
        $url = getenv('AKTORA_TEST_DB');
        if (!is_string($url) || $url === '') {
            return ['driver' => 'sqlite', 'sqlite_path' => $this->tmp . '/storage/test.sqlite'];
        }
        $p = parse_url($url);
        $name = 'aktora_t_' . bin2hex(random_bytes(6));
        self::mysqlServer()->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->mysqlDatabases[] = $name;
        return ['driver' => 'mysql', 'host' => $p['host'] ?? '127.0.0.1', 'port' => (int)($p['port'] ?? 3306), 'name' => $name,
            'user' => rawurldecode($p['user'] ?? 'root'), 'pass' => rawurldecode($p['pass'] ?? '')];
    }

    private static ?\PDO $mysqlServer = null;

    private static function mysqlServer(): \PDO
    {
        $p = parse_url((string)getenv('AKTORA_TEST_DB'));
        return self::$mysqlServer ??= new \PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $p['host'] ?? '127.0.0.1', (int)($p['port'] ?? 3306)),
            rawurldecode($p['user'] ?? 'root'),
            rawurldecode($p['pass'] ?? ''),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
    }

    /** @return array<string,mixed> */
    protected function config(): array
    {
        return [
            'app_key' => Crypto::generateKey(),
            'debug' => false,
            'storage_dir' => $this->tmp . '/storage',
            'db' => $this->testDatabase(),
            'session' => ['name' => 'aktora_test', 'idle_timeout' => 1800, 'absolute_timeout' => 43200],
            'security' => [
                'require_2fa_roles' => ['admin'],
                // Tests that need it turn it on (LivePreview/Passkey tests); elsewhere admins work as before.
                'require_passkey_roles' => [],
                'login_max_attempts' => 3,
                'login_window' => 900,
                'login_lockout' => 900,
                'trusted_proxies' => [],
                'trusted_proxy_header' => null,
                'public_csp' => '',
            ],
            'media' => ['max_upload_bytes' => 1024 * 1024],
        ];
    }

    /** @param array<string,mixed> $config */
    protected function makeApp(array $config): App
    {
        $app = new App($config, dirname(__DIR__));
        $app->useTestSession();
        return $app;
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,string> $headers
     * @param array<string,mixed> $files
     */
    protected function request(string $method, string $path, array $post = [], array $headers = [], array $files = [], string $ip = '127.0.0.1'): Response
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $path,
            'SCRIPT_NAME' => '/index.php',
            'SERVER_NAME' => 'localhost',
            'REMOTE_ADDR' => $ip,
            'HTTP_HOST' => 'localhost',
            'HTTP_USER_AGENT' => 'phpunit',
        ];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $query = [];
        $q = parse_url($path, PHP_URL_QUERY);
        if (is_string($q)) {
            parse_str($q, $query);
        }
        $req = Request::fromGlobals($server, $query, $post, [], $files, $this->app->config());
        return $this->app->handle($req);
    }

    /** @param array<string,mixed> $post */
    protected function post(string $path, array $post = [], bool $withCsrf = true, array $files = [], string $ip = '127.0.0.1'): Response
    {
        if ($withCsrf) {
            $post['_token'] = $this->app->csrf()->token();
        }
        // The page editor says when it was opened (publishing checks the fragments did not change after): a test
        // posting a page acts as an editor opened just now, unless it says otherwise.
        if (preg_match('#^/admin/pages(/\d+)?$#', $path) === 1 && !array_key_exists('opened_at', $post)) {
            $post['opened_at'] = gmdate('Y-m-d H:i:s', time() + 5);
        }
        return $this->request('POST', $path, $post, ['Origin' => 'http://localhost'], $files, $ip);
    }

    protected function get(string $path, string $ip = '127.0.0.1'): Response
    {
        return $this->request('GET', $path, [], [], [], $ip);
    }

    protected function logout(): void
    {
        $req = Request::fromGlobals(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '127.0.0.1'], [], [], [], []);
        $this->app->auth()->logout($req);
    }

    protected function createUser(string $role = Roles::EDITOR, string $username = 'editor', string $password = 'CorrectHorse-Battery-9'): int
    {
        return $this->app->users()->create($username . '@example.com', $username, $this->app->hasher()->hash($password), $role);
    }

    /** Logs in a user directly (bypasses password), like a completed login (which also grants sudo). */
    protected function loginAs(int $userId, bool $sudo = true): void
    {
        $this->app->session()->set('user_id', $userId);
        $this->app->session()->set('login_at', time());
        $this->app->session()->set('sudo_until', $sudo ? time() + 300 : 0);
    }

    protected function assertRedirectTo(string $path, Response $r): void
    {
        $this->assertSame(303, $r->status(), 'Expected redirect, got ' . $r->status() . ': ' . substr(strip_tags($r->body()), 0, 200));
        $this->assertSame($path, $r->header('Location'));
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) ? $this->rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
