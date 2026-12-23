<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Security\PublicCsp;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** "Sicurezza del sito": the public Content-Security-Policy built by Aktora and the reports of the browsers. */
final class PublicCspTest extends AppTestCase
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

    private function page(string $slug, string $html, string $js = ''): void
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => $html, 'js' => $js]);
        $this->logout();
    }

    /** @param array<string,mixed> $data */
    private function asAdmin(string $path, array $data): \Aktora\Core\Response
    {
        $this->loginAs($this->adminId);
        $r = $this->post($path, $data);
        $this->logout();
        return $r;
    }

    /** @return array<string, list<string>> */
    private static function directives(string $header): array
    {
        $out = [];
        foreach (explode(';', $header) as $part) {
            $tokens = preg_split('/\s+/', trim($part)) ?: [];
            $name = (string)array_shift($tokens);
            if ($name !== '') {
                $out[$name] = $tokens;
            }
        }
        return $out;
    }

    private static function sha(string $script): string
    {
        return "'sha256-" . base64_encode(hash('sha256', $script, true)) . "'";
    }

    public function testOffByDefaultAndOnlyOnHtml(): void
    {
        $this->page('home', '<p>Ciao</p>');
        $r = $this->get('/');
        $this->assertNull($r->header('Content-Security-Policy'));
        $this->assertNull($r->header('Content-Security-Policy-Report-Only'));
        $this->asAdmin('/admin/security', ['mode' => 'enforce']);
        $this->assertNotNull($this->get('/')->header('Content-Security-Policy'));
        $this->assertNull($this->get('/robots.txt')->header('Content-Security-Policy'), 'only HTML pages');
    }

    private function getSecure(string $path): \Aktora\Core\Response
    {
        $req = \Aktora\Core\Request::fromGlobals(
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTPS' => 'on'],
            [],
            [],
            [],
            [],
            $this->app->config(),
        );
        return $this->app->handle($req);
    }

    public function testUpgradeInsecureRequestsOnlyWhenEnforced(): void
    {
        $this->page('home', '<p>Ciao</p>');
        $this->asAdmin('/admin/security', ['mode' => 'report']);
        $report = (string)$this->getSecure('/')->header('Content-Security-Policy-Report-Only');
        $this->assertArrayNotHasKey('upgrade-insecure-requests', self::directives($report), 'ignored by browsers in report-only, and logs a console warning');
        $this->asAdmin('/admin/security', ['mode' => 'enforce']);
        $enforced = (string)$this->getSecure('/')->header('Content-Security-Policy');
        $this->assertArrayHasKey('upgrade-insecure-requests', self::directives($enforced));
    }

    public function testHashesOfEveryInlineScriptAndNothingElse(): void
    {
        $this->asAdmin('/admin/tools/stats', ['enabled' => '1']);
        $this->page('home', "<p onclick=\"rubato()\">x</p><script>\r\nautore();\r\n</script><script src=\"/a.js\"></script>", 'pagina();');
        $this->asAdmin('/admin/security', ['mode' => 'report']);
        $r = $this->get('/');
        $this->assertNull($r->header('Content-Security-Policy'));
        $header = (string)$r->header('Content-Security-Policy-Report-Only');
        $d = self::directives($header);
        $this->assertContains(self::sha("\nautore();\n"), $d['script-src'], 'line breaks as the browser reads them');
        // Every inline script really sent has its hash: the page JS, the statistics, whatever Aktora adds.
        preg_match_all('#<script\b(?![^>]*\ssrc=)[^>]*>(.*?)</script>#s', $r->body(), $m);
        $this->assertGreaterThanOrEqual(3, count($m[1]));
        foreach ($m[1] as $script) {
            if (trim($script) !== '') {
                $this->assertContains(self::sha(str_replace("\r\n", "\n", $script)), $d['script-src']);
            }
        }
        $this->assertNotContains("'unsafe-inline'", $d['script-src'], 'handlers like onclick= stay blocked');
        $this->assertNotContains("'unsafe-eval'", $d['script-src']);
        $this->assertSame(["'none'"], $d['object-src']);
        $this->assertSame(["'self'"], $d['base-uri']);
        $this->assertSame(["'self'"], $d['form-action']);
        $this->assertSame(["'self'"], $d['frame-ancestors']);
        $this->assertSame(['http://localhost/aktora/csp'], $d['report-uri'], 'from the site address, never from the Host header');
        $this->assertArrayNotHasKey('report-to', $d);
    }

    public function testKnownSitesAndConsentCodes(): void
    {
        $this->page('home', '<iframe src="https://www.youtube.com/embed/abcDEF12345"></iframe>');
        $this->asAdmin('/admin/tracking', [
            'services' => ['ga4' => ['id' => 'G-ABC123XYZ9', 'category' => 'statistiche']],
            'custom' => [['name' => 'Chat', 'position' => 'body_end', 'category' => 'marketing', 'code' => '<script src="https://chat.example.com/w.js"></script><script>chat.init(1);</script>']],
        ]);
        $this->asAdmin('/admin/tools/embeds', ['enabled' => '1', 'youtube' => '1']);
        $this->app->settings()->set('turnstile_site_key', '0x4AAAA');
        $this->asAdmin('/admin/security', ['mode' => 'enforce', 'extra_script' => "https://cdn.jsdelivr.net/npm/x\n https://*.esempio.it ", 'extra_frame' => 'www.openstreetmap.org']);
        $d = self::directives((string)$this->get('/')->header('Content-Security-Policy'));
        foreach (['https://www.googletagmanager.com', 'https://chat.example.com', 'https://challenges.cloudflare.com', 'https://cdn.jsdelivr.net', 'https://*.esempio.it'] as $s) {
            $this->assertContains($s, $d['script-src']);
        }
        $this->assertContains('https://cdn.jsdelivr.net', $d['connect-src']);
        $this->assertContains('https://*.google-analytics.com', $d['connect-src']);
        foreach (['https://www.youtube-nocookie.com', 'https://www.openstreetmap.org', 'https://challenges.cloudflare.com'] as $s) {
            $this->assertContains($s, $d['frame-src']);
        }
        // The code waiting for consent (JSON text) is not run by the page, but by the banner after consent: its
        // inline script must already be allowed.
        $this->assertContains(self::sha('chat.init(1);'), $d['script-src']);
    }

    public function testHandWrittenPolicyWins(): void
    {
        $this->page('home', '<p>x</p>');
        $this->asAdmin('/admin/security', ['mode' => 'enforce']);
        $this->app->settings()->set('public_csp', "default-src 'self'");
        $this->assertSame("default-src 'self'", $this->get('/')->header('Content-Security-Policy'));
        $this->loginAs($this->adminId);
        $this->assertStringContainsString('CSP scritta a mano', $this->get('/admin/security')->body());
    }

    public function testPanelPage(): void
    {
        $this->page('home', '<button onclick="x()">x</button><script src="https://cdn.terzi.example/lib.js"></script><iframe src="https://maps.example.org/e"></iframe>');
        $this->loginAs($this->editorId);
        $this->assertSame(403, $this->get('/admin/security')->status());
        $this->assertSame(403, $this->post('/admin/security', ['mode' => 'enforce'])->status());
        $this->logout();
        $this->loginAs($this->adminId);
        $body = $this->get('/admin/security')->body();
        $this->assertStringContainsString('https://cdn.terzi.example', $body, 'suggested from the pages');
        $this->assertStringContainsString('https://maps.example.org', $body);
        $this->assertStringContainsString('Da sistemare prima di attivarla', $body);
        $this->assertSame(422, $this->post('/admin/security', ['mode' => 'enforce', 'extra_script' => "http://insicuro.it\njavascript:alert(1)"])->status());
        $this->assertSame('off', $this->app->publicCsp()->mode(), 'nothing saved with errors');
        $this->assertSame(422, $this->post('/admin/security', ['mode' => 'tutto'])->status());

        $this->post('/admin/security/allow', ['kind' => 'script', 'origin' => 'https://cdn.terzi.example/lib.js']);
        $this->post('/admin/security/allow', ['kind' => 'frame', 'origin' => 'https://maps.example.org']);
        $this->post('/admin/security/allow', ['kind' => 'script', 'origin' => "https://ok.example'; script-src *"]);
        $this->assertSame(['script' => ['https://cdn.terzi.example'], 'connect' => [], 'frame' => ['https://maps.example.org'], 'form' => []], $this->app->publicCsp()->extra());
        // A site where anyone publishes files only with the box ticked (reports can be forged by anyone).
        $this->post('/admin/security/allow', ['kind' => 'script', 'origin' => 'https://cdn.jsdelivr.net/gh/x/y.js']);
        $this->assertNotContains('https://cdn.jsdelivr.net', $this->app->publicCsp()->extra()['script']);
        $this->post('/admin/security/allow', ['kind' => 'script', 'origin' => 'https://cdn.jsdelivr.net', 'confirm_open' => '1']);
        $this->assertContains('https://cdn.jsdelivr.net', $this->app->publicCsp()->extra()['script']);
        $this->post('/admin/security/allow', ['kind' => 'form', 'origin' => 'https://esempio.us1.list-manage.com']);
        $this->assertSame(['https://esempio.us1.list-manage.com'], $this->app->publicCsp()->extra()['form']);
        $this->assertStringNotContainsString('<td class="mono">https://cdn.terzi.example</td><td>script</td>', $this->get('/admin/security')->body(), 'no longer suggested');
        $this->assertContains('security.csp_allowed', array_column($this->app->audit()->recent(10), 'action'));

        $check = $this->get('/admin/seo/check')->body();
        $this->assertStringContainsString('onclick= o link javascript:', $check);
    }

    public function testReportsFromBrowsers(): void
    {
        $this->app->settings()->set('site_url', 'https://sito.example');
        $send = function (string $body, string $type = 'application/csp-report'): \Aktora\Core\Response {
            $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/aktora/csp', 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost',
                'REMOTE_ADDR' => '198.51.100.7', 'HTTP_HOST' => 'localhost', 'CONTENT_TYPE' => $type];
            $req = \Aktora\Core\Request::fromGlobals($server, [], [], [], [], $this->app->config());
            $req->setRawBody($body);
            return $this->app->handle($req);
        };
        $old = json_encode(['csp-report' => ['document-uri' => 'https://sito.example/chi-siamo?token=segreto', 'effective-directive' => 'script-src-elem', 'blocked-uri' => 'https://evil.example/x.js?id=1']]);
        $this->assertSame(204, $send((string)$old)->status());
        $this->assertSame([], $this->app->publicCsp()->reports(), 'nothing kept while the protection is off');

        $this->app->settings()->set('csp_mode', 'report');
        $send((string)$old);
        $send((string)$old);
        $send((string)json_encode([['type' => 'csp-violation', 'body' => ['documentURL' => 'https://sito.example/', 'effectiveDirective' => 'script-src-attr', 'blockedURL' => 'inline']]]), 'application/reports+json');
        $send((string)json_encode(['csp-report' => ['document-uri' => 'https://altro.example/', 'effective-directive' => 'script-src', 'blocked-uri' => 'eval']]));
        $send((string)json_encode(['csp-report' => ['document-uri' => 'https://sito.example/', 'effective-directive' => '<b>x</b>', 'blocked-uri' => 'eval']]));
        $send('non json');
        $rows = $this->app->publicCsp()->reports();
        $this->assertCount(2, $rows, 'other sites and bad directives dropped');
        $byPath = array_column($rows, null, 'path');
        $this->assertSame('https://evil.example', $byPath['/chi-siamo']['blocked'], 'only the origin, no query');
        $this->assertSame(2, (int)$byPath['/chi-siamo']['hits']);
        $this->assertSame('inline', $byPath['/']['blocked']);
        $this->assertStringNotContainsString('segreto', (string)json_encode($rows));
        $this->assertStringNotContainsString('198.51.100', (string)json_encode($rows));

        for ($i = 0; $i < 120; $i++) {
            $send((string)$old);
        }
        $this->assertLessThan(110, (int)array_column($this->app->publicCsp()->reports(), null, 'path')['/chi-siamo']['hits'], 'limited per address');

        $this->loginAs($this->adminId);
        $this->assertStringContainsString('https://evil.example', $this->get('/admin/security')->body());
        $this->post('/admin/security/clear');
        $this->assertSame([], $this->app->publicCsp()->reports());
    }

    public function testOriginsAndHashes(): void
    {
        $this->assertSame('https://cdn.example.com', PublicCsp::origin('https://CDN.example.com/lib.js?v=1'));
        $this->assertSame('https://cdn.example.com', PublicCsp::origin('cdn.example.com'));
        $this->assertSame('https://*.example.com', PublicCsp::origin('https://*.example.com'));
        $this->assertSame('https://x.example.com:8443', PublicCsp::origin('https://x.example.com:8443/'));
        $this->assertSame('https://js.hs-scripts.com', PublicCsp::origin('//js.hs-scripts.com/123.js'));
        $this->assertSame('https://xn--80ak6aa92e.xn--p1ai', PublicCsp::origin('https://xn--80ak6aa92e.xn--p1ai/'));
        $this->assertTrue(PublicCsp::isOpenHost('https://cdn.jsdelivr.net'));
        $this->assertTrue(PublicCsp::isOpenHost('https://qualcuno.github.io'));
        $this->assertFalse(PublicCsp::isOpenHost('https://www.googletagmanager.com'));
        foreach (
            ['http://x.example.com', 'https://localhost', "https://a.example.com'; script-src *", 'https://*', 'javascript:alert(1)', 'https://a b.com', 'https://x.example.com:99999',
            'https://*.co.uk', 'https://*.com.br', 'https://*.github.io', 'https://*.vercel.app', 'https://' . str_repeat('a', 60) . '.' . str_repeat('b', 60) . '.it'] as $bad
        ) {
            $this->assertNull(PublicCsp::origin($bad), $bad);
        }
        $this->assertSame([self::sha('a();')], PublicCsp::hashes('<script>a();</script><script src="x.js">ignored();</script><SCRIPT type="module" >a();</SCRIPT  >'));
        // Read like the browser: these end tags close the script, ">" in a quoted attribute does not end the tag.
        $this->assertSame([self::sha('b();'), self::sha('c();')], PublicCsp::hashes('<script>b();</script/><script data-x=">">c();</script x>'));
        // "<!--<script>" inside a script: "</script>" does not end it until "-->".
        $double = "x='<!--<script>';y='</script>';-->";
        $this->assertSame([self::sha($double . 'z();')], PublicCsp::hashes('<script>' . $double . 'z();</script>'));
        // Comments, textarea, style and attributes are text, not scripts.
        $this->assertSame([], PublicCsp::hashes('<!-- <script>no();</script> --><textarea><script>no();</script></textarea><style>/*<script>no()</script>*/</style><p title="<script>no();</script>">'));
        // NUL as U+FFFD, invalid UTF-8 replaced, as the browser decodes.
        $this->assertSame([self::sha("a\u{FFFD}b\u{FFFD}")], PublicCsp::hashes("<script>a\0b\xC3</script>"));
        // Megabytes of script or text: still every hash (no PCRE limit).
        $big = '<script type="application/json">' . str_repeat('{"k":"v"},', 120000) . '</script><!-- esempio: <script --><p>' . str_repeat('testo ', 200000) . '</p><script>dopo();</script>';
        $this->assertContains(self::sha('dopo();'), PublicCsp::hashes($big));
        $this->assertCount(2, PublicCsp::hashes($big));
        $this->assertSame(0, PublicCsp::countInlineHandlers('<p>onclick=x</p><a href="/x">x</a>'));
        $this->assertSame(3, PublicCsp::countInlineHandlers("<img src=x onerror=alert(1)><a href=\" javascript:x()\">x</a><div\nonmouseover=\"y()\">"));
    }

    public function testFormsAndCodesAndLongPages(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/forms', ['name' => 'Contatti', 'slug' => 'contatti', 'fields' => '[{"name":"nome","label":"Nome","type":"text"}]', 'store' => '1', 'active' => '1',
            'success_url' => 'https://www.altrosito.example/grazie', 'placement' => 'none', 'position' => 'bottom']);
        $this->post('/admin/tracking', ['custom' => [['name' => 'HubSpot', 'position' => 'body_end', 'category' => 'necessario', 'code' => '<script id="hs" src="//js.hs-scripts.com/1.js"></script>']]]);
        $this->post('/admin/security', ['mode' => 'enforce']);
        $this->logout();
        $this->page('home', str_repeat('<script>x();</script>', 3) . implode('', array_map(static fn(int $i): string => "<script>s$i();</script>", range(1, 120))));
        $d = self::directives((string)$this->get('/')->header('Content-Security-Policy'));
        $this->assertContains('https://www.altrosito.example', $d['form-action'], 'the thank-you page after sending');
        $this->assertContains('https://js.hs-scripts.com', $d['script-src']);
        $this->assertContains("'unsafe-inline'", $d['script-src'], 'too many scripts for the header: allowed as a whole');
        $this->assertLessThan(3000, strlen((string)$this->get('/')->header('Content-Security-Policy')));
        $this->loginAs($this->adminId);
        $this->assertStringContainsString('la protezione di &quot;Sicurezza del sito&quot; non può riconoscerli', $this->get('/admin/seo/check')->body());
    }

    public function testReportsCannotFreezeTheList(): void
    {
        $this->app->settings()->set('site_url', 'https://www.sito.example');
        $this->app->settings()->set('csp_mode', 'report');
        $send = function (array $entries, string $ip): void {
            $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/aktora/csp', 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost',
                'REMOTE_ADDR' => $ip, 'HTTP_HOST' => 'localhost', 'CONTENT_TYPE' => 'application/reports+json'];
            $req = \Aktora\Core\Request::fromGlobals($server, [], [], [], [], $this->app->config());
            $req->setRawBody((string)json_encode($entries));
            $this->app->handle($req);
        };
        $entry = fn(string $path, string $doc = 'https://sito.example') => ['type' => 'csp-violation', 'body' => ['documentURL' => $doc . $path, 'effectiveDirective' => 'img-src', 'blockedURL' => 'https://x.example/a']];
        // Each report counts against the limit, not each request: 20 per request, 100 per address.
        for ($i = 0; $i < 10; $i++) {
            $send(array_map(fn(int $j) => $entry("/p$i-$j"), range(1, 20)), '2001:db8:1:1::' . ($i + 1));
        }
        $this->assertCount(100, $this->app->publicCsp()->reports(), 'an IPv6 /64 is one address; "www." or not, it is the site');
        $send([$entry('/x', 'https://evil.example\\@sito.example')], '198.51.100.1');
        $this->assertCount(100, $this->app->publicCsp()->reports());
        // Full list: the oldest make room.
        $this->app->db()->run("UPDATE {csp_reports} SET last_seen = '2000-01-01 00:00:00'");
        for ($k = 0; $k < 25; $k++) {
            $send(array_map(fn(int $j) => $entry("/q$k-$j"), range(1, 20)), '203.0.113.' . ($k + 1));
        }
        $rows = $this->app->publicCsp()->reports();
        $this->assertCount(500, $rows);
        $send([$entry('/nuova')], '192.0.2.200');
        $this->assertContains('/nuova', array_column($this->app->publicCsp()->reports(), 'path'), 'a real report still gets in');
        $this->assertNull(PublicCsp::reportKind('frame-ancestors'), 'no "Ammetti" for who frames the site');
        $this->assertSame('connect', PublicCsp::reportKind('connect-src'));
    }

    public function testAssistantIsTold(): void
    {
        $this->asAdmin('/admin/security', ['mode' => 'enforce', 'extra_script' => 'https://cdn.jsdelivr.net']);
        $info = $this->app->publicCsp()->forAssistant();
        $this->assertSame('attiva', $info['csp']);
        $this->assertStringContainsString('onclick=', $info['note']);
        $this->assertStringContainsString('https://cdn.jsdelivr.net', $info['note']);
    }
}
