<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Database;
use Aktora\Core\Migrator;
use Aktora\Tests\AppTestCase;

/** Giro d'attacco 0.56 (prefisso delle tabelle di Aktora). */
final class Attack056Test extends AppTestCase
{
    private const MIGRATIONS = __DIR__ . '/../../migrations';

    /** The database of $this->app as a 0.55 site left it: tables without a prefix, plugin tables aeg_*. */
    private function legacy(): void
    {
        $db = $this->app->db();
        $raw = $db->raw();
        $db->run("DELETE FROM {migrations} WHERE name = '037_table_prefix'");
        if ($db->driver() === 'sqlite') {
            foreach (['ai', 'ad', 'au'] as $t) {
                $raw->exec('DROP TRIGGER IF EXISTS aktora_search_index_' . $t);
            }
            $raw->exec('DROP TABLE IF EXISTS aktora_search_fts');
        }
        foreach (Migrator::ownTables($db, Migrator::declaredTables(self::MIGRATIONS)) as $t) {
            $name = (string)$db->logical($t);
            $raw->exec('ALTER TABLE ' . $raw->quoteIdent($t) . ' RENAME TO ' . $raw->quoteIdent(str_starts_with($name, 'wp_') ? 'aeg_' . substr($name, 3) : $name));
        }
    }

    /** Placeholders live in the SQL text only: data that looks like one is stored and read back as written. */
    public function testDataLookingLikePlaceholdersStaysData(): void
    {
        $id = $this->app->pages()->create(['slug' => 'prova', 'title' => '{users} {audit_log}', 'status' => 'published', 'html' => '<p>{settings}</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $page = $this->app->pages()->find($id);
        $this->assertSame('{users} {audit_log}', $page['title'] ?? null);
        $this->assertSame('<p>{settings}</p>', $page['html'] ?? null);
        $this->app->settings()->set('site_name', '{pages}');
        $this->app->settings()->reload();
        $this->assertSame('{pages}', $this->app->settings()->get('site_name'));
    }

    /**
     * VULN (alta), corretta: un sito 0.55 e un sito 0.56 nello stesso database MySQL. Il secondo viene installato con il
     * prefisso predefinito aktora_ (l'installazione lo permette: non ci sono tabelle aktora_*). Quando il primo si
     * aggiorna alla 0.56, l'adozione dei nomi vecchi scambia le tabelle aktora_* del secondo sito per copie lasciate da
     * un ritorno indietro e le elimina.
     */
    public function testAnOlderSiteUpdatingNeverDropsTheTablesOfANewerOne(): void
    {
        if ($this->app->db()->driver() === 'sqlite') {
            // Two sites in one SQLite file is not a real case (the file lives in the storage of one site), and the
            // simulated 0.55 keeps index names that only 0.56 gives: tests/mariadb.sh runs this one.
            $this->markTestSkipped('MySQL/MariaDB');
        }
        $this->legacy();
        // A real older site applied its migrations long before the newer one was installed: without this, on a fast
        // machine both lists can carry the same dates to the second and look like a copy left by a way back.
        $this->app->db()->raw()->exec("UPDATE migrations SET applied_at = '2026-01-01 00:00:00'");
        $old = $this->app->config();
        // The newer site: its own configuration with the default prefix, same database.
        $newer = $old;
        $newer['db']['prefix'] = 'aktora_';
        $errors = [];
        $ctl = new \ReflectionMethod(\Aktora\Http\Controllers\InstallController::class, 'openDatabase');
        $accepted = $ctl->invokeArgs(new \Aktora\Http\Controllers\InstallController($this->app), [$newer['db'], &$errors]);
        $this->assertNull($accepted, 'the installer refuses aktora_: the older site will take it when it updates');
        $this->assertStringContainsString('versione precedente alla 0.56', implode(' ', $errors));
        // Another prefix is fine.
        $errors = [];
        $this->assertNotNull($ctl->invokeArgs(new \Aktora\Http\Controllers\InstallController($this->app), [['prefix' => 'sito2_'] + $newer['db'], &$errors]));

        // A site made with aktora_ all the same (by hand, or by 0.56.0 before this correction).
        $site2 = $this->makeApp($newer);
        $site2->migrator()->migrate();
        $site2->pages()->create(['slug' => 'secondo', 'title' => 'Secondo sito', 'status' => 'published', 'html' => '<p>2</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        unset($old['db']['prefix']);
        $site1 = $this->makeApp($old);
        try {
            $site1->migrator()->migrate();
            $this->fail('the older site must not take the names of the other one');
        } catch (\Aktora\Core\LegacyTablesConflict) {
            // refused: the update goes back (manual: the page runs the rescue; automatic: the check fails)
        }
        $this->assertSame('Secondo sito', $site2->db()->value("SELECT title FROM {pages} WHERE slug = 'secondo'"), 'the newer site keeps its pages');
        $this->assertContains('pages', $site1->db()->allTables(), 'nothing of the older site was renamed');
        // Served by hand (FTP update): a page that says so, never the pages of the other site.
        $r = $site1->handle(\Aktora\Core\Request::fromGlobals(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/secondo', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'], [], [], [], []));
        $this->assertSame(503, $r->status());
        $this->assertStringNotContainsString('Secondo sito', $r->body());
    }

    /**
     * VULN (bassa), corretta: l'adozione dei nomi vecchi prende tutte le tabelle aeg_* del database come tabelle dei plugin,
     * anche quelle di un'altra applicazione che usa lo stesso prefisso: da lì finiscono nei backup e sono leggibili
     * dai plugin con il permesso "database".
     */
    public function testAdoptionTakesOnlyTheTablesOfOurPlugins(): void
    {
        $this->legacy();
        $raw = $this->app->db()->raw();
        $raw->exec('CREATE TABLE aeg_ordini (id INTEGER)');
        $config = $this->app->config();
        unset($config['db']['prefix']);
        $app = $this->makeApp($config);
        $app->migrator()->migrate();
        $tables = $app->db()->allTables();
        $this->assertContains('aeg_ordini', $tables, 'a table no plugin of ours created is not ours');
        $this->assertNotContains('aktora_wp_ordini', $tables);
    }

    /** The prefix of the plugins can never be the prefix of another installation (one word, one underscore). */
    public function testNoPrefixOverlapsThePluginTablesOfAnother(): void
    {
        foreach (['aktora_wp_', 'aktorawp_x_', 'sito_wp_'] as $p) {
            $this->assertFalse(Database::validPrefix($p), $p);
        }
        $other = new Database(['driver' => 'sqlite', 'sqlite_path' => ':memory:', 'prefix' => 'sito2_']);
        $this->assertFalse(str_starts_with($other->table('users'), $this->app->db()->pluginPrefix()));
    }
}
