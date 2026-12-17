<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;
use Aktora\Wp\PluginManager;

/** Plugins declare global functions: each test needs a fresh PHP process. */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class PluginPermissionsTest extends AppTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $dst = $this->tmp . '/storage/plugins';
        mkdir($dst, 0750, true);
        exec('cp -R ' . escapeshellarg(dirname(__DIR__) . '/fixtures/plugins/perm-probe') . ' ' . escapeshellarg("$dst/perm-probe"));
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>[probe]</p>', 'css' => '', 'js' => '', 'head' => ''], null);
    }

    /**
     * Next request sees the permissions now in the database, as a new request would. Plugin files are loaded once
     * per PHP process (require_once), so the running layer is kept and only its permissions are reloaded.
     */
    private function reboot(): void
    {
        $this->app->pageCache()->clear();
        $rt = $this->app->wp();
        if ($rt === null) {
            return;
        }
        $grants = [];
        foreach ($this->app->plugins()->enabled() as $p) {
            $grants[$p['slug']] = $p['granted'];
        }
        (new \ReflectionProperty($rt, 'grants'))->setValue($rt, $grants);
        (new \ReflectionProperty($rt, 'refused'))->setValue($rt, []);
    }

    private function row(): array
    {
        return $this->app->db()->fetch('SELECT * FROM {plugins} WHERE slug = ?', ['perm-probe']) ?? [];
    }

    /** @return array<string,mixed> */
    private function ajax(string $action, string $query = ''): array
    {
        $this->reboot();
        parse_str(ltrim($query, '&'), $get);
        $_GET = $get; // plugins read the superglobal, which the test request does not fill
        $r = $this->request('GET', '/wp-ajax?action=' . $action . $query, [], ['Origin' => 'http://localhost']);
        return ['status' => $r->status(), 'json' => json_decode($r->body(), true), 'location' => $r->header('Location')];
    }

    /** @param list<string> $permissions @param list<string> $hosts */
    private function setGrant(array $permissions, array $hosts = []): void
    {
        $this->app->db()->update('plugins', ['granted' => json_encode(['permissions' => $permissions, 'hosts' => $hosts]), 'denied' => null], ['slug' => 'perm-probe']);
    }

    public function testScanListsPermissionsAndHosts(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/perm-probe/scan');
        $scan = json_decode((string)$this->row()['scan'], true);
        $this->assertSame(['public', 'visitors', 'network', 'mail', 'database', 'users'], $scan['permissions'], 'wp_redirect alone does not ask for headers; $_GET does not either');
        $this->assertSame(['api.probe.invalid'], $scan['hosts'], 'a host built at run time is not found; "https://other" has no dot');

        $page = $this->get('/admin/plugins')->body();
        $this->assertStringContainsString('Permessi che il plugin chiede', $page);
        $this->assertStringContainsString('Rete esterna', $page);
        $this->assertStringContainsString('value="api.probe.invalid" checked', $page);
        $this->assertStringContainsString('Approva e attiva', $page);
    }

    public function testApprovalRequiresSudoAndRecordsTheGrant(): void
    {
        $this->loginAs($this->adminId, sudo: false);
        $this->post('/admin/plugins/perm-probe/scan');
        $this->assertSame(403, $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1', 'hosts_form' => '1'])->status());
        $this->loginAs($this->createUser(Roles::EDITOR));
        $this->assertSame(403, $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1'])->status(), 'administrators only');

        $this->loginAs($this->adminId);
        $r = $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1', 'hosts_form' => '1', 'hosts' => ['api.probe.invalid'], 'hosts_extra' => "*.cdn.example\nhttps://Status.Example.org/path"]);
        $this->assertSame(303, $r->status());
        $row = $this->row();
        $this->assertSame(1, (int)$row['enabled']);
        $this->assertSame(['public', 'visitors', 'network', 'mail', 'database', 'users'], PluginManager::grantOf($row['granted'])['permissions']);
        $this->assertSame(['*.cdn.example', 'api.probe.invalid', 'status.example.org'], PluginManager::grantOf($row['granted'])['hosts']);
        $audit = $this->app->db()->fetch("SELECT * FROM {audit_log} WHERE action = 'plugin.enable' ORDER BY id DESC");
        $this->assertNotNull($audit);
        $this->assertStringContainsString('api.probe.invalid', (string)json_encode($audit));

        $bad = $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1', 'hosts_form' => '1', 'hosts_extra' => '127.0.0.1 localhost evil..x']);
        $this->assertSame(303, $bad->status());
        $this->assertSame(['*.cdn.example', 'api.probe.invalid', 'status.example.org'], PluginManager::grantOf($this->row()['granted'])['hosts'], 'invalid hosts change nothing');
    }

    public function testNetworkOnlyToApprovedHosts(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/perm-probe/scan');
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1', 'hosts_form' => '1']);
        $this->assertSame([], PluginManager::grantOf($this->row()['granted'])['hosts'], 'unchecked hosts are not granted');
        $this->logout();

        $r = $this->ajax('probe_net');
        $this->assertSame(200, $r['status']);
        $this->assertStringContainsString('Dominio non approvato', $r['json']['a']);
        $this->assertStringContainsString('Dominio non approvato', $r['json']['b']);
        $denied = PluginManager::grantOf($this->row()['denied']);
        $this->assertSame(['network'], $denied['permissions']);
        $this->assertSame(['api.probe.invalid', 'other.probe.invalid'], $denied['hosts']);

        $this->setGrant(['visitors', 'network'], ['api.probe.invalid']);
        $r = $this->ajax('probe_net');
        $this->assertStringNotContainsString('Dominio non approvato', $r['json']['a'], 'approved: the request goes on (and fails on DNS)');
        $this->assertStringContainsString('Dominio non approvato', $r['json']['b']);
        $this->setGrant(['visitors', 'network'], ['*.probe.invalid']);
        $r = $this->ajax('probe_net');
        $this->assertStringNotContainsString('Dominio non approvato', $r['json']['b'], 'wildcard covers subdomains');
    }

    public function testEachPermissionIsEnforced(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/perm-probe/scan');
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1']);
        $this->logout();

        $this->reboot();
        $body = $this->get('/')->body();
        $this->assertStringContainsString('probe-ok', $body);
        $this->assertStringContainsString('<meta name="probe" content="head">', $body);
        $this->assertNotNull($this->ajax('probe_db')['json']['db']);
        $this->assertSame('admin@example.com', $this->ajax('probe_user')['json']['user']);
        $this->assertNull($this->ajax('probe_go', '&to=' . rawurlencode('https://elsewhere.example/x'))['location'], 'wp_redirect alone does not ask for "headers": refused');
        $this->setGrant(['visitors', 'headers']);
        $this->assertSame('https://elsewhere.example/x', $this->ajax('probe_go', '&to=' . rawurlencode('https://elsewhere.example/x'))['location']);

        $this->setGrant(['visitors']);
        $this->reboot();
        $body = $this->get('/')->body();
        $this->assertStringNotContainsString('probe-ok', $body, 'no shortcode output without "public"');
        $this->assertStringNotContainsString('<meta name="probe"', $body, 'no wp_head without "public"');
        $this->assertNull($this->ajax('probe_db')['json']['db'], '$wpdb refuses without "database"');
        $this->assertNull($this->ajax('probe_user')['json']['user'], 'no user data without "users"');
        $this->assertFalse($this->ajax('probe_mail')['json']['sent'], 'no email without "mail"');
        $this->assertSame('/pagina', $this->ajax('probe_go', '&to=/pagina')['location'], 'redirects on the site need nothing');
        foreach (['https://elsewhere.example/x', '//elsewhere.example/x', "/\t/elsewhere.example", '/\\elsewhere.example'] as $target) {
            $this->assertNotSame($target, $this->ajax('probe_go', '&to=' . rawurlencode($target))['location'], "external redirect refused: $target");
        }
        $denied = PluginManager::grantOf($this->row()['denied'])['permissions'];
        $this->assertSame(['public', 'mail', 'database', 'users', 'headers'], $denied);

        $this->setGrant([]);
        $this->assertSame(400, $this->ajax('probe_db')['status'], 'no visitor requests without "visitors"');

        $this->loginAs($this->adminId);
        $this->setGrant(['visitors'], []);
        $this->app->db()->update('plugins', ['denied' => json_encode(['permissions' => ['mail'], 'hosts' => []])], ['slug' => 'perm-probe']);
        $this->reboot();
        $page = $this->get('/admin/plugins')->body();
        $this->assertStringContainsString('ha provato a fare cose non approvate', $page);
        $this->assertStringContainsString('Approva i permessi', $page);
        $this->assertStringContainsString('permessi da rivedere', $this->get('/admin')->body(), 'dashboard notice');
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1', 'hosts_form' => '1', 'hosts' => ['api.probe.invalid']]);
        $row = $this->row();
        $this->assertNull($row['denied']);
        $this->assertContains('mail', PluginManager::grantOf($row['granted'])['permissions']);
        $this->reboot();
        $this->assertStringNotContainsString('permessi da rivedere', $this->get('/admin')->body());
    }

    public function testNewPermissionsAfterAnUpdateStayBlocked(): void
    {
        $file = $this->tmp . '/storage/plugins/perm-probe/perm-probe.php';
        $original = (string)file_get_contents($file);
        file_put_contents($file, (string)preg_replace('/add_action\(\'wp_ajax_nopriv_probe_mail\'.*?\}\);/s', '', $original));
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/perm-probe/scan');
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1']);
        $this->assertNotContains('mail', PluginManager::grantOf($this->row()['granted'])['permissions']);
        $this->app->plugins()->preparedFile('perm-probe', 'perm-probe.php');

        file_put_contents($file, $original);
        touch($file, time() + 10);
        clearstatcache();
        $this->assertStringContainsString('I file del plugin sono cambiati', $this->get('/admin/plugins')->body(), 'detected before running');
        $this->app->plugins()->preparedFile('perm-probe', 'perm-probe.php'); // what the next request does
        $this->assertSame(1, (int)$this->row()['changed']);
        $this->assertSame(1, (int)$this->row()['enabled'], 'still active');
        $this->assertNotContains('mail', $this->app->plugins()->enabled()[0]['granted']['permissions'], 'new permission not granted');
        $this->assertStringContainsString('permessi da rivedere', $this->get('/admin')->body());

        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/perm-probe/scan');
        $this->assertSame(0, (int)$this->row()['changed']);
        $this->reboot();
        $page = $this->get('/admin/plugins')->body();
        $this->assertStringContainsString('chiede permessi in più', $page);
        $this->assertSame(['mail'], PluginManager::permissionState($this->row())['new']);
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1', 'hosts_form' => '1', 'hosts' => ['api.probe.invalid']]);
        $this->assertContains('mail', PluginManager::grantOf($this->row()['granted'])['permissions']);
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'plugin.permissions'"));
    }

    public function testPluginsActiveBeforeTheUpdateKeepWorking(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/perm-probe/scan');
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1']);
        // As left by migration 033 on a plugin enabled with an older version.
        $this->app->db()->update('plugins', ['granted' => null, 'review' => 1], ['slug' => 'perm-probe']);
        $this->logout();

        $this->reboot();
        $this->assertStringContainsString('probe-ok', $this->get('/')->body());
        $row = $this->row();
        $this->assertSame(['public', 'visitors', 'network', 'mail', 'database', 'users'], PluginManager::grantOf($row['granted'])['permissions']);
        $this->assertSame(['api.probe.invalid'], PluginManager::grantOf($row['granted'])['hosts']);

        $this->loginAs($this->adminId);
        $this->reboot();
        $page = $this->get('/admin/plugins')->body();
        $this->assertStringContainsString('era già attivo prima dei permessi', $page);
        $this->assertStringContainsString('Conferma i permessi', $page);
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1', 'hosts_form' => '1', 'hosts' => ['api.probe.invalid']]);
        $this->assertSame(0, (int)$this->row()['review']);
    }

    public function testRevokeDisablesAndForgets(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/perm-probe/scan');
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1']);
        $this->loginAs($this->adminId, sudo: false);
        $this->assertSame(403, $this->post('/admin/plugins/perm-probe/revoke')->status());
        $this->loginAs($this->adminId);
        $this->assertSame(303, $this->post('/admin/plugins/perm-probe/revoke')->status());
        $row = $this->row();
        $this->assertSame(0, (int)$row['enabled']);
        $this->assertNull($row['granted']);
        $this->reboot();
        $this->assertStringContainsString('Approva e attiva', $this->get('/admin/plugins')->body());
    }

    public function testAmbiguousAddressesAreRefused(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/perm-probe/scan');
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1']);
        $this->logout();
        $this->assertSame(array_fill(0, 4, 'URL non valido'), $this->ajax('probe_urls')['json'], 'backslash, user@, controls and spaces never reach cURL');
    }

    public function testAttemptedPermissionsNeedTheirOwnTick(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/perm-probe/scan');
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1']);
        // "files" is not in the plugin's code: the plugin only tried it at run time.
        $this->app->db()->update('plugins', ['denied' => json_encode(['permissions' => ['files'], 'hosts' => []])], ['slug' => 'perm-probe']);
        $this->reboot();
        $page = $this->get('/admin/plugins')->body();
        $this->assertStringContainsString('tentato, non trovato nel codice', $page);
        $this->assertStringContainsString('name="grant_attempted"', $page);

        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1', 'hosts_form' => '1', 'hosts' => ['api.probe.invalid']]);
        $row = $this->row();
        $this->assertNotContains('files', PluginManager::grantOf($row['granted'])['permissions'], 'not ticked: not granted');
        $this->assertNull($row['denied'], 'and the notice goes away');

        $this->app->db()->update('plugins', ['denied' => json_encode(['permissions' => ['files'], 'hosts' => []])], ['slug' => 'perm-probe']);
        $this->post('/admin/plugins/perm-probe/enable', ['acknowledge' => '1', 'hosts_form' => '1', 'hosts' => ['api.probe.invalid'], 'grant_attempted' => '1']);
        $this->assertContains('files', PluginManager::grantOf($this->row()['granted'])['permissions']);
    }
}
