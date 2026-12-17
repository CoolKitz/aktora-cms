<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tracking\Tracking;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class TrackingTest extends AppTestCase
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

    /** @return list<string> the code waiting for consent to $category (Aktora mode), decoded */
    private static function blocked(string $html, string $category): array
    {
        preg_match_all('#<script type="application/json" data-aktora-consent="' . $category . '">(.*?)</script>#s', $html, $m);
        return array_map(static fn(string $j): string => (string)json_decode($j), $m[1]);
    }

    private function page(string $slug, string $html = '<h1>Ciao</h1>'): int
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => $html, 'js' => 'pagina();']);
        $this->logout();
        return (int)$this->app->pages()->findBySlug($slug)['id'];
    }

    /** @param array<string,mixed> $data */
    private function saveTracking(array $data): \Aktora\Core\Response
    {
        $this->loginAs($this->adminId);
        $r = $this->post('/admin/tracking', $data);
        $this->logout();
        return $r;
    }

    public function testNothingIsAddedUntilConfigured(): void
    {
        $this->page('home');
        $html = $this->get('/')->body();
        $this->assertStringNotContainsString('aktora-consent', $html);
        $this->assertStringNotContainsString('googletagmanager', $html);
    }

    public function testServicesAreBlockedBehindAktoraBanner(): void
    {
        $this->page('home');
        $this->assertSame(303, $this->saveTracking([
            'services' => ['ga4' => ['id' => 'g-abc123xyz9', 'category' => 'statistiche'], 'meta' => ['id' => '123456789012345', 'category' => 'marketing']],
            'custom' => [['name' => 'Necessario', 'position' => 'body_end', 'category' => 'necessario', 'code' => '<script>necessario();</script>']],
            'button' => '1',
        ])->status());
        $html = $this->get('/')->body();
        $this->assertStringStartsWith('<script async src="https://www.googletagmanager.com/gtag/js?id=G-ABC123XYZ9"></script>', self::blocked($html, 'statistiche')[0]);
        $this->assertStringStartsWith('<script>!function(f,b,e,v,n,t,s)', self::blocked($html, 'marketing')[0]);
        $this->assertStringContainsString("fbq('init','123456789012345')", self::blocked($html, 'marketing')[0]);
        $this->assertStringNotContainsString('googletagmanager.com/gtag/js?id=G-ABC123XYZ9"></script>', $html, 'nothing loads before consent');
        $this->assertStringContainsString('<script>necessario();</script>', $html, 'necessary code runs straight away');
        $this->assertStringContainsString('id="aktora-consent"', $html);
        $this->assertStringContainsString('"cats":["statistiche","marketing"]', $html);
        $this->assertStringContainsString('id="aktora-consent-open"', $html);
        // Placement: services early in <head>, banner last in <body>, after the page's own script.
        $this->assertLessThan(strpos($html, '<title>'), strpos($html, 'googletagmanager'));
        $this->assertLessThan(strpos($html, 'id="aktora-consent"'), strpos($html, 'pagina();'));
        $this->assertLessThan(strpos($html, '</body>'), strpos($html, 'id="aktora-consent"'));
    }

    public function testIubendaModeTagsCodeForPriorBlocking(): void
    {
        $this->page('home');
        $this->saveTracking([
            'iubenda' => '<script type="text/javascript" src="https://embeds.iubenda.com/widgets/abc.js"></script>',
            'services' => ['ga4' => ['id' => 'G-ABC123XYZ9', 'category' => 'statistiche']],
            'custom' => [['name' => 'Pixel', 'position' => 'body_start', 'category' => 'marketing', 'code' => "<script class='x' src=\"https://p.example/p.js\"></script><img src=\"https://p.example/p.gif\" alt=\"\"><noscript><img src=\"https://p.example/n.gif\"></noscript><script type=\"application/ld+json\">{}</script>"]],
        ]);
        $html = $this->get('/')->body();
        $this->assertStringNotContainsString('aktora-consent"', $html, 'no Aktora banner with iubenda');
        $this->assertStringContainsString('<script type="text/javascript" src="https://embeds.iubenda.com/widgets/abc.js"></script>', $html);
        $this->assertLessThan(strpos($html, 'googletagmanager'), strpos($html, 'embeds.iubenda.com'), 'iubenda first');
        $this->assertStringContainsString('<script async data-suppressedsrc="https://www.googletagmanager.com/gtag/js?id=G-ABC123XYZ9" type="text/plain" class="_iub_cs_activate" data-iub-purposes="4">', $html);
        $this->assertStringContainsString('<script type="text/plain" class="_iub_cs_activate-inline" data-iub-purposes="4">window.dataLayer', $html);
        $this->assertStringContainsString('<script class="x _iub_cs_activate" data-suppressedsrc="https://p.example/p.js" type="text/plain" data-iub-purposes="5">', $html);
        $this->assertStringContainsString('<img src="about:blank" alt="" suppressedsrc="https://p.example/p.gif" class="_iub_cs_activate" data-iub-purposes="5">', $html);
        $this->assertStringNotContainsString('n.gif', $html, 'noscript dropped');
        $this->assertStringContainsString('<script type="application/ld+json">{}</script>', $html, 'data blocks untouched');
        $this->assertStringContainsString('_iub.cs.api.openPreferences()', $html);
    }

    public function testExcludedPagesKeepOnlyTheConsentChoice(): void
    {
        $this->page('home');
        $privacy = $this->page('privacy');
        $this->saveTracking(['services' => ['clarity' => ['id' => 'abcd1234ef', 'category' => 'statistiche']], 'excluded' => [(string)$privacy]]);
        $this->assertStringContainsString('clarity.ms', $this->get('/')->body());
        $html = $this->get('/privacy')->body();
        $this->assertStringNotContainsString('clarity.ms', $html);
        $this->assertStringContainsString('"auto":false', $html, 'banner reachable, not opened by itself');
    }

    public function testFullDocumentsGetCodeAfterHeadAndBody(): void
    {
        $this->page('home', "<!DOCTYPE html>\n<html><head><meta charset=\"utf-8\"><title>T</title></head><body class=\"b\"><p>x</p></body></html>");
        $this->saveTracking([
            'services' => ['gtm' => ['id' => 'GTM-AB12CD3', 'category' => 'marketing']],
            'custom' => [['position' => 'body_start', 'category' => 'necessario', 'code' => '<div id="inizio"></div>']],
        ]);
        $html = $this->get('/')->body();
        $this->assertStringContainsString("<head>\n<script type=\"application/json\" data-aktora-consent=\"marketing\">", $html);
        $this->assertStringStartsWith('<script>(function(w,d,s,l,i)', self::blocked($html, 'marketing')[0]);
        $this->assertStringContainsString("<body class=\"b\">\n<div id=\"inizio\"></div><p>x</p>", $html);
        $this->assertSame(1, substr_count($html, 'id="aktora-consent"'));
    }

    public function testValidationAndPermissions(): void
    {
        [, $errors] = Tracking::normalize([
            'services' => ['ga4' => ['id' => "G-1');alert(1)//"], 'meta' => ['id' => '12ab'], 'gtm' => ['id' => 'GTM-OK1234', 'category' => 'inventata']],
            'iubenda' => '<script>non iubenda</script>',
            'privacy_url' => 'javascript:alert(1)',
            'custom' => [['code' => str_repeat('a', Tracking::CODE_MAX + 1)]],
        ]);
        $this->assertCount(5, $errors);
        [$ok] = Tracking::normalize(['services' => ['gtm' => ['id' => 'gtm-ok1234', 'category' => 'inventata']]]);
        $this->assertSame(['id' => 'GTM-OK1234', 'category' => 'marketing'], $ok['services']['gtm']);

        $this->assertSame(422, $this->saveTracking(['services' => ['ga4' => ['id' => 'UA-123']]])->status());
        $this->assertSame('', $this->app->settings()->get('tracking', ''));

        $this->loginAs($this->editorId);
        $this->assertSame(403, $this->get('/admin/tracking')->status());
        $this->assertSame(403, $this->post('/admin/tracking', ['services' => ['ga4' => ['id' => 'G-ABC123XYZ9']]])->status());
    }

    public function testCacheIsClearedAndCspGapsReported(): void
    {
        $this->page('home');
        $this->get('/');
        $this->assertSame('hit', $this->get('/')->header('X-Aktora-Cache'));
        $this->app->settings()->set('public_csp', "default-src 'self'; script-src 'self' 'unsafe-inline' https://www.googletagmanager.com; img-src *");
        $this->saveTracking(['services' => ['ga4' => ['id' => 'G-ABC123XYZ9'], 'meta' => ['id' => '123456789']]]);
        $this->assertStringContainsString('googletagmanager', $this->get('/')->body());
        $gaps = $this->app->tracking()->cspGaps($this->app->settings()->get('public_csp'));
        $this->assertSame(['https://connect.facebook.net'], $gaps['script-src']);
        $this->assertContains('https://*.google-analytics.com', $gaps['connect-src']);
        $this->assertArrayNotHasKey('img-src', $gaps);
        $this->loginAs($this->adminId);
        $this->assertStringContainsString('https://connect.facebook.net', $this->get('/admin/tracking')->body());
    }

    /** Attack round: tags inside attributes, comments and scripts are text, not places to insert code. */
    public function testOnlyRealTagsAreInsertionPoints(): void
    {
        $doc = "<!DOCTYPE html>\n<html data-x=\"<head>\"><!-- layout: <body> --><head><meta name=\"description\" content=\"Guida al tag <body> in HTML\"><script>var s=\"</body>\";</script><title>T</title></head>"
            . "<body><p title=\"</body>\">x</p></body></html>";
        $this->page('home', $doc);
        $this->saveTracking(['custom' => [
            ['position' => 'head', 'category' => 'necessario', 'code' => '<script>testa();</script>'],
            ['position' => 'body_start', 'category' => 'necessario', 'code' => '<script>inizio();</script>'],
            ['position' => 'body_end', 'category' => 'statistiche', 'code' => '<script>fine();</script>'],
        ]]);
        $html = $this->get('/')->body();
        $this->assertStringContainsString("<head>\n<script>testa();</script>", $html);
        $this->assertStringContainsString("<body>\n<script>inizio();</script><p title=\"</body>\">", $html);
        $this->assertStringContainsString('data-x="<head>"', $html);
        $this->assertStringContainsString('content="Guida al tag <body> in HTML"', $html);
        $this->assertStringContainsString('var s="</body>";', $html);
        $this->assertMatchesRegularExpression('#x</p>.*data-aktora-consent="statistiche".*</body></html>#s', $html);
        $this->assertSame(['<script>fine();</script>'], self::blocked($html, 'statistiche'));
    }

    public function testDocumentsWithoutHeadOrBodyKeepTheCode(): void
    {
        $this->page('home', "<!DOCTYPE html>\n<html><p>senza head</p></html>");
        $this->saveTracking(['custom' => [
            ['position' => 'head', 'category' => 'necessario', 'code' => '<script>testa();</script>'],
            ['position' => 'body_start', 'category' => 'necessario', 'code' => '<script>inizio();</script>'],
        ]]);
        $html = $this->get('/')->body();
        $this->assertStringContainsString('testa();', $html);
        $this->assertStringContainsString('inizio();', $html);
        $this->assertLessThan(strpos($html, '<p>senza head'), strpos($html, 'testa();'));
    }

    public function testUnbalancedCodeStaysInsideItsPlaceholder(): void
    {
        $this->page('home');
        $this->saveTracking(['custom' => [['position' => 'body_start', 'category' => 'marketing', 'code' => '<template><b>x</template></template><script>non chiuso <!-- <plaintext>']]]);
        $html = $this->get('/')->body();
        $this->assertStringNotContainsString('<plaintext>', $html);
        $this->assertStringNotContainsString('<template>', $html);
        $this->assertStringContainsString('<h1>Ciao</h1>', $html);
        $this->assertStringContainsString('id="aktora-consent"', $html);
    }

    public function testIubendaRefusesWhatItCannotHoldBack(): void
    {
        $cases = [
            '<link rel="stylesheet" href="https://fonts.example/css">',
            '<img src="https://p.example/x.gif" onerror="alert(1)">',
            '<img srcset="https://p.example/x.gif 1x">',
            '<script type="text/ecmascript">x()</script>',
            '<script type="text/javascript" type="x">x()</script>',
            '<script type="module">x()</script>',
            '<iframe srcdoc="<script>x()</script>"></iframe>',
            '<video src="https://p.example/v.mp4"></video>',
            '<style>@import url(https://p.example/s.css)</style>',
            '<div style="background:url(https://p.example/b.png)"></div>',
            '<img x"=1 src=X>',
            '<svg onload="x()"></svg>',
        ];
        foreach ($cases as $code) {
            [, $errors] = Tracking::normalize(['iubenda' => '<script src="https://cdn.iubenda.com/cs/iubenda_cs.js"></script>', 'custom' => [['name' => 'P', 'position' => 'body_end', 'category' => 'marketing', 'code' => $code]]]);
            $this->assertNotSame([], $errors, $code);
        }
        // Accepted: what iubenda blocks, plain markup, data blocks; necessary code is not checked.
        [, $errors] = Tracking::normalize(['iubenda' => '<script src="https://cdn.iubenda.com/cs/iubenda_cs.js"></script>', 'custom' => [
            ['position' => 'body_end', 'category' => 'marketing', 'code' => '<!-- Pixel --><script>var t="<img src=x>";</script><noscript><img src="n.gif"></noscript><div><a href="/x">x</a></div><img src="p.gif" alt="">'],
            ['position' => 'body_end', 'category' => 'necessario', 'code' => '<link rel="stylesheet" href="/s.css">'],
        ]]);
        $this->assertSame([], $errors);
        // An unquoted value with an apostrophe is still one attribute for the browser: rewritten, not skipped.
        $this->assertSame('<img src="about:blank" alt="it\'s" suppressedsrc="X" class="_iub_cs_activate" data-iub-purposes="5">', Tracking::iubendaBlocked("<img src=X alt=it's>", 5));
        $this->assertSame('<script type="text/plain" class="_iub_cs_activate-inline" data-iub-purposes="5">var t="<img src=x>";</script>', Tracking::iubendaBlocked('<script>var t="<img src=x>";</script>', 5), 'JS strings are not rewritten');
    }

    public function testHeadAcceptsOnlyHeadTags(): void
    {
        [, $errors] = Tracking::normalize(['custom' => [['name' => 'P', 'position' => 'head', 'category' => 'necessario', 'code' => '<script>x()</script><img src="p.gif">']]]);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('<img>', $errors[0]);
        [, $errors] = Tracking::normalize(['custom' => [['position' => 'head', 'category' => 'necessario', 'code' => "<!-- c -->\n<script>x()</script><noscript><img src=\"p.gif\"></noscript><link rel=\"preconnect\" href=\"https://x.example\">"]]]);
        $this->assertSame([], $errors);
    }

    public function testCspHintsFollowTheBrowser(): void
    {
        $t = Tracking::normalize(['services' => ['ga4' => ['id' => 'G-ABC123XYZ9']]])[0];
        $gaps = $this->app->tracking()->cspGaps("script-src 'nonce-abc' 'UNSAFE-INLINE' https://www.googletagmanager.com; script-src *", $t);
        $this->assertStringContainsString('ignora', $gaps['script-src'][0]);
        $gaps = $this->app->tracking()->cspGaps("script-src *; script-src-elem 'self'", $t);
        $this->assertArrayHasKey('script-src-elem', $gaps);
        [, $errors] = Tracking::normalize(['privacy_url' => '//evil.example/x']);
        $this->assertCount(1, $errors);
    }
}
