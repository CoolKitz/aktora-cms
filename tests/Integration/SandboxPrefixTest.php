<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Backup\BackupService;
use Aktora\Core\Migrator;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** 0.54: tables of sandboxed plugins have their own prefix (aeg_* in 0.54–0.55, aktora_wp_* since 0.56), recorded per plugin and dropped with it. */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class SandboxPrefixTest extends AppTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $dst = $this->tmp . '/storage/plugins';
        mkdir($dst, 0750, true);
        exec('cp -R ' . escapeshellarg(dirname(__DIR__) . '/fixtures/plugins/table-maker') . ' ' . escapeshellarg("$dst/table-maker"));
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '[tables]', 'css' => '', 'js' => '', 'head' => ''], null);
    }

    /** @return list<string> */
    private function tables(): array
    {
        $db = $this->app->db();
        return $db->driver() === 'sqlite'
            ? array_map('strval', array_column($db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"), 'name'))
            : array_map(static fn(array $r): string => (string)array_values($r)[0], $db->fetchAll('SHOW TABLES'));
    }

    /** @return array<string,string> */
    private function runPlugin(): array
    {
        $this->loginAs($this->adminId);
        $this->assertSame(303, $this->post('/admin/plugins/table-maker/scan')->status());
        $this->assertSame(303, $this->post('/admin/plugins/table-maker/enable', ['acknowledge' => '1'])->status());
        $this->assertSame(1, (int)$this->app->db()->value("SELECT enabled FROM {plugins} WHERE slug = 'table-maker'"));
        $this->logout();
        $body = $this->get('/')->body();
        $this->assertSame(1, preg_match('#<pre class="tables">(.*?)</pre>#s', $body, $m), $body);
        $out = [];
        foreach (explode("\n", html_entity_decode($m[1], ENT_QUOTES)) as $line) {
            [$k, $v] = explode(':', $line, 2);
            $out[$k] = $v;
        }
        return $out;
    }

    public function testOwnTablesWorkAndOthersAreRefused(): void
    {
        $out = $this->runPlugin();
        $this->assertSame("", $out["err"]);
        $this->assertSame(["true", "true", "1", "true"], [$out["log"], $out['insert'], $out['count'], $out['tmp']], 'dbDelta(), CREATE, INSERT, DROP of its own tables');
        $this->assertSame('true', $out['add-column'], 'ALTER TABLE ... ADD COLUMN on its own table');
        foreach (['wp-create', 'copy-users', 'rename', 'rename-table', 'drop-core', 'view', 'upper', 'reserved'] as $k) {
            $this->assertSame('false', $out[$k], $k);
        }
        $this->assertSame('NULL', $out['wp-posts']);
        $tables = $this->tables();
        $this->assertContains('aktora_wp_tm_items', $tables);
        $this->assertContains('aktora_wp_tm_log', $tables);
        $this->assertContains('aktora_pages', $tables);
        foreach (['wp_evil', 'aktora_wp_stolen', 'plugins_x', 'aktora_wp_tm_tmp', 'aktora_wp_users', 'aktora_wp_v'] as $t) {
            $this->assertNotContains($t, $tables, $t);
        }
        $this->assertSame(['aktora_wp_tm_items', 'aktora_wp_tm_log'], json_decode((string)$this->app->db()->value("SELECT data_tables FROM {plugins} WHERE slug = 'table-maker'"), true), 'a dropped table is forgotten');
        $this->assertSame('table-maker', $this->app->db()->value("SELECT plugin FROM {wp_options} WHERE option_name = 'tm_opt'"));

        $scan = json_decode((string)$this->app->db()->value("SELECT scan FROM {plugins} WHERE slug = 'table-maker'"), true);
        $this->assertContains('table-prefix', array_column($scan['warnings'], 'type'), 'tables written as wp_ are pointed out');
    }

    public function testDeleteWithDataDropsTablesAndOptions(): void
    {
        $this->runPlugin();
        $this->app->db()->insert('wp_options', ['option_name' => 'other', 'option_value' => 'j:1', 'autoload' => 'yes', 'plugin' => 'someone-else']);
        $this->loginAs($this->adminId);
        $page = $this->get('/admin/plugins')->body();
        $this->assertStringContainsString('name="with_data" value="1" checked', $page);
        $this->assertStringContainsString('2 tabelle', $page);
        $this->assertSame(303, $this->post('/admin/plugins/table-maker/delete', ['with_data' => '1'])->status());
        $tables = $this->tables();
        $this->assertNotContains('aktora_wp_tm_items', $tables);
        $this->assertNotContains('aktora_wp_tm_log', $tables);
        $this->assertNull($this->app->db()->value("SELECT option_name FROM {wp_options} WHERE option_name = 'tm_opt'"));
        $this->assertSame('other', $this->app->db()->value("SELECT option_name FROM {wp_options} WHERE plugin = 'someone-else'"));
    }

    public function testDeleteWithoutDataKeepsThem(): void
    {
        $this->runPlugin();
        $this->loginAs($this->adminId);
        $this->assertSame(303, $this->post('/admin/plugins/table-maker/delete')->status());
        $this->assertContains('aktora_wp_tm_items', $this->tables());
        $this->assertSame('table-maker', $this->app->db()->value("SELECT plugin FROM {wp_options} WHERE option_name = 'tm_opt'"));
    }

    public function testRecordsCannotBeForgedToDropOtherTables(): void
    {
        $this->app->db()->insert('plugins', ['slug' => 'forged', 'name' => 'x', 'enabled' => 0, 'updated_at' => 'now',
            'data_tables' => json_encode(['pages', 'users', 'aktora_wp_options', 'wp_posts', 'aktora_wp_users', '../x'])]);
        $this->assertSame([], $this->app->plugins()->data('forged')['tables']);
        $this->app->plugins()->remove('forged', true);
        $this->assertContains('aktora_pages', $this->tables());
        $this->assertContains('aktora_wp_options', $this->tables());
    }

    /** An installation from before 0.54: plugin tables named wp_*, 036 not applied. */
    private function legacy(bool $wordpress): void
    {
        $db = $this->app->db();
        $db->exec('DROP TABLE {wp_options}');
        $id = $db->driver() === 'mysql' ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $db->exec("CREATE TABLE wp_options (option_id $id, option_name VARCHAR(191) NOT NULL UNIQUE, option_value TEXT NOT NULL, autoload VARCHAR(20) NOT NULL DEFAULT 'yes', plugin VARCHAR(100) NULL)");
        $db->raw()->insert('wp_options', ['option_name' => 'ours', 'option_value' => 'j:1', 'autoload' => 'yes', 'plugin' => 'converto']);
        $db->raw()->insert('wp_options', ['option_name' => 'siteurl', 'option_value' => 'https://wp.example', 'autoload' => 'yes', 'plugin' => null]);
        $db->exec('CREATE TABLE wp_converto_jobs (id INTEGER)');
        $db->exec('INSERT INTO wp_converto_jobs (id) VALUES (7)');
        if ($wordpress) {
            $db->exec('CREATE TABLE wp_users (id INTEGER)');
            $db->exec('CREATE TABLE wp_posts (id INTEGER)');
        }
        $db->run("DELETE FROM {migrations} WHERE name = '036_sandbox_prefix'");
    }

    public function testMigrationMovesPluginTables(): void
    {
        $this->legacy(false);
        // Left by an update that went back: replaced by the current wp_* copy.
        $this->app->db()->exec('CREATE TABLE aktora_wp_converto_jobs (id INTEGER)');
        $this->app->migrator()->migrate();
        $this->app->settings()->reload();
        $tables = $this->tables();
        $this->assertNotContains('wp_options', $tables);
        $this->assertNotContains('wp_converto_jobs', $tables);
        $this->assertSame('7', (string)$this->app->db()->value('SELECT id FROM aktora_wp_converto_jobs'));
        $this->assertSame('converto', $this->app->db()->value("SELECT plugin FROM {wp_options} WHERE option_name = 'ours'"));
        $this->assertSame('', $this->app->settings()->get('sandbox_legacy_tables'));
        // Run again (as after restoring an older backup): nothing to do, nothing breaks.
        $this->app->db()->run("DELETE FROM {migrations} WHERE name = '036_sandbox_prefix'");
        $this->app->migrator()->migrate();
        $this->app->settings()->reload();
        $this->assertSame(2, (int)$this->app->db()->value('SELECT COUNT(*) FROM {wp_options}'));
    }

    public function testMigrationLeavesWordPressAlone(): void
    {
        $this->legacy(true);
        $this->app->migrator()->migrate();
        $this->app->settings()->reload();
        $tables = $this->tables();
        foreach (['wp_options', 'wp_users', 'wp_posts', 'wp_converto_jobs'] as $t) {
            $this->assertContains($t, $tables, $t);
        }
        $this->assertSame(['ours'], array_column($this->app->db()->fetchAll('SELECT option_name FROM {wp_options}'), 'option_name'), 'only options our plugins own');
        $this->assertSame(2, (int)$this->app->db()->value('SELECT COUNT(*) FROM wp_options'));
        $this->assertSame('["wp_converto_jobs"]', $this->app->settings()->get('sandbox_legacy_tables'));

        $declared = Migrator::declaredTables(dirname(__DIR__, 2) . '/migrations');
        foreach (['wp_options', 'wp_users', 'wp_posts', 'wp_converto_jobs'] as $t) {
            $this->assertFalse(Migrator::isOwnTable($this->app->db(), $t, $declared), "$t is not saved in backups nor touched by updates");
        }
        $this->assertTrue(Migrator::isOwnTable($this->app->db(), 'aktora_wp_options', $declared));

        $this->loginAs($this->adminId);
        $this->assertStringContainsString('wp_converto_jobs', $this->get('/admin/plugins')->body());
        $this->assertSame(303, $this->post('/admin/plugins/legacy-tables')->status());
        $this->assertSame('', $this->app->settings()->get('sandbox_legacy_tables'));
        $this->assertStringNotContainsString('wp_converto_jobs', $this->get('/admin/plugins')->body());
    }

    public function testOldBackupsGoIntoTheNewTables(): void
    {
        $legacy = new \ReflectionMethod(BackupService::class, 'legacyNames');
        $old = ['migrations' => ['035_passkey_rp'], 'tables' => ['pages', 'wp_options', 'wp_converto_jobs']];
        // Before 0.54 the tables of the plugins were wp_*: the same name the plugin tables have after the prefix.
        $this->assertSame([], $legacy->invoke(null, $old));
        $shared = ['migrations' => ['035_passkey_rp'], 'tables' => ['pages', 'wp_options', 'wp_posts', 'wp_users', 'wp_converto_jobs']];
        $skip = ['to' => '', 'owned_only' => false];
        $this->assertSame(['wp_options' => ['to' => 'wp_options', 'owned_only' => true], 'wp_posts' => $skip, 'wp_users' => $skip, 'wp_converto_jobs' => $skip], $legacy->invoke(null, $shared));
        // 0.54–0.55: the plugins' tables were aeg_*, and wp_* belonged to WordPress.
        $this->assertSame(['aeg_options' => ['to' => 'wp_options', 'owned_only' => false], 'wp_options' => $skip], $legacy->invoke(null, ['migrations' => ['036_sandbox_prefix'], 'tables' => ['aeg_options', 'wp_options']]));
        // 0.56 and later: names without the prefix, nothing to map.
        $this->assertSame([], $legacy->invoke(null, ['migrations' => ['037_table_prefix'], 'table_names' => 'unprefixed', 'tables' => ['wp_options']]));

        // The rows themselves: written as the backup holds them, read into the options table of the plugins.
        $dir = $this->tmp . '/restore-tables';
        mkdir($dir);
        file_put_contents($dir . '/wp_options.0001.json', json_encode([
            ['option_id' => 1, 'option_name' => 'ours', 'option_value' => 'j:2', 'autoload' => 'yes', 'plugin' => 'converto'],
            ['option_id' => 2, 'option_name' => 'siteurl', 'option_value' => 'x', 'autoload' => 'yes', 'plugin' => null],
        ]));
        $restore = new \ReflectionMethod(BackupService::class, 'restoreDatabase');
        $restore->invoke($this->app->backups(), $dir, $shared['tables'], $legacy->invoke(null, $shared));
        $this->assertSame([['option_name' => 'ours', 'option_value' => 'j:2']], $this->app->db()->fetchAll('SELECT option_name, option_value FROM {wp_options}'));
    }
}
