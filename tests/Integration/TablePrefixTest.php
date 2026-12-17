<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\App;
use Aktora\Core\Database;
use Aktora\Core\Migrator;
use Aktora\Tests\AppTestCase;

/** 0.56: every table of Aktora carries a prefix (aktora_ by default), chosen at installation. */
final class TablePrefixTest extends AppTestCase
{
    private const MIGRATIONS = __DIR__ . '/../../migrations';

    /** @return list<string> */
    private function tables(?Database $db = null): array
    {
        return ($db ?? $this->app->db())->allTables();
    }

    /** The same database as $this->app, with another configuration of the tables. */
    private function appWith(?string $prefix): App
    {
        $config = $this->app->config();
        unset($config['db']['prefix']);
        if ($prefix !== null) {
            $config['db']['prefix'] = $prefix;
        }
        return $this->makeApp($config);
    }

    /**
     * Turns the database of $this->app into one of 0.55: tables without a prefix, plugin tables aeg_*, the search
     * tables of SQLite with their old names, 037 not applied.
     */
    private function makeLegacy(): void
    {
        $db = $this->app->db();
        $raw = $db->raw();
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Casa', 'status' => 'published', 'html' => '<p>finocchio selvatico</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $db->exec('CREATE TABLE {wp_converto_jobs} (id INTEGER)');
        $db->exec('INSERT INTO {wp_converto_jobs} (id) VALUES (7)');
        $db->insert('wp_options', ['option_name' => 'ours', 'option_value' => 'j:1', 'autoload' => 'yes', 'plugin' => 'converto']);
        $db->insert('plugins', ['slug' => 'converto', 'name' => 'Converto', 'enabled' => 0, 'updated_at' => 'now', 'data_tables' => json_encode(['aeg_converto_jobs'])]);
        $db->run("DELETE FROM {migrations} WHERE name = '037_table_prefix'");
        $sqlite = $db->driver() === 'sqlite';
        if ($sqlite) {
            foreach (['ai', 'ad', 'au'] as $t) {
                $raw->exec('DROP TRIGGER IF EXISTS aktora_search_index_' . $t);
            }
            $raw->exec('DROP TABLE IF EXISTS aktora_search_fts');
        }
        $map = [];
        foreach (Migrator::ownTables($db, Migrator::declaredTables(self::MIGRATIONS)) as $t) {
            $name = (string)$db->logical($t);
            $map[$t] = str_starts_with($name, 'wp_') ? 'aeg_' . substr($name, 3) : $name;
        }
        foreach ($map as $old => $new) {
            $raw->exec('ALTER TABLE ' . $raw->quoteIdent($old) . ' RENAME TO ' . $raw->quoteIdent($new));
        }
        if ($sqlite) {
            // 0.55 named its indexes without the prefix too (in SQLite those names belong to the whole file).
            foreach ($raw->fetchAll("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND name LIKE 'aktora\\_idx\\_%' ESCAPE '\\' AND sql IS NOT NULL") as $ix) {
                $bare = substr((string)$ix['name'], strlen('aktora_'));
                $raw->exec('DROP INDEX ' . $raw->quoteIdent((string)$ix['name']));
                $raw->exec((string)preg_replace('/INDEX\s+"?aktora_' . $bare . '"?/', 'INDEX ' . $bare, (string)$ix['sql'], 1));
            }
            $raw->exec("CREATE VIRTUAL TABLE search_fts USING fts5(title, description, body, content='search_index', content_rowid='page_id', tokenize='unicode61 remove_diacritics 2')");
            $raw->exec('CREATE TRIGGER search_index_ai AFTER INSERT ON search_index BEGIN INSERT INTO search_fts(rowid, title, description, body) VALUES (new.page_id, new.title, new.description, new.body); END');
            $raw->exec("INSERT INTO search_index (page_id, lang, title, description, body, signature) VALUES (1, 'it', 'Casa', '', 'finocchio selvatico', 'x')");
        }
    }

    public function testPrefixRules(): void
    {
        foreach (['aktora_', 'sito2_', 'ab_', 'x1_'] as $ok) {
            $this->assertTrue(Database::validPrefix($ok), $ok);
        }
        foreach (['', 'aktora', 'wp_', 'aeg_', 'a_', '1a_', 'Aktora_', 'ae gis_', 'aktora__', 'my_site_', 'abcdefghijklmnopq_', 'a-b_'] as $bad) {
            $this->assertFalse(Database::validPrefix($bad), $bad);
        }
        $this->expectException(\InvalidArgumentException::class);
        new Database(['driver' => 'sqlite', 'sqlite_path' => ':memory:', 'prefix' => 'wp_']);
    }

    public function testFreshTablesCarryThePrefix(): void
    {
        $tables = $this->tables();
        foreach (['aktora_users', 'aktora_pages', 'aktora_migrations', 'aktora_wp_options', 'aktora_settings'] as $t) {
            $this->assertContains($t, $tables, $t);
        }
        foreach ($tables as $t) {
            $this->assertStringStartsWith('aktora_', $t, 'no table of Aktora without the prefix');
        }
        // Plugin tables live after "wp_": no table of Aktora may start like that, or plugins would reach it.
        foreach (Migrator::declaredTables(self::MIGRATIONS) as $t) {
            $this->assertTrue($t === 'wp_options' || !str_starts_with($t, 'wp_'), $t);
        }
        $this->assertSame('{x}', $this->app->db()->raw()->sql('{x}'), 'raw SQL keeps braces');
        $this->assertSame("'{}' aktora_pages", $this->app->db()->sql("'{}' {pages}"));
    }

    public function testLegacyInstallationTakesThePrefix(): void
    {
        $this->makeLegacy();
        $this->assertContains('pages', $this->tables());
        $app = $this->appWith(null);
        $app->migrator()->migrate();
        $tables = $this->tables($app->db());
        foreach (['pages', 'users', 'migrations', 'aeg_options', 'aeg_converto_jobs', 'search_index', 'search_fts'] as $t) {
            $this->assertNotContains($t, $tables, $t);
        }
        $this->assertSame('Casa', $app->db()->value("SELECT title FROM {pages} WHERE slug = 'home'"));
        $this->assertSame(7, (int)$app->db()->value('SELECT id FROM {wp_converto_jobs}'));
        $this->assertSame('converto', $app->db()->value("SELECT plugin FROM {wp_options} WHERE option_name = 'ours'"));
        $this->assertSame(['aktora_wp_converto_jobs'], json_decode((string)$app->db()->value("SELECT data_tables FROM {plugins} WHERE slug = 'converto'"), true));
        $this->assertSame(['tables' => ['aktora_wp_converto_jobs'], 'options' => 1], ['tables' => $app->plugins()->data('converto')['tables'], 'options' => $app->plugins()->data('converto')['options']]);
        if ($app->db()->driver() === 'sqlite') {
            $this->assertSame(1, (int)$app->db()->value("SELECT COUNT(*) FROM {search_fts} WHERE {search_fts} MATCH 'finocchio'"), 'the search index came along');
            $this->assertSame(0, (int)$app->db()->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'search_index_%'"));
            $app->db()->run("UPDATE {search_index} SET body = 'carciofo' WHERE page_id = 1");
            $this->assertSame(1, (int)$app->db()->value("SELECT COUNT(*) FROM {search_fts} WHERE {search_fts} MATCH 'carciofo'"), 'triggers on the new names');
        }
        // Nothing left to adopt: running again changes nothing.
        $this->assertSame([], $app->migrator()->adoptLegacy());
    }

    /**
     * The way back to 0.55 after the tables took the prefix: 0.55 makes its tables again from the shape it saved
     * before the update (SchemaSnapshot, the copy of 0.55 or of this version), then restores its backup.
     */
    public function testTheWayBackTo055CanMakeItsTablesAgain(): void
    {
        $this->makeLegacy();
        $db = $this->app->db();
        $legacyTables = array_values(array_filter($db->allTables(), static fn(string $t): bool => !str_starts_with($t, 'aktora_') && !str_starts_with($t, 'search_fts') && $t !== 'other_app'));
        $snapshot = \Aktora\Update\SchemaSnapshot::capture($db->raw(), $legacyTables);
        $this->assertArrayHasKey('pages', $snapshot);
        $app = $this->appWith(null);
        $app->migrator()->migrate();
        $this->assertNotContains('pages', $app->db()->allTables());
        if ($app->db()->driver() === 'sqlite') {
            $this->assertSame(0, (int)$app->db()->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name LIKE 'idx\\_%' ESCAPE '\\'"), 'old index names are free again');
        }
        // As the rescue of 0.55 does it: tables recreated from the snapshot (none of them is there any more).
        \Aktora\Update\SchemaSnapshot::restore($app->db()->raw(), $snapshot, []);
        $tables = $app->db()->allTables();
        foreach (['pages', 'users', 'settings', 'migrations'] as $t) {
            $this->assertContains($t, $tables, "$t made again");
        }
        // And the next update: the renamed copy is recognised as left over (same migrations), the 0.55 tables
        // take the names again.
        $raw = $app->db()->raw();
        foreach ($app->db()->raw()->fetchAll('SELECT name, applied_at FROM aktora_migrations') as $row) {
            if ($row['name'] !== '037_table_prefix') {
                $raw->insert('migrations', $row);
            }
        }
        $raw->run("INSERT INTO pages (slug, title, status, html, css, js, head, created_at, updated_at) VALUES ('ritorno', 'Ritorno', 'draft', '', '', '', '', '2026-01-01', '2026-01-01')");
        $again = $this->appWith(null);
        $again->migrator()->migrate();
        $this->assertSame('Ritorno', $again->db()->value("SELECT title FROM {pages} WHERE slug = 'ritorno'"));
        $this->assertNotContains('pages', $again->db()->allTables());
    }

    public function testLeftoversOfAWayBackGiveWayToTheCurrentTables(): void
    {
        $this->makeLegacy();
        // 0.56 renamed the tables, then went back to 0.55, which put its own tables back from the backup.
        $raw = $this->app->db()->raw();
        $raw->exec('CREATE TABLE aktora_pages (id INTEGER)');
        $raw->exec('CREATE TABLE aktora_migrations AS SELECT * FROM migrations');
        $raw->exec('CREATE TABLE aktora_wp_converto_jobs (id INTEGER)');
        $app = $this->appWith(null);
        $app->migrator()->migrate();
        $this->assertSame('Casa', $app->db()->value("SELECT title FROM {pages} WHERE slug = 'home'"));
        $this->assertSame(7, (int)$app->db()->value('SELECT id FROM {wp_converto_jobs}'));
        $this->assertNotContains('pages', $this->tables($app->db()));
    }

    public function testTablesWithTheNewNamesOfAnotherSiteStopTheAdoption(): void
    {
        $this->makeLegacy();
        $raw = $this->app->db()->raw();
        // Not a copy of ours: its own list of migrations, applied at other moments.
        $raw->exec('CREATE TABLE aktora_migrations AS SELECT * FROM migrations');
        $raw->exec("UPDATE aktora_migrations SET applied_at = '2020-01-01 00:00:00'");
        $raw->exec('CREATE TABLE aktora_pages (id INTEGER)');
        $app = $this->appWith(null);
        try {
            $app->migrator()->migrate();
            $this->fail('LegacyTablesConflict expected');
        } catch (\Aktora\Core\LegacyTablesConflict) {
        }
        $tables = $this->tables($app->db());
        $this->assertContains('pages', $tables, 'nothing renamed');
        $this->assertContains('aktora_pages', $tables, 'nothing dropped');
        $this->assertSame('Casa', $raw->value("SELECT title FROM pages WHERE slug = 'home'"));
    }

    public function testAnotherApplicationsMigrationsTableIsNotAdopted(): void
    {
        $file = $this->tmp . '/storage/laravel.sqlite';
        $pdo = new \PDO('sqlite:' . $file);
        $pdo->exec('CREATE TABLE migrations (id INTEGER PRIMARY KEY, migration VARCHAR(191), name VARCHAR(191))');
        $pdo->exec("INSERT INTO migrations (migration, name) VALUES ('2014_10_12_000000_create_users_table', '2014_10_12_000000_create_users_table')");
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT)');
        $pdo->exec('CREATE TABLE pages (id INTEGER PRIMARY KEY)');
        $db = new Database(['driver' => 'sqlite', 'sqlite_path' => $file]);
        $this->assertTrue($db->legacyNames());
        (new Migrator($db, self::MIGRATIONS))->migrate();
        $tables = $db->allTables();
        foreach (['migrations', 'users', 'pages'] as $t) {
            $this->assertContains($t, $tables, "$t of Laravel stays");
        }
        $this->assertSame(1, (int)$db->raw()->value('SELECT COUNT(*) FROM migrations'));
        $this->assertContains('aktora_users', $tables);
        $this->assertSame([], $db->raw()->fetchAll('SELECT * FROM users'));
    }

    public function testANewInstallationNeverAdoptsTablesOfAnOlderAktora(): void
    {
        // A 0.55 site in the database; another site is installed beside it with its own prefix.
        $this->makeLegacy();
        $second = $this->appWith('sito2_');
        $second->migrator()->migrate();
        $tables = $this->tables($second->db());
        $this->assertContains('pages', $tables, 'the older site keeps its tables');
        $this->assertContains('aeg_converto_jobs', $tables);
        $this->assertContains('sito2_pages', $tables);
        $this->assertNull($second->db()->value("SELECT title FROM {pages} WHERE slug = 'home'"));
    }

    public function testTwoSitesShareADatabase(): void
    {
        $second = $this->appWith('sito2_');
        $second->migrator()->migrate();
        $this->app->pages()->create(['slug' => 'uno', 'title' => 'Uno', 'status' => 'published', 'html' => '<p>1</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $second->pages()->create(['slug' => 'due', 'title' => 'Due', 'status' => 'published', 'html' => '<p>2</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $this->assertSame(['uno'], array_column($this->app->db()->fetchAll('SELECT slug FROM {pages}'), 'slug'));
        $this->assertSame(['due'], array_column($second->db()->fetchAll('SELECT slug FROM {pages}'), 'slug'));
        $declared = Migrator::declaredTables(self::MIGRATIONS);
        foreach (Migrator::ownTables($second->db(), $declared) as $t) {
            $this->assertStringStartsWith('sito2_', $t);
        }
        $this->assertFalse(Migrator::isOwnTable($second->db(), 'aktora_pages', $declared));
        $this->assertSame('sito2_wp_', $second->db()->pluginPrefix());

        // A backup of the second site goes into the first one: tables are named without the prefix.
        $path = $second->backups()->create('Password-Del-Backup-1');
        $dir = $this->tmp . '/estratto';
        mkdir($dir);
        $manifest = \Aktora\Backup\ArchiveReader::extract($path, $dir, 'Password-Del-Backup-1', null);
        $this->assertSame('unprefixed', $manifest['table_names']);
        $this->assertContains('pages', $manifest['tables']);
        foreach ($manifest['tables'] as $t) {
            $this->assertStringStartsNotWith('sito2_', (string)$t);
            $this->assertStringStartsNotWith('aktora_', (string)$t);
        }
        copy($path, $this->app->backups()->dir() . '/' . basename($path));
        $this->app->backups()->restore(basename($path), 'Password-Del-Backup-1');
        $this->assertSame(['due'], array_column($this->app->db()->fetchAll('SELECT slug FROM {pages}'), 'slug'));
        $this->assertSame(['due'], array_column($second->db()->fetchAll('SELECT slug FROM {pages}'), 'slug'), 'the second site is untouched');
    }

    /** SQL of Aktora names its tables with {placeholders}: a bare name would miss the prefix. */
    public function testNoBareTableNamesInTheSqlOfAktora(): void
    {
        $names = array_merge(Migrator::declaredTables(self::MIGRATIONS), ['migrations', 'search_fts']);
        $pattern = '/(\b(FROM|JOIN|INTO|UPDATE|TABLE|EXISTS|REFERENCES|ON)\s+[`"]?|table_info\(|SHOW\s+COLUMNS\s+FROM\s+)(' . implode('|', array_map('preg_quote', $names)) . ')\b(?![{])/';
        // Names that are meant as written: the "migrations" of 0.55 that adoptLegacy looks for, and the wp_options
        // of the plugins of 0.53 and older (and of a WordPress sharing the database), moved by 034 and 036.
        $allowed = ['Migrator.php' => ['FROM migrations', 'FROM plugins'], 'InstallController.php' => ['FROM migrations'], '034_plugin_option_owner.php' => ['TABLE wp_options', 'table_info(wp_options'], '036_sandbox_prefix.php' => ['FROM wp_options']];
        $found = [];
        $files = array_merge(glob(self::MIGRATIONS . '/*.php') ?: [], iterator_to_array(new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src')), '/\.php$/'), false));
        foreach ($files as $file) {
            $file = (string)$file;
            foreach (file($file) ?: [] as $n => $line) {
                $code = ltrim($line);
                if (str_starts_with($code, '//') || str_starts_with($code, '*') || str_starts_with($code, '/*')) {
                    continue;
                }
                if (preg_match($pattern, $line, $m) === 1 && !in_array(trim($m[0]), $allowed[basename($file)] ?? [], true)) {
                    $found[] = basename($file) . ':' . ($n + 1) . ' ' . trim($m[0]);
                }
            }
        }
        $this->assertSame([], $found);
    }
}
