<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Redirects\NotFoundLog;
use Aktora\Redirects\Redirects;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class RedirectsTest extends AppTestCase
{
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
        $this->loginAs($this->editorId);
    }

    private function page(string $slug, string $status = 'published'): int
    {
        $this->post('/admin/pages', ['title' => ucfirst($slug), 'slug' => $slug, 'status' => $status, 'lang' => 'it', 'html' => "<p>$slug</p>"]);
        return (int)$this->app->pages()->findBySlug($slug)['id'];
    }

    /** @param array<string,string> $fields */
    private function rule(array $fields): \Aktora\Core\Response
    {
        return $this->post('/admin/redirects', $fields + ['match_type' => 'exact', 'code' => '301', 'target_type' => 'page']);
    }

    public function testSourcesAreNormalized(): void
    {
        $this->assertSame(['/chi-siamo', null], Redirects::normalizeSource('https://vecchiosito.it/Chi-Siamo/'));
        $this->assertSame(['/?p=123', null], Redirects::normalizeSource('/?utm_source=x&p=123'));
        $this->assertSame(['/a?b=2&c=1', null], Redirects::normalizeSource('a//?c=1&b=2#ancora'));
        $this->assertSame('/caffè', Redirects::normalizeSource('/caff%C3%A8')[0]);
        $this->assertNotNull(Redirects::normalizeSource('/admin/login')[1], 'reserved');
        $this->assertNotNull(Redirects::normalizeSource('/blog?x=1', 'prefix')[1]);
        $this->assertNotNull(Redirects::normalizeSource('/', 'prefix')[1]);
        $this->assertNotNull(Redirects::normalizeSource("/a\\b")[1]);
        $this->assertNotNull(Redirects::normalizeSource('/' . str_repeat('a', 200))[1]);
    }

    public function testExactRedirectToAPageKeepsCampaignParameters(): void
    {
        $id = $this->page('servizi');
        $this->assertSame(303, $this->rule(['source' => '/Old-Services.html', 'target_page_id' => (string)$id])->status());
        $this->logout();
        $r = $this->get('/old-services.html?utm_source=newsletter');
        $this->assertSame(301, $r->status());
        $this->assertSame('http://localhost/servizi?utm_source=newsletter', $r->header('Location'));
        $this->assertSame('public, max-age=3600', $r->header('Cache-Control'));
        $this->assertSame(1, (int)$this->app->db()->value('SELECT hits FROM {redirects}'));

        // The rule follows the page when its slug changes.
        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id, ['title' => 'Servizi', 'slug' => 'cosa-facciamo', 'status' => 'published', 'lang' => 'it', 'html' => '<p>s</p>']);
        $this->logout();
        $this->assertSame('http://localhost/cosa-facciamo', $this->get('/old-services.html')->header('Location'));
    }

    public function testPagesAlwaysWinAndRulesCannotSitOnThem(): void
    {
        $id = $this->page('contatti');
        $r = $this->rule(['source' => '/contatti', 'target_page_id' => (string)$id]);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('le pagine hanno la precedenza', $r->body());
        $this->assertSame(422, $this->rule(['source' => '/admin', 'target_page_id' => (string)$id])->status());
    }

    public function testPrefixRules(): void
    {
        $this->rule(['source' => '/blog', 'match_type' => 'prefix', 'target_type' => 'path', 'target_path' => '/notizie', 'append_rest' => '1']);
        $this->rule(['source' => '/categoria', 'match_type' => 'prefix', 'target_type' => 'path', 'target_path' => '/notizie']);
        $this->rule(['source' => '/blog/vecchio', 'target_type' => 'path', 'target_path' => '/archivio']);
        $this->logout();
        $this->assertSame('http://localhost/notizie/2023/ciao-mondo', $this->get('/blog/2023/ciao-mondo')->header('Location'));
        $this->assertSame('http://localhost/notizie', $this->get('/blog')->header('Location'));
        $this->assertSame('http://localhost/notizie', $this->get('/categoria/eventi')->header('Location'), 'everything to one place');
        $this->assertSame('http://localhost/archivio', $this->get('/blog/vecchio')->header('Location'), 'exact beats prefix');
        $this->assertSame(404, $this->get('/blogger')->status(), 'a prefix stops at a whole segment');
    }

    public function testWordPressQueryAddressesAndGone(): void
    {
        $home = $this->page('home');
        $id = $this->page('chi-siamo');
        $this->rule(['source' => 'https://vecchio.it/?p=42', 'target_page_id' => (string)$id]);
        $this->rule(['source' => '/listino-2019.pdf', 'code' => '410']);
        $this->logout();
        $this->assertSame('http://localhost/chi-siamo', $this->get('/?p=42')->header('Location'));
        $this->assertSame(200, $this->get('/?utm_source=x')->status(), 'other parameters: the home page');
        $this->assertSame(200, $this->get('/')->status());
        $this->assertSame(410, $this->get('/listino-2019.pdf')->status());
        $this->assertGreaterThan(0, $home);
    }

    public function testSlugChangeCreatesARedirectThatCanBeUndone(): void
    {
        $id = $this->page('offerta');
        $form = ['title' => 'Offerta', 'status' => 'published', 'lang' => 'it', 'html' => '<p>o</p>'];
        $this->post('/admin/pages/' . $id, $form + ['slug' => 'promozioni']);
        $rule = $this->app->db()->fetch('SELECT * FROM {redirects}');
        $this->assertSame(['/offerta', 'page', $id, 'slug'], [$rule['source'], $rule['target_type'], (int)$rule['target_page_id'], $rule['origin']]);
        $edit = $this->get('/admin/pages/' . $id . '/edit')->body();
        $this->assertStringContainsString('Annulla il redirect', $edit);
        $this->assertStringNotContainsString('Annulla il redirect', $this->get('/admin/pages/' . $id . '/edit')->body(), 'shown once');

        // Back to the old address: the page lives there again, the rule goes.
        $this->post('/admin/pages/' . $id, $form + ['slug' => 'offerta']);
        $this->assertSame('/promozioni', $this->app->db()->value('SELECT source FROM {redirects}'));
        $this->assertSame(0, (int)$this->app->db()->value("SELECT COUNT(*) FROM {redirects} WHERE source = '/offerta'"));

        $rid = (int)$this->app->db()->value('SELECT id FROM {redirects}');
        $r = $this->post('/admin/redirects/' . $rid . '/delete', ['return_page' => (string)$id]);
        $this->assertRedirectTo('/admin/pages/' . $id . '/edit', $r);
        $this->assertSame(0, $this->app->redirects()->count());

        $draft = $this->page('bozza', 'draft');
        $this->post('/admin/pages/' . $draft, ['title' => 'Bozza', 'status' => 'draft', 'lang' => 'it', 'html' => '', 'slug' => 'bozza-2']);
        $this->assertSame(0, $this->app->redirects()->count(), 'a draft had no public address');
    }

    public function testDeletingAPageDecidesWhereItsAddressGoes(): void
    {
        $home = $this->page('home');
        $a = $this->page('vecchia');
        $this->rule(['source' => '/ancora-piu-vecchia', 'target_page_id' => (string)$a]);
        $this->post('/admin/pages/' . $a . '/delete', ['redirect_choice' => 'page', 'redirect_page_id' => (string)$home]);
        $this->logout();
        $this->assertSame('http://localhost/', $this->get('/vecchia')->header('Location'));
        $this->assertSame('http://localhost/', $this->get('/ancora-piu-vecchia')->header('Location'), 'incoming rules follow the choice');

        $this->loginAs($this->editorId);
        $b = $this->page('evento-2025');
        $this->post('/admin/pages/' . $b . '/delete', ['redirect_choice' => 'gone']);
        $c = $this->page('nulla');
        $this->post('/admin/pages/' . $c . '/delete', ['redirect_choice' => 'none']);
        $this->logout();
        $this->assertSame(410, $this->get('/evento-2025')->status());
        $this->assertSame(404, $this->get('/nulla')->status());
    }

    public function testNoChainsAndNoLoops(): void
    {
        $x = $this->page('meta-finale');
        $this->rule(['source' => '/a', 'target_type' => 'path', 'target_path' => '/b']);
        $r = $this->rule(['source' => '/b', 'target_page_id' => (string)$x]);
        $this->assertSame(303, $r->status());
        $a = $this->app->db()->fetch("SELECT * FROM {redirects} WHERE source = '/a'");
        $this->assertSame(['page', $x], [$a['target_type'], (int)$a['target_page_id']], 'the older rule now skips /b');

        $this->rule(['source' => '/c', 'target_type' => 'path', 'target_path' => '/a']);
        $c = $this->app->db()->fetch("SELECT * FROM {redirects} WHERE source = '/c'");
        $this->assertSame(['page', $x], [$c['target_type'], (int)$c['target_page_id']], 'a redirected destination is followed to its end');

        $this->rule(['source' => '/x', 'target_type' => 'path', 'target_path' => '/y']);
        $loop = $this->rule(['source' => '/y', 'target_type' => 'path', 'target_path' => '/x']);
        $this->assertSame(422, $loop->status());
        $this->assertStringContainsString('ciclo', $loop->body());
        $self = $this->rule(['source' => '/z', 'match_type' => 'prefix', 'target_type' => 'path', 'target_path' => '/z/nuovo', 'append_rest' => '1']);
        $this->assertStringContainsString('ciclo', $self->body(), 'a prefix pointing inside itself would grow forever');
        $this->assertSame(422, $this->rule(['source' => '/d', 'target_type' => 'path', 'target_path' => '/d'])->status());
    }

    public function testDestinationsAreChecked(): void
    {
        $this->assertStringContainsString('spunta la conferma', $this->rule(['source' => '/e', 'target_type' => 'url', 'target_url' => 'https://altro.it/'])->body());
        $this->assertSame(303, $this->rule(['source' => '/e', 'target_type' => 'url', 'target_url' => 'https://altro.it/pagina', 'external_ok' => '1'])->status());
        foreach (['http://insicuro.it', 'javascript:alert(1)', 'https://a.it/"><script>'] as $bad) {
            $this->assertSame(422, $this->rule(['source' => '/f', 'target_type' => 'url', 'target_url' => $bad, 'external_ok' => '1'])->status(), $bad);
        }
        foreach (['//evil.com', '/\\evil.com', 'https://evil.com', "/a\r\nSet-Cookie: x=1"] as $bad) {
            $this->assertSame(422, $this->rule(['source' => '/g', 'target_type' => 'path', 'target_path' => $bad])->status(), $bad);
        }
        $this->logout();
        $this->assertSame('https://altro.it/pagina', $this->get('/e')->header('Location'));
        $this->loginAs($this->createUser(Roles::VIEWER, 'viewer'));
        $this->assertSame(403, $this->get('/admin/redirects')->status());
    }

    public function testNotFoundLog(): void
    {
        $this->logout();
        $this->request('GET', '/vecchia-pagina', [], ['Referer' => 'https://www.google.com/search?q=segreto']);
        $this->get('/Vecchia-Pagina/');
        $this->get('/wp-login.php');
        $this->get('/.env');
        $this->get('/qualcosa.php');
        $rows = $this->app->notFoundLog()->all();
        $this->assertCount(1, $rows, 'bot noise is not recorded');
        $this->assertSame(['/vecchia-pagina', 2, 'www.google.com'], [$rows[0]['path'], (int)$rows[0]['hits'], $rows[0]['referrer']], 'host only, no query');

        $this->loginAs($this->editorId);
        $page = $this->get('/admin/redirects?tab=404')->body();
        $this->assertStringContainsString('Crea redirect', $page);
        $this->assertStringContainsString('source=%2Fvecchia-pagina', $page);
        $id = $this->page('nuova');
        $this->rule(['source' => '/vecchia-pagina', 'target_page_id' => (string)$id, 'from_404' => '1']);
        $this->assertSame(0, $this->app->notFoundLog()->count(), 'handled: off the list');
        $this->assertSame('not_found', $this->app->db()->value('SELECT origin FROM {redirects}'));

        // Bounded.
        $now = $this->app->db()->now();
        for ($i = 0; $i < NotFoundLog::MAX_ROWS; $i++) {
            $this->app->db()->insert('not_found', ['path' => '/p' . $i, 'hits' => 1, 'first_seen' => $now, 'last_seen' => $now]);
        }
        $this->logout();
        $this->get('/ancora-una');
        $this->assertLessThanOrEqual(NotFoundLog::MAX_ROWS, $this->app->notFoundLog()->count());
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {not_found} WHERE path = '/ancora-una'"));
    }

    public function testCsvRoundTrip(): void
    {
        $id = $this->page('servizi');
        $csv = "da;a;codice;corrispondenza;aggiungi_resto;nota\n/vecchio-servizi;/servizi;301;esatta;no;dal vecchio sito\n/blog;/notizie;301;prefisso;si;\n/promo-2020;;410;;;\n/esterno;https://partner.it;302;;;\n/rotto;//evil.com;301;;;\n";
        $file = $this->app->storageDir() . '/import.csv';
        file_put_contents($file, $csv);
        $upload = ['csv' => ['name' => 'r.csv', 'tmp_name' => $file, 'size' => strlen($csv), 'error' => UPLOAD_ERR_OK, 'type' => 'text/csv']];
        $this->request('POST', '/admin/redirects/import', ['_token' => $this->app->csrf()->token()], [], $upload);
        $this->assertSame(3, $this->app->redirects()->count(), 'external rows need the confirmation; the bad row is skipped');
        $this->request('POST', '/admin/redirects/import', ['_token' => $this->app->csrf()->token(), 'external_ok' => '1'], [], $upload);
        $this->assertSame(4, $this->app->redirects()->count());
        $servizi = $this->app->db()->fetch("SELECT * FROM {redirects} WHERE source = '/vecchio-servizi'");
        $this->assertSame(['page', $id], [$servizi['target_type'], (int)$servizi['target_page_id']], 'a page address becomes a link to the page');
        $export = $this->get('/admin/redirects/export');
        $this->assertSame('text/csv; charset=utf-8', $export->header('Content-Type'));
        $this->assertStringContainsString('/blog;/notizie;301;prefisso;si', $export->body());
        $this->assertStringContainsString('/promo-2020;;410', $export->body());
    }

    // ---- MCP -----------------------------------------------------------------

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

    public function testMcpRedirectTools(): void
    {
        $id = $this->page('servizi');
        $reader = $this->app->tokens()->create($this->editorId, 'r', ['pages:read', 'pages:write'], null)['token'];
        $publisher = $this->app->tokens()->create($this->editorId, 'p', ['pages:read', 'pages:publish'], null)['token'];
        $this->assertTrue($this->call($reader, 'save_redirect', ['source' => '/x', 'page_id' => $id])['error'], 'needs pages:publish');

        $s = $this->call($publisher, 'save_redirect', ['source' => 'https://vecchio.it/Servizi.html', 'page_id' => $id]);
        $this->assertFalse($s['error'], $s['text']);
        $this->assertSame('/servizi.html', $s['data']['source']);
        $this->assertTrue($this->call($publisher, 'save_redirect', ['source' => '/partner', 'target' => 'https://partner.it'])['error'], 'external needs confirmation');
        $this->assertFalse($this->call($publisher, 'save_redirect', ['source' => '/partner', 'target' => 'https://partner.it', 'external' => true])['error']);
        $this->assertTrue($this->call($publisher, 'save_redirect', ['source' => '/servizi', 'page_id' => $id])['error'], 'a published page is there');

        $list = $this->call($reader, 'list_redirects')['data']['items'];
        $this->assertCount(2, $list);
        $this->assertSame('ai', $this->app->db()->value("SELECT origin FROM {redirects} WHERE source = '/partner'"));
        $this->logout();
        $this->get('/pagina-sparita');
        $this->assertSame('/pagina-sparita', $this->call($reader, 'list_not_found')['data']['items'][0]['path']);
        $this->assertFalse($this->call($publisher, 'delete_redirect', ['id' => $list[0]['id']])['error']);
        $this->assertSame(1, $this->app->redirects()->count());
    }

    public function testLoopsThroughQueriesPrefixesAndGrowthAreRefused(): void
    {
        $this->assertStringContainsString('ciclo', $this->rule(['source' => '/y?p=1', 'target_type' => 'path', 'target_path' => '/y?p=1'])->body());
        $this->assertStringContainsString('ciclo', $this->rule(['source' => '/?p=1', 'target_type' => 'path', 'target_path' => '/?p=1'])->body());
        $this->rule(['source' => '/x', 'target_type' => 'path', 'target_path' => '/y']);
        $this->assertSame(422, $this->rule(['source' => '/y?p=1', 'target_type' => 'path', 'target_path' => '/x?p=1'])->status());

        $this->rule(['source' => '/b/x', 'target_type' => 'path', 'target_path' => '/a/x']);
        $r = $this->rule(['source' => '/a', 'match_type' => 'prefix', 'target_type' => 'path', 'target_path' => '/b', 'append_rest' => '1']);
        $this->assertSame(422, $r->status(), 'exact then prefix');
        $this->assertSame(0, (int)$this->app->db()->value("SELECT COUNT(*) FROM {redirects} WHERE source = '/a'"), 'undone');

        $this->rule(['source' => '/d/x', 'match_type' => 'prefix', 'target_type' => 'path', 'target_path' => '/c/x/x', 'append_rest' => '1']);
        $r = $this->rule(['source' => '/c', 'match_type' => 'prefix', 'target_type' => 'path', 'target_path' => '/d', 'append_rest' => '1']);
        $this->assertSame(422, $r->status(), 'an address that keeps growing');

        // An edit that would loop restores the rule as it was.
        $this->rule(['source' => '/e', 'target_type' => 'path', 'target_path' => '/f']);
        $this->rule(['source' => '/f', 'target_type' => 'path', 'target_path' => '/nuova']);
        $f = (int)$this->app->db()->value("SELECT id FROM {redirects} WHERE source = '/f'");
        $this->post('/admin/redirects/' . $f, ['source' => '/f', 'match_type' => 'exact', 'code' => '301', 'target_type' => 'path', 'target_path' => '/e']);
        $this->assertSame('/nuova', $this->app->redirects()->find($f)['target']);
    }

    public function testALoopBornLaterIsNeverFollowed(): void
    {
        $now = $this->app->db()->now();
        foreach (['/pa' => '/pb', '/pb' => '/pa'] as $from => $to) {
            $this->app->db()->insert('redirects', ['source' => $from, 'match_type' => 'exact', 'target_type' => 'path', 'target' => $to, 'code' => 301, 'append_rest' => 0, 'origin' => 'manual', 'created_at' => $now, 'updated_at' => $now]);
        }
        $this->logout();
        $this->assertSame(404, $this->get('/pa')->status());
    }

    public function testOtherAddressChecks(): void
    {
        $this->assertNotNull(Redirects::normalizeSource('/./admin')[1]);
        $this->assertNotNull(Redirects::normalizeSource('/x/../chi-siamo')[1]);
        $this->assertSame(422, $this->rule(['source' => '/h', 'target_type' => 'url', 'target_url' => 'https://www.example.it@evil.com/', 'external_ok' => '1'])->status());
        $id = $this->page('chi-siamo');
        $this->assertSame(422, $this->rule(['source' => '/chi-siamo?x=1', 'target_page_id' => (string)$id])->status(), 'it would never fire');
    }

    public function testNotFoundLogKeepsNoPersonalParameters(): void
    {
        $this->logout();
        $this->get('/reset-password?token=SEGRETO123&email=mario.rossi%40example.com&p=5');
        $this->assertSame('/reset-password?p=5', $this->app->notFoundLog()->all()[0]['path']);
    }
}
