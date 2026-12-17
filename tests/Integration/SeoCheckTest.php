<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Pages\PageRepository;
use Aktora\Seo\PageCheck;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class SeoCheckTest extends AppTestCase
{
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
        $this->app->settings()->set('site_url', 'https://www.example.it');
    }

    /** @param array<string,string> $extra */
    private function page(string $slug, array $extra = []): int
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', $extra + ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => "<h1>$slug</h1><p>x</p>"]);
        $this->logout();
        return (int)$this->app->pages()->findBySlug($slug)['id'];
    }

    // ---- no_index on the public page ------------------------------------------------------------------

    public function testNoIndexAddsARobotsTagOnlyWhenSet(): void
    {
        $this->page('normale');
        $this->assertStringNotContainsString('name="robots"', $this->get('/normale')->body());

        $this->page('test', ['no_index' => '1']);
        $html = $this->get('/test')->body();
        $this->assertStringContainsString('<meta name="robots" content="noindex, follow">', $html);
    }

    public function testFullDocumentKeepsWhatTheAuthorAlreadyWrote(): void
    {
        $this->loginAs($this->editorId);
        $doc = '<!DOCTYPE html><html><head><title>Mio</title><meta name="robots" content="noindex"></head><body>x</body></html>';
        $this->post('/admin/pages', ['title' => 'Doc', 'slug' => 'doc', 'status' => 'published', 'lang' => 'it', 'html' => $doc, 'no_index' => '1']);
        $this->logout();
        $html = $this->get('/doc')->body();
        $this->assertSame(1, substr_count($html, 'name="robots"'), 'not duplicated');
        $this->assertStringContainsString('content="noindex"', $html, 'the author\'s own tag wins');
    }

    // ---- revisions, proposals, fingerprint -------------------------------------------------------------

    public function testRevisionsAndProposalsCoverNoIndex(): void
    {
        $this->page('home', ['no_index' => '0']);
        $id = (int)$this->app->pages()->findBySlug('home')['id'];
        $rid = $this->app->pages()->propose($id, ['title' => 'Home', 'html' => '<p>x</p>', 'no_index' => 1], $this->editorId, 'ai');
        $this->loginAs($this->editorId);
        $this->assertStringContainsString('Escludi dai motori di ricerca', $this->get("/admin/pages/$id/revisions/$rid/diff")->body());
        $this->post("/admin/pages/$id/revisions/$rid/restore");
        $this->assertSame(1, (int)$this->app->pages()->find($id)['no_index']);

        // An old revision (no no_index at all, as if saved before 0.15.0) restores content without touching it.
        $old = $this->app->db()->insert('page_revisions', ['page_id' => $id, 'title' => 'Home', 'html' => '<p>vecchia</p>', 'created_at' => '2026-01-01 00:00:00', 'pending' => 0]);
        $this->post("/admin/pages/$id/revisions/$old/restore");
        $this->assertSame('<p>vecchia</p>', $this->app->pages()->find($id)['html']);
        $this->assertSame(1, (int)$this->app->pages()->find($id)['no_index'], 'untouched by the field-less old revision');
    }

    public function testFingerprintOnlyChangesWhenNoIndexIsSet(): void
    {
        $page = ['title' => 'T', 'head' => '', 'html' => '<p>x</p>', 'css' => '', 'js' => '', 'meta_title' => '', 'meta_description' => ''];
        $before015 = hash('sha256', implode("\0", ['T', '', '<p>x</p>', '', '', '', '']));
        $this->assertSame($before015, PageRepository::fingerprint($page + ['og_title' => null, 'og_type' => null, 'no_index' => 0]), 'default (indexable) matches pre-0.15.0 fingerprints: scheduled proposals stay valid across the upgrade');
        $this->assertNotSame($before015, PageRepository::fingerprint($page + ['no_index' => 1]));
    }

    // ---- MCP -------------------------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $args
     * @return array{error:bool, text:string, data:mixed}
     */
    private function call(string $token, string $tool, array $args = []): array
    {
        $server = [
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'phpunit', 'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ];
        $req = Request::fromGlobals($server, [], [], [], [], $this->app->config());
        $req->setRawBody((string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args ?: new \stdClass()]]));
        $res = json_decode($this->app->handle($req)->body(), true);
        $text = $res['result']['content'][0]['text'];
        return ['error' => $res['result']['isError'], 'text' => $text, 'data' => json_decode($text, true)];
    }

    public function testMcpReadsWritesAndProposesNoIndex(): void
    {
        $t = $this->app->tokens()->create($this->editorId, 'test', ['pages:read', 'pages:write', 'pages:publish'], null)['token'];
        $c = $this->call($t, 'create_page', ['title' => 'Test', 'no_index' => true]);
        $this->assertFalse($c['error'], $c['text']);
        $id = $c['data']['id'];
        $this->assertTrue($this->call($t, 'get_page', ['id' => $id])['data']['no_index']);
        $this->assertTrue($this->call($t, 'update_page', ['id' => $id, 'no_index' => 'yes'])['error'], 'must be a real boolean');

        $this->call($t, 'update_page', ['id' => $id, 'no_index' => false]);
        $this->assertFalse($this->call($t, 'get_page', ['id' => $id])['data']['no_index']);

        $this->call($t, 'publish_page', ['id' => $id]);
        $u = $this->call($t, 'update_page', ['id' => $id, 'no_index' => true]);
        $this->assertFalse($u['data']['applied'], 'published: a proposal');
        $this->assertFalse((bool)$this->app->pages()->find($id)['no_index'], 'not live yet');
        $this->call($t, 'publish_page', ['id' => $id, 'revision_id' => $u['data']['revision_id']]);
        $this->assertTrue((bool)$this->app->pages()->find($id)['no_index']);
    }

    // ---- PageCheck ---------------------------------------------------------------------------------------

    public function testPageCheckFlagsCommonIssues(): void
    {
        $pages = [
            ['id' => 1, 'slug' => 'a', 'title' => 'A', 'meta_title' => '', 'meta_description' => '', 'html' => '<p>niente H1 e niente alt</p><img src="x.jpg">', 'no_index' => 0],
            ['id' => 2, 'slug' => 'b', 'title' => 'Titolo uguale per errore qui', 'meta_title' => '', 'meta_description' => str_repeat('d', 200), 'html' => '<h1>Uno</h1><h1>Due</h1><img src="y.jpg" alt="descrizione">', 'no_index' => 0],
            ['id' => 3, 'slug' => 'c', 'title' => 'Titolo uguale per errore qui', 'meta_title' => '', 'meta_description' => 'Una descrizione di lunghezza perfettamente ragionevole per i motori di ricerca davvero.', 'html' => '<h1>Solo uno</h1>', 'no_index' => 0],
            ['id' => 4, 'slug' => 'd', 'title' => 'Esclusa', 'meta_title' => '', 'meta_description' => '', 'html' => '<p>senza h1</p>', 'no_index' => 1],
        ];
        $results = PageCheck::run($pages);
        $this->assertCount(4, $results);

        $byId = [];
        foreach ($results as $r) {
            $byId[$r['page']['id']] = $r;
        }
        $this->assertContains('Meta description mancante.', $byId[1]['issues']);
        $this->assertContains('Nessun titolo H1 nel contenuto (solo nel codice di questa pagina: non conta quello di un frammento automatico).', $byId[1]['issues']);
        $this->assertContains('1 immagine senza testo alternativo.', $byId[1]['issues']);

        $this->assertContains('Titolo uguale a quello di un\'altra pagina.', $byId[2]['issues']);
        $this->assertStringContainsString('Meta description lunga', implode(' ', $byId[2]['issues']));
        $this->assertContains('2 titoli H1 nel contenuto: di solito ce ne vuole uno solo.', $byId[2]['issues']);
        $this->assertNotContains('1 immagine senza testo alternativo.', $byId[2]['issues'], 'has a real alt');

        $this->assertContains('Titolo uguale a quello di un\'altra pagina.', $byId[3]['issues']);

        $this->assertTrue($byId[4]['excluded']);
        $this->assertSame([], $byId[4]['issues'], 'excluded pages are not analyzed');
    }

    public function testCheckPageInThePanel(): void
    {
        $this->page('ok', ['meta_title' => 'Un titolo ragionevole per questa pagina', 'meta_description' => str_repeat('buona descrizione ', 6)]);
        $this->page('problematica');
        $this->page('fuori-indice', ['no_index' => '1']);

        $this->loginAs($this->editorId);
        $body = $this->get('/admin/seo/check')->body();
        $this->assertStringContainsString('3', $body);
        $this->assertStringContainsString('Meta description mancante', $body);
        $this->assertStringContainsString('esclusa dai motori', $body);
        $this->logout();

        $this->loginAs($this->createUser(Roles::VIEWER, 'viewer'));
        $this->assertSame(403, $this->get('/admin/seo/check')->status());
    }
}
