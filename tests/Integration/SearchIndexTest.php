<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** The site search on the database's full-text index (FTS5 here, FULLTEXT on MariaDB via tests/mariadb.sh). */
final class SearchIndexTest extends AppTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->tools()->save('search', true, ['quick_max' => 5, 'placeholder' => '', 'excluded' => []]);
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

    /** A change as every path makes it: the page saved, the page cache cleared. @param array<string,mixed> $data */
    private function change(int $id, array $data): void
    {
        $this->app->pages()->update($id, $data, $this->adminId);
        $this->app->pageCache()->clear();
    }

    /** @return list<string> slugs found, best first */
    private function found(string $query, ?string $lang = null): array
    {
        return array_column($this->app->search()->search($query, 20, 0, $lang)['results'], 'slug');
    }

    public function testRelevanceTitleFirstAndRareWordsWeighMore(): void
    {
        $this->assertSame($this->app->db()->driver() === 'mysql' ? 'fulltext' : 'fts5', $this->app->searchIndex()->engine());
        $this->page('chi-siamo', 'Chi siamo', '<p>Lavoriamo sui giardini da vent\'anni. Giardini, giardini e ancora giardini.</p>');
        $this->page('giardini', 'Giardini pensili', '<p>Progetti sui tetti.</p>');
        $this->page('contatti', 'Contatti', '<p>Scrivici per un preventivo sui giardini.</p>');
        $this->assertSame('giardini', $this->found('giardini')[0], 'the word in the title wins over many repetitions');
        $this->assertCount(3, $this->found('giardini'));
        $this->assertSame(['giardini'], $this->found('giardini tetti'), 'every word must appear');
        $this->assertSame(['contatti'], $this->found('PREVENTIVO'));
    }

    public function testPrefixesAccentsAndHighlight(): void
    {
        $this->page('servizi', 'I nostri servizi', '<p>Perché sceglierci: qualità e cortesia.</p>');
        $this->assertSame(['servizi'], $this->found('serviz'));
        $this->assertSame(['servizi'], $this->found('perche qualita'));
        $res = $this->app->search()->search('perche', 5)['results'][0];
        $this->assertStringContainsString('<mark>Perché</mark>', $res['highlighted']);
        $this->assertSame([], $this->found('rvizi'), 'inside a word does not count, only its beginning');
    }

    public function testIndexFollowsEveryChange(): void
    {
        $id = $this->page('offerte', 'Offerte', '<p>Sconto invernale</p>');
        $this->assertSame(['offerte'], $this->found('invernale'));
        $this->change($id, ['html' => '<p>Sconto estivo</p>']);
        $this->assertSame([], $this->found('invernale'));
        $this->assertSame(['offerte'], $this->found('estivo'));
        $this->change($id, ['no_index' => 1]);
        $this->assertSame([], $this->found('estivo'));
        $this->change($id, ['no_index' => 0, 'slug' => 'promozioni']);
        $this->assertSame(['promozioni'], $this->found('estivo'), 'a new address is followed');
        $this->change($id, ['status' => 'draft']);
        $this->assertSame([], $this->found('estivo'));
        $this->change($id, ['status' => 'published']);
        $this->app->pages()->delete($id);
        $this->app->pageCache()->clear();
        $this->assertSame([], $this->found('estivo'));
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {search_index}'), 'no row left behind');
    }

    public function testProtectedExcludedAndOtherLanguagesAreNotShown(): void
    {
        $a = $this->page('listino', 'Listino', '<p>Tariffe riservate</p>');
        $this->page('price-list', 'Price list', '<p>Tariffe reserved</p>', ['lang' => 'en']);
        $this->assertSame(['listino'], $this->found('tariffe', 'it'));
        $this->assertCount(2, $this->found('tariffe'));
        // Protected a moment ago, the index not in step yet: hidden all the same.
        $this->app->db()->update('pages', ['access_hash' => 'x'], ['id' => $a]);
        $this->assertSame(['price-list'], $this->found('tariffe'));
        $this->app->db()->update('pages', ['access_hash' => null], ['id' => $a]);
        $this->app->tools()->save('search', true, ['quick_max' => 5, 'placeholder' => '', 'excluded' => [$a]]);
        $this->assertSame(['price-list'], $this->found('tariffe'));
    }

    public function testNoSizeLimitAndRoundsWhenTheChangeIsLarge(): void
    {
        $text = str_repeat('<p>' . str_repeat('lorem ipsum dolor sit amet ', 30) . '</p>', 1200);
        // Pages are read in address order: pagina-9 comes last, past 20 MB of HTML.
        for ($i = 1; $i <= 22; $i++) {
            $this->page('pagina-' . $i, 'Pagina ' . $i, ($i === 9 ? '<p>ultimissima</p>' : '') . $text);
        }
        $index = $this->app->searchIndex();
        $this->assertGreaterThan(0, $index->sync(0.0), 'a round with no time left leaves pages waiting');
        $this->assertSame(0, $index->sync(60.0));
        $this->assertSame(['pagina-9'], $this->found('ultimissima'), 'past the 20 MB the older engine read');
    }

    public function testQueriesThatLookLikeOperatorsAreJustWords(): void
    {
        $this->page('logica', 'Logica', '<p>Vero or falso and near not</p>');
        foreach (['or', 'NEAR(vero falso)', 'vero AND', '"falso', 'vero*', '-falso', 'title:vero', '^vero', 'not near'] as $q) {
            $this->app->search()->search($q, 10);
        }
        $this->assertSame(['logica'], $this->found('near not'));
        $this->assertSame(['logica'], $this->found('vero:falso'));
        $this->assertSame([], $this->found('title:vero'), '"title" is just a word, and it is not in the page');
    }

    public function testOlderEngineWhenTheDatabaseHasNoFullText(): void
    {
        $this->page('fallback', 'Motore di riserva', '<p>Funziona comunque</p>');
        $this->app->db()->exec($this->app->db()->driver() === 'mysql' ? 'ALTER TABLE {search_index} DROP INDEX ft_search_all' : 'DROP TABLE {search_fts}');
        $this->app->setService('searchIndex', new \Aktora\Tools\SearchIndex($this->app));
        $this->assertNull($this->app->searchIndex()->engine());
        $this->assertSame(['fallback'], $this->found('comunque'));
        $this->assertSame(['fallback'], $this->found('unziona'), 'the older engine also matches inside words');
    }

    public function testNeverInABackupAndBuiltAgainAfterARestore(): void
    {
        $this->page('backup', 'Backup', '<p>Archivio</p>');
        $this->assertSame(['backup'], $this->found('archivio'));
        $skipped = new \ReflectionMethod(\Aktora\Backup\BackupService::class, 'skipped');
        foreach (['search_index', 'search_fts', 'search_fts_data', 'search_fts_idx', 'search_fts_docsize', 'search_fts_config', 'import_items'] as $t) {
            $this->assertTrue($skipped->invoke(null, $t), $t);
        }
        $this->assertFalse($skipped->invoke(null, 'pages'));
        $this->app->searchIndex()->clear();
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {search_index}'));
        $this->assertSame(['backup'], $this->found('archivio'), 'built again at the next search');
    }

    public function testReindexFromThePanel(): void
    {
        $this->page('panel', 'Pannello', '<p>Indice</p>');
        $editor = $this->createUser(Roles::EDITOR);
        $this->loginAs($editor);
        $this->assertSame(403, $this->post('/admin/tools/search/reindex')->status());
        $this->loginAs($this->adminId);
        $this->assertSame(200, $this->get('/admin/tools/search')->status());
        $this->assertStringContainsString($this->app->db()->driver() === 'mysql' ? 'MySQL/MariaDB FULLTEXT' : 'SQLite FTS5', $this->get('/admin/tools/search')->body());
        $this->assertSame(303, $this->post('/admin/tools/search/reindex')->status());
        $this->assertSame(1, (int)$this->app->db()->value('SELECT COUNT(*) FROM {search_index}'));
        $this->assertSame(419, $this->post('/admin/tools/search/reindex', [], false)->status());
    }
}
