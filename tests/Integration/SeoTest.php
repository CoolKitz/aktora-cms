<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Pages\PageRepository;
use Aktora\Seo\Seo;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class SeoTest extends AppTestCase
{
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
        $this->app->settings()->set('site_name', 'Studio Rossi');
        $this->app->settings()->set('site_url', 'https://www.example.it');
    }

    private function image(string $name = 'copertina.jpg', int $w = 1200, int $h = 630, string $visibility = 'public', string $mime = 'image/jpeg'): int
    {
        return $this->app->mediaRepo()->create([
            'filename' => bin2hex(random_bytes(8)) . '.jpg', 'original_name' => $name, 'mime' => $mime, 'size' => 1000,
            'width' => $w, 'height' => $h, 'hash' => bin2hex(random_bytes(16)), 'visibility' => $visibility, 'user_id' => null,
        ]);
    }

    /** @param array<string,string> $extra */
    private function savePage(string $slug, array $extra = [], int $id = 0): \Aktora\Core\Response
    {
        return $this->post($id > 0 ? '/admin/pages/' . $id : '/admin/pages', $extra + ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => "<p>$slug</p>"]);
    }

    private function admin(): int
    {
        $id = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        return $id;
    }

    public function testSharingTagsOnAPublicPage(): void
    {
        $this->loginAs($this->editorId);
        $img = $this->image();
        $this->savePage('servizi', ['meta_title' => 'Servizi dello studio', 'meta_description' => 'Cosa facciamo.', 'og_image_id' => (string)$img]);
        $this->logout();
        $html = $this->get('/servizi')->body();
        $this->assertStringContainsString('<link rel="canonical" href="https://www.example.it/servizi">', $html);
        $this->assertStringContainsString('<meta property="og:title" content="Servizi dello studio">', $html, 'falls back to the meta title');
        $this->assertStringContainsString('<meta property="og:description" content="Cosa facciamo.">', $html);
        $this->assertStringContainsString('<meta property="og:url" content="https://www.example.it/servizi">', $html);
        $v = $this->app->mediaVariants()->version((array)$this->app->mediaRepo()->find($img));
        $this->assertStringContainsString('<meta property="og:image" content="https://www.example.it/media/' . $img . '/copertina.jpg?v=' . $v . '">', $html, 'versioned like every media address');
        $this->assertStringContainsString('<meta property="og:image:width" content="1200">', $html);
        $this->assertStringContainsString('<meta property="og:locale" content="it_IT">', $html);
        $this->assertStringContainsString('<meta property="og:site_name" content="Studio Rossi">', $html);
        $this->assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);
        $this->assertStringNotContainsString('application/ld+json', $html, 'not the home: no site data');
    }

    public function testFallbacksAndArticleDates(): void
    {
        $this->loginAs($this->editorId);
        $this->savePage('news', ['og_title' => 'Titolo "social" <b>', 'og_type' => 'article']);
        $this->logout();
        $html = $this->get('/news')->body();
        $this->assertStringContainsString('content="Titolo &quot;social&quot; &lt;b&gt;"', $html, 'escaped');
        $this->assertStringContainsString('<meta name="twitter:card" content="summary">', $html, 'no image: small card');
        $this->assertStringContainsString('article:published_time', $html);

        $default = $this->image('logo.png');
        $this->app->settings()->set('seo_default_image', (string)$default);
        $this->app->settings()->set('seo_twitter', '@studiorossi');
        $this->app->pageCache()->clear();
        $html = $this->get('/news')->body();
        $this->assertStringContainsString('/media/' . $default . '/logo.png', $html, 'site default image');
        $this->assertStringContainsString('<meta name="twitter:site" content="@studiorossi">', $html);
    }

    public function testImageMustBePublicAndReadableBySocialNetworks(): void
    {
        $this->loginAs($this->editorId);
        $private = $this->image('riservata.jpg', 1200, 630, 'private');
        $pdf = $this->image('listino.pdf', 0, 0, 'public', 'application/pdf');
        foreach ([$private, $pdf, 999] as $id) {
            $r = $this->savePage('p' . $id, ['og_image_id' => (string)$id]);
            $this->assertSame(422, $r->status());
            $this->assertStringContainsString('Immagine di condivisione non valida', $r->body());
        }
    }

    public function testFullDocumentKeepsWhatTheAuthorWrote(): void
    {
        $this->loginAs($this->editorId);
        $doc = "<!DOCTYPE html><html><head><title>Mio</title><meta property=\"og:title\" content=\"Mio titolo\">\n<link rel=\"canonical\" href=\"https://altro.it/x\"></head><body>x</body></html>";
        $this->savePage('doc', ['html' => $doc]);
        $this->logout();
        $html = $this->get('/doc')->body();
        $this->assertSame(1, substr_count($html, 'og:title'), 'not duplicated');
        $this->assertSame(1, substr_count($html, 'rel="canonical"'));
        $this->assertStringContainsString('https://altro.it/x', $html);
        $this->assertStringContainsString('og:url', $html, 'the missing ones are added');
    }

    public function testPageJsonLdIsValidatedAndCannotBreakOut(): void
    {
        $this->loginAs($this->editorId);
        $r = $this->savePage('faq', ['jsonld' => '{"@type": "FAQPage",']);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('non è JSON valido', $r->body());
        $this->assertSame(422, $this->savePage('faq', ['jsonld' => '"solo testo"'])->status());

        $this->savePage('faq', ['jsonld' => '{"@context":"https://schema.org","@type":"FAQPage","name":"</script><script>alert(1)</script>"}']);
        $page = $this->app->pages()->findBySlug('faq');
        $this->assertStringContainsString("\n", (string)$page['jsonld'], 'stored pretty-printed');
        $this->logout();
        $html = $this->get('/faq')->body();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('</script>', $html);
    }

    public function testHomeDescribesTheLocalBusiness(): void
    {
        $this->loginAs($this->admin());
        $logo = $this->image('logo.png', 512, 512);
        $hours = [];
        foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'] as $d) {
            $hours[$d] = [['open' => '09:00', 'close' => '13:00'], ['open' => '15:00', 'close' => '19:00']];
        }
        $hours['Saturday'] = [['open' => '09:00', 'close' => '12:30']];
        $r = $this->post('/admin/seo', [
            'org_type' => 'LocalBusiness', 'org_business_type' => 'Dentist', 'org_name' => 'Studio Dentistico Rossi', 'org_logo' => (string)$logo,
            'org_same_as' => "https://www.facebook.com/studiorossi\nhttps://www.instagram.com/studiorossi", 'org_phone' => '+39 011 1234567',
            'org_email' => 'info@example.it', 'org_street' => 'Via Roma 1', 'org_city' => 'Torino', 'org_postal' => '10100', 'org_region' => 'TO',
            'org_country' => 'it', 'org_area' => "Torino, Moncalieri\nChieri", 'hours' => $hours,
        ]);
        $this->assertSame(303, $r->status(), $r->body());
        $this->assertStringContainsString('OpeningHoursSpecification', $this->get('/admin/seo')->body(), 'preview of the generated data');

        $this->savePage('home');
        $this->savePage('contatti');
        $this->logout();
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $this->get('/')->body(), $m);
        $data = json_decode($m[1] ?? '', true);
        $this->assertIsArray($data);
        [$site, $org] = $data['@graph'];
        $this->assertSame('WebSite', $site['@type']);
        $this->assertSame(['@id' => 'https://www.example.it/#organization'], $site['publisher']);
        $this->assertSame('Dentist', $org['@type']);
        $this->assertSame('IT', $org['address']['addressCountry']);
        $this->assertSame(['Torino', 'Moncalieri', 'Chieri'], $org['areaServed']);
        $this->assertCount(3, $org['openingHoursSpecification'], 'days with the same hours are grouped');
        $this->assertSame(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], $org['openingHoursSpecification'][0]['dayOfWeek']);
        $this->assertStringContainsString('/media/' . $logo . '/logo.png', $org['logo']);
        $this->assertStringNotContainsString('application/ld+json', $this->get('/contatti')->body(), 'home only');
    }

    public function testSeoSettingsAreValidated(): void
    {
        $this->loginAs($this->admin());
        $r = $this->post('/admin/seo', [
            'org_type' => 'Alieno', 'seo_twitter' => 'nome con spazi', 'org_same_as' => 'http://insicuro.it', 'org_phone' => 'chiamami',
            'org_country' => 'Italia', 'hours' => ['Monday' => [['open' => '19:00', 'close' => '09:00']]], 'org_logo' => '999',
        ]);
        $this->assertSame(422, $r->status());
        foreach (['Tipo non valido', 'Account X non valido', 'Profilo social non valido', 'Telefono non valido', 'Paese non valido', 'Orario non valido per Lunedì', 'Logo non valido'] as $msg) {
            $this->assertStringContainsString($msg, $r->body());
        }
        $this->loginAs($this->editorId);
        $this->assertSame(403, $this->get('/admin/seo')->status(), 'site-wide settings are for administrators');
    }

    public function testRevisionsProposalsAndComparisonCoverSharingFields(): void
    {
        $this->loginAs($this->editorId);
        $this->savePage('home', ['og_title' => 'Uno']);
        $id = (int)$this->app->pages()->findBySlug('home')['id'];
        $rid = $this->app->pages()->propose($id, ['title' => 'Home', 'html' => '<p>home</p>', 'og_title' => 'Due', 'og_type' => 'website'], $this->editorId, 'ai');
        $diff = $this->get("/admin/pages/$id/revisions/$rid/diff")->body();
        $this->assertStringContainsString('Titolo social', $diff);
        $this->post("/admin/pages/$id/revisions/$rid/restore");
        $this->assertSame('Due', $this->app->pages()->find($id)['og_title']);

        // An old revision (no og_type) restores the content without wiping the sharing fields.
        $old = $this->app->db()->insert('page_revisions', ['page_id' => $id, 'title' => 'Home', 'html' => '<p>vecchia</p>', 'created_at' => '2026-01-01 00:00:00', 'pending' => 0]);
        $this->post("/admin/pages/$id/revisions/$old/restore");
        $this->assertSame('<p>vecchia</p>', $this->app->pages()->find($id)['html']);
        $this->assertSame('Due', $this->app->pages()->find($id)['og_title']);
    }

    public function testFingerprintOfPagesWithoutSharingFieldsIsUnchanged(): void
    {
        $page = ['title' => 'T', 'head' => '', 'html' => '<p>x</p>', 'css' => '', 'js' => '', 'meta_title' => '', 'meta_description' => ''];
        $legacy = hash('sha256', implode("\0", ['T', '', '<p>x</p>', '', '', '', '']));
        $this->assertSame($legacy, PageRepository::fingerprint($page + ['og_title' => null, 'og_type' => null]), 'proposals scheduled with 0.10.0 stay valid');
        $this->assertNotSame($legacy, PageRepository::fingerprint($page + ['og_title' => 'x']));
    }

    public function testHelpers(): void
    {
        $this->assertSame('en_GB', Seo::locale('en-GB'));
        $this->assertSame('de_DE', Seo::locale('de'));
        $this->assertNull(Seo::locale('xx'));
        $this->assertSame(['Monday' => [['09:00', '13:00']]], Seo::parseHours('{"Monday":[["09:00","13:00"],["25:00","26:00"]],"Funday":[["09:00","10:00"]]}'));
        $this->assertSame([null, null], Seo::normalizeJsonLd('  '));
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

    public function testMcpReadsWritesAndProposesSharingFields(): void
    {
        $t = $this->app->tokens()->create($this->editorId, 'test', ['pages:read', 'pages:write', 'pages:publish'], null)['token'];
        $img = $this->image();
        $c = $this->call($t, 'create_page', ['title' => 'Evento', 'og_title' => 'Serata', 'og_image_id' => $img, 'og_type' => 'article', 'jsonld' => '{"@context":"https://schema.org","@type":"Event","name":"Serata"}']);
        $this->assertFalse($c['error'], $c['text']);
        $id = $c['data']['id'];
        $p = $this->call($t, 'get_page', ['id' => $id])['data'];
        $this->assertSame(['Serata', $img, 'article'], [$p['og_title'], $p['og_image_id'], $p['og_type']]);
        $this->assertStringContainsString('"Event"', $p['jsonld']);

        $this->assertTrue($this->call($t, 'update_page', ['id' => $id, 'jsonld' => '{rotto'])['error']);
        $this->assertTrue($this->call($t, 'update_page', ['id' => $id, 'og_image_id' => 'uno'])['error']);
        $this->assertTrue($this->call($t, 'update_page', ['id' => $id, 'og_image_id' => 424242])['error']);

        $this->call($t, 'publish_page', ['id' => $id]);
        $u = $this->call($t, 'update_page', ['id' => $id, 'og_title' => 'Serata speciale']);
        $this->assertFalse($u['data']['applied'], 'published: a proposal');
        $this->assertSame('Serata', $this->app->pages()->find($id)['og_title']);
        $this->call($t, 'publish_page', ['id' => $id, 'revision_id' => $u['data']['revision_id']]);
        $page = $this->app->pages()->find($id);
        $this->assertSame('Serata speciale', $page['og_title']);
        $this->assertSame($img, (int)$page['og_image_id'], 'fields not sent stay as they were');
        $this->assertStringContainsString('"Event"', (string)$page['jsonld']);
    }

    public function testWithoutSiteAddressPagesAreNotCachedAndDashboardWarns(): void
    {
        $this->app->settings()->set('site_url', '');
        $this->loginAs($this->editorId);
        $this->savePage('servizi');
        $this->logout();
        $evil = $this->request('GET', '/servizi', [], ['Host' => 'evil.example']);
        $this->assertStringContainsString('http://evil.example/servizi', $evil->body());
        $this->assertSame('bypass', $evil->header('X-Aktora-Cache'));
        $this->assertStringNotContainsString('evil.example', $this->get('/servizi')->body(), 'nobody else gets the forged host');
        $this->loginAs($this->admin());
        $this->assertStringContainsString('Indirizzo pubblico del sito impostato', $this->get('/admin')->body());
    }

    public function testMediaChangesReachCachedPagesAndDoNotBlockEditing(): void
    {
        $this->loginAs($this->editorId);
        $img = $this->image();
        $this->savePage('servizi', ['og_image_id' => (string)$img]);
        $id = (int)$this->app->pages()->findBySlug('servizi')['id'];
        $this->assertStringContainsString('/media/' . $img . '/', $this->get('/servizi')->body());
        $this->post('/admin/media/' . $img . '/visibility');
        $this->assertSame('private', $this->app->mediaRepo()->find($img)['visibility']);
        $this->assertStringNotContainsString('/media/' . $img . '/', $this->get('/servizi')->body(), 'cache cleared');
        $this->assertStringContainsString('non più disponibile', $this->get('/admin/pages/' . $id . '/edit')->body());
        $r = $this->savePage('servizi', ['og_image_id' => (string)$img, 'html' => '<p>nuovo</p>'], $id);
        $this->assertSame(303, $r->status(), 'the rest of the page can still be saved');
    }

    public function testJsonLdKeepsObjectsAndWhatWasTyped(): void
    {
        [$json] = Seo::normalizeJsonLd('{"@type":"Product","offers":{},"x":{"0":"a"}}');
        $this->assertStringContainsString('"offers": {}', (string)$json);
        $this->assertStringContainsString('"0": "a"', (string)$json);
        $this->assertStringContainsString('"offers":{}', Seo::scriptTag((string)$json));
        $this->assertNotNull(Seo::normalizeJsonLd('{"n": 1e400}')[1], 'unrepresentable numbers are an error, not an empty field');
        $this->assertNotNull(Seo::normalizeJsonLd('{}')[1]);
        $this->loginAs($this->editorId);
        $r = $this->savePage('faq', ['jsonld' => '{"@type": "FAQPage", "rotto": ']);
        $this->assertStringContainsString('&quot;rotto&quot;', $r->body(), 'shown again next to the error');
    }
}
