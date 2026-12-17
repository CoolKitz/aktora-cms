<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Response;
use Aktora\Seo\Crawlers;
use Aktora\Seo\LlmsText;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class CrawlersTest extends AppTestCase
{
    private const GPTBOT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)';
    private const CLAUDEBOT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)';
    private const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0 Safari/537.36';

    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
        $this->app->settings()->set('site_url', 'https://www.example.it');
        $this->app->settings()->set('site_name', 'Studio Esempio');
    }

    private ?int $adminId = null;

    private function admin(): int
    {
        if ($this->adminId !== null) {
            return $this->adminId;
        }
        $id = $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        return $id;
    }

    /** @param array<string,string> $extra */
    private function page(string $slug, array $extra = [], string $html = ''): void
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', $extra + ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => $html !== '' ? $html : "<p>Testo di $slug</p>"]);
        $this->logout();
    }

    private function as(string $ua, string $path): Response
    {
        return $this->request('GET', $path, [], ['User-Agent' => $ua]);
    }

    /** @param array<string,mixed> $post */
    private function save(array $post): Response
    {
        $this->loginAs($this->admin());
        $r = $this->post('/admin/crawlers', $post + ['crawler_log_enabled' => '1']);
        $this->logout();
        return $r;
    }

    /** @return array<string,int> */
    private function blockedAt(string ...$ids): array
    {
        return array_fill_keys($ids, time());
    }

    // ---- recognition and robots.txt ----------------------------------------------------------------------

    public function testRecognizesBotsByUserAgent(): void
    {
        $this->assertSame('gptbot', Crawlers::identify(self::GPTBOT));
        $this->assertSame('claudebot', Crawlers::identify(self::CLAUDEBOT));
        $this->assertSame('claude-user', Crawlers::identify('Mozilla/5.0 (compatible; Claude-User/1.0)'));
        $this->assertSame('googlebot', Crawlers::identify('Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'));
        $this->assertNull(Crawlers::identify(self::BROWSER));
        $this->assertNull(Crawlers::identify(''));
        // Google-Extended is only a robots.txt token: no request ever carries it.
        $this->assertNull(Crawlers::BOTS['google-extended'][3]);
    }

    public function testRobotsUnchangedByDefault(): void
    {
        $this->assertSame(
            "User-agent: *\nDisallow: /admin\nDisallow: /forms/\nDisallow: /wp-ajax\n\nSitemap: https://www.example.it/sitemap.xml\n",
            $this->get('/robots.txt')->body()
        );
    }

    public function testBlockedBotsAndExtraLinesInRobots(): void
    {
        $this->assertSame(303, $this->save(['block' => ['gptbot', 'google-extended'], 'robots_extra' => "User-agent: *\r\nDisallow: /riservata   \r\n\r\n\r\n\r\n# fine"])->status());
        $txt = $this->get('/robots.txt')->body();
        $this->assertStringContainsString("User-agent: GPTBot\nUser-agent: Google-Extended\nDisallow: /\n", $txt);
        $this->assertStringContainsString("User-agent: *\nDisallow: /riservata\n\n# fine\n\nSitemap: https://www.example.it/sitemap.xml\n", $txt);
        $this->assertStringStartsWith("User-agent: *\nDisallow: /admin\n", $txt);
    }

    public function testRejectsInvalidRobotsLinesAndIgnoresUnknownBots(): void
    {
        $r = $this->save(['robots_extra' => "Disallow: /x\x01"]);
        $this->assertSame(422, $r->status());
        $this->assertSame('', $this->app->settings()->get('robots_extra', ''));
        $this->assertSame(422, $this->save(['robots_extra' => str_repeat('a', Crawlers::ROBOTS_EXTRA_MAX + 1)])->status());

        $this->save(['block' => ['gptbot', 'googlebot', 'inventato', ['nested']]]);
        $this->assertSame(['gptbot'], array_keys($this->app->crawlers()->blocked()));
    }

    public function testTrainingPresetAndBlockTimeKept(): void
    {
        $this->app->settings()->set('ai_bots_blocked', (string)json_encode(['gptbot' => 1000]));
        $this->save(['preset' => 'training', 'block' => ['claude-user']]);
        $blocked = $this->app->crawlers()->blocked();
        $this->assertSame(1000, $blocked['gptbot'], 'a bot already blocked keeps its original time');
        $this->assertArrayHasKey('ccbot', $blocked);
        $this->assertArrayHasKey('google-extended', $blocked);
        $this->assertArrayNotHasKey('claude-user', $blocked, 'the preset replaces the selection');
        $this->assertArrayNotHasKey('oai-searchbot', $blocked);
    }

    public function testPermissions(): void
    {
        $this->loginAs($this->editorId);
        $this->assertSame(200, $this->get('/admin/crawlers')->status(), 'editors can read the log');
        $this->assertSame(403, $this->post('/admin/crawlers', ['block' => ['gptbot']])->status());
        $this->assertSame(403, $this->post('/admin/crawlers/clear-log')->status());
        $this->logout();
        $this->assertSame([], $this->app->crawlers()->blocked());

        $this->loginAs($this->admin(), false);
        $r = $this->post('/admin/crawlers', ['block' => ['gptbot']]);
        $this->assertNotSame(303, $r->status(), 'saving needs a fresh password confirmation');
        $this->assertSame(419, $this->post('/admin/crawlers', ['block' => ['gptbot']], false)->status());
        $this->assertSame([], $this->app->crawlers()->blocked());
    }

    // ---- 403 for blocked bots ---------------------------------------------------------------------------

    public function testEnforcementRefusesOnlyBlockedBots(): void
    {
        $this->page('servizi');
        $this->app->settings()->set('ai_bots_blocked', (string)json_encode($this->blockedAt('gptbot')));

        $this->assertSame(200, $this->as(self::GPTBOT, '/servizi')->status(), 'without enforcement robots.txt is only a request');

        $this->app->settings()->set('ai_bots_enforce', '1');
        $refused = $this->as(self::GPTBOT, '/servizi');
        $this->assertSame(403, $refused->status());
        $this->assertSame('no-store', $refused->header('Cache-Control'));
        $this->assertSame(403, $this->as(self::GPTBOT, '/')->status());
        $this->assertSame(403, $this->as(self::GPTBOT, '/sitemap.xml')->status());
        $this->assertSame(200, $this->as(self::GPTBOT, '/robots.txt')->status(), 'robots.txt stays readable');
        $this->assertSame(200, $this->as(self::CLAUDEBOT, '/servizi')->status());
        $this->assertSame(200, $this->as(self::BROWSER, '/servizi')->status());
        // A cached page is refused too: the check runs before the page cache answers.
        $this->assertSame('hit', $this->as(self::BROWSER, '/servizi')->header('X-Aktora-Cache'));
        $this->assertSame(403, $this->as(self::GPTBOT, '/servizi')->status());
        // Admin, MCP and OAuth are never screened.
        $this->assertNotSame(403, $this->as(self::GPTBOT, '/admin/login')->status());
    }

    // ---- log ---------------------------------------------------------------------------------------------

    public function testLogCountsKnownBotsWithoutIpsAndIgnoresPrivatePaths(): void
    {
        $this->page('servizi');
        $this->as(self::CLAUDEBOT, '/robots.txt');
        $this->as(self::CLAUDEBOT, '/servizi');
        $this->as(self::CLAUDEBOT, '/non-esiste');
        $this->as(self::CLAUDEBOT, '/admin/login');
        $this->as(self::BROWSER, '/servizi');

        $rows = $this->app->db()->fetchAll('SELECT * FROM {crawler_hits}');
        $this->assertCount(1, $rows);
        $this->assertSame('claudebot', $rows[0]['bot']);
        $this->assertSame(2, (int)$rows[0]['hits']);
        $this->assertSame(1, (int)$rows[0]['robots_reads']);
        $this->assertSame('/non-esiste', $rows[0]['last_path']);
        $this->assertSame(['id', 'bot', 'day', 'hits', 'robots_reads', 'refused', 'last_path', 'last_seen'], array_keys($rows[0]));
    }

    public function testLogCanBeTurnedOffAndCleared(): void
    {
        $this->app->settings()->set('crawler_log_enabled', '0');
        $this->as(self::CLAUDEBOT, '/');
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {crawler_hits}'));

        $this->app->settings()->set('crawler_log_enabled', '1');
        $this->as(self::CLAUDEBOT, '/');
        $this->loginAs($this->admin());
        $this->assertSame(303, $this->post('/admin/crawlers/clear-log')->status());
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {crawler_hits}'));
    }

    public function testForgedUserAgentsCannotGrowTheLog(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $this->as('GPTBot-' . $i . ' ' . bin2hex(random_bytes(4)), '/p' . $i);
        }
        $this->assertSame(1, (int)$this->app->db()->value('SELECT COUNT(*) FROM {crawler_hits}'));
        $this->as(self::GPTBOT, '/' . str_repeat('x', 300));
        $this->assertSame('(indirizzo troppo lungo o non valido)', $this->app->db()->value('SELECT last_path FROM {crawler_hits}'));
    }

    public function testReportFlagsBotsThatIgnoreTheBlock(): void
    {
        $this->as(self::GPTBOT, '/');
        $this->as(self::CLAUDEBOT, '/');
        $this->app->settings()->set('ai_bots_blocked', (string)json_encode([
            'gptbot' => time() - 3 * 86400,   // blocked days ago, still came: ignores robots.txt
            'claudebot' => time() - 3600,     // blocked an hour ago: its robots.txt cache may be older
        ]));
        $report = array_column($this->app->crawlers()->report(), null, 'id');
        $this->assertTrue($report['gptbot']['ignores_block']);
        $this->assertFalse($report['claudebot']['ignores_block']);

        $html = (function () {
            $this->loginAs($this->editorId);
            return $this->get('/admin/crawlers')->body();
        })();
        $this->assertStringContainsString('ignora il blocco', $html);
    }

    public function testPruneKeepsNinetyDays(): void
    {
        $db = $this->app->db();
        $db->insert('crawler_hits', ['bot' => 'gptbot', 'day' => gmdate('Y-m-d', time() - 100 * 86400), 'hits' => 1]);
        $db->insert('crawler_hits', ['bot' => 'gptbot', 'day' => gmdate('Y-m-d', time() - 10 * 86400), 'hits' => 1]);
        $this->app->maintenance()->run();
        $this->assertSame(1, (int)$db->value('SELECT COUNT(*) FROM {crawler_hits}'));
    }

    // ---- llms.txt ----------------------------------------------------------------------------------------

    public function testLlmsOffByDefaultAndNeedsSiteUrl(): void
    {
        $this->assertSame(404, $this->get('/llms.txt')->status());
        $this->assertSame(404, $this->get('/llms-full.txt')->status());

        $this->app->settings()->set('site_url', '');
        $r = $this->save(['llms_enabled' => '1']);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('indirizzo pubblico', $r->body());
    }

    public function testLlmsIndexListsOnlyFindablePages(): void
    {
        $this->page('home', ['meta_description' => 'La pagina principale.']);
        $this->page('servizi', ['meta_description' => "Siti web\ne consulenza."]);
        $this->page('privata', ['no_index' => '1']);
        $this->page('grazie', ['no_sitemap' => '1']);
        $this->page('404');
        $this->page('bozza', ['status' => 'draft']);
        $this->save(['llms_enabled' => '1', 'llms_summary' => "Studio di architettura\na Torino.", 'llms_details' => "Orari: 9-18.\r\nTel. 011 123456"]);

        $r = $this->get('/llms.txt');
        $this->assertSame(200, $r->status());
        $this->assertStringStartsWith('text/plain', (string)$r->header('Content-Type'));
        $this->assertSame('noindex', $r->header('X-Robots-Tag'));
        $this->assertSame(
            "# Studio Esempio\n\n> Studio di architettura a Torino.\n\nOrari: 9-18.\nTel. 011 123456\n\n## Pagine\n\n"
            . "- [Home](https://www.example.it/): La pagina principale.\n"
            . "- [Servizi](https://www.example.it/servizi): Siti web e consulenza.\n",
            $r->body()
        );
    }

    public function testLlmsUrlsNeverComeFromTheHostHeader(): void
    {
        $this->page('servizi');
        $this->app->settings()->set('llms_enabled', '1');
        $body = $this->request('GET', '/llms.txt', [], ['Host' => 'attacker.example'])->body();
        $this->assertStringContainsString('https://www.example.it/servizi', $body);
        $this->assertStringNotContainsString('attacker', $body);
    }

    public function testLlmsFullHasPageTextWithoutScriptsOrForms(): void
    {
        $this->page('servizi', ['meta_description' => 'Cosa facciamo.'], '<nav><a href="/">Menu</a></nav><h1>Servizi</h1>'
            . '<p>Siti <strong>veloci</strong>. <a href="/contatti">Scrivici</a>, <a href="javascript:alert(1)">trappola</a>, <a href="mailto:a@b.it">email</a>.</p>'
            . '<ul><li>Progetto</li><li>Sviluppo</li></ul><img src="a.jpg" alt="Il nostro ufficio"><img src="b.jpg">'
            . '<script>segreto()</script><style>.x{}</style><form><input name="q" value="nascosto"></form><!--snippet:footer-->');
        $this->app->settings()->set('llms_enabled', '1');
        $full = $this->get('/llms-full.txt')->body();

        $this->assertStringContainsString("## Servizi\n\nIndirizzo: https://www.example.it/servizi\n\n> Cosa facciamo.\n\n### Servizi\n\nSiti veloci. [Scrivici](https://www.example.it/contatti), trappola, email.\n\n- Progetto\n- Sviluppo\n\n[Immagine: Il nostro ufficio]", $full);
        foreach (['segreto', 'javascript', 'nascosto', 'Menu', 'snippet', '.x{}', 'b.jpg'] as $absent) {
            $this->assertStringNotContainsString($absent, $full);
        }
    }

    public function testLlmsFilesAreRebuiltAfterChanges(): void
    {
        $this->page('servizi');
        $this->app->settings()->set('llms_enabled', '1');
        $this->assertStringNotContainsString('aggiornato', $this->get('/llms-full.txt')->body());
        $this->assertTrue($this->app->pageCache()->has('llms-full.txt'));

        $id = (int)$this->app->pages()->findBySlug('servizi')['id'];
        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id, ['title' => 'Servizi', 'slug' => 'servizi', 'status' => 'published', 'lang' => 'it', 'html' => '<p>Testo aggiornato</p>']);
        $this->logout();
        $this->assertStringContainsString('Testo aggiornato', $this->get('/llms-full.txt')->body());

        $this->save(['llms_enabled' => '0']);
        $this->assertSame(404, $this->get('/llms-full.txt')->status());
    }

    public function testMarkdownConversionEdgeCases(): void
    {
        $base = 'https://www.example.it';
        $this->assertSame('', LlmsText::htmlToMarkdown('', $base));
        $this->assertSame('', LlmsText::htmlToMarkdown("\xC3\x28", $base), 'invalid UTF-8 is skipped');
        $doc = '<!DOCTYPE html><html><head><title>Titolo</title><script>x()</script></head><body><h2>Sezione</h2><p>A<br>B</p><table><tr><th>Piano</th><th>Prezzo</th></tr><tr><td>Base</td><td>500 €</td></tr></table></body></html>';
        $this->assertSame("#### Sezione\n\nA\nB\n\nPiano | Prezzo\nBase | 500 €", LlmsText::htmlToMarkdown($doc, $base));
        $this->assertSame('[a \] b](https://www.example.it/x%20y%28z%29)', LlmsText::htmlToMarkdown('<a href="x y(z)">a ] b</a>', $base));
        // Deep nesting does not exhaust the stack.
        $deep = str_repeat('<div>', 5000) . 'fondo' . str_repeat('</div>', 5000);
        $this->assertIsString(LlmsText::htmlToMarkdown($deep, $base));
    }

    public function testExtraRobotsLinesWithoutUserAgentGetTheirOwnGroup(): void
    {
        $this->save(['block' => ['gptbot'], 'robots_extra' => "# mie regole\nAllow: /\nDisallow: /riservata"]);
        $txt = $this->get('/robots.txt')->body();
        $this->assertStringContainsString("User-agent: GPTBot\nDisallow: /\n\nUser-agent: *\n# mie regole\nAllow: /\nDisallow: /riservata\n", $txt);

        $this->save(['block' => ['gptbot'], 'robots_extra' => "user-agent: Bingbot\nDisallow: /x"]);
        $this->assertStringContainsString("Disallow: /\n\nuser-agent: Bingbot\nDisallow: /x\n", $this->get('/robots.txt')->body());
        $this->assertSame("user-agent: Bingbot\nDisallow: /x", $this->app->settings()->get('robots_extra', ''), 'stored as typed');
    }

    public function testLlmsRefusesASiteUrlItCannotUse(): void
    {
        $this->app->settings()->set('site_url', 'https://www.caffè.it');
        $r = $this->save(['llms_enabled' => '1']);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('xn--', $r->body());
        $this->assertSame('0', $this->app->settings()->get('llms_enabled', '0'));
    }

    public function testLlmsIndexDoesNotReadPageHtml(): void
    {
        $this->page('servizi');
        $row = $this->app->pages()->publishedForLlms()[0];
        $this->assertArrayNotHasKey('html', $row);
        $this->assertGreaterThan(0, (int)$row['html_length']);
    }

    public function testLlmsFullSkipsOversizedPagesAndKeepsAnInputBudget(): void
    {
        $this->page('aaa');
        $this->page('grande');
        $this->app->db()->run("UPDATE {pages} SET html = ? WHERE slug = 'grande'", ['<p>' . str_repeat('x', LlmsText::PAGE_HTML_MAX) . '</p>']);
        $this->app->settings()->set('llms_enabled', '1');
        $full = $this->get('/llms-full.txt')->body();
        $this->assertStringContainsString("## Grande\n\nIndirizzo: https://www.example.it/grande\n\n(Pagina troppo grande per essere inclusa.)", $full);
        $this->assertStringContainsString('Testo di aaa', $full);
        $this->assertLessThan(LlmsText::PAGE_HTML_MAX, strlen($full));
    }

    public function testLlmsFullLeavesOutShortcodePagesWhenPluginsRun(): void
    {
        $this->page('soci', [], '<p>Benvenuti.</p>[members_only key="SEGRETO"]Area riservata[/members_only]');
        $this->page('normale', [], '<p>Testo [1] con nota.</p>');
        $this->app->settings()->set('llms_enabled', '1');
        $this->assertStringContainsString('SEGRETO', $this->get('/llms-full.txt')->body(), 'without plugins a shortcode is just text');

        $this->app->db()->insert('plugins', ['slug' => 'membri', 'name' => 'Membri', 'enabled' => 1, 'updated_at' => $this->app->db()->now()]);
        $this->app->pageCache()->clear();
        $full = $this->get('/llms-full.txt')->body();
        $this->assertStringNotContainsString('SEGRETO', $full);
        $this->assertStringNotContainsString('Area riservata', $full);
        $this->assertStringContainsString("## Soci\n\nIndirizzo: https://www.example.it/soci\n\n(Testo non incluso: la pagina contiene contenuti generati da un plugin.)", $full);
        $this->assertStringContainsString('Testo [1] con nota.', $full);
    }

    public function testLlmsPathsAreReservedForRedirects(): void
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/redirects', ['source' => '/llms.txt', 'match_type' => 'exact', 'target_type' => 'path', 'target' => '/', 'code' => '301']);
        $this->assertSame(0, (int)$this->app->db()->value("SELECT COUNT(*) FROM {redirects} WHERE source = '/llms.txt'"));
    }
}
