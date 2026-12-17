<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Response;
use Aktora\Tests\AppTestCase;
use Aktora\Tools\Reviews;
use Aktora\Users\Roles;

/** "Multilingua": languages of the site, switcher, per-language fragments, visitor texts in the page's language. */
final class MultilingualTest extends AppTestCase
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
    private function page(string $slug, string $lang, string $html, array $extra = []): int
    {
        $this->loginAs($this->editorId);
        $r = $this->post('/admin/pages', ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => $lang, 'html' => $html] + $extra);
        $this->logout();
        $page = $this->app->pages()->findBySlug($slug);
        $this->assertNotNull($page, $r->body());
        return (int)$page['id'];
    }

    /** @param array<string,mixed> $data */
    private function saveTool(string $key, array $data): Response
    {
        $this->loginAs($this->adminId);
        $r = $this->post('/admin/tools/' . $key, $data);
        $this->logout();
        return $r;
    }

    public function testTextsFollowThePageLanguageEvenWithoutTheTool(): void
    {
        $this->saveTool('toc', ['enabled' => '1']);
        $this->saveTool('search', ['enabled' => '1']);
        $this->page('home', 'it', '<!--strumento:indice--><h2>Uno</h2><!--strumento:ricerca-->');
        $this->page('en/about', 'en-GB', '<!--strumento:indice--><h2>One</h2><!--strumento:ricerca-->');
        $it = $this->get('/')->body();
        $en = $this->get('/en/about')->body();
        $this->assertStringContainsString('<p class="toc-title">Indice</p>', $it);
        $this->assertStringContainsString('<p class="toc-title">Contents</p>', $en);
        $this->assertStringContainsString('placeholder="Search the site…"', $en);
        $this->assertStringContainsString('data-none="No results for “{q}”"', $en);
        $this->assertStringNotContainsString('name="lingua"', $en, 'no language filter without the tool');
    }

    public function testSwitcherFragmentsAndSearchPerLanguage(): void
    {
        $home = $this->page('home', 'it', '<p>Benvenuti, consulenza</p><!--strumento:lingue-->');
        $this->page('chi-siamo', 'it', '<p>Chi siamo, consulenza</p><!--strumento:lingue-->');
        $enHome = $this->page('en', 'en', '<p>Welcome, consulting</p><!--strumento:lingue-->', ['translation_of' => (string)$home]);
        $de = $this->page('de/start', 'de', '<p>Willkommen</p><!--strumento:lingue-->');

        $this->assertStringNotContainsString('aktora-lang', $this->get('/')->body(), 'tool off: the tag goes away');
        $this->assertStringNotContainsString('strumento:lingue', $this->get('/')->body());

        $r = $this->saveTool('languages', ['enabled' => '1', 'main' => 'it', 'others' => ['en', 'de'], 'homes' => ['en' => (string)$enHome], 'style' => 'code']);
        $this->assertSame(303, $r->status(), $r->body());
        $it = $this->get('/')->body();
        $this->assertStringContainsString('<nav class="aktora-lang aktora-lang--code" aria-label="Lingua">', $it);
        $this->assertStringContainsString('<a href="/" hreflang="it" lang="it" title="Italiano" aria-current="true">IT</a>', $it);
        $this->assertStringContainsString('<a href="/en" hreflang="en" lang="en" title="English">EN</a>', $it, 'translation');
        $this->assertStringNotContainsString('hreflang="de"', $it, 'no German translation and no German home: left out');

        $this->saveTool('languages', ['enabled' => '1', 'main' => 'it', 'others' => ['en', 'de'], 'homes' => ['en' => (string)$enHome, 'de' => (string)$de], 'style' => 'name']);
        $about = $this->get('/chi-siamo')->body();
        $this->assertStringContainsString('<a href="/en" hreflang="en" lang="en">English</a>', $about, 'no translation: that language\'s home');
        $this->assertStringContainsString('<a href="/de/start" hreflang="de" lang="de">Deutsch</a>', $about);
        $this->assertStringContainsString('aria-label="Sprache"', $this->get('/de/start')->body());

        $this->saveTool('languages', ['enabled' => '1', 'main' => 'it', 'others' => ['en', 'de'], 'homes' => ['en' => (string)$enHome], 'style' => 'select']);
        $this->assertStringContainsString('<select id="aktora-lang-1" data-aktora-lang>', $this->get('/')->body());

        // A header per language, inserted automatically into the pages of its language only.
        $this->loginAs($this->adminId);
        $this->post('/admin/snippets', ['name' => 'Menu IT', 'snippet_key' => 'menu-it', 'html' => '<nav>MENU-IT</nav>', 'placement' => 'all', 'position' => 'top', 'placement_lang' => 'it']);
        $this->post('/admin/snippets', ['name' => 'Menu EN', 'snippet_key' => 'menu-en', 'html' => '<nav>MENU-EN</nav>', 'placement' => 'all', 'position' => 'top', 'placement_lang' => 'en']);
        $this->post('/admin/snippets', ['name' => 'Footer', 'snippet_key' => 'footer', 'html' => '<footer>FOOT</footer>', 'placement' => 'all', 'position' => 'bottom', 'placement_lang' => '']);
        $this->assertStringContainsString('solo English (en)', $this->get('/admin/snippets/new')->body());
        $this->logout();
        $it = $this->get('/chi-siamo')->body();
        $en = $this->get('/en')->body();
        $this->assertStringContainsString('MENU-IT', $it);
        $this->assertStringNotContainsString('MENU-EN', $it);
        $this->assertStringContainsString('MENU-EN', $en);
        $this->assertStringNotContainsString('MENU-IT', $en);
        $this->assertStringContainsString('FOOT', $it);
        $this->assertStringContainsString('FOOT', $en);
        $used = array_column($this->app->snippets()->referencingPublishedPages('menu-it'), 'slug');
        sort($used);
        $this->assertSame(['chi-siamo', 'home'], $used, 'a fragment for one language is used by that language\'s pages only');

        // Search: only the language searched from.
        $this->saveTool('search', ['enabled' => '1']);
        $this->assertSame(2, json_decode($this->get('/cerca.json?q=consul&lingua=it')->body(), true)['total']);
        $this->assertSame(1, json_decode($this->get('/cerca.json?q=consul&lingua=en')->body(), true)['total']);
        $this->assertSame(2, json_decode($this->get('/cerca.json?q=consul&lingua=xx')->body(), true)['total'], 'unknown language: the main one');
        $page = $this->get('/cerca?q=consulting&lingua=en')->body();
        $this->assertStringContainsString('<html lang="en">', $page);
        $this->assertStringContainsString('1 result for “consulting”', $page);
        $this->assertStringContainsString('<input type="hidden" name="lingua" value="en">', $page);
        $this->assertStringContainsString('f.querySelector("input[type=search]")', $page, 'the quick results listen to the search field, not the hidden language');
        $this->assertStringContainsString('MENU-EN', $page, 'the search page gets the header of its language');
    }

    public function testEditedTextsAndExtraLanguages(): void
    {
        $this->saveTool('search', ['enabled' => '1']);
        $this->page('home', 'it', '<!--strumento:ricerca-->');
        $this->page('pt', 'pt', '<!--strumento:ricerca--><!--strumento:lingue-->');
        $this->page('en', 'en', '<!--strumento:ricerca-->');
        $r = $this->saveTool('languages', ['enabled' => '1', 'main' => 'it', 'others' => ['en'], 'extra' => "pt=Português\nnon valida", 'style' => 'name']);
        $this->assertSame(422, $r->status(), 'a bad extra line is reported');
        $this->assertStringContainsString('il codice della lingua deve avere due o tre lettere', $r->body());
        $this->saveTool('languages', ['enabled' => '1', 'main' => 'it', 'others' => ['en'], 'extra' => 'pt=Português <script>', 'style' => 'name']);
        $c = $this->app->tools()->config('languages');
        $this->assertSame(['en', 'pt'], $c['others']);
        $this->assertSame(['pt' => 'Português script'], $c['names']);
        // One language per form.
        $this->loginAs($this->adminId);
        $this->assertRedirectTo('/admin/tools/languages#texts-en', $this->post('/admin/tools/languages/texts/en', ['texts' => ['search.button' => 'Go <b>"now"</b>', 'non.esiste' => 'x']]));
        $this->post('/admin/tools/languages/texts/pt', ['texts' => ['search.button' => 'Pesquisar']]);
        $this->assertSame(422, $this->post('/admin/tools/languages/texts/fr', ['texts' => ['search.button' => 'Allez']])->status(), 'not a language of the site');
        $this->logout();
        $this->assertSame(['en' => ['search.button' => 'Go <b>"now"</b>'], 'pt' => ['search.button' => 'Pesquisar']], $this->app->languages()->texts(), 'unknown keys and languages dropped');
        $this->assertArrayNotHasKey('texts', $c, 'texts live apart from the tools\' settings');
        $en = $this->get('/en')->body();
        $this->assertStringContainsString('>Go &lt;b&gt;&quot;now&quot;&lt;/b&gt;</button>', $en);
        $pt = $this->get('/pt')->body();
        $this->assertStringContainsString('>Pesquisar</button>', $pt);
        $this->assertStringContainsString('placeholder="Search the site…"', $pt, 'a language Aktora does not ship falls back on English');
        $this->assertStringContainsString('<html lang="pt">', $pt);
        $this->assertStringContainsString('>Cerca</button>', $this->get('/')->body());

        $this->loginAs($this->adminId);
        $card = $this->get('/admin/tools/languages')->body();
        $this->assertStringContainsString('name="texts[search.button]" value="Pesquisar" placeholder="Search"', $card);
        $this->assertStringContainsString('action="/admin/tools/languages/texts/pt"', $card);
        $this->logout();
    }

    public function testLimitsAndChecks(): void
    {
        $home = $this->page('home', 'it', '<p>Ciao</p>');
        $en = $this->page('en', 'en', '<p>Hello</p>', ['translation_of' => (string)$home]);
        $itPage = $this->page('altra', 'it', '<p>Altra</p>');
        $r = $this->saveTool('languages', ['enabled' => '1', 'main' => 'it', 'others' => ['en', 'pt'], 'homes' => ['en' => (string)$itPage]]);
        $this->assertSame(422, $r->status(), 'a home must be in its own language');
        $this->assertStringContainsString('deve essere una pagina pubblicata, non protetta, in quella lingua', $r->body());
        $this->saveTool('languages', ['enabled' => '1', 'main' => 'it', 'others' => ['en', 'pt'], 'homes' => ['en' => (string)$en]]);

        // The visitor texts have a total size limit.
        $full = array_fill_keys(array_keys(\Aktora\I18n\SiteText::TEXTS), str_repeat('é', 600));
        $this->loginAs($this->adminId);
        $this->post('/admin/tools/languages/texts/it', ['texts' => $full]);
        $this->post('/admin/tools/languages/texts/en', ['texts' => $full]);
        $r = $this->post('/admin/tools/languages/texts/pt', ['texts' => $full]);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('superano 300 KB', $r->body());
        $this->assertArrayNotHasKey('pt', $this->app->languages()->texts());

        // A fragment for a language without pages is still online on /cerca when the search is on.
        $this->post('/admin/snippets', ['name' => 'Menu PT', 'snippet_key' => 'menu-pt', 'html' => '<nav>PT</nav>', 'placement' => 'all', 'position' => 'top', 'placement_lang' => 'pt']);
        $this->assertSame([], $this->app->snippets()->referencingPublishedPages('menu-pt'));
        $this->logout();
        $this->saveTool('search', ['enabled' => '1']);
        $this->assertSame(['cerca'], array_column($this->app->snippets()->referencingPublishedPages('menu-pt'), 'slug'));
        $this->assertStringContainsString('<nav>PT</nav>', $this->get('/cerca?q=ab&lingua=pt')->body());

        // A page in a language the site does not have follows the main one, for fragments too.
        $this->loginAs($this->adminId);
        $this->post('/admin/snippets', ['name' => 'Menu IT', 'snippet_key' => 'menu-it', 'html' => '<nav>MENU-IT</nav>', 'placement' => 'all', 'position' => 'top', 'placement_lang' => 'it']);
        $this->logout();
        $this->page('fr/page', 'fr', '<p>Bonjour</p>');
        $this->assertStringContainsString('MENU-IT', $this->get('/fr/page')->body());
    }

    public function testFormsAndConsentSpeakThePageLanguage(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/forms', ['name' => 'Contatti', 'slug' => 'contatti', 'fields' => (string)json_encode([['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true]]),
            'store' => '1', 'active' => '1', 'turnstile' => '0', 'honeypot' => 'website', 'success_message' => 'Grazie mille!']);
        $this->post('/admin/tracking', ['services' => ['ga4' => ['id' => 'G-ABC123XYZ9', 'category' => 'statistiche']]]);
        $this->logout();
        $this->page('home', 'it', '<!--form:contatti-->');
        $this->page('de/kontakt', 'de', '<!--form:contatti-->');
        $de = $this->get('/de/kontakt')->body();
        $this->assertStringContainsString('<button type="submit" class="aktora-submit">Senden</button>', $de);
        $r = $this->request('POST', '/forms/contatti', ['email' => 'nein'], ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/de/kontakt']);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('Ungültige E-Mail-Adresse.', $r->body());
        $this->assertStringContainsString('<html lang="de">', $r->body());
        $ok = $this->request('POST', '/forms/contatti', ['email' => 'a@b.de'], ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/de/kontakt']);
        $this->assertStringContainsString('Nachricht gesendet, danke.', $ok->body(), 'the form\'s own message is in the main language');
        $okIt = $this->request('POST', '/forms/contatti', ['email' => 'c@d.it'], ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/']);
        $odd = $this->request('POST', '/forms/contatti', ['email' => 'e@f.it'], ['Origin' => 'http://localhost', 'Referer' => 'javascript://localhost/%0aalert(1)']);
        $this->assertStringNotContainsString('javascript:', $odd->body(), 'back link: http(s) only');
        $this->assertStringContainsString('Grazie mille!', $okIt->body());
        $this->assertStringContainsString('Alle akzeptieren', $de, 'consent banner in German');
        $this->assertStringContainsString('>Statistik</strong>', $de);
        $this->assertStringContainsString('Accetta tutti', $this->get('/')->body());
    }

    public function testReviewsAskedPerLanguage(): void
    {
        $calls = [];
        $this->app->setService('reviews', new Reviews($this->app, function (string $method, string $url, array $headers, ?string $body) use (&$calls): array {
            $calls[] = $url;
            $lang = str_contains($url, 'languageCode=en') ? 'en' : 'it';
            return ['status' => 200, 'error' => null, 'body' => (string)json_encode(['displayName' => ['text' => 'Studio'], 'rating' => 4.5, 'userRatingCount' => 3, 'googleMapsUri' => 'https://maps.google.com/?cid=1',
                'reviews' => [['rating' => 5, 'text' => ['text' => $lang === 'en' ? 'Great people' : 'Bravissimi'], 'authorAttribution' => ['displayName' => 'Anna']]]])];
        }));
        $home = $this->page('home', 'it', '<!--strumento:recensioni:elenco-->');
        $this->page('en', 'en', '<!--strumento:recensioni:elenco-->', ['translation_of' => (string)$home]);
        $this->saveTool('languages', ['enabled' => '1', 'main' => 'it', 'others' => ['en']]);
        $this->app->reviews()->setApiKey('AIzaSyTestKey_1234567890abcdefgh');
        $this->saveTool('reviews', ['enabled' => '1', 'place_id' => 'ChIJN1t_tDeuEmsRUsoyG83frY4', 'layout' => 'list']);
        $this->assertCount(2, $calls, 'one call per language');
        $this->assertStringContainsString('languageCode=it', $calls[0]);
        $this->assertStringContainsString('languageCode=en', $calls[1]);
        $this->assertStringContainsString('Bravissimi', $this->get('/')->body());
        $en = $this->get('/en')->body();
        $this->assertStringContainsString('Great people', $en);
        $this->assertStringContainsString('3 reviews', $en);
        $this->assertStringContainsString('aria-label="4.5 out of 5"', $en);

        // After an error (e.g. a key no longer valid) the whole site waits before asking again, not each language.
        foreach (['reviews_cache', 'reviews_cache_en'] as $name) {
            $c = json_decode($this->app->settings()->get($name), true);
            $c['fetched_at'] = time() - 200000;
            $this->app->settings()->set($name, (string)json_encode($c));
        }
        $c = json_decode($this->app->settings()->get('reviews_cache'), true);
        $c['error'] = 'Google ha rifiutato la richiesta';
        $c['tried_at'] = time() - 60;
        $this->app->settings()->set('reviews_cache', (string)json_encode($c));
        $before = count($calls);
        $this->get('/en');
        $this->app->runDeferred();
        $this->assertCount($before, $calls);

        // Removing a language drops its copy.
        $this->saveTool('languages', ['enabled' => '1', 'main' => 'it', 'others' => []]);
        $this->assertSame('', $this->app->settings()->get('reviews_cache_en'));
    }
}
