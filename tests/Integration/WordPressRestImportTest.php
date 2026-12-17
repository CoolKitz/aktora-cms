<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Import\MigrationReport;
use Aktora\Import\SafeFetcher;
use Aktora\Import\WordPressImport;
use Aktora\Import\WpRest;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Import through the REST API of a fake WordPress site: reading in steps, the migration report, the import. */
final class WordPressRestImportTest extends AppTestCase
{
    private const AUTH = 'admin:abcd efgh ijkl mnop';
    private int $adminId;
    /** @var list<array{url: string, headers: array<string,string>}> */
    private array $requests = [];
    /** @var array<string,string> host => IP the fake DNS gives */
    private array $dns = [];
    private bool $blocked = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->settings()->set('site_url', 'https://www.nuovo.example');
        $this->dns = ['wp.example' => '93.184.216.34', 'www.wp.example' => '93.184.216.34', 'cdn.example.net' => '93.184.216.35'];
        $this->app->setService('wpImport', new WordPressImport($this->app, function (string $host, int $max = 5242880): SafeFetcher {
            return new SafeFetcher($host, $max, fn(string $h): array => isset($this->dns[$h]) ? [$this->dns[$h]] : [], function (string $url, string $ip, int $max, int $timeout = 20, array $headers = []): array {
                $this->requests[] = ['url' => $url, 'headers' => $headers];
                return $this->site($url, $headers);
            });
        }));
    }

    // ---- the fake site --------------------------------------------------------------------------------------

    /**
     * @param array<string,string> $headers
     * @return array{status:int, body:string, location:?string, error:?string}
     */
    private function site(string $url, array $headers): array
    {
        $p = parse_url($url);
        $host = (string)($p['host'] ?? '');
        $path = (string)($p['path'] ?? '/');
        parse_str((string)($p['query'] ?? ''), $q);
        $json = static fn(mixed $data, int $status = 200): array => ['status' => $status, 'body' => (string)json_encode($data), 'location' => null, 'error' => null];
        if ($host === 'cdn.example.net' && str_ends_with($path, '/logo.jpg')) {
            return ['status' => 200, 'body' => self::jpeg(), 'location' => null, 'error' => null];
        }
        if ($host !== 'wp.example') {
            return ['status' => 404, 'body' => '', 'location' => null, 'error' => null];
        }
        if (str_ends_with($path, '/team.jpg')) {
            return ['status' => 200, 'body' => self::jpeg(), 'location' => null, 'error' => null];
        }
        if ($path === '/' && !isset($q['rest_route'])) {
            return ['status' => 200, 'body' => self::homeHtml(), 'location' => null, 'error' => null];
        }
        if ($path === '/chi-siamo/') {
            return ['status' => 200, 'body' => '<!doctype html><html lang="it-IT"><head><script>gtag("config","G-ABCDE12345")</script></head><body>Chi siamo</body></html>', 'location' => null, 'error' => null];
        }
        if (!str_starts_with($path, '/wp-json/')) {
            return ['status' => 404, 'body' => 'not found', 'location' => null, 'error' => null];
        }
        if ($this->blocked) {
            return $json(['code' => 'rest_disabled', 'message' => 'REST API disabled'], 403);
        }
        $route = '/' . substr($path, strlen('/wp-json/'));
        $authed = ($headers['Authorization'] ?? '') === 'Basic ' . base64_encode(self::AUTH);
        $needsAuth = in_array($route, ['/wp/v2/users/me', '/wp/v2/plugins', '/wp/v2/themes', '/wp/v2/global-styles/8', '/code-snippets/v1/snippets', '/redirection/v1/redirect', '/wp/v2/blocks'], true)
            || ($q['context'] ?? '') === 'edit' || isset($q['status']);
        if (isset($headers['Authorization']) && !$authed) {
            return $json(['code' => 'incorrect_password', 'message' => 'The provided password is an invalid application password.'], 401);
        }
        if ($needsAuth && !$authed) {
            return $json(['code' => 'rest_forbidden', 'message' => 'Sorry, you are not allowed to do that.'], 401);
        }
        $page = (int)($q['page'] ?? 1);
        return match ($route) {
            '/' => $json(['name' => 'Studio WP &amp; Co', 'description' => '', 'url' => 'https://wp.example', 'home' => 'https://wp.example', 'namespaces' => ['oembed/1.0', 'wp/v2', 'code-snippets/v1', 'redirection/v1']]),
            '/wp/v2/users/me' => $json(['id' => 1, 'name' => 'Mario', 'capabilities' => ['edit_pages' => true, 'edit_posts' => true, 'activate_plugins' => true, 'manage_options' => true]]),
            '/wp/v2/pages' => $json($page === 1 ? array_values(array_filter([
                self::page(10, 'publish', 'chi-siamo', 'Chi siamo', $authed, '<!-- wp:paragraph --><p>Ciao <img src="https://wp.example/wp-content/uploads/2024/01/team-1024x768.jpg"> <img src="https://cdn.example.net/wp-content/uploads/logo.jpg"></p><!-- /wp:paragraph --><!-- wp:block {"ref":77} /-->', '<p>Ciao <img src="https://wp.example/wp-content/uploads/2024/01/team-1024x768.jpg" srcset="x 1x"> <img src="https://cdn.example.net/wp-content/uploads/logo.jpg"></p><p>Blocco</p>'),
                $authed ? self::page(11, 'draft', '', 'Bozza segreta', true, '<p>Bozza</p>', '') : null,
            ])) : ['code' => 'rest_post_invalid_page_number'], $page === 1 ? 200 : 400),
            '/wp/v2/posts' => $json(array_map(static fn(int $n): array => self::page(100 + $n, 'publish', 'articolo-' . $n, 'Articolo ' . $n, $authed, '<p>Testo ' . $n . '</p>', '<p>Testo ' . $n . '</p>'), $page === 1 ? range(1, 50) : ($page === 2 ? [51] : []))),
            '/wp/v2/blocks' => $json([['id' => 77, 'title' => ['raw' => 'Blocco'], 'content' => ['raw' => '<p>Blocco</p>']]]),
            '/wp/v2/media' => $json([['id' => 55, 'source_url' => 'https://wp.example/wp-content/uploads/2024/01/team.jpg']]),
            '/wp/v2/plugins' => $json([
                ['plugin' => 'wordpress-seo/wp-seo', 'status' => 'active', 'name' => 'Yoast SEO', 'version' => '23.0'],
                ['plugin' => 'contact-form-7/wp-contact-form-7', 'status' => 'active', 'name' => 'Contact Form 7', 'version' => '5.9'],
                ['plugin' => 'misterioso/misterioso', 'status' => 'inactive', 'name' => 'Plugin <b>misterioso</b>', 'version' => '1.0'],
            ]),
            '/wp/v2/themes' => $json([['stylesheet' => 'astra-child', 'template' => 'astra', 'name' => ['raw' => 'Astra Child'], '_links' => ['wp:user-global-styles' => [['href' => 'https://wp.example/wp-json/wp/v2/global-styles/8']]]]]),
            '/wp/v2/global-styles/8' => $json(['styles' => ['css' => '.editor-css{gap:1rem}']]),
            '/code-snippets/v1/snippets' => $json($page === 1 ? [
                ['id' => 1, 'name' => 'Menu animato', 'code' => "jQuery(function($){ $('a').hide(); });\neval('1');", 'scope' => 'site-footer-js', 'active' => true],
                ['id' => 2, 'name' => 'Titolo personalizzato', 'code' => "add_filter('document_title_parts', 'x');\nadd_action('wp_head', 'y');", 'scope' => 'global', 'active' => true],
                ['id' => 3, 'name' => 'Stile', 'code' => '.box{color:red}', 'scope' => 'site-css', 'active' => false],
                ['id' => 4, 'name' => 'Cestinato', 'code' => 'x', 'scope' => 'site-css', 'active' => false, 'trashed' => true],
            ] : []),
            '/redirection/v1/redirect' => $json(['items' => [
                ['id' => 1, 'url' => '/vecchia-chi-siamo/', 'action_type' => 'url', 'action_code' => 301, 'action_data' => ['url' => '/chi-siamo/'], 'match_type' => 'url', 'regex' => false, 'enabled' => true, 'title' => ''],
                ['id' => 2, 'url' => '^/old/(.*)', 'action_type' => 'url', 'action_code' => 301, 'action_data' => ['url' => '/new/$1'], 'match_type' => 'url', 'regex' => true, 'enabled' => true],
                ['id' => 3, 'url' => '/sparita/', 'action_type' => 'error', 'action_code' => 410, 'action_data' => null, 'match_type' => 'url', 'regex' => false, 'enabled' => true],
                ['id' => 4, 'url' => '/fuori/', 'action_type' => 'url', 'action_code' => 307, 'action_data' => ['url' => 'http://altro.example/x'], 'match_type' => 'url', 'regex' => false, 'enabled' => true],
                ['id' => 5, 'url' => '/solo-loggati/', 'action_type' => 'url', 'action_code' => 301, 'action_data' => ['url' => '/'], 'match_type' => 'login', 'regex' => false, 'enabled' => true],
            ], 'total' => 5]),
            default => $json(['code' => 'rest_no_route'], 404),
        };
    }

    /** @return array<string,mixed> */
    private static function page(int $id, string $status, string $slug, string $title, bool $raw, string $rawContent, string $rendered): array
    {
        return [
            'id' => $id, 'parent' => 0, 'status' => $status, 'slug' => $slug, 'link' => $slug !== '' ? 'https://wp.example/' . $slug . '/' : 'https://wp.example/?page_id=' . $id,
            'title' => $raw ? ['raw' => $title, 'rendered' => $title] : ['rendered' => $title],
            'content' => $raw ? ['raw' => $rawContent, 'rendered' => $rendered] : ['rendered' => $rendered],
            'excerpt' => ['rendered' => '<p>Estratto</p>'], 'date_gmt' => '2024-03-01T10:00:00', 'featured_media' => $id === 10 ? 55 : 0,
            'yoast_head_json' => ['title' => $title . ' - Studio', 'description' => 'Descrizione SEO di ' . $title],
        ];
    }

    private static function homeHtml(): string
    {
        return '<!doctype html><html lang="it-IT"><head>'
            . '<meta name="google-site-verification" content="abc123XYZ">'
            . '<meta name="generator" content="Elementor 3.25.0">'
            . '<link rel="stylesheet" href="https://wp.example/wp-content/themes/astra/style.css">'
            . '<link rel="stylesheet" href="https://wp.example/wp-content/themes/astra-child/style.css">'
            . '<script src="https://wp.example/wp-content/plugins/contact-form-7/index.js"></script>'
            . '<script src="https://wp.example/wp-content/themes/astra-child/js/custom.js"></script>'
            . '<script async src="https://www.googletagmanager.com/gtag/js?id=G-ABCDE12345"></script>'
            . '<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag("config","G-ABCDE12345");</script>'
            . '<script>!function(f){}(window);fbq("init", "123456789012");</script>'
            . '<script id="contact-form-7-js-extra">var wpcf7 = {"api":{}};</script>'
            . '<script type="application/ld+json" class="yoast-schema-graph">{"@context":"https://schema.org","@graph":[{"@type":"Organization"},{"@type":"WebSite"}]}</script>'
            . '<script src="https://widget.example.org/w.js"></script>'
            . '<style id="wp-custom-css">.menu{gap:2rem}</style>'
            . '</head><body><script>document.querySelector(".menu").classList.add("ok");</script></body></html>';
    }

    private static function jpeg(): string
    {
        $img = imagecreatetruecolor(80, 60);
        imagefilledrectangle($img, 0, 0, 79, 59, (int)imagecolorallocate($img, 120, 80, 200));
        ob_start();
        imagejpeg($img, null, 100);
        return (string)ob_get_clean();
    }

    // ---- helpers --------------------------------------------------------------------------------------------

    private function connect(?string $auth = self::AUTH): int
    {
        [$user, $pass] = $auth !== null ? explode(':', $auth, 2) : ['', ''];
        [$id, $error] = $this->app->wpImport()->rest()->create('wp.example', $user, $pass, $this->adminId);
        $this->assertNull($error);
        return (int)$id;
    }

    private function readToEnd(int $id, ?string $auth = self::AUTH): void
    {
        for ($i = 0; $i < 60; $i++) {
            $res = $this->app->wpImport()->step($id, $auth);
            if ($res['status'] !== 'reading') {
                $this->assertSame('ready', $res['status'], (string)json_encode($this->app->wpImport()->find($id)['report'] ?? null));
                return;
            }
        }
        $this->fail('reading did not finish');
    }

    private function runToEnd(int $id): void
    {
        for ($i = 0; $i < 200; $i++) {
            if ($this->app->wpImport()->step($id)['status'] !== 'running') {
                return;
            }
        }
        $this->fail('import did not finish');
    }

    /** @return array<string, array<string,mixed>> */
    private function itemsBySlug(int $id): array
    {
        return array_column($this->app->wpImport()->contentItems($id), null, 'slug');
    }

    // ---- tests ----------------------------------------------------------------------------------------------

    public function testSiteAddressIsNormalized(): void
    {
        $this->assertSame('https://wp.example', WpRest::siteUrl('wp.example'));
        $this->assertSame('https://wp.example', WpRest::siteUrl('http://wp.example/'));
        $this->assertSame('https://www.wp.example/blog', WpRest::siteUrl('https://www.wp.example/blog/wp-json/wp/v2/pages'));
        $this->assertSame('https://wp.example', WpRest::siteUrl('https://wp.example/wp-admin/'));
        foreach (['', 'ftp://wp.example', 'https://user:pw@wp.example', 'https://wp.example:8080', 'https://10.0.0.1', 'https://localhost', 'https://wp.example/a b', 'javascript:alert(1)', 'https://wp.example/"><x'] as $bad) {
            $this->assertNull(WpRest::siteUrl($bad), $bad);
        }
    }

    public function testWithoutPasswordOnlyPublishedContentAndThePublicPages(): void
    {
        $id = $this->connect(null);
        $this->readToEnd($id, null);
        foreach ($this->requests as $r) {
            $this->assertArrayNotHasKey('Authorization', $r['headers']);
        }
        $job = $this->app->wpImport()->find($id);
        $this->assertSame('Studio WP & Co', $job['site_title']);
        $this->assertSame('https://wp.example', $job['base_url']);
        $this->assertSame('it', $job['options']['language']);
        $items = $this->itemsBySlug($id);
        $this->assertArrayNotHasKey('bozza-segreta', $items);
        $this->assertCount(52, $items, 'one page and 51 posts over two pages of the API');
        $this->assertTrue($items['chi-siamo']['meta']['rendered']);
        $this->assertSame('Descrizione SEO di Chi siamo', $items['chi-siamo']['meta']['desc']);
        $this->assertStringContainsString('<p>Blocco</p>', (string)$this->app->db()->value("SELECT content FROM {import_items} WHERE import_id = ? AND slug = 'chi-siamo'", [$id]));

        $m = $this->app->wpImport()->migration($id);
        $this->assertFalse($m['auth']);
        $this->assertFalse($m['plugins_from_api']);
        $this->assertSame(['contact-form-7'], array_column($m['plugins'], 'folder'), 'guessed from the files the pages load');
        $this->assertSame([], $m['rules']);
        $a = $m['analysis'];
        $this->assertCount(2, $a['sampled']);
        $this->assertSame([['service' => 'Google Search Console', 'name' => 'google-site-verification', 'content' => 'abc123XYZ']], $a['verification']);
        $this->assertSame(['G-ABCDE12345', '123456789012'], array_column($a['tracking'], 'id'));
        $this->assertSame(['astra', 'astra-child'], $a['themes']);
        $this->assertSame(['https://wp.example/wp-content/themes/astra-child/js/custom.js'], $a['theme_files']);
        $this->assertSame(['https://widget.example.org'], $a['external']);
        $this->assertSame(['Organization', 'WebSite'], $a['jsonld']['types']);
        $this->assertSame(['Yoast SEO'], $a['jsonld']['sources']);
        $this->assertSame(['Elementor 3.25.0'], $a['generators']);
        // Only the code somebody wrote: the CSS of the Customizer and the menu script, not WordPress's own.
        $code = array_column($m['snippets'], 'content');
        $this->assertContains('.menu{gap:2rem}', $code);
        $this->assertContains('document.querySelector(".menu").classList.add("ok");', $code);
        $this->assertCount(2, $code);
        $this->assertSame(['cdn.example.net' => 1], $m['other_hosts']);
    }

    public function testWithPasswordDraftsPluginsSnippetsAndRedirects(): void
    {
        $id = $this->connect();
        $this->readToEnd($id);
        foreach ($this->requests as $r) {
            if (isset($r['headers']['Authorization'])) {
                $this->assertStringStartsWith('https://wp.example/wp-json/', $r['url'], 'the password goes only to the API');
            }
        }
        $items = $this->itemsBySlug($id);
        $this->assertArrayHasKey('bozza-segreta', $items);
        $this->assertSame(0, (int)$items['bozza-segreta']['selected'], 'drafts are not ticked');
        $this->assertFalse($items['chi-siamo']['meta']['rendered']);
        $html = (string)$this->app->db()->value("SELECT content FROM {import_items} WHERE import_id = ? AND slug = 'chi-siamo'", [$id]);
        $this->assertStringNotContainsString('wp:paragraph', $html);
        $this->assertStringContainsString('<p>Blocco</p>', $html, 'reusable block put in');

        $m = $this->app->wpImport()->migration($id);
        $this->assertTrue($m['auth']);
        $this->assertSame('Mario', $m['wp_user']);
        $plugins = array_column($m['plugins'], null, 'folder');
        $this->assertSame('/admin/seo', $plugins['wordpress-seo']['path']);
        $this->assertSame('/admin/forms', $plugins['contact-form-7']['path']);
        $this->assertSame('Plugin misterioso', $plugins['misterioso']['name']);
        $this->assertSame('inactive', end($m['plugins'])['status'], 'inactive plugins last');

        $snippets = array_column($m['snippets'], null, 'title');
        $this->assertArrayNotHasKey('Cestinato', $snippets);
        $this->assertSame('.editor-css{gap:1rem}', $snippets["CSS aggiuntivo dell'editor del sito"]['content'], 'Site Editor CSS read from the API');
        $this->assertSame('site-editor', $snippets["CSS aggiuntivo dell'editor del sito"]['meta']['source']);
        $this->assertSame(['astra', 'astra-child'], $m['analysis']['themes']);
        $menu = $snippets['Menu animato']['meta'];
        $this->assertSame('js', $menu['type']);
        $this->assertTrue($menu['importable']);
        $this->assertStringContainsString('jQuery', implode(' ', $menu['warnings']));
        $this->assertStringContainsString('eval', implode(' ', $menu['warnings']));
        $php = $snippets['Titolo personalizzato']['meta'];
        $this->assertSame('php', $php['type']);
        $this->assertFalse($php['importable']);
        $this->assertStringContainsString('titoli', implode(' ', $php['hints']));
        $this->assertStringContainsString('intestazione', implode(' ', $php['hints']));

        $rules = array_column($m['rules'], null, 'link');
        $this->assertNull($rules['/vecchia-chi-siamo/']['meta']['reason']);
        $this->assertSame(1, (int)$rules['/vecchia-chi-siamo/']['selected']);
        $this->assertStringContainsString('espressione regolare', (string)$rules['^/old/(.*)']['meta']['reason']);
        $this->assertStringContainsString('condizione', (string)$rules['/solo-loggati/']['meta']['reason']);
        $this->assertNull($rules['/sparita/']['meta']['reason']);
        $this->assertSame(410, $rules['/sparita/']['meta']['code']);
    }

    public function testImportBringsFragmentsRedirectsAndFilesFromAllowedDomains(): void
    {
        $id = $this->connect();
        $this->readToEnd($id);
        $m = $this->app->wpImport()->migration($id);
        $snippets = array_column($m['snippets'], null, 'title');
        $items = $this->itemsBySlug($id);
        // A page already calls the key the first fragment would get: it must not be taken.
        $this->app->db()->update('pages', ['html' => '<!--snippet:wp-menu-animato-->'], ['id' => $this->app->pages()->create([
            'title' => 'Altra', 'slug' => 'altra', 'status' => 'draft', 'lang' => 'it', 'translation_group' => null, 'head' => '', 'html' => '', 'css' => '', 'js' => '',
            'meta_title' => '', 'meta_description' => '', 'og_title' => '', 'og_description' => '', 'og_image_id' => null, 'og_type' => 'website', 'jsonld' => null, 'no_index' => 0,
        ], $this->adminId)]);
        $rules = array_map('intval', array_column($m['rules'], 'id'));
        $this->assertTrue($this->app->wpImport()->start($id, [(int)$items['chi-siamo']['id']], [
            'download' => true, 'redirects' => true, 'blog_page' => false, 'hosts' => ['cdn.example.net', 'evil.example'],
            'snippets' => [(int)$snippets['Menu animato']['id'], (int)$snippets['Titolo personalizzato']['id'], (int)$snippets['Stile']['id']],
            'rules' => $rules,
        ], $this->adminId));
        $this->runToEnd($id);
        $job = $this->app->wpImport()->find($id);
        $this->assertSame('done', $job['status']);
        $this->assertSame(2, $job['report']['snippets'], 'PHP is never imported, even if ticked');

        $menu = $this->app->snippets()->findByKey('wp-menu-animato-2');
        $this->assertNotNull($menu);
        $this->assertSame('none', $menu['placement']);
        $this->assertStringContainsString('jQuery', (string)$menu['js']);
        $this->assertSame('.box{color:red}', (string)$this->app->snippets()->findByKey('wp-stile')['css']);

        $page = $this->app->pages()->find((int)$this->itemsBySlug($id)['chi-siamo']['result_id']);
        $this->assertDoesNotMatchRegularExpression('#https://(wp|cdn)\.example#', (string)$page['html'], 'both files now in Aktora');
        $fetched = array_column($this->requests, 'url');
        $this->assertContains('https://cdn.example.net/wp-content/uploads/logo.jpg', $fetched);

        $redirects = array_column($this->app->redirects()->all(), null, 'source');
        $this->assertSame('/chi-siamo', $redirects['/vecchia-chi-siamo']['target'] ?? null, 'follows the page to its new address');
        $this->assertSame('gone', $redirects['/sparita']['target_type'] ?? null);
        $this->assertSame('https://altro.example/x', $redirects['/fuori']['target'] ?? null);
        $this->assertSame(302, (int)($redirects['/fuori']['code'] ?? 0));
        $this->assertArrayNotHasKey('/solo-loggati', $redirects, 'a rule with a condition is never imported, even if posted');

        $pdf = (new \Aktora\Import\MigrationPdf($this->app))->render($job, $this->app->wpImport()->migration($id));
        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    public function testPreparationInRoundsGivesTheSameSummary(): void
    {
        $id = $this->connect();
        $this->readToEnd($id);
        // Back to "read, not prepared", the draft made a child of "Chi siamo": prepared in separate rounds, the
        // child must still build its address from the parent's WordPress slug.
        $db = $this->app->db();
        foreach ($db->fetchAll("SELECT id, meta FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post')", [$id]) as $r) {
            $meta = (array)json_decode((string)$r['meta'], true);
            $db->update('import_items', ['slug' => (string)$meta['wp_slug'], 'meta' => (string)json_encode(['prepared' => false] + $meta)], ['id' => (int)$r['id']]);
        }
        $db->update('import_items', ['parent_wp_id' => 10], ['import_id' => $id, 'wp_id' => 11]);
        $options = $this->app->wpImport()->find($id)['options'];
        unset($options['other_hosts']);
        $db->update('imports', ['status' => 'reading', 'phase' => 'prepare', 'options' => (string)json_encode($options)], ['id' => $id]);
        $rounds = 0;
        while (!$this->app->wpImport()->prepare($id, 'https://wp.example', 'it', microtime(true) - 1.0)) {
            $rounds++;
        }
        $this->assertGreaterThan(50, $rounds, 'one item per round when the time is up');
        $items = $this->itemsBySlug($id);
        $this->assertArrayHasKey('chi-siamo/bozza-segreta', $items);
        $this->assertArrayHasKey('blog/articolo-51', $items);
        $this->assertSame('ready', $this->app->wpImport()->find($id)['status']);
        $this->assertSame(['cdn.example.net' => 1], $this->app->wpImport()->find($id)['options']['other_hosts']);
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = 'media' AND link LIKE '%cdn.example.net%'", [$id]));
    }

    public function testRulesForTheHomeOrToOtherSitesAreNotTicked(): void
    {
        $id = $this->connect();
        $this->readToEnd($id);
        $rules = array_column($this->app->wpImport()->migration($id)['rules'], null, 'link');
        $this->assertSame(0, (int)$rules['/fuori/']['selected'], 'another site: offered, not ticked');
        $this->assertNull($rules['/fuori/']['meta']['reason']);
        $this->assertSame(1, (int)$rules['/vecchia-chi-siamo/']['selected']);
        $this->assertFalse(WpRest::siteUrl('https://127.1') !== null);
        $this->assertNull(WpRest::siteUrl('https://10.0.0.1.'));
    }

    public function testCdnFilesStayWhenTheDomainIsNotAllowed(): void
    {
        $id = $this->connect(null);
        $this->readToEnd($id, null);
        $items = $this->itemsBySlug($id);
        $this->app->wpImport()->start($id, [(int)$items['chi-siamo']['id']], ['download' => true, 'redirects' => false, 'blog_page' => false], $this->adminId);
        $this->runToEnd($id);
        $this->assertNotContains('https://cdn.example.net/wp-content/uploads/logo.jpg', array_column($this->requests, 'url'));
        $page = $this->app->pages()->find((int)$this->itemsBySlug($id)['chi-siamo']['result_id']);
        $this->assertStringContainsString('https://cdn.example.net/wp-content/uploads/logo.jpg', (string)$page['html']);
    }

    public function testRefusals(): void
    {
        $rest = $this->app->wpImport()->rest();
        [$id, $error] = $rest->create('wp.example', 'admin', 'sbagliata', $this->adminId);
        $this->assertNull($id);
        $this->assertStringContainsString('non accettati', (string)$error);
        [$id, $error] = $rest->create('wp.example', 'admin', '', $this->adminId);
        $this->assertNull($id);
        $this->assertStringContainsString('sia il nome utente sia', (string)$error);

        $this->dns['wp.example'] = '10.0.0.5';
        [$id, $error] = $rest->create('wp.example', '', '', $this->adminId);
        $this->assertNull($id);
        $this->assertStringContainsString('interno o riservato', (string)$error);

        $this->dns['wp.example'] = '93.184.216.34';
        $this->blocked = true;
        [$id, $error] = $rest->create('wp.example', '', '', $this->adminId);
        $this->assertNull($id);
        $this->assertStringContainsString('blocca l\'API REST', (string)$error);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {imports}'));
    }

    public function testReadingStopsWhenThePasswordIsGone(): void
    {
        $id = $this->connect();
        $res = $this->app->wpImport()->step($id, null);
        $this->assertSame('failed', $res['status']);
        $this->assertStringContainsString('non è più disponibile', (string)$this->app->wpImport()->find($id)['report']['errors'][0]);
    }

    public function testPanelKeepsThePasswordOnlyInTheSession(): void
    {
        $this->loginAs($this->adminId, false);
        $this->assertSame(403, $this->post('/admin/import/connect', ['site' => 'wp.example'])->status(), 'connecting needs the password');
        $editor = $this->createUser(Roles::EDITOR);
        $this->loginAs($editor);
        $this->assertSame(403, $this->post('/admin/import/connect', ['site' => 'wp.example'])->status());

        $this->loginAs($this->adminId);
        [$user, $pass] = explode(':', self::AUTH, 2);
        $r = $this->post('/admin/import/connect', ['site' => 'https://wp.example/', 'wp_user' => $user, 'wp_password' => $pass]);
        $this->assertSame(303, $r->status());
        $id = (int)$this->app->db()->value('SELECT MAX(id) FROM {imports}');
        $stored = $this->app->session()->get('wp_import_auth_' . $id);
        $this->assertIsArray($stored);
        $this->assertIsString($stored['secret']);
        $this->assertStringNotContainsString($pass, (string)json_encode($stored));
        foreach (['imports', 'import_items', 'audit_log'] as $table) {
            foreach ($this->app->db()->fetchAll("SELECT * FROM {{$table}}") as $row) {
                $this->assertStringNotContainsString('abcd efgh', (string)json_encode($row), $table);
            }
        }
        $this->assertStringContainsString('Lettura del sito', $this->get('/admin/import/' . $id)->body());
        for ($i = 0; $i < 60; $i++) {
            $step = $this->request('POST', '/admin/import/' . $id . '/step', ['_token' => $this->app->csrf()->token()], ['Origin' => 'http://localhost', 'X-Aktora-Step' => '1']);
            $res = json_decode($step->body(), true);
            if ($res['status'] !== 'reading') {
                break;
            }
        }
        $this->assertSame('ready', $res['status']);
        $this->assertNull($this->app->session()->get('wp_import_auth_' . $id), 'gone once the reading is over');
        $page = $this->get('/admin/import/' . $id)->body();
        $this->assertStringContainsString('Rapporto di migrazione', $page);
        $this->assertStringContainsString('Plugin misterioso', $page, 'markup in a plugin name is dropped');
        $this->assertStringNotContainsString('<b>misterioso</b>', $page);
        $this->assertStringContainsString('jQuery(function($){ $(&apos;a&apos;).hide(); });', $page, 'code shown escaped');
        $pdf = $this->get('/admin/import/' . $id . '/report.pdf');
        $this->assertSame(200, $pdf->status());
        $this->assertSame('application/pdf', $pdf->header('Content-Type'));
        $this->assertStringContainsString('rapporto-migrazione-wp.example.pdf', (string)$pdf->header('Content-Disposition'));
    }

    public function testPhpHintsAndCodeWarnings(): void
    {
        $this->assertSame(['Nessun effetto riconosciuto: leggilo per capire cosa fa.'], MigrationReport::phpHints('$a = 1;'));
        $this->assertStringContainsString('shortcode', implode(' ', MigrationReport::phpHints("add_shortcode('x', 'f');")));
        $html = MigrationReport::codeWarnings($this->app, 'html', '<button onclick="go()">x</button><script src="https://cdn.terzi.example/x.js"></script>');
        $this->assertStringContainsString('onclick', implode(' ', $html));
        $this->assertStringContainsString('https://cdn.terzi.example', implode(' ', $html));
        $this->assertSame([], MigrationReport::codeWarnings($this->app, 'js', 'document.body.classList.add("x");'));
        $this->assertSame('php', MigrationReport::snippetType('front-end'));
        $this->assertSame('html', MigrationReport::snippetType('head-content'));
        $this->assertSame('', MigrationReport::pluginFolder('../etc/passwd'));
    }
}
