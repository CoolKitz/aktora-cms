<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/**
 * Attack round on 0.49.0 (site search on the database's full-text index).
 * testVuln… fail while the weakness exists; the others pass for what held up.
 * SQLite: vendor/bin/phpunit --filter Attack049Test
 * MariaDB: AKTORA_TEST_DB=mysql://root:pw@127.0.0.1:port vendor/bin/phpunit --filter Attack049Test
 */
final class Attack049Test extends AppTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->tools()->save('search', true, ['quick_max' => 10, 'placeholder' => '', 'excluded' => []]);
    }

    /** @param array<string,mixed> $extra */
    private function page(string $slug, string $title, string $html, array $extra = []): int
    {
        return $this->app->pages()->create($extra + [
            'title' => $title, 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'translation_group' => null,
            'head' => '', 'html' => $html, 'css' => '', 'js' => '', 'meta_title' => '', 'meta_description' => '',
            'og_title' => '', 'og_description' => '', 'og_image_id' => null, 'og_type' => 'website', 'jsonld' => null, 'no_index' => 0,
        ], $this->adminId);
    }

    /** @param array<string,mixed> $data */
    private function change(int $id, array $data): void
    {
        $this->app->pages()->update($id, $data, $this->adminId);
        $this->app->pageCache()->clear();
    }

    /** @return list<string> */
    private function found(string $query, ?string $lang = null): array
    {
        return array_column($this->app->search()->search($query, 20, 0, $lang)['results'], 'slug');
    }

    private function visitor(string $path, string $ip = '198.51.100.9'): Response
    {
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost',
            'REMOTE_ADDR' => $ip, 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'Mozilla/5.0'];
        $query = [];
        $q = parse_url($path, PHP_URL_QUERY);
        if (is_string($q)) {
            parse_str($q, $query);
        }
        return $this->app->handle(Request::fromGlobals($server, $query, [], [], [], $this->app->config()));
    }

    /** An AFTER INSERT trigger on search_index running $statement (new.* available). */
    private function trigger(string $name, string $statement): void
    {
        $this->app->db()->exec($this->mysql()
            ? "CREATE TRIGGER $name AFTER INSERT ON {search_index} FOR EACH ROW $statement"
            : "CREATE TRIGGER $name AFTER INSERT ON {search_index} BEGIN $statement; END");
    }

    private function mysql(): bool
    {
        return $this->app->db()->driver() === 'mysql';
    }

    // ---- findings ------------------------------------------------------------------------------------------------

    /**
     * Race: a sync reads the list of pages that may be found, the admin takes one of them offline (page saved, page
     * cache cleared: the "in step" mark is not there yet, so nothing is lost), then the sync finishes and writes the
     * mark. The row of the page taken offline stays, and query() never looks at pages.status / no_index again: the
     * page's title and text are served until the next change anywhere on the site. Simulated deterministically with a
     * trigger that takes page B offline while the sync is writing page A's row.
     */
    public function testVulnPageTakenOfflineDuringASyncStaysSearchable(): void
    {
        $a = $this->page('pubblica', 'Pubblica', '<p>Testo normale</p>');
        $b = $this->page('ritirata', 'Comunicato ritirato', '<p>Fusione segretissima con Rossi Spa</p>');
        $this->assertSame(['ritirata'], $this->found('segretissima'));
        // Page A changes: the next search must rebuild its row.
        $this->change($a, ['html' => '<p>Testo normale aggiornato</p>']);
        $db = $this->app->db();
        // The admin's "take offline" lands while the sync is between reading the pages and writing its mark.
        $this->trigger('att049_race', "UPDATE {pages} SET status = 'draft' WHERE id = $b AND new.page_id = $a");
        $this->found('aggiornato');
        $db->exec('DROP TRIGGER att049_race');
        $this->assertSame('draft', (string)$db->value('SELECT status FROM {pages} WHERE id = ?', [$b]));
        // (the admin's request cleared the page cache at that moment: the mark did not exist yet, nothing to clear)
        $leak = $this->visitor('/cerca.json?q=segretissima');
        $this->assertStringNotContainsString('segretissima', $leak->body(), 'a page taken offline must not be found: ' . $leak->body());
        $this->assertSame([], $this->found('segretissima'), 'still served by the index, until the next change anywhere');
    }

    /** Same race with "noindex" (thank-you pages, landing pages for one client). */
    public function testVulnPageSetNoindexDuringASyncStaysSearchable(): void
    {
        $a = $this->page('altra', 'Altra', '<p>uno</p>');
        $b = $this->page('grazie', 'Grazie', '<p>Codice sconto riservato XQ77ZETA</p>');
        $this->assertSame(['grazie'], $this->found('xq77zeta'));
        $this->change($a, ['html' => '<p>due</p>']);
        $db = $this->app->db();
        $this->trigger('att049_race2', "UPDATE {pages} SET no_index = 1 WHERE id = $b AND new.page_id = $a");
        $this->found('due');
        $db->exec('DROP TRIGGER att049_race2');
        $this->assertSame([], $this->found('xq77zeta'));
    }

    /**
     * The signature holds updated_at (to the second) and the LENGTH of the HTML, not the HTML: a second edit in the same
     * second that keeps the length (a price, a phone number, a name, one word swapped for another of the same
     * length: typical of the AI tools and of quick "save, fix, save") leaves the index on the first text forever.
     */
    public function testVulnSameSecondSameLengthEditKeepsTheOldTextInTheIndex(): void
    {
        for ($try = 0; $try < 5; $try++) {
            usleep((int)(1_000_000 - (microtime(true) - floor(microtime(true))) * 1_000_000) + 20_000);
            $id = $this->page('listino-' . $try, 'Listino', '<p>Prezzo riservato vecchio 100</p>');
            $this->found('prezzo');
            $before = (string)$this->app->db()->value('SELECT updated_at FROM {pages} WHERE id = ?', [$id]);
            $this->change($id, ['html' => '<p>Prezzo riservato attuale 900</p>']);
            if ((string)$this->app->db()->value('SELECT updated_at FROM {pages} WHERE id = ?', [$id]) === $before) {
                break;
            }
            $this->app->pages()->delete($id);
            $this->app->pageCache()->clear();
        }
        $this->assertSame([], $this->found('vecchio'), 'the replaced text must not be found');
        $this->assertCount(1, $this->found('attuale'), 'the current text must be found');
    }

    /**
     * Every result's snippet folds the page's whole indexed body (up to 200,000 characters) in PHP at query time, and
     * the SQL carries every body through the sort: a common word on a site with long pages costs ~0.6 s of CPU per
     * /cerca request (20 results), 60 a minute per address. The older engine kept the folded text precomputed and
     * capped at 60,000 characters.
     */
    public function testVulnOneSearchOnLongPagesIsCheap(): void
    {
        $body = '<p>' . str_repeat('parola comune nel testo lungo della pagina ', 4600) . '</p>';
        for ($i = 0; $i < 20; $i++) {
            $this->page('lunga-' . $i, 'Lunga ' . $i, $body);
        }
        $this->assertSame(0, $this->app->searchIndex()->sync(120.0));
        $t = microtime(true);
        $r = $this->app->search()->search('comune', 20);
        $spent = microtime(true) - $t;
        $this->assertSame(20, $r['total']);
        $this->assertLessThan(0.25, $spent, sprintf('one visitor search took %.2fs of CPU', $spent));
    }

    /**
     * Search::fold() turns ß into s and ø into o; FTS5's unicode61 (and InnoDB's collation) do not, and SQLite's
     * Unicode tables fold neither Georgian Mtavruli nor Adlam capitals: typing the very word that is on the page finds
     * nothing (the older engine folded both sides alike and found it).
     */
    public function testVulnTheExactWordOnThePageIsFound(): void
    {
        $this->page('citta', 'Città', '<p>Straße di København, ærø</p>');
        $this->assertSame(['citta'], $this->found('Straße'));
        $this->assertSame(['citta'], $this->found('København'));
        $this->assertSame(['citta'], $this->found('Ærø'));
    }

    /**
     * MySQL/MariaDB: a word with an apostrophe goes to LIKE with the apostrophe turned into a space, so "l'acqua" looks
     * for "l acqua" and never finds "l'acqua" or "l’acqua". (Holds on SQLite.)
     */
    public function testVulnWordWithApostropheIsFound(): void
    {
        $this->page('acqua', 'Acqua', "<p>Il ciclo dell'acqua e l’acqua piovana</p>");
        $this->assertSame(['acqua'], $this->found("dell'acqua"));
        $this->assertSame(['acqua'], $this->found('l’acqua'));
    }

    // ---- what held -----------------------------------------------------------------------------------------------

    public function testOperatorsWildcardsAndBrokenInputNeverError(): void
    {
        $this->page('logica', 'Logica', '<p>alfa beta gamma 50% a_b</p>');
        $queries = ['"', '""*', '*', '^alfa', 'NEAR(alfa beta, 1)', 'title:alfa', '{title body}:alfa', '- alfa', 'alfa OR beta', 'NOT alfa',
            '+alfa -beta', '>alfa <beta', '~alfa', '"alfa beta"@3', '(alfa)', 'alfa*', '%', '_', '\\', "''", "l'", '50%', 'a_b', '%%%%',
            "\0alfa", "\xC3\x28", "\xff\xfe", "\xED\xA0\x80", str_repeat('a', 300), str_repeat('ab ', 200), str_repeat('é', 200),
            'ᲐᲑᲒ', '𞤀𞤁', 'ﬁne', 'Ⅻ', "a\u{0301}bc", "\u{202E}alfa", "\u{200B}alfa", '١٢٣', '𝐚𝐛𝐜', 'ab' . str_repeat("\u{0301}", 50)];
        foreach ($queries as $q) {
            $this->app->search()->search($q, 20);
        }
        $this->assertSame([], $this->found('%'), 'LIKE wildcards are not wildcards');
        $this->assertSame([], $this->found('a_'));
        $this->assertSame([], $this->found('title:alfa'), 'no column filter');
        foreach (['%C3%28', '%FF', '%00alfa', '%22%2A', '%ED%A0%80', '%2Balfa+-beta', 'NEAR%28alfa%29'] as $i => $raw) {
            $this->assertSame(200, $this->visitor('/cerca.json?q=' . $raw, '198.51.100.' . (20 + $i))->status(), $raw);
            $this->assertSame(200, $this->visitor('/cerca?q=' . $raw . '&pagina=99999999999', '198.51.100.' . (40 + $i))->status(), $raw);
        }
        $this->assertSame(200, $this->visitor('/cerca.json?q[]=alfa', '198.51.100.60')->status());
        $this->assertSame(200, $this->visitor('/cerca?q[]=alfa&pagina[]=1', '198.51.100.61')->status());
    }

    public function testHiddenPagesNeverShowUpInResultsCountsOrSnippets(): void
    {
        $this->page('pubblica', 'Pubblica', '<p>zafferano pubblico</p>');
        $this->page('bozza', 'Bozza', '<p>zafferano bozza</p>', ['status' => 'draft']);
        $this->page('programmata', 'Programmata', '<p>zafferano futuro</p>', ['status' => 'draft', 'publish_at' => gmdate('Y-m-d H:i:s', time() + 3600)]);
        $this->page('nascosta', 'Nascosta', '<p>zafferano invisibile</p>', ['no_index' => 1]);
        $this->page('404', 'Non trovata', '<p>zafferano 404</p>');
        $prot = $this->page('protetta', 'Protetta', '<p>zafferano riservato</p>');
        $this->app->pageAccess()->setPassword($prot, 'Segreta-123!');
        $excl = $this->page('esclusa', 'Esclusa', '<p>zafferano escluso</p>');
        $this->app->tools()->save('search', true, ['quick_max' => 10, 'placeholder' => '', 'excluded' => [$excl]]);
        $this->page('english', 'English', '<p>zafferano english</p>', ['lang' => 'en']);
        $gone = $this->page('cancellata', 'Cancellata', '<p>zafferano cancellato</p>');
        $this->found('zafferano');
        $this->app->pages()->delete($gone);
        $this->app->pageCache()->clear();
        $this->assertSame(['english', 'pubblica'], $this->found('zafferano'));
        $this->assertSame(['pubblica'], $this->found('zafferano', 'it'));
        $json = json_decode($this->visitor('/cerca.json?q=zafferano')->body(), true);
        $this->assertSame(2, $json['total']);
        $html = $this->visitor('/cerca?q=zafferano', '198.51.100.10')->body();
        foreach (['bozza', 'futuro', 'invisibile', 'riservato', 'escluso', 'cancellato', 'zafferano 404'] as $w) {
            $this->assertStringNotContainsString($w, $html, $w);
        }
        foreach (['bozza', 'futuro', 'invisibile', 'riservato', 'escluso', 'cancellato'] as $w) {
            $this->assertSame([], $this->found($w), $w);
        }
    }

    /** Protection and exclusion are checked live, so the counts do not leak either, even with the index out of step. */
    public function testPasswordSetWithoutAnyCacheClearIsHiddenAndNotCounted(): void
    {
        $id = $this->page('listino', 'Listino', '<p>tariffario</p>');
        $this->page('altro', 'Altro', '<p>tariffario pubblico</p>');
        $this->assertCount(2, $this->found('tariffario'));
        $this->app->db()->update('pages', ['access_hash' => 'x'], ['id' => $id]);
        $r = $this->app->search()->search('tariffario', 20);
        $this->assertSame(1, $r['total']);
        $this->assertSame(['altro'], array_column($r['results'], 'slug'));
    }

    /** While another request holds the sync lock, the older engine answers, with the same filters, without waiting. */
    public function testFallbackWhileTheLockIsHeldKeepsTheFilters(): void
    {
        $this->page('pubblica', 'Pubblica', '<p>rosmarino</p>');
        $prot = $this->page('protetta', 'Protetta', '<p>rosmarino riservato</p>');
        $this->app->pageAccess()->setPassword($prot, 'Segreta-123!');
        $this->page('bozza', 'Bozza', '<p>rosmarino bozza</p>', ['status' => 'draft']);
        $this->app->pageCache()->clear();
        $lock = fopen($this->app->storageDir() . '/cache/search-sync.lock', 'c');
        $this->assertNotFalse($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $t = microtime(true);
            $this->assertSame(1, $this->app->searchIndex()->sync(5.0), 'does not wait for the lock');
            $this->assertSame(['pubblica'], $this->found('rosmarino'));
            $this->assertLessThan(1.0, microtime(true) - $t);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->assertSame(['pubblica'], $this->found('rosmarino'));
    }

    public function testTitlesDescriptionsAndTextAreEscapedInResults(): void
    {
        $this->page(
            'xss',
            '<script>alert(1)</script>Origano',
            '<p>&lt;img src=x onerror=alert(3)&gt; origano <b onclick="x">grassetto</b></p>',
            ['meta_description' => '"><svg onload=alert(2)> origano']
        );
        $this->page('xss2', 'Due', '<p>altro</p>', ['meta_description' => '<iframe src=javascript:alert(4)> origano']);
        $html = $this->visitor('/cerca?q=origano')->body();
        foreach (['<script>alert(1)', '<img src=x', '<svg onload', '<iframe', 'onclick'] as $bad) {
            $this->assertStringNotContainsString($bad, $html, $bad);
        }
        $this->assertStringContainsString('<mark>origano</mark>', $html);
        $json = $this->visitor('/cerca.json?q=origano', '198.51.100.11');
        $this->assertStringStartsWith('application/json', (string)$json->header('Content-Type'));
        $this->assertSame('no-store', $json->header('Cache-Control'));
    }

    public function testReindexNeedsTheRightUserATokenAndAPost(): void
    {
        $this->page('pagina', 'Pagina', '<p>basilico</p>');
        $this->app->searchIndex()->clear();
        $rows = fn(): int => (int)$this->app->db()->value('SELECT COUNT(*) FROM {search_index}');
        // visitor
        $this->post('/admin/tools/search/reindex');
        $this->assertSame(0, $rows(), 'a visitor cannot rebuild');
        $this->loginAs($this->createUser(Roles::EDITOR, 'editor'));
        $this->assertSame(403, $this->post('/admin/tools/search/reindex')->status());
        $this->assertSame(403, $this->get('/admin/tools/search')->status(), 'nor see the status');
        $this->assertSame(0, $rows());
        $this->loginAs($this->adminId);
        $this->assertSame(419, $this->post('/admin/tools/search/reindex', [], false)->status(), 'no token');
        $this->assertNotSame(303, $this->request('POST', '/admin/tools/search/reindex', ['_token' => $this->app->csrf()->token()], ['Origin' => 'https://evil.example'])->status(), 'foreign Origin');
        $this->assertSame(0, $rows());
        $this->assertNotSame(303, $this->get('/admin/tools/search/reindex')->status(), 'GET does nothing');
        $this->assertSame(0, $rows());
        $this->assertSame(303, $this->post('/admin/tools/search/reindex')->status());
        $this->assertSame(1, $rows());
    }

    /** SQLite: the external-content FTS5 table agrees with search_index after every kind of churn. */
    public function testFts5StaysConsistentThroughChurnAndRollbacks(): void
    {
        if ($this->mysql()) {
            $this->markTestSkipped('FTS5 only');
        }
        $db = $this->app->db();
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $ids[] = $this->page('p' . $i, 'Pagina ' . $i, '<p>timo ' . $i . '</p>');
        }
        $this->found('timo');
        // (a different length on purpose: '<p>salvia</p>' has the length of '<p>timo 0</p>' and, saved in the same
        // second, is the signature collision of testVulnSameSecondSameLengthEdit… — it first showed up here by chance)
        $this->change($ids[0], ['html' => '<p>salvia fresca</p>']);
        $this->change($ids[1], ['status' => 'draft']);
        $this->app->pages()->delete($ids[2]);
        $this->app->pageCache()->clear();
        $this->found('timo');
        // A rolled-back write leaves both tables as they were.
        try {
            $db->transaction(function () use ($db, $ids): void {
                $db->run('DELETE FROM {search_index} WHERE page_id = ?', [$ids[3]]);
                $db->run("UPDATE {search_index} SET body = 'menta' WHERE page_id = ?", [$ids[4]]);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $db->exec("INSERT INTO {search_fts}({search_fts}, rank) VALUES ('integrity-check', 1)");
        $this->assertSame([], $this->found('menta'));
        $this->assertSame(['p3', 'p4', 'p5'], $this->found('timo'));
        $this->app->searchIndex()->clear();
        $db->exec("INSERT INTO {search_fts}({search_fts}, rank) VALUES ('integrity-check', 1)");
        $this->assertCount(3, $this->found('timo'));
        $db->exec("INSERT INTO {search_fts}({search_fts}, rank) VALUES ('integrity-check', 1)");
    }

    public function testBackupCarriesNoSearchTableAndRestoreLeavesNoStaleRow(): void
    {
        $keep = $this->page('tenuta', 'Tenuta', '<p>finocchio antico</p>');
        $this->assertSame(['tenuta'], $this->found('finocchio'));
        $path = $this->app->backups()->create(null, 'manuale');
        $dir = $this->tmp . '/extract';
        mkdir($dir);
        $raw = (new \ReflectionMethod(\Aktora\Backup\BackupService::class, 'rawKey'))->invoke($this->app->backups());
        $manifest = \Aktora\Backup\ArchiveReader::extract($path, $dir, null, $raw);
        foreach ((array)$manifest['tables'] as $t) {
            $this->assertFalse($t === 'search_index' || str_starts_with((string)$t, 'search_fts'), (string)$t);
        }
        $this->assertSame([], glob($dir . '/tables/search*') ?: []);
        // After the backup: the page changes, another one arrives; the index follows.
        $this->change($keep, ['html' => '<p>finocchio nuovo</p>']);
        $this->page('nuova', 'Nuova', '<p>cumino recente</p>');
        $this->assertCount(1, $this->found('cumino'));
        $this->app->backups()->restore(basename($path), null);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {search_index}'), 'emptied by the restore');
        $this->assertSame([], $this->found('cumino'));
        $this->assertSame([], $this->found('nuovo'));
        $this->assertSame(['tenuta'], $this->found('antico'));
    }

    /** A cleared page cache (which some visitor actions can cause) re-checks signatures but rewrites no row. */
    public function testCacheClearDoesNotForceARebuild(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->page('p' . $i, 'Pagina ' . $i, '<p>alloro</p>');
        }
        $this->found('alloro');
        $db = $this->app->db();
        $db->exec('CREATE TABLE att049_writes (n INTEGER)');
        $this->trigger('att049_count', 'INSERT INTO att049_writes (n) VALUES (1)');
        $this->app->pageCache()->clear();
        $this->found('alloro');
        $this->assertSame(0, (int)$db->value('SELECT COUNT(*) FROM att049_writes'));
        $db->exec('DROP TRIGGER att049_count');
    }
}
