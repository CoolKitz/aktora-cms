<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\DomainChange;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Migrazione guidata: the site moves from https://vecchio.example to https://nuovo.example. */
final class DomainChangeTest extends AppTestCase
{
    private int $adminId;
    private int $pageId;
    private int $snippetId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $s = $this->app->settings();
        $s->set('site_url', 'https://vecchio.example');
        $s->set('contact_page', 'Scrivici su https://vecchio.example/contatti');
        $this->pageId = $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'css' => 'body{background:url(//vecchio.example/media/1/a.webp)}', 'js' => '', 'head' => '',
            'html' => '<a href="https://vecchio.example/chi-siamo">Chi siamo</a> <a href="http://vecchio.example">home</a> <a href="https://blog.vecchio.example/x">blog</a> <a href="https://vecchio.example.evil/x">altro</a> https://vecchio.example'], null);
        $this->snippetId = $this->app->snippets()->create(['snippet_key' => 'piede', 'name' => 'Piede', 'html' => '<a href="https://vecchio.example/privacy">Privacy</a>', 'css' => '', 'js' => ''], null);
        $db = $this->app->db();
        $db->insert('redirects', ['source' => '/vecchia', 'match_type' => 'exact', 'target_type' => 'external', 'target' => 'https://vecchio.example/nuova', 'code' => 301, 'append_rest' => 0, 'hits' => 0, 'origin' => 'manual', 'created_at' => $db->now(), 'updated_at' => $db->now()]);
        $db->insert('passkeys', ['user_id' => $this->adminId, 'name' => 'Mac', 'cred_hash' => str_repeat('a', 64), 'credential_id' => 'x', 'alg' => -7, 'public_key' => 'k', 'sign_count' => 0, 'backed_up' => 0, 'created_at' => $db->now(), 'rp_id' => 'vecchio.example']);
        $this->app->tokens()->create($this->adminId, 'Claude Code', ['pages:read'], null, null, 'https://vecchio.example/mcp');
        $this->app->tokens()->create($this->adminId, 'Senza indirizzo', ['pages:read'], null);
        $s->set('panel_url', 'https://gestione.vecchio.example');
    }

    /** @param array<string,mixed> $post */
    private function onNew(string $method, string $path, array $post = []): \Aktora\Core\Response
    {
        if ($method === 'POST') {
            $post['_token'] = $this->app->csrf()->token();
        }
        return $this->request($method, $path, $post, ['Host' => 'nuovo.example', 'Origin' => 'http://nuovo.example']);
    }

    public function testAddressesAreRecognisedExactly(): void
    {
        $this->assertSame('https://nuovo.example', DomainChange::normalize('HTTPS://Nuovo.Example/'));
        $this->assertSame('https://nuovo.example/sito', DomainChange::normalize('https://nuovo.example/sito/'));
        foreach (['ftp://x.example', 'https://', 'https://a b.example', 'https://x.example/<script>', 'javascript:alert(1)', 'https://x.example?a=1', 'https://-x.example'] as $bad) {
            $this->assertNull(DomainChange::normalize($bad), $bad);
        }
    }

    public function testTheMoveIsProposedWhereTheSiteAnswers(): void
    {
        $this->loginAs($this->adminId);
        // The panel's own address is on the old domain: the panel answers only there, so here it would redirect.
        $this->app->settings()->set('panel_url', '');
        $res = $this->onNew('GET', '/admin');
        $page = $res->body();
        $this->assertStringContainsString('avvia il cambio di dominio', $page, $res->status() . ' ' . $res->header('Location') . ' ' . substr(strip_tags($page), 0, 600));
        $this->assertStringContainsString('://nuovo.example', $page);
        $this->assertStringNotContainsString('avvia il cambio di dominio', $this->get('/admin')->body(), 'localhost is a try-out, not a move');

        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->loginAs($editor);
        $this->assertStringNotContainsString('avvia il cambio di dominio', $this->onNew('GET', '/admin')->body(), 'only administrators');
    }

    public function testPreviewThenApply(): void
    {
        $this->app->settings()->set('panel_url', '');
        $this->app->settings()->set('panel_url', 'https://gestione.vecchio.example');
        $dc = $this->app->domainChange();
        $p = $dc->preview('https://vecchio.example', 'https://nuovo.example');
        $this->assertSame([$this->pageId], array_column($p['pages'], 'id'));
        $this->assertSame([$this->snippetId], array_column($p['snippets'], 'id'));
        $this->assertSame(2, $p['other'], 'the redirect and the setting');
        $this->assertSame(1, $p['passkeys']);
        $this->assertSame(1, $p['tokens'], 'only the token bound to the old address');
        $this->assertSame('https://gestione.vecchio.example', $p['panel']);
        $this->assertSame('https://vecchio.example', $this->app->settings()->get('site_url'), 'the preview changes nothing');

        $r = $dc->apply('https://vecchio.example', 'https://nuovo.example', $this->adminId);
        $html = (string)$this->app->db()->value('SELECT html FROM {pages} WHERE id = ?', [$this->pageId]);
        $this->assertStringContainsString('href="https://nuovo.example/chi-siamo"', $html);
        $this->assertStringContainsString('href="https://nuovo.example"', $html, 'http:// too, and the scheme of the new address');
        $this->assertStringContainsString('https://blog.vecchio.example/x', $html, 'a subdomain is another site');
        $this->assertStringContainsString('https://vecchio.example.evil/x', $html, 'a longer host is another site');
        $this->assertStringEndsWith(' https://nuovo.example', $html);
        $this->assertSame('body{background:url(https://nuovo.example/media/1/a.webp)}', $this->app->db()->value('SELECT css FROM {pages} WHERE id = ?', [$this->pageId]));
        $this->assertSame('domain', $this->app->db()->value('SELECT source FROM {page_revisions} WHERE page_id = ? ORDER BY id DESC', [$this->pageId]), 'a revision to go back to');
        $this->assertStringContainsString('https://nuovo.example/privacy', (string)$this->app->db()->value('SELECT html FROM {snippets} WHERE id = ?', [$this->snippetId]));
        $this->assertSame('https://nuovo.example/nuova', $this->app->db()->value("SELECT target FROM {redirects} WHERE source = '/vecchia'"));
        $this->app->settings()->reload();
        $this->assertSame('Scrivici su https://nuovo.example/contatti', $this->app->settings()->get('contact_page'));
        $this->assertSame('https://nuovo.example', $this->app->settings()->get('site_url'));
        $this->assertSame('', $this->app->settings()->get('panel_url'), 'the panel address lived on the old domain');
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {api_tokens} WHERE revoked_at IS NOT NULL AND name = 'Claude Code'"));
        $this->assertSame(0, (int)$this->app->db()->value("SELECT COUNT(*) FROM {api_tokens} WHERE revoked_at IS NOT NULL AND name = 'Senza indirizzo'"), 'a token for any address stays');
        $this->assertGreaterThan(time() + 6 * 86400, $dc->graceUntil());
        $this->assertSame(1, (int)$this->app->db()->value('SELECT COUNT(*) FROM {passkeys}'), 'old passkeys stay until removed');
        $this->assertStringContainsString('RewriteRule ^(.*)$ https://nuovo.example/$1 [R=301,L,NE]', $r['htaccess']);
        $this->assertNotEmpty(array_filter($r['todo'], static fn(string $t): bool => str_contains($t, 'passkey')));
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'domain.change'"));
    }

    public function testPanelFlowNeedsSudoAndTheSameStartingAddress(): void
    {
        $this->app->settings()->set('panel_url', '');
        $this->loginAs($this->adminId, sudo: false);
        $preview = $this->onNew('GET', '/admin/domain?verso=https://nuovo.example');
        $this->assertSame(200, $preview->status());
        $this->assertStringContainsString('Applica il cambio di dominio', $preview->body());
        $this->assertStringContainsString('1 pagine', $preview->body());
        $this->assertSame(403, $this->onNew('POST', '/admin/domain', ['from' => 'https://vecchio.example', 'to' => 'https://nuovo.example'])->status(), 'needs the password again');

        $this->loginAs($this->adminId);
        $stale = $this->onNew('POST', '/admin/domain', ['from' => 'https://altro.example', 'to' => 'https://nuovo.example']);
        $this->assertSame(303, $stale->status(), 'a page prepared for another starting address changes nothing');
        $this->assertSame('https://vecchio.example', $this->app->settings()->get('site_url'));
        $this->assertSame(303, $this->onNew('POST', '/admin/domain', ['from' => 'https://vecchio.example', 'to' => 'javascript:alert(1)'])->status());

        $done = $this->onNew('POST', '/admin/domain', ['from' => 'https://vecchio.example', 'to' => 'https://nuovo.example']);
        $this->assertSame(200, $done->status());
        $this->assertStringContainsString('Cosa resta da fare', $done->body());
        $this->app->settings()->reload();
        $this->assertSame('https://nuovo.example', $this->app->settings()->get('site_url'));

        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->loginAs($editor);
        $this->assertSame(403, $this->onNew('GET', '/admin/domain')->status(), 'administrators only');
    }

    public function testAMovedSiteWithItsPanelAddressOnTheOldDomainCanStillBeMoved(): void
    {
        // panel_url is https://gestione.vecchio.example (setUp): the site now answers on nuovo.example.
        $this->assertSame(200, $this->onNew('GET', '/admin/login')->status(), 'signing in stays reachable here');
        $this->loginAs($this->adminId);
        $this->assertSame(200, $this->onNew('GET', '/admin/domain')->status(), 'and the change of domain');
        $this->assertStringStartsWith('https://gestione.vecchio.example/admin/pages', (string)$this->onNew('GET', '/admin/pages')->header('Location'), 'the rest of the panel keeps its address');
        $this->assertSame('/admin/domain', $this->app->afterLoginPath(), 'after signing in here: the change of domain');
        $this->assertStringStartsWith('https://gestione.vecchio.example/admin/login', (string)$this->request('GET', '/admin/login', [], ['Host' => 'vecchio.example'])->header('Location'), 'on the site\'s own domain nothing changes');
    }

    public function testAdministratorsHaveSevenDaysToAddAPasskey(): void
    {
        $this->app->settings()->set('panel_url', '');
        $cfg = $this->app->config();
        $cfg['security']['require_passkey_roles'] = ['admin'];
        $cfg['force_https'] = true;
        $this->app = $this->makeApp($cfg);
        $this->app->settings()->set('site_url', 'https://nuovo.example');
        $this->loginAs($this->adminId);
        // Before the move the panel asks for a passkey of this domain first.
        $this->assertSame('/admin/passkey/setup', parse_url((string)$this->onNew('GET', '/admin/pages')->header('Location'), PHP_URL_PATH));
        $this->app->settings()->set(DomainChange::GRACE_SETTING, (string)(time() + 7 * 86400));
        $page = $this->onNew('GET', '/admin/pages');
        $this->assertSame(200, $page->status(), 'within the grace period the panel is open');
        $this->assertStringContainsString('Il sito ha cambiato dominio', $page->body());
        $this->app->settings()->set(DomainChange::GRACE_SETTING, (string)(time() - 1));
        $this->assertSame('/admin/passkey/setup', parse_url((string)$this->onNew('GET', '/admin/pages')->header('Location'), PHP_URL_PATH), 'then a passkey again');
    }
}
