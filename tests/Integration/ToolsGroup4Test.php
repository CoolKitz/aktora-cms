<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Response;
use Aktora\Forms\Mailer;
use Aktora\Tests\AppTestCase;
use Aktora\Tools\LinkChecker;
use Aktora\Tools\LinkProbe;
use Aktora\Tools\Reviews;
use Aktora\Users\Roles;

/** Strumenti, group 4: broken links, Google reviews. No real network: DNS and HTTP are fakes. */
final class ToolsGroup4Test extends AppTestCase
{
    private int $adminId;
    private int $editorId;
    /** @var list<array{to:string, subject:string, body:string}> */
    private array $sent = [];
    /** @var list<array{0:string, 1:string}> url, method */
    private array $probed = [];
    /** @var list<array{method:string, url:string, headers:array<string,string>, body:?string}> */
    private array $google = [];
    /** @var array{status:int, body:string, error:?string} */
    private array $googleAnswer = ['status' => 200, 'body' => '{}', 'error' => null];

    private const DNS = ['ok.example' => ['93.184.216.34'], 'gone.example' => ['93.184.216.35'], 'nohead.example' => ['93.184.216.36'],
        'loop.example' => ['93.184.216.37'], 'shy.example' => ['93.184.216.38'], 'intranet.example' => ['192.168.1.10'], 'moved.example' => ['93.184.216.39']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->editorId = $this->createUser(Roles::EDITOR);
        $this->app->settings()->set('site_name', 'Sito Prova');
        $this->app->settings()->set('site_url', 'https://www.sito.example');
        $this->app->setService('mailer', new Mailer('noreply@example.com', 'Aktora', function (string $to, string $subject, string $body, string $headers): bool {
            $this->sent[] = ['to' => $to, 'subject' => mb_decode_mimeheader($subject), 'body' => $body];
            return true;
        }));
        $probe = new LinkProbe(
            static fn(string $host): array => self::DNS[$host] ?? [],
            function (string $url, string $ip, string $method, int $timeout): array {
                $this->probed[] = [$url, $method];
                $host = (string)parse_url($url, PHP_URL_HOST);
                return match ($host) {
                    'ok.example' => ['status' => 200, 'location' => null, 'error' => null],
                    'gone.example' => ['status' => 404, 'location' => null, 'error' => null],
                    'nohead.example' => ['status' => $method === 'HEAD' ? 405 : 200, 'location' => null, 'error' => null],
                    'loop.example' => ['status' => 302, 'location' => $url === 'https://loop.example/a' ? '/b' : '/a', 'error' => null],
                    'shy.example' => ['status' => 999, 'location' => null, 'error' => null],
                    'moved.example' => ['status' => 301, 'location' => 'http://intranet.example/x', 'error' => null],
                    default => ['status' => 0, 'location' => null, 'error' => 'il sito non risponde'],
                };
            }
        );
        $this->app->setService('linkChecker', new LinkChecker($this->app, $probe));
        $this->app->setService('reviews', new Reviews($this->app, function (string $method, string $url, array $headers, ?string $body): array {
            $this->google[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            return $this->googleAnswer;
        }));
    }

    /** @param array<string,string> $extra */
    private function page(string $slug, string $html, string $status = 'published', array $extra = []): int
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', ['title' => ucfirst($slug), 'slug' => $slug, 'status' => $status, 'lang' => 'it', 'html' => $html] + $extra);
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

    // ---- broken links ----------------------------------------------------------------------------------------

    public function testLinksAreCollectedAndNormalized(): void
    {
        $this->page('home', '<p>Home</p>');
        $links = $this->app->linkChecker()->linksIn(
            '<a href="/servizi">a</a><a href="https://www.sito.example/chi-siamo#team">b</a><a href="contatti">c</a><a href="mailto:a@b.it">d</a>'
            . '<a href="tel:+39011">e</a><a href="javascript:alert(1)">f</a><a href="/admin/pages">g</a><a href="#sezione">h</a><a href="#">i</a>'
            . '<img src="/media/7/foto.jpg"><a href="https://ok.example/pagina#x">j</a><a href="//ok.example/rel">k</a><!-- <a href="/nascosto">x</a> -->',
            'blog/articolo'
        );
        sort($links);
        $this->assertSame(['/blog/articolo#sezione', '/blog/contatti', '/chi-siamo#team', '/media/7/foto.jpg', '/servizi', 'https://ok.example/pagina', 'https://ok.example/rel'], $links);
    }

    public function testAWholeCheckFromThePanel(): void
    {
        $this->page('home', '<h2 id="orari">Orari</h2><a href="/servizi">ok</a><a href="/sparita">404</a><a href="/bozza">bozza</a><a href="/#orari">ancora ok</a><a href="/#nessuna">ancora no</a>'
            . '<a href="/vecchia">redirect</a><a href="/media/99/x.pdf">file</a><a href="/cerca">ricerca spenta</a>');
        $this->page('servizi', '<a href="https://ok.example/">ok</a> <a href="https://gone.example/p">404</a> <a href="https://nohead.example/">HEAD no</a>'
            . '<a href="https://nodns.example/">dns</a><a href="https://loop.example/a">loop</a><a href="https://shy.example/">999</a><a href="http://intranet.example/">lan</a>'
            . '<a href="https://moved.example/">verso la lan</a><a href="https://ok.example:8080/">porta</a>');
        $this->page('bozza', '<p>non pubblicata</p>', 'draft');
        $this->loginAs($this->adminId);
        $this->post('/admin/redirects', ['source' => '/vecchia', 'target_type' => 'page', 'target_page_id' => (string)$this->app->pages()->findBySlug('servizi')['id'], 'code' => '301']);
        $this->logout();

        $this->loginAs($this->editorId);
        $this->assertSame(404, $this->post('/admin/links/start')->status(), 'tool off');
        $this->logout();
        $this->saveTool('links', ['enabled' => '1', 'email' => '1']);
        $this->loginAs($this->editorId);
        $this->assertRedirectTo('/admin/links', $this->post('/admin/links/start'));
        $this->assertStringContainsString('data-links-step', $this->get('/admin/links')->body());
        do {
            $r = $this->request('POST', '/admin/links/step', ['_token' => $this->app->csrf()->token()], ['Origin' => 'http://localhost', 'X-Aktora-Step' => '1']);
            $step = json_decode($r->body(), true);
        } while ($step['running'] === true);
        $this->assertSame([], $this->sent, 'a manual check sends no email');

        $states = [];
        foreach ($this->app->db()->fetchAll('SELECT url, state, detail FROM {link_checks}') as $l) {
            $states[$l['url']] = $l['state'] . ': ' . $l['detail'];
        }
        $expect = [
            '/servizi' => 'ok: pagina', '/sparita' => 'broken: pagina non trovata (404)', '/bozza' => 'broken: pagina non pubblicata', '/#orari' => 'ok: pagina',
            '/#nessuna' => 'warning: ancora "#nessuna" non trovata nella pagina', '/vecchia' => 'warning: reindirizzato: meglio puntare al nuovo indirizzo',
            '/media/99/x.pdf' => 'broken: file non trovato nei Media', '/cerca' => 'broken: pagina non trovata (404)',
            'https://ok.example/' => 'ok: 200', 'https://gone.example/p' => 'broken: pagina non trovata (404)', 'https://nohead.example/' => 'ok: 200',
            'https://nodns.example/' => 'broken: dominio inesistente', 'https://loop.example/a' => 'broken: reindirizzamento circolare',
            'https://shy.example/' => 'warning: il sito non permette la verifica (999)', 'http://intranet.example/' => 'warning: indirizzo interno o riservato: non controllato',
            'https://moved.example/' => 'warning: indirizzo interno o riservato: non controllato', 'https://ok.example:8080/' => 'warning: porta o credenziali nell\'indirizzo: non controllato',
        ];
        ksort($expect);
        ksort($states);
        $this->assertSame($expect, $states);
        foreach ($this->probed as [$url]) {
            $this->assertStringNotContainsString('intranet', $url, 'never a request to a private address');
        }

        $page = $this->get('/admin/links')->body();
        $this->assertStringContainsString('https://gone.example/p', $page);
        $this->assertStringContainsString('/admin/pages/' . $this->app->pages()->findBySlug('servizi')['id'] . '/edit', $page, 'where to fix it');
        $id = (int)$this->app->db()->value("SELECT id FROM {link_checks} WHERE url = '/sparita'");
        $this->assertRedirectTo('/admin/links', $this->post('/admin/links/' . $id . '/ignore', ['ignored' => '1']));
        $this->assertSame(1, (int)$this->app->db()->value('SELECT ignored FROM {link_checks} WHERE id = ?', [$id]));
        $this->assertStringContainsString('link rotti</strong>', $this->get('/admin')->body(), 'dashboard warning');
        $this->assertStringContainsString('href="/admin/links"', $this->get('/admin')->body(), 'menu entry while the tool is on');
        $this->logout();
    }

    public function testOnlyFragmentsShownOnTheSiteAreChecked(): void
    {
        $this->page('home', '<p>Home <!--snippet:usato--></p>');
        $this->loginAs($this->adminId);
        $this->post('/admin/snippets', ['name' => 'Usato', 'snippet_key' => 'usato', 'html' => '<a href="/da-frammento-usato">x</a>']);
        $this->post('/admin/snippets', ['name' => 'Inutile', 'snippet_key' => 'inutile', 'html' => '<a href="https://ok.example/inutile">y</a>']);
        $this->logout();
        $this->app->linkChecker()->start('manual');
        $urls = array_column($this->app->db()->fetchAll('SELECT url FROM {link_checks}'), 'url');
        $this->assertContains('/da-frammento-usato', $urls);
        $this->assertNotContains('https://ok.example/inutile', $urls);
    }

    public function testWeeklyCheckEmailsOnlyNewBrokenLinks(): void
    {
        $this->page('home', '<a href="https://gone.example/p">x</a><a href="/sparita">y</a>');
        $this->saveTool('links', ['enabled' => '1', 'email' => '1']);
        $checker = $this->app->linkChecker();
        for ($i = 0; $i < 5 && ($i === 0 || $checker->state()['running']); $i++) {
            $checker->tickIfDue();
        }
        $this->app->runDeferred();
        $this->assertSame(['admin@example.com'], array_column($this->sent, 'to'), 'administrators only');
        $this->assertStringContainsString('2 link rotti nuovi', $this->sent[0]['subject']);
        $this->assertStringContainsString('https://gone.example/p', $this->sent[0]['body']);
        $this->assertStringContainsString('https://www.sito.example/admin/links', $this->sent[0]['body']);

        // Not due again for a week; when it runs again, the same links are not news.
        $this->sent = [];
        $checker->tickIfDue();
        $this->assertFalse($checker->state()['running']);
        $this->app->settings()->set('link_check', (string)json_encode(['running' => false, 'finished_at' => gmdate('Y-m-d H:i:s', time() - 8 * 86400)] + $checker->state()));
        for ($i = 0; $i < 5 && ($i === 0 || $checker->state()['running']); $i++) {
            $checker->tickIfDue();
        }
        $this->app->runDeferred();
        $this->assertSame([], $this->sent);

        // A link that broke since then is.
        $this->page('nuova', '<a href="https://nodns.example/">z</a>');
        $this->saveTool('links', ['enabled' => '1']);
        $this->assertFalse($this->app->tools()->config('links')['email'], 'email switched off');
        $checker->runAll('auto');
        $this->app->runDeferred();
        $this->assertSame([], $this->sent);
    }

    // ---- Google reviews --------------------------------------------------------------------------------------

    private const PLACE = 'ChIJN1t_tDeuEmsRUsoyG83frY4';

    private function placeJson(string $text = 'Ottimo studio'): string
    {
        return (string)json_encode([
            'id' => self::PLACE, 'displayName' => ['text' => 'Studio <Rossi>'], 'rating' => 4.6, 'userRatingCount' => 87, 'googleMapsUri' => 'https://maps.google.com/?cid=123',
            'reviews' => [
                ['rating' => 5, 'relativePublishTimeDescription' => '2 settimane fa', 'publishTime' => '2026-11-10T10:00:00Z', 'text' => ['text' => $text], 'authorAttribution' => ['displayName' => 'Anna <b>Bianchi</b>', 'uri' => 'https://www.google.com/maps/contrib/1', 'photoUri' => 'https://lh3.googleusercontent.com/a.jpg']],
                ['rating' => 2, 'relativePublishTimeDescription' => 'un mese fa', 'text' => ['text' => 'Così così'], 'authorAttribution' => ['displayName' => 'Bruno', 'uri' => 'javascript:alert(1)']],
                ['rating' => 4, 'relativePublishTimeDescription' => 'un anno fa', 'text' => ['text' => 'Bene'], 'authorAttribution' => ['displayName' => 'Carla', 'uri' => 'https://evil.example/']],
            ],
        ]);
    }

    public function testReviewsSetupAndDisplay(): void
    {
        $this->page('home', '<h1>Ciao</h1><!--strumento:recensioni--><!--strumento:recensioni:badge-->');
        $this->assertStringNotContainsString('aktora-reviews', $this->get('/')->body());

        $r = $this->saveTool('reviews', ['enabled' => '1', 'api_key' => 'corta']);
        $this->assertSame(422, $r->status());
        $this->googleAnswer = ['status' => 200, 'body' => (string)json_encode(['places' => [['id' => self::PLACE, 'displayName' => ['text' => 'Studio Rossi'], 'formattedAddress' => 'Via Roma 1, Torino']]]), 'error' => null];
        $this->saveTool('reviews', ['enabled' => '1', 'api_key' => 'AIzaSyTestKey_1234567890abcdefgh', 'layout' => 'grid']);
        $this->assertStringNotContainsString('AIzaSyTestKey', $this->app->settings()->get('reviews_api_key'), 'stored encrypted');
        $this->assertSame('AIzaSyTestKey_1234567890abcdefgh', $this->app->reviews()->apiKey());

        $this->loginAs($this->adminId);
        $found = $this->post('/admin/tools/reviews/search', ['query' => 'Studio Rossi Torino'])->body();
        $this->assertStringContainsString('value="' . self::PLACE . '"', $found);
        $this->assertStringContainsString('Via Roma 1, Torino', $found);
        $this->assertStringNotContainsString('AIzaSyTestKey', $found, 'the key is never shown again');
        $this->assertSame('places.id,places.displayName,places.formattedAddress', end($this->google)['headers']['X-Goog-FieldMask']);
        $this->assertTrue(json_decode((string)end($this->google)['body'], true)['includePureServiceAreaBusinesses'] ?? false, 'businesses without a public address too');
        $this->logout();

        $this->googleAnswer = ['status' => 200, 'body' => $this->placeJson("Ottimo studio.\n<script>alert(1)</script>"), 'error' => null];
        $this->saveTool('reviews', ['enabled' => '1', 'place_id' => self::PLACE, 'place_name' => 'Studio Rossi', 'layout' => 'grid', 'limit' => '5', 'min_rating' => '3']);
        $call = end($this->google);
        $this->assertSame('https://places.googleapis.com/v1/places/' . self::PLACE . '?languageCode=it', $call['url']);
        $this->assertSame(Reviews::FIELD_MASK, $call['headers']['X-Goog-FieldMask']);
        $this->assertSame('AIzaSyTestKey_1234567890abcdefgh', $call['headers']['X-Goog-Api-Key']);

        $html = $this->get('/')->body();
        $this->assertStringContainsString('class="aktora-reviews ar-grid"', $html);
        $this->assertStringContainsString('class="aktora-reviews ar-badge"', $html);
        $this->assertStringContainsString('Studio &lt;Rossi&gt;', $html);
        $this->assertStringContainsString('Anna &lt;b&gt;Bianchi&lt;/b&gt;', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('Così così', $html, 'below the minimum rating');
        $this->assertStringContainsString('Bene', $html);
        $this->assertStringNotContainsString('googleusercontent', $html, 'no photos from Google');
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringContainsString('href="https://maps.google.com/?cid=123"', $html, 'attribution link');
        $this->assertStringContainsString('Recensioni Google', $html);
        $this->assertStringContainsString('aria-label="4,6 su 5"', $html);
    }

    public function testGoogleRefusalsSayWhy(): void
    {
        $why = static fn(string $reason, string $consumer = 'projects/123456789'): string => (string)(new \ReflectionMethod(Reviews::class, 'apiError'))->invoke(null, [
            'status' => 403, 'error' => null,
            'body' => (string)json_encode(['error' => ['code' => 403, 'message' => 'The caller does not have permission', 'status' => 'PERMISSION_DENIED',
                'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => $reason, 'metadata' => ['consumer' => $consumer]]]]]),
        ]);
        $this->assertStringContainsString('non è attiva nel progetto Google 123456789', $why('SERVICE_DISABLED'));
        $this->assertStringContainsString('fatturazione', $why('BILLING_DISABLED'));
        $this->assertStringContainsString('restrizioni API', $why('API_KEY_SERVICE_BLOCKED'));
        $this->assertStringContainsString('referrer HTTP', $why('API_KEY_HTTP_REFERRER_BLOCKED'));
        $this->assertStringNotContainsString('<b>', $why('SERVICE_DISABLED', '<b>x</b>'), 'only digits from the project');
        $this->assertStringContainsString('The caller does not have permission', $why('SOMETHING_ELSE'), 'unknown reason: the general message');
    }

    public function testReviewsUpdateOncePerDayAfterTheResponseAndKeepOldDataOnErrors(): void
    {
        $this->page('home', '<!--strumento:recensioni:carosello-->');
        $this->app->reviews()->setApiKey('AIzaSyTestKey_1234567890abcdefgh');
        $this->googleAnswer = ['status' => 200, 'body' => $this->placeJson(), 'error' => null];
        $this->saveTool('reviews', ['enabled' => '1', 'place_id' => self::PLACE]);
        $calls = count($this->google);
        $this->assertStringContainsString('ar-carousel', $this->get('/')->body());
        $this->app->runDeferred();
        $this->assertCount($calls, $this->google, 'fresh: no call');

        // A day later: the visitor gets the saved copy at once; Google is asked after the response, only once.
        $c = json_decode($this->app->settings()->get('reviews_cache'), true);
        $c['fetched_at'] = time() - 90000;
        $c['tried_at'] = time() - 90000;
        $this->app->settings()->set('reviews_cache', (string)json_encode($c));
        $this->googleAnswer = ['status' => 403, 'body' => '{"error":{"message":"API key not valid"}}', 'error' => null];
        $this->assertStringContainsString('Ottimo studio', $this->get('/')->body());
        $this->assertCount($calls, $this->google, 'nothing while the visitor waits');
        $this->get('/servizi');
        $this->app->runDeferred();
        $this->assertCount($calls + 1, $this->google, 'one update for many visits');
        $this->assertStringContainsString('controlla la chiave API', $this->app->reviews()->cached()['error']);
        $this->assertStringContainsString('Ottimo studio', $this->get('/')->body(), 'old reviews stay on error');
        $this->app->runDeferred();
        $this->assertCount($calls + 1, $this->google, 'after an error, it waits before trying again');
        $this->assertStringContainsString('Ultimo aggiornamento non riuscito', (function (): string {
            $this->loginAs($this->adminId);
            $b = $this->get('/admin/tools/reviews')->body();
            $this->logout();
            return $b;
        })());

        // "Aggiorna ora": one call every few minutes at most.
        $this->loginAs($this->adminId);
        $before = count($this->google);
        $this->post('/admin/tools/reviews/refresh');
        $this->post('/admin/tools/reviews/refresh');
        $this->assertCount($before + 1, $this->google);
        $this->logout();

        // A saved copy with a link that is not Google's (written by something else than normalize()): not shown.
        $c = json_decode($this->app->settings()->get('reviews_cache'), true);
        $c['data']['url'] = 'javascript:alert(1)';
        $c['data']['reviews'][0]['author_url'] = 'https://evil.example/';
        $this->app->settings()->set('reviews_cache', (string)json_encode($c));
        $this->app->pageCache()->clear();
        $html = $this->get('/')->body();
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('evil.example', $html);

        $this->assertFalse(Reviews::validPlaceId('../../x'));
        $r = $this->saveTool('reviews', ['enabled' => '1', 'place_id' => 'abc/../../admin']);
        $this->assertSame(422, $r->status());
    }
}
