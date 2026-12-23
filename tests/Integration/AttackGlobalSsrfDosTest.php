<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Import\SafeFetcher;
use Aktora\Tests\AppTestCase;
use Aktora\Tools\LinkProbe;
use Aktora\Users\Roles;

/**
 * Global attack round on 0.60.0, areas 9 and 10: outgoing requests (SSRF) and application DoS.
 * Every test is a defence that holds (kept as a regression test) or a weakness that was fixed.
 * SQLite: vendor/bin/phpunit --filter AttackGlobalSsrfDosTest
 * MariaDB: AKTORA_TEST_DB=mysql://root:pw@127.0.0.1:port vendor/bin/phpunit --filter AttackGlobalSsrfDosTest
 */
final class AttackGlobalSsrfDosTest extends AppTestCase
{
    /** A public address that the stub DNS gives for every "attacker" name. */
    private const PUBLIC_IP = '93.184.215.14';

    /** Internal targets in every spelling: none may ever reach the transport. */
    private const INTERNAL_URLS = [
        'http://127.0.0.1/', 'http://127.1/', 'http://0177.0.0.1/', 'http://0x7f.0.0.1/', 'http://0x7f000001/', 'http://2130706433/',
        'http://017700000001/', 'http://0.0.0.0/', 'http://0/', 'http://[::]/', 'http://[::1]/', 'http://[::ffff:127.0.0.1]/',
        'http://[::ffff:7f00:1]/', 'http://[0:0:0:0:0:ffff:127.0.0.1]/', 'http://[::127.0.0.1]/', 'http://[64:ff9b::7f00:1]/',
        'http://[fe80::1]/', 'http://[fe80::1%25en0]/', 'http://[fc00::1]/', 'http://[fd12:3456::1]/', 'http://[2002:7f00:1::1]/',
        'http://169.254.169.254/latest/meta-data/', 'http://[::ffff:a9fe:a9fe]/', 'http://100.100.100.200/', 'http://10.0.0.1/',
        'http://172.16.0.1/', 'http://192.168.1.1/', 'http://198.18.0.1/', 'http://224.0.0.1/', 'http://255.255.255.255/',
        'http://localhost/', 'http://LOCALHOST./', 'http://intranet.example/', 'http://rebind.example/',
        'http://evil.example:22/', 'http://evil.example:8080/', 'https://evil.example:80/', 'http://user:pw@evil.example/',
        'http://evil.example@127.0.0.1/', 'http://127.0.0.1#@evil.example/', 'http://evil.example\@127.0.0.1/',
        'gopher://evil.example/', 'file:///etc/passwd', 'dict://evil.example:11211/', 'ftp://evil.example/', 'ldap://evil.example/',
        "http://evil.example\t/", "http://evil.example\r\nX: y/", 'http://ev%69l.example/', 'http://ⓔvil.example/',
        'http://evil.example%2f@127.0.0.1/', 'http://xn--vil-ko0a.example%00/',
    ];

    /** Stub DNS: "attacker" names resolve to a public address, a few to internal ones. */
    private static function dns(string $host): array
    {
        return match ($host) {
            'localhost', 'localhost.' => ['127.0.0.1', '::1'],
            'intranet.example' => ['10.1.2.3'],
            // Round-robin with one internal address among public ones: refused as a whole.
            'rebind.example' => [self::PUBLIC_IP, '127.0.0.1'],
            default => [self::PUBLIC_IP],
        };
    }

    // ---- SSRF: network filter of the plugins (wp_remote_request) -------------------------------------------------

    /**
     * FIXED (medium): wp_remote_request() checked the resolved addresses with filter_var(NO_PRIV|NO_RES), which lets
     * CGNAT (100.64/10, Alibaba metadata 100.100.100.200), benchmark (198.18/15), NAT64 (64:ff9b::/96), 6to4,
     * 192.0.0/24 and multicast through. A plugin approved for its own domain only had to point that domain there.
     * Now the same list as the importer (SafeFetcher::isPublicIp) applies. The hosts are granted directly here
     * (IP literals: the panel would refuse them) so the address check is reached without a DNS stub.
     */
    public function testPluginNetworkFilterRefusesNonStandardInternalRanges(): void
    {
        $ips = ['100.64.0.1', '100.100.100.200', '198.18.0.1', '192.0.0.1', '224.0.0.1', '64:ff9b::a9fe:a9fe', '2002:7f00:1::1', 'ff02::1', 'fec0::1'];
        $previous = \Aktora\Wp\Runtime::instance();
        $rt = new \Aktora\Wp\Runtime($this->app, $this->app->plugins());
        (new \ReflectionProperty($rt, 'grants'))->setValue($rt, ['netprobe' => ['permissions' => ['network'], 'hosts' => $ips]]);
        $rt->currentPlugin = 'netprobe';
        require_once dirname(__DIR__, 2) . '/src/Wp/functions.php';
        try {
            foreach ($ips as $ip) {
                $url = 'http://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':9/';
                $res = \wp_remote_request($url, ['timeout' => 1]);
                $this->assertInstanceOf(\WP_Error::class, $res, $ip);
                $this->assertSame('Destinazione non consentita', $res->get_error_message(), $ip);
            }
        } finally {
            (new \ReflectionProperty(\Aktora\Wp\Runtime::class, 'instance'))->setValue(null, $previous);
        }
        $this->assertTrue(SafeFetcher::isPublicIp(self::PUBLIC_IP));
    }

    // ---- SSRF: broken-link checker (LinkProbe) -------------------------------------------------------------------

    public function testLinkProbeNeverContactsInternalAddresses(): void
    {
        $calls = [];
        $probe = new LinkProbe(static fn(string $h): array => self::dns($h), static function (string $url, string $ip) use (&$calls): array {
            $calls[] = [$url, $ip];
            return ['status' => 200, 'location' => null, 'error' => null];
        });
        foreach (self::INTERNAL_URLS as $url) {
            $res = $probe->check($url);
            $this->assertNotSame('ok', $res['state'], $url);
        }
        $this->assertSame([], $calls, 'no internal address may ever be contacted');
    }

    /**
     * FIXED (high): cURL decodes "%xx" in the host and converts IDN names (ⓛ → l) before resolving, so a host like
     * "reb%69nd.attacker.tld" or "ⓡebind.attacker.tld" was resolved by Aktora under one name (public answer) and by
     * cURL under another: the CURLOPT_RESOLVE pin no longer applied and cURL looked the name up itself (an internal
     * address). An author who can publish a link made the server send HEAD/GET requests to the internal network.
     */
    public function testLinkProbeRefusesHostsThatCurlWouldRewrite(): void
    {
        $calls = [];
        $probe = new LinkProbe(static fn(string $h): array => [self::PUBLIC_IP], static function (string $url) use (&$calls): array {
            $calls[] = $url;
            return ['status' => 200, 'location' => null, 'error' => null];
        });
        foreach (
            ['http://reb%69nd.attacker.example/', 'https://%72ebind.attacker.example/', 'http://ⓡebind.attacker.example/',
            'http://rebind。attacker.example/', 'http://ｒebind.attacker.example/', 'http://ⓛocalhost/', 'http://１２７.１/'] as $url
        ) {
            $this->assertSame('warning', $probe->check($url)['state'], $url);
        }
        $this->assertSame([], $calls);
        // The same through a redirect from a public site.
        $probe = new LinkProbe(static fn(string $h): array => [self::PUBLIC_IP], static function (string $url) use (&$calls): array {
            $calls[] = $url;
            return str_contains($url, 'start.example')
                ? ['status' => 302, 'location' => 'http://reb%69nd.attacker.example/', 'error' => null]
                : ['status' => 200, 'location' => null, 'error' => null];
        });
        $this->assertSame('warning', $probe->check('https://start.example/')['state']);
        $this->assertSame(['https://start.example/'], $calls, 'only the public start is contacted');
        // Ordinary names (upper case, trailing dot, underscores) are still checked.
        $calls = [];
        $this->assertSame('ok', $probe->check('https://Www.Sito_Prova.example./x')['state']);
    }

    /**
     * Since 0.61 a domain written in Unicode (città.example, rebınd.example) is checked under its punycode name, and
     * the transport (cURL) is given that ASCII name too: nothing is converted after the check, so the pinning holds.
     * Names that the conversion would change (ⓡ, fullwidth letters, "。") stay unchecked (test above).
     */
    public function testLinkProbeChecksUnicodeDomainsUnderTheirPunycodeName(): void
    {
        if (!function_exists('idn_to_ascii')) {
            $this->markTestSkipped('intl extension missing: Unicode domains stay unchecked');
        }
        $asked = [];
        $calls = [];
        $probe = new LinkProbe(static function (string $h) use (&$asked): array {
            $asked[] = $h;
            return str_starts_with($h, 'xn--rebnd') ? ['10.1.2.3'] : [self::PUBLIC_IP];
        }, static function (string $url, string $ip) use (&$calls): array {
            $calls[] = [$url, $ip];
            return ['status' => 200, 'location' => null, 'error' => null];
        });
        $this->assertSame('ok', $probe->check('https://Città.example/pàgina?a=1#x')['state']);
        $this->assertSame(['xn--citt-3na.example'], $asked);
        $this->assertSame([['https://xn--citt-3na.example/pàgina?a=1', self::PUBLIC_IP]], $calls);
        // A Unicode name that resolves inside is refused like any other.
        $calls = [];
        $this->assertSame('warning', $probe->check('http://rebınd.attacker.example/')['state']);
        $this->assertSame([], $calls);
    }

    public function testLinkProbeConnectsToTheAddressItChecked(): void
    {
        // A DNS that answers public the first time and internal afterwards (rebinding): the transport is given the
        // address of the one lookup that was checked, and cURL is pinned to it (CURLOPT_RESOLVE).
        $answers = 0;
        $seen = [];
        $probe = new LinkProbe(static function (string $h) use (&$answers): array {
            return $answers++ === 0 ? [self::PUBLIC_IP] : ['127.0.0.1'];
        }, static function (string $url, string $ip, string $method) use (&$seen): array {
            $seen[] = $ip;
            return ['status' => $method === 'HEAD' ? 405 : 200, 'location' => null, 'error' => null];
        });
        $this->assertSame('ok', $probe->check('https://rebind.example/')['state']);
        $this->assertSame([self::PUBLIC_IP, self::PUBLIC_IP], $seen);
        $this->assertSame(1, $answers, 'one lookup per hop: the address used is the address checked');
    }

    public function testLinkProbeDoesNotFollowRedirectsInside(): void
    {
        $targets = ['http://127.0.0.1/admin', 'http://[::1]/', 'http://169.254.169.254/latest/meta-data/', 'http://intranet.example/',
            'http://localhost:8080/', 'gopher://127.0.0.1:6379/_INFO', 'file:///etc/passwd', '//127.0.0.1/x', 'http://0x7f000001/'];
        foreach ($targets as $target) {
            $calls = [];
            $probe = new LinkProbe(static fn(string $h): array => self::dns($h), static function (string $url, string $ip) use (&$calls, $target): array {
                $calls[] = $ip;
                return ['status' => 302, 'location' => $target, 'error' => null];
            });
            $probe->check('https://start.example/');
            // "gopher://…" and "file://…" are not addresses of a site: they are read as paths of the same public host.
            $this->assertSame([self::PUBLIC_IP], array_values(array_unique($calls)), $target);
        }
    }

    // ---- SSRF: WordPress import (SafeFetcher) ---------------------------------------------------------------------

    public function testSafeFetcherRefusesEverythingButTheSiteOverHttps(): void
    {
        $calls = [];
        $make = static function (string $host) use (&$calls): SafeFetcher {
            return new SafeFetcher($host, 1_000_000, static fn(string $h): array => self::dns($h), static function (string $url, string $ip) use (&$calls): array {
                $calls[] = [$url, $ip];
                return ['status' => 200, 'body' => 'x', 'location' => null, 'error' => null];
            });
        };
        $f = $make('sito.example');
        $refused = ['http://sito.example/wp-content/uploads/a.jpg', 'https://sito.example:8443/a.jpg', 'https://u:p@sito.example/a.jpg',
            'https://altro.example/a.jpg', 'https://sito.example.evil.example/a.jpg', 'https://sito.example@127.0.0.1/a.jpg',
            'https://127.0.0.1/a.jpg', 'https://[::1]/a.jpg', 'ftp://sito.example/a.jpg', 'https://si%74o.example/a.jpg',
            "https://sito.example/a\r\n.jpg", 'https://sito.example\@127.0.0.1/', 'https://ⓢito.example/'];
        foreach ($refused as $url) {
            [$body, $error] = $f->fetch($url);
            $this->assertNull($body, $url);
            $this->assertNotNull($error, $url);
        }
        $this->assertSame([], $calls);
        // The site itself, when its name leads inside (or partly inside), is refused too.
        foreach (['localhost', 'intranet.example', 'rebind.example'] as $host) {
            $this->assertNull($make($host)->fetch('https://' . $host . '/a.jpg')[0], $host);
        }
        $this->assertSame([], $calls);
        foreach (
            ['127.0.0.1', '0.0.0.0', '169.254.169.254', '100.64.0.1', '198.18.0.1', '::', '::1', '::ffff:127.0.0.1', '64:ff9b::a9fe:a9fe',
            '2002:7f00:1::', 'fe80::1', 'fc00::1', 'ff02::1', '224.0.0.1', '192.0.0.8', '2001:db8::1'] as $ip
        ) {
            $this->assertFalse(SafeFetcher::isPublicIp($ip), $ip);
        }
        $this->assertTrue(SafeFetcher::isPublicIp(self::PUBLIC_IP));
        $this->assertTrue(SafeFetcher::isPublicIp('2a00:1450:4002:402::200e'));
    }

    public function testSafeFetcherRedirectsAreCheckedAndCredentialsStayBehind(): void
    {
        foreach (['https://127.0.0.1/x', 'http://sito.example/x', 'https://altro.example/x', 'https://sito.example:444/x', '//127.0.0.1/x'] as $location) {
            $calls = [];
            $f = new SafeFetcher('sito.example', 1_000_000, static fn(string $h): array => self::dns($h), static function (string $url, string $ip, int $max, int $t, array $headers) use (&$calls, $location): array {
                $calls[] = [$url, $ip, $headers];
                return count($calls) === 1 ? ['status' => 302, 'body' => '', 'location' => $location, 'error' => null] : ['status' => 200, 'body' => 'x', 'location' => null, 'error' => null];
            });
            [$status] = $f->request('https://sito.example/wp-json/', null, ['Authorization' => 'Basic c2VncmV0bw==']);
            foreach ($calls as $c) {
                $this->assertSame(self::PUBLIC_IP, $c[1], $location);
                $this->assertStringStartsWith('https://sito.example/', $c[0], $location);
            }
            if ($location === '//127.0.0.1/x') {
                // Resolved as a path of the same site ("https://sito.example//127.0.0.1/x"): harmless.
                $this->assertSame(200, $status);
            } else {
                $this->assertCount(1, $calls, $location);
            }
        }
        // To the www. twin the request goes, but without the API password.
        $calls = [];
        $f = new SafeFetcher('sito.example', 1_000_000, static fn(string $h): array => self::dns($h), static function (string $url, string $ip, int $max, int $t, array $headers) use (&$calls): array {
            $calls[] = $headers;
            return count($calls) === 1 ? ['status' => 301, 'body' => '', 'location' => 'https://www.sito.example/wp-json/', 'error' => null] : ['status' => 200, 'body' => 'x', 'location' => null, 'error' => null];
        });
        $f->request('https://sito.example/wp-json/', null, ['Authorization' => 'Basic c2VncmV0bw==']);
        $this->assertSame([['Authorization' => 'Basic c2VncmV0bw=='], []], $calls);
    }

    // ---- DoS ---------------------------------------------------------------------------------------------------------

    /** @param array<string,mixed> $extra */
    private function page(int $by, string $slug, string $title, string $html, array $extra = []): int
    {
        return $this->app->pages()->create($extra + [
            'title' => $title, 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'translation_group' => null,
            'head' => '', 'html' => $html, 'css' => '', 'js' => '', 'meta_title' => '', 'meta_description' => '',
            'og_title' => '', 'og_description' => '', 'og_image_id' => null, 'og_type' => 'website', 'jsonld' => null, 'no_index' => 0,
        ], $by);
    }

    /** @param array<string,string> $headers */
    private function visitor(string $method, string $path, array $post = [], array $headers = [], string $ip = '198.51.100.9'): Response
    {
        return $this->request($method, $path, $post, $headers + ['User-Agent' => 'Mozilla/5.0'], [], $ip);
    }

    /** @return array{0: float, 1: float} seconds, MB of peak memory above the start */
    private static function measure(callable $fn): array
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $t = microtime(true);
        $fn();
        return [microtime(true) - $t, (memory_get_peak_usage() - $base) / 1048576];
    }

    public function testSearchWithPathologicalQueriesStaysCheap(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->tools()->save('search', true, ['quick_max' => 10, 'placeholder' => '', 'excluded' => []]);
        $words = ['aa', 'ab', 'ac', 'ad', 'ae', 'af', 'ag', 'ah', 'servizi', 'prezzo', 'contatti', 'orari'];
        mt_srand(7);
        for ($i = 0; $i < 300; $i++) {
            $text = '';
            for ($w = 0; $w < 4000; $w++) {
                $text .= $words[mt_rand(0, count($words) - 1)] . mt_rand(0, 9) . ' ';
            }
            $this->page($admin, 'p-' . $i, 'Pagina aa ab ' . $i, '<p>' . $text . '</p>');
        }
        $this->app->searchIndex()->sync(300.0);
        $queries = [
            'aa ab ac ad ae af ag ah', str_repeat('a', 100), str_repeat('aa ', 33), '"aa" OR ab NEAR(ac ad) * ^ae -af',
            str_repeat("a\u{0301}", 50), str_repeat('è', 100), "aa'ab'ac'ad'ae'af'ag'ah", str_repeat('%_', 50), 'a*b*c*d*e*f*g*',
        ];
        $worst = 0.0;
        $mem = 0.0;
        $ip = 0;
        foreach ($queries as $q) {
            foreach (['/cerca?q=', '/cerca.json?q='] as $path) {
                foreach (['1', '1000'] as $page) {
                    [$t, $m] = self::measure(function () use ($path, $q, $page, &$ip): void {
                        $r = $this->visitor('GET', $path . rawurlencode($q) . '&pagina=' . $page, [], [], '198.51.100.' . (++$ip % 250));
                        $this->assertContains($r->status(), [200, 404]);
                    });
                    $worst = max($worst, $t);
                    $mem = max($mem, $m);
                }
            }
        }
        fwrite(STDERR, sprintf("\n[search] %d queries on 300 pages x 4000 words: worst %.3f s, peak +%.1f MB\n", count($queries) * 4, $worst, $mem));
        $this->assertLessThan(5.0, $worst);
        $this->assertLessThan(64.0, $mem);
    }

    public function testQueryStringsAndHeadersNeitherFillNorPoisonThePageCache(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->settings()->set('site_url', 'https://www.sito.example');
        $this->page($admin, 'chi-siamo', 'Chi siamo', '<p>Testo</p>');
        $first = $this->visitor('GET', '/chi-siamo')->body();
        for ($i = 0; $i < 200; $i++) {
            $this->visitor('GET', '/chi-siamo?x' . $i . '=' . str_repeat('y', 200) . '&utm_source=' . $i, [], [
                'Host' => 'evil.example', 'X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'http', 'X-Original-URL' => '/admin',
                'Accept-Language' => 'en', 'Cookie' => 'lang=en',
            ]);
        }
        $this->assertSame(1, $this->app->pageCache()->stats()['count'], 'one file per page, whatever the query string');
        $this->assertSame($first, $this->visitor('GET', '/chi-siamo')->body());
        $this->assertStringNotContainsString('evil.example', $first);
        // Not-found addresses are never cached and the 404 log is capped.
        for ($i = 0; $i < 300; $i++) {
            $this->visitor('GET', '/non-esiste-' . $i . '/' . str_repeat('a', 150) . '?page=' . $i);
        }
        $this->assertSame(1, $this->app->pageCache()->stats()['count']);
        $this->assertLessThanOrEqual(\Aktora\Redirects\NotFoundLog::MAX_ROWS, (int)$this->app->db()->value('SELECT COUNT(*) FROM {not_found}'));
    }

    public function testHugePathsAndQueryStringsAreCheap(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->tools()->save('search', true, ['quick_max' => 10, 'placeholder' => '', 'excluded' => []]);
        $this->page($admin, 'blog', 'Blog', '<!--elenco:blog-->');
        // Router patterns with ".+" and "[a-z0-9\-/]*/feed.xml" against long paths that almost match.
        $paths = ['/' . str_repeat('a/', 4000) . 'feed.xm', '/' . str_repeat('a-', 4000) . '/feed.xml', '/' . str_repeat('%2F', 3000),
            '/cerca?q=' . str_repeat('a ', 50000), '/cerca.json?q=' . str_repeat("\u{0301}", 20000), '/media/1/' . str_repeat('x', 8000) . '?w=99999',
            '/' . str_repeat('a', 191), '/' . str_repeat('a', 192), '/blog/' . str_repeat('x/', 3000) . 'feed.xml'];
        $worst = 0.0;
        foreach ($paths as $path) {
            [$t] = self::measure(fn() => $this->visitor('GET', $path));
            $worst = max($worst, $t);
        }
        fwrite(STDERR, sprintf("\n[paths] %d long addresses: worst %.3f s\n", count($paths), $worst));
        $this->assertLessThan(2.0, $worst);
    }

    public function testPagePasswordGuessesStopBeforeHashing(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $id = $this->page($admin, 'riservata', 'Riservata', '<p>Segreto</p>');
        $this->app->pageAccess()->setPassword($id, 'Password-giusta-1');
        // Same address: locked after 8 wrong passwords on the page.
        for ($i = 0; $i < 8; $i++) {
            $this->assertSame(403, $this->visitor('POST', '/riservata', ['aktora_page_password' => str_repeat('x', 200)], [], '203.0.113.5')->status());
        }
        $this->assertSame(429, $this->visitor('POST', '/riservata', ['aktora_page_password' => 'Password-giusta-1'], [], '203.0.113.5')->status());
        // FIXED (low): rotating inside one IPv6 /64 the per-page counter counted every single address, so only the
        // site-wide counter (30) stopped the guesses. Now the per-page counter takes the /64 too: 8 tries.
        $statuses = [];
        for ($i = 0; $i < 9; $i++) {
            $statuses[] = $this->visitor('POST', '/riservata', ['aktora_page_password' => str_repeat('x', 200)], [], '2001:db8:1:2::' . dechex($i + 1))->status();
        }
        $this->assertSame(array_merge(array_fill(0, 8, 403), [429]), $statuses);
        // Another /64 is another visitor.
        $this->assertSame(403, $this->visitor('POST', '/riservata', ['aktora_page_password' => 'x'], [], '2001:db8:1:3::1')->status());
        // Once locked, an attempt costs no Argon2 verification (64 MB, ~0.1 s each on shared hosting).
        [$t, $m] = self::measure(fn() => $this->visitor('POST', '/riservata', ['aktora_page_password' => 'Password-giusta-1'], [], '2001:db8:1:2::ff'));
        fwrite(STDERR, sprintf("\n[page password] locked attempt: %.3f s, peak +%.1f MB\n", $t, $m));
        $this->assertLessThan(0.05, $t);
    }

    public function testMarkersAndListsOnHugePagesStayLinear(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->settings()->set('site_url', 'https://www.sito.example');
        // Almost-markers that make a backtracking regex retry from every "<!--".
        $html = str_repeat('<!-- elenco : ' . str_repeat(' ', 200) . 'x', 3000) . str_repeat('<!--snippet:' . str_repeat('a', 61), 3000)
            . str_repeat('<!--form:a ', 20000) . str_repeat('<!-- elenco:blog 999999 ', 2000);
        $this->assertLessThan(2_000_000, strlen($html));
        $this->page($admin, 'marcatori', 'Marcatori', $html);
        [$t, $m] = self::measure(fn() => $this->assertSame(200, $this->visitor('GET', '/marcatori')->status()));
        fwrite(STDERR, sprintf("\n[markers] %.1f MB of almost-markers: %.3f s, peak +%.1f MB\n", strlen($html) / 1048576, $t, $m));
        $this->assertLessThan(3.0, $t);
    }

    public function testOversizedBodiesOnPublicEndpointsAreRefusedCheaply(): void
    {
        $deep = str_repeat('[', 100000) . str_repeat(']', 100000);
        $wide = '{' . implode(',', array_map(static fn(int $i): string => '"k' . $i . '":1', range(1, 1500))) . '}';
        $cases = [
            ['/oauth/register', $deep], ['/oauth/register', $wide], ['/oauth/register', str_repeat('a', 5_000_000)],
            ['/mcp', $deep], ['/mcp', '{"jsonrpc":"2.0","id":1,"method":"initialize","params":' . str_repeat('{"a":', 60) . '1' . str_repeat('}', 60) . '}'],
            [\Aktora\Tools\Stats::ENDPOINT, $deep], [\Aktora\Security\PublicCsp::REPORT_PATH, $deep],
            [\Aktora\Security\PublicCsp::REPORT_PATH, '{"csp-report":{"blocked-uri":"' . str_repeat('a', 3_000_000) . '"}}'],
        ];
        $worst = 0.0;
        $mem = 0.0;
        foreach ($cases as [$path, $body]) {
            [$t, $m] = self::measure(function () use ($path, $body): void {
                $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost',
                    'REMOTE_ADDR' => '198.51.100.7', 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'Mozilla/5.0',
                    'CONTENT_TYPE' => 'application/json', 'HTTP_CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];
                $req = Request::fromGlobals($server, [], [], [], [], $this->app->config());
                $req->setRawBody($body);
                $this->assertLessThan(500, $this->app->handle($req)->status(), $path);
            });
            $worst = max($worst, $t);
            $mem = max($mem, $m);
        }
        fwrite(STDERR, sprintf("\n[bodies] %d oversized/deep bodies: worst %.3f s, peak +%.1f MB\n", count($cases), $worst, $mem));
        $this->assertLessThan(1.0, $worst);
    }
}
