<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Strumenti, group 3: site search, protected pages, cookieless statistics. */
final class ToolsGroup3Test extends AppTestCase
{
    private int $adminId;
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->editorId = $this->createUser(Roles::EDITOR);
    }

    /** @param array<string,string> $extra */
    private function page(string $slug, string $html = '<h1>Ciao</h1>', array $extra = []): int
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => $html] + $extra);
        $this->logout();
        return (int)$this->app->pages()->findBySlug($slug)['id'];
    }

    /** @param array<string,mixed> $data */
    private function saveTool(string $key, array $data): Response
    {
        $this->loginAs($this->adminId);
        $r = $this->post('/admin/tools/' . $key, $data);
        $this->logout();
        return $r;
    }

    /**
     * A visitor's request with cookies, headers and an optional raw body.
     * @param array<string,string> $cookies
     * @param array<string,string> $headers
     * @param array<string,mixed> $post
     */
    private function visit(string $method, string $path, array $cookies = [], array $headers = [], array $post = [], ?string $body = null, string $ip = '203.0.113.7', string $ua = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1'): Response
    {
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost', 'REMOTE_ADDR' => $ip, 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => $ua];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $query = [];
        $q = parse_url($path, PHP_URL_QUERY);
        if (is_string($q)) {
            parse_str($q, $query);
        }
        $req = Request::fromGlobals($server, $query, $post, $cookies, [], $this->app->config());
        if ($body !== null) {
            $req->setRawBody($body);
        }
        return $this->app->handle($req);
    }

    /** @return array<string,string> the cookie set by a response, as a browser would send it back */
    private static function cookieFrom(Response $r): array
    {
        $raw = (string)$r->header('Set-Cookie');
        [$pair] = explode(';', $raw, 2);
        [$name, $value] = explode('=', $pair, 2);
        return [$name => $value];
    }

    // ---- search ----------------------------------------------------------------------------------------------

    public function testSearchIsOffByDefault(): void
    {
        $this->page('home', '<p>Prezzi</p><!--strumento:ricerca-->');
        $this->assertSame(404, $this->get('/cerca?q=prezzi')->status());
        $this->assertSame(404, $this->get('/cerca.json?q=prezzi')->status());
        $this->assertStringNotContainsString('aktora-search', $this->get('/')->body());
    }

    public function testSearchFindsPagesWithoutCaseOrAccents(): void
    {
        $this->page('home', '<h1>Benvenuti</h1><!--strumento:ricerca-->');
        $this->page('servizi', '<h1>Servizi</h1><p>Facciamo siti web e consulenza di qualità per attività locali.</p><script>var segreto="nascosto";</script>');
        $this->page('chi-siamo', '<h1>Chi siamo</h1><p>Una piccola agenzia: consulenza e caffè.</p>', ['meta_description' => 'La nostra storia']);
        $this->page('test', '<p>Consulenza di prova</p>', ['no_index' => '1']);
        $this->page('nascosta', '<p>Consulenza riservata</p>');
        $hidden = (int)$this->app->pages()->findBySlug('nascosta')['id'];
        $this->saveTool('search', ['enabled' => '1', 'quick_max' => '1', 'placeholder' => 'Cerca un servizio', 'excluded' => [(string)$hidden]]);

        $home = $this->get('/')->body();
        $this->assertStringContainsString('<form class="aktora-search" data-aktora-search role="search" method="get" action="/cerca"', $home);
        $this->assertStringContainsString('placeholder="Cerca un servizio"', $home);
        $this->assertStringNotContainsString('strumento:ricerca', $home);

        $json = json_decode($this->get('/cerca.json?q=QUALITA')->body(), true);
        $this->assertSame(1, $json['total']);
        $this->assertSame('/servizi', $json['results'][0]['url']);
        $this->assertStringContainsString('qualità', $json['results'][0]['snippet']);

        $json = json_decode($this->get('/cerca.json?q=consulenza')->body(), true);
        $this->assertSame(2, $json['total'], 'noindex and excluded pages are left out');
        $this->assertCount(1, $json['results'], 'quick results stop at the chosen number');
        $this->assertSame(0, json_decode($this->get('/cerca.json?q=nascosto')->body(), true)['total'], 'script text is not searched');
        $this->assertSame(0, json_decode($this->get('/cerca.json?q=consulenza%20pizza')->body(), true)['total'], 'every word must appear');
        $this->assertSame(1, json_decode($this->get('/cerca.json?q=storia')->body(), true)['total'], 'the description is searched');

        $r = $this->get('/cerca?q=caff%C3%A8');
        $this->assertSame(200, $r->status());
        $this->assertSame('noindex', $r->header('X-Robots-Tag'));
        $this->assertStringContainsString('1 risultato per «caffè»', $r->body());
        $this->assertStringContainsString('<mark>caffè</mark>', $r->body());
        $this->assertStringContainsString('href="/chi-siamo"', $r->body());
        $this->assertStringContainsString('value="caffè"', $r->body());
    }

    public function testSearchEscapesTheQueryAndLimitsRequests(): void
    {
        $this->page('home', '<p>Testo &lt;b&gt;</p>');
        $this->saveTool('search', ['enabled' => '1']);
        $r = $this->get('/cerca?q=' . rawurlencode('"><script>alert(1)</script>'));
        $this->assertStringNotContainsString('<script>alert(1)</script>', $r->body());
        $this->assertStringContainsString('&lt;script&gt;', $r->body());
        $json = $this->get('/cerca.json?q=' . rawurlencode('<b>'))->body();
        $this->assertStringNotContainsString('<b>', $json);
        $status = 200;
        for ($i = 0; $i < 70 && $status === 200; $i++) {
            $status = $this->get('/cerca.json?q=testo', '198.51.100.9')->status();
        }
        $this->assertSame(429, $status);
    }

    public function testSearchIndexFollowsChanges(): void
    {
        $id = $this->page('home', '<p>Primo testo</p>');
        $this->saveTool('search', ['enabled' => '1']);
        $this->assertSame(1, json_decode($this->get('/cerca.json?q=primo')->body(), true)['total']);
        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id, ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'lang' => 'it', 'html' => '<p>Secondo testo</p>']);
        $this->logout();
        $this->assertSame(0, json_decode($this->get('/cerca.json?q=primo')->body(), true)['total']);
        $this->assertSame(1, json_decode($this->get('/cerca.json?q=secondo')->body(), true)['total']);
    }

    // ---- protected pages -------------------------------------------------------------------------------------

    public function testProtectedPage(): void
    {
        $this->page('home');
        $id = $this->page('listino', '<h1>Prezzi riservati</h1>', ['meta_description' => 'Listino 2026']);
        $this->get('/listino'); // cached before the password exists
        $this->saveTool('protected', ['enabled' => '1']);
        $this->loginAs($this->editorId);
        $r = $this->post('/admin/pages/' . $id, ['title' => 'Listino', 'slug' => 'listino', 'status' => 'published', 'lang' => 'it', 'html' => '<h1>Prezzi riservati</h1>', 'access_password' => 'corta']);
        $this->assertSame(422, $r->status(), 'too short');
        $this->post('/admin/pages/' . $id, ['title' => 'Listino', 'slug' => 'listino', 'status' => 'published', 'lang' => 'it', 'html' => '<h1>Prezzi riservati</h1>', 'access_password' => 'listino-segreto']);
        $this->assertStringContainsString('badge-warn">protetta', $this->get('/admin/pages/' . $id . '/edit')->body());
        $this->assertSame(200, $this->get('/listino')->status(), 'signed-in users see it');
        $this->logout();

        $r = $this->visit('GET', '/listino');
        $this->assertSame(403, $r->status());
        $this->assertStringNotContainsString('Prezzi riservati', $r->body());
        $this->assertStringNotContainsString('Listino', $r->body(), 'not even the title');
        $this->assertSame('private, no-store', $r->header('Cache-Control'));
        $this->assertStringContainsString('name="aktora_page_password"', $r->body());

        $wrong = $this->visit('POST', '/listino', [], ['Origin' => 'http://localhost'], ['aktora_page_password' => 'sbagliata']);
        $this->assertSame(403, $wrong->status());
        $this->assertStringContainsString('Password non corretta', $wrong->body());
        $this->assertNull($wrong->header('Set-Cookie'));
        $this->assertStringContainsString('Richiesta non valida', $this->visit('POST', '/listino', [], ['Origin' => 'https://evil.example'], ['aktora_page_password' => 'listino-segreto'])->body());

        $ok = $this->visit('POST', '/listino', [], ['Origin' => 'http://localhost'], ['aktora_page_password' => 'listino-segreto']);
        $this->assertRedirectTo('/listino', $ok);
        $this->assertStringContainsString('HttpOnly', (string)$ok->header('Set-Cookie'));
        $this->assertStringContainsString('Max-Age=2592000', (string)$ok->header('Set-Cookie'));
        $cookie = self::cookieFrom($ok);
        $in = $this->visit('GET', '/listino', $cookie);
        $this->assertSame(200, $in->status());
        $this->assertStringContainsString('Prezzi riservati', $in->body());
        $this->assertStringContainsString('noindex', $in->body());
        $this->assertSame('bypass', $in->header('X-Aktora-Cache'));
        $this->assertSame('private, no-store', $in->header('Cache-Control'));

        // A forged or another page's cookie does not open it.
        $this->assertSame(403, $this->visit('GET', '/listino', ['aktora_pp_' . $id => (time() + 999) . '.' . str_repeat('a', 64)])->status());
        $this->assertSame('DENY', $r->header('X-Frame-Options'));
        $this->assertSame('DENY', $in->header('X-Frame-Options'));

        // Statistics: a visit to the protected page counts only with its access cookie.
        $this->saveTool('stats', ['enabled' => '1']);
        $body = (string)json_encode(['e' => 'v', 'p' => $id, 'k' => bin2hex(random_bytes(16))]);
        $this->visit('POST', '/aktora/v', [], ['Content-Type' => 'text/plain'], [], $body);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {stats_views}'));
        $this->visit('POST', '/aktora/v', $cookie, ['Content-Type' => 'text/plain'], [], (string)json_encode(['e' => 'v', 'p' => $id, 'k' => bin2hex(random_bytes(16))]));
        $this->assertSame(1, (int)$this->app->db()->value('SELECT COUNT(*) FROM {stats_views}'));

        // Out of sitemap, lists, llms; cannot switch the tool off while it is used.
        $this->assertStringNotContainsString('/listino', $this->get('/sitemap.xml')->body());
        $r = $this->saveTool('protected', []);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('/listino', $r->body());
        $this->assertTrue($this->app->tools()->enabled('protected'));

        // A new password ends the access already given.
        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id, ['title' => 'Listino', 'slug' => 'listino', 'status' => 'published', 'lang' => 'it', 'html' => '<h1>Prezzi riservati</h1>', 'access_password' => 'nuova-password-1']);
        $this->logout();
        $this->assertSame(403, $this->visit('GET', '/listino', $cookie)->status());

        // Removing it opens the page again.
        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id, ['title' => 'Listino', 'slug' => 'listino', 'status' => 'published', 'lang' => 'it', 'html' => '<h1>Prezzi riservati</h1>', 'access_remove' => '1']);
        $this->logout();
        $this->assertSame(200, $this->visit('GET', '/listino')->status());
        $this->assertSame([], $this->app->pageAccess()->protectedSlugs());
    }

    public function testProtectedPageLockoutAndCopies(): void
    {
        $id = $this->page('riservata', '<p>Solo clienti</p>');
        $this->saveTool('protected', ['enabled' => '1']);
        $this->saveTool('duplicate', ['enabled' => '1']);
        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id, ['title' => 'Riservata', 'slug' => 'riservata', 'status' => 'published', 'lang' => 'it', 'html' => '<p>Solo clienti</p>', 'access_password' => 'password-clienti']);
        $this->post('/admin/pages/' . $id . '/duplicate');
        $copy = $this->app->pages()->findBySlug('riservata-copia');
        $this->post('/admin/pages/' . $copy['id'], ['title' => 'Copia', 'slug' => 'riservata-copia', 'status' => 'published', 'lang' => 'it', 'html' => '<p>Solo clienti</p>']);
        $this->logout();
        $this->assertSame(403, $this->visit('GET', '/riservata-copia')->status(), 'a published copy stays protected');

        for ($i = 0; $i < 8; $i++) {
            $this->visit('POST', '/riservata', [], [], ['aktora_page_password' => 'tentativo-' . $i], null, '192.0.2.50');
        }
        $r = $this->visit('POST', '/riservata', [], [], ['aktora_page_password' => 'password-clienti'], null, '192.0.2.50');
        $this->assertSame(429, $r->status(), 'even the right password waits after too many wrong ones');
        $this->assertNull($r->header('Set-Cookie'));
        $this->assertRedirectTo('/riservata', $this->visit('POST', '/riservata', [], [], ['aktora_page_password' => 'password-clienti'], null, '192.0.2.51'));
    }

    public function testPasswordFieldNeedsTheToolAndThePublishRight(): void
    {
        $id = $this->page('pagina', '<p>Testo</p>');
        $this->loginAs($this->editorId);
        $this->assertStringNotContainsString('access_password', $this->get('/admin/pages/' . $id . '/edit')->body());
        $this->post('/admin/pages/' . $id, ['title' => 'Pagina', 'slug' => 'pagina', 'status' => 'published', 'lang' => 'it', 'html' => '<p>Testo</p>', 'access_password' => 'una-password-lunga']);
        $this->logout();
        $this->assertSame(200, $this->visit('GET', '/pagina')->status(), 'tool off: ignored');
        $this->assertSame(405, $this->visit('POST', '/admin/inesistente')->status());
    }

    // ---- statistics ------------------------------------------------------------------------------------------

    /** @param array<string,mixed> $data */
    private function beacon(array $data, string $ip = '203.0.113.7', string $ua = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1'): Response
    {
        return $this->visit('POST', '/aktora/v', [], ['Content-Type' => 'text/plain'], [], (string)json_encode($data), $ip, $ua);
    }

    public function testStatisticsCountWithoutCookies(): void
    {
        $home = $this->page('home', '<p>Home</p>');
        $about = $this->page('chi-siamo', '<p>Chi siamo</p>');
        $this->assertSame(204, $this->beacon(['e' => 'v', 'p' => $home, 'k' => str_repeat('a', 32)])->status());
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {stats_views}'), 'tool off: nothing counted');
        $this->assertStringNotContainsString('/aktora/v', $this->get('/')->body());

        $this->saveTool('stats', ['enabled' => '1', 'retention' => '6']);
        $page = $this->visit('GET', '/');
        $this->assertStringContainsString('(function(u,p){', $page->body());
        $this->assertStringContainsString('})("/aktora/v",' . $home . ');', $page->body());
        $this->assertNull($page->header('Set-Cookie'), 'no cookie for visitors');

        $k1 = bin2hex(random_bytes(16));
        $k2 = bin2hex(random_bytes(16));
        $k3 = bin2hex(random_bytes(16));
        $this->beacon(['e' => 'v', 'p' => $home, 'k' => $k1, 'r' => 'https://www.google.com/', 'q' => '?utm_source=Newsletter&utm_campaign=Natale%202026<script>']);
        $this->beacon(['e' => 'v', 'p' => $about, 'k' => $k2, 'r' => 'http://localhost/']);
        $this->beacon(['e' => 'v', 'p' => $home, 'k' => $k3, 'r' => 'https://www.bing.com/'], '198.51.100.20', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36');
        $this->beacon(['e' => 'v', 'p' => $home, 'k' => $k1]); // the same view sent twice
        $this->beacon(['e' => 'd', 'k' => $k1, 's' => 40]);
        $this->beacon(['e' => 'd', 'k' => $k1, 's' => 30]); // never decreases
        $this->beacon(['e' => 'd', 'k' => $k1, 's' => 99999]); // capped
        $this->beacon(['e' => 'd', 'k' => $k2, 's' => 20]);
        // Ignored: bots, signed-in users, unknown or draft pages, malformed events.
        $this->beacon(['e' => 'v', 'p' => $home, 'k' => bin2hex(random_bytes(16))], '192.0.2.1', 'Mozilla/5.0 (compatible; Googlebot/2.1)');
        $this->beacon(['e' => 'v', 'p' => 9999, 'k' => bin2hex(random_bytes(16))]);
        $this->beacon(['e' => 'v', 'p' => (string)$home, 'k' => bin2hex(random_bytes(16))]);
        $this->beacon(['e' => 'v', 'p' => $home, 'k' => 'non-esadecimale']);
        $this->assertSame(204, $this->visit('POST', '/aktora/v', [], [], [], '{rotto')->status());
        $this->assertSame(204, $this->visit('POST', '/aktora/v', [], [], [], str_repeat('x', 5000))->status());

        $days = $this->app->db()->fetch('SELECT * FROM {stats_days}');
        $this->assertSame(3, (int)$days['views']);
        $this->assertSame(2, (int)$days['visits'], 'same person, same day: one visit');
        $this->assertSame(2, (int)$days['visitors']);
        $this->assertSame(1800 + 20, (int)$days['seconds']);
        $dims = [];
        foreach ($this->app->db()->fetchAll('SELECT dim, value, visits FROM {stats_dims}') as $d) {
            $dims[$d['dim'] . ':' . $d['value']] = (int)$d['visits'];
        }
        $this->assertSame(1, $dims['ref:google.com']);
        $this->assertSame(1, $dims['ref:bing.com']);
        $this->assertSame(1, $dims['utm_source:newsletter']);
        $this->assertSame(1, $dims['utm_campaign:natale 2026script']);
        $this->assertSame(1, $dims['device:mobile']);
        $this->assertSame(1, $dims['device:desktop']);
        $this->assertSame(1, $dims['browser:Safari']);
        $this->assertSame(1, $dims['browser:Chrome']);
        $db = $this->app->db();
        $columns = $db->driver() === 'sqlite'
            ? array_column($db->fetchAll('PRAGMA table_info(stats_visits)'), 'name')
            : array_column($db->fetchAll('SHOW COLUMNS FROM {stats_visits}'), 'Field');
        $this->assertNotContains('ip', $columns);
        $this->assertDoesNotMatchRegularExpression('/203\.0\.113|iPhone/', (string)json_encode($this->app->db()->fetchAll('SELECT * FROM {stats_visits}')), 'no IP, no user agent');

        // The panel page.
        $this->loginAs($this->editorId);
        $panel = $this->get('/admin/stats')->body();
        $this->assertStringContainsString('href="/admin/stats"', $panel, 'menu entry while the tool is on');
        $this->assertStringContainsString('google.com', $panel);
        $this->assertStringContainsString('Chi-siamo', $panel);
        $this->assertStringContainsString('30 min', $panel);
        $this->assertStringContainsString('<svg class="stats-chart"', $panel);
        $this->assertStringNotContainsString('Azzera le statistiche', $panel, 'only administrators wipe them');
        $this->beacon(['e' => 'v', 'p' => $home, 'k' => bin2hex(random_bytes(16))], '127.0.0.1', 'phpunit-browser');
        $this->logout();
        $this->assertSame(3, (int)$this->app->db()->value('SELECT views FROM {stats_days}'), 'panel users are not counted');

        $this->loginAs($this->adminId);
        $this->assertRedirectTo('/admin/stats', $this->post('/admin/stats/clear'));
        $this->logout();
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {stats_days}'));
    }

    public function testStatisticsPruneAndForgetVisitors(): void
    {
        $home = $this->page('home', '<p>Home</p>');
        $this->saveTool('stats', ['enabled' => '1', 'retention' => '3']);
        $this->beacon(['e' => 'v', 'p' => $home, 'k' => bin2hex(random_bytes(16))]);
        $db = $this->app->db();
        $old = $this->app->stats()->daysAgo(10);
        $db->run('UPDATE {stats_visits} SET day = ?', [$old]);
        $db->run('UPDATE {stats_views} SET day = ?', [$old]);
        $db->insert('stats_days', ['day' => $this->app->stats()->daysAgo(200), 'views' => 5, 'visits' => 1, 'visitors' => 1, 'seconds' => 0]);
        $db->insert('stats_days', ['day' => $this->app->stats()->daysAgo(40), 'views' => 7, 'visits' => 1, 'visitors' => 1, 'seconds' => 0]);
        $this->app->stats()->prune();
        $this->assertSame(0, (int)$db->value('SELECT COUNT(*) FROM {stats_visits}'), 'single visits go after 7 days');
        $this->assertSame(0, (int)$db->value('SELECT COUNT(*) FROM {stats_views}'));
        $this->assertSame([7, 1], array_map('intval', array_column($db->fetchAll('SELECT views FROM {stats_days} ORDER BY day'), 'views')), 'totals older than 3 months go');

        // Yesterday's visits lose the link to their visitor.
        $this->beacon(['e' => 'v', 'p' => $home, 'k' => bin2hex(random_bytes(16))]);
        $db->run('UPDATE {stats_visits} SET day = ?', [$this->app->stats()->daysAgo(1)]);
        $this->app->stats()->prune();
        $this->assertNull($db->value('SELECT visitor FROM {stats_visits}'));
    }

    public function testSearchPageIsCountedWithItsWords(): void
    {
        $this->page('home', '<p>Consulenza fiscale a Torino</p>');
        $this->saveTool('stats', ['enabled' => '1']);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {stats_views}'));
        $this->beacon(['e' => 'v', 'p' => 0, 'k' => bin2hex(random_bytes(16)), 'q' => '?q=Consulenza']);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {stats_views}'), 'search off: /cerca is no page');

        $this->saveTool('search', ['enabled' => '1']);
        $this->assertStringContainsString('})("/aktora/v",0);', $this->visit('GET', '/cerca?q=consulenza')->body());
        foreach (['?q=Consulènza', '?q=pizza', '?q=consulenza&pagina=2', '?q=mario%40example.com', '?q=339%20123%204567', '?q=listino%202025%202026'] as $i => $q) {
            $this->beacon(['e' => 'v', 'p' => 0, 'k' => bin2hex(random_bytes(16)), 'q' => $q], '203.0.113.' . (10 + $i));
        }
        $this->assertSame(6, (int)$this->app->db()->value('SELECT views FROM {stats_pages} WHERE page_id = 0'));
        $dims = [];
        foreach ($this->app->db()->fetchAll("SELECT dim, value, visits FROM {stats_dims} WHERE dim LIKE 'search%'") as $d) {
            $dims[$d['dim'] . ':' . $d['value']] = (int)$d['visits'];
        }
        $this->assertSame(['search:consulenza' => 1, 'search:pizza' => 1, 'search_none:pizza' => 1, 'search:listino 2025 2026' => 1, 'search_none:listino 2025 2026' => 1], $dims, 'page 2, emails and phone numbers are left out');

        $this->loginAs($this->editorId);
        $panel = $this->get('/admin/stats')->body();
        $this->assertStringContainsString('<strong>Ricerca nel sito</strong>', $panel);
        $this->assertStringContainsString('Ricerche senza risultati', $panel);
        $this->assertStringContainsString('<td>pizza</td>', $panel);
        $this->logout();
    }

    public function testToolCardsAndAssistantNotes(): void
    {
        $this->saveTool('search', ['enabled' => '1']);
        $this->saveTool('stats', ['enabled' => '1']);
        $this->saveTool('protected', ['enabled' => '1']);
        $this->loginAs($this->adminId);
        $body = $this->get('/admin/tools')->body();
        foreach (['Ricerca nel sito', 'Pagine protette', 'Statistiche senza cookie'] as $needle) {
            $this->assertStringContainsString($needle, $body);
        }
        $this->assertStringContainsString('name="quick_max"', $this->get('/admin/tools/search')->body());
        $this->assertStringContainsString('name="retention"', $this->get('/admin/tools/stats')->body());
        $this->logout();
        $notes = array_column($this->app->tools()->forAssistant(), 'note', 'key');
        $this->assertStringContainsString('<!--strumento:ricerca-->', $notes['search']);
        $this->assertArrayHasKey('stats', $notes);
        $this->assertArrayHasKey('protected', $notes);
    }
}
