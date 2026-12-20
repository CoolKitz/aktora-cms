<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Core\SiteTime;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class SchedulingTest extends AppTestCase
{
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
    }

    /** A moment from now, as typed in a datetime-local field (site time). */
    private static function local(string $modify): string
    {
        return (new \DateTimeImmutable($modify, new \DateTimeZone(SiteTime::DEFAULT_ZONE)))->format('Y-m-d\TH:i');
    }

    /** Pretends the scheduled moments have come: moves them into the past and lets the next request run them. */
    private function timePasses(bool $withdrawals = true): void
    {
        $past = gmdate('Y-m-d H:i:s', time() - 60);
        $db = $this->app->db();
        $db->run('UPDATE {pages} SET publish_at = ? WHERE publish_at IS NOT NULL', [$past]);
        if ($withdrawals) {
            $db->run('UPDATE {pages} SET unpublish_at = ? WHERE unpublish_at IS NOT NULL', [$past]);
        }
        $db->run('UPDATE {page_revisions} SET apply_at = ? WHERE apply_at IS NOT NULL', [$past]);
        $this->app->scheduler()->refresh();
    }

    /** @param array<string,string> $extra */
    private function newPage(string $slug, array $extra = []): \Aktora\Core\Response
    {
        return $this->post('/admin/pages', $extra + ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'draft', 'lang' => 'it', 'html' => "<p>$slug v1</p>"]);
    }

    /** @return array<string,mixed> */
    private function page(string $slug): array
    {
        return $this->app->pages()->findBySlug($slug) ?? [];
    }

    public function testSiteTimeReadsAndShowsTheSiteZone(): void
    {
        $t = new SiteTime('Europe/Rome');
        $this->assertSame('2026-07-01 07:00:00', $t->parse('2026-07-01T09:00'), 'summer time: UTC+2');
        $this->assertSame('2026-12-01 08:00:00', $t->parse('2026-12-01 09:00'), 'winter time: UTC+1');
        $this->assertSame('2026-12-01 09:00:00', $t->parse('2026-12-01T09:00:00Z'));
        $this->assertSame('2026-12-01 04:00:00', $t->parse('2026-12-01T09:00+05:00'));
        $this->assertNull($t->parse('2026-02-30T09:00'), 'no silent roll-over');
        $this->assertNull($t->parse('2026-03-29T02:30'), 'a time that does not exist (clocks go forward)');
        $this->assertNull($t->parse('domani alle 9'));
        $this->assertNull($t->parse('2027-02-31T10:00Z'), 'no roll-over with an explicit offset either');
        $this->assertNull($t->parse('2027-01-10T24:00Z'));
        $this->assertSame('1 dic 2026, 09:00', $t->format('2026-12-01 08:00:00'));
        $this->assertSame('2026-12-01T09:00', $t->input('2026-12-01 08:00:00'));
        $this->assertSame('2026-12-01T09:00:00+01:00', $t->iso('2026-12-01 08:00:00'));
        $this->assertSame('Europe/Rome', (new SiteTime('Mars/Olympus'))->zoneName(), 'unknown zone falls back');
    }

    public function testPanelSchedulesPublicationAndWithdrawal(): void
    {
        $this->loginAs($this->editorId);
        $this->newPage('promo', ['publish_at' => self::local('+2 days 09:00'), 'unpublish_at' => self::local('+9 days 18:00')]);
        $page = $this->page('promo');
        $this->assertSame('draft', $page['status']);
        $this->assertNotNull($page['publish_at']);
        $this->assertSame((new SiteTime('Europe/Rome'))->parse(self::local('+2 days 09:00')), $page['publish_at'], 'stored in UTC');
        $this->assertSame($this->editorId, (int)$page['schedule_user_id']);

        $list = $this->get('/admin/pages')->body();
        $this->assertStringContainsString('programmata', $list);
        $this->assertStringContainsString('ritiro:', $list);
        $this->assertStringContainsString('andrà online il', $this->get('/admin/pages/' . $page['id'] . '/edit')->body());

        $this->logout();
        $this->assertSame(404, $this->get('/promo')->status(), 'not before its time');
        $this->timePasses(false);
        $this->assertSame(200, $this->get('/promo')->status(), 'online on the first request after the time');
        $page = $this->page('promo');
        $this->assertSame('published', $page['status']);
        $this->assertNull($page['publish_at']);
        $this->assertStringContainsString('promo', $this->get('/sitemap.xml')->body());
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'page.scheduled_publish'"));

        $this->assertSame('hit', $this->get('/promo')->header('X-Aktora-Cache'));
        $this->timePasses();
        $this->assertSame(404, $this->get('/promo')->status(), 'withdrawn, and out of the cache');
        $this->assertSame('draft', $this->page('promo')['status']);
        $this->assertNull($this->page('promo')['unpublish_at']);
        $this->assertStringNotContainsString('promo', $this->get('/sitemap.xml')->body());
    }

    public function testDatesAreValidated(): void
    {
        $this->loginAs($this->editorId);
        $r = $this->newPage('passata', ['publish_at' => self::local('-1 hour')]);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('già passata', $r->body());
        $this->assertNull($this->page('passata')['id'] ?? null);

        $r = $this->newPage('rovescia', ['publish_at' => self::local('+3 days'), 'unpublish_at' => self::local('+2 days')]);
        $this->assertStringContainsString('Il ritiro deve venire dopo', $r->body());
        $r = $this->newPage('ritiro-bozza', ['unpublish_at' => self::local('+2 days')]);
        $this->assertStringContainsString('Una bozza non è online', $r->body());
        $this->assertStringContainsString('value="' . self::local('+2 days') . '"', $r->body(), 'what was typed is shown again');
        $this->assertStringContainsString('troppo lontana', $this->newPage('lontana', ['publish_at' => self::local('+7 years')])->body());

        // Choosing "Pubblicata" with a publication date: online now, the date is dropped.
        $this->newPage('subito', ['status' => 'published', 'publish_at' => self::local('+2 days')]);
        $this->assertSame('published', $this->page('subito')['status']);
        $this->assertNull($this->page('subito')['publish_at']);
    }

    public function testSavingAgainKeepsTheScheduleAndBackToDraftDropsTheWithdrawal(): void
    {
        $this->loginAs($this->editorId);
        $this->newPage('news', ['status' => 'published', 'unpublish_at' => self::local('+5 days')]);
        $page = $this->page('news');
        $form = ['title' => 'News', 'slug' => 'news', 'lang' => 'it', 'html' => '<p>news v2</p>', 'unpublish_at' => self::local('+5 days')];
        $this->post('/admin/pages/' . $page['id'], $form + ['status' => 'published']);
        $this->assertSame($page['unpublish_at'], $this->page('news')['unpublish_at'], 'unchanged');
        $this->post('/admin/pages/' . $page['id'], $form + ['status' => 'draft']);
        $this->assertSame('draft', $this->page('news')['status']);
        $this->assertNull($this->page('news')['unpublish_at'], 'nothing left to withdraw');
    }

    public function testAuthorOfTheScheduleMustStillBeAbleToPublish(): void
    {
        $this->loginAs($this->editorId);
        $this->newPage('lancio', ['publish_at' => self::local('+1 day')]);
        $this->logout();
        $this->app->db()->run("UPDATE {users} SET status = 'disabled' WHERE id = ?", [$this->editorId]);
        $this->timePasses();
        $this->assertSame(404, $this->get('/lancio')->status());
        $this->assertSame('draft', $this->page('lancio')['status']);
        $this->assertNull($this->page('lancio')['publish_at'], 'cancelled, not retried forever');
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'page.schedule_cancelled'"));
    }

    public function testProposalAppliedAtTheChosenTime(): void
    {
        $this->loginAs($this->editorId);
        $this->newPage('home', ['status' => 'published']);
        $id = (int)$this->page('home')['id'];
        $rid = $this->app->pages()->propose($id, ['title' => 'Home', 'html' => '<p>home v2</p>'], $this->editorId, 'ai');

        $r = $this->post("/admin/pages/$id/revisions/$rid/schedule", ['apply_at' => self::local('-5 minutes')]);
        $this->assertSame(303, $r->status());
        $this->assertNull($this->app->pages()->revision($id, $rid)['apply_at'], 'a past time is refused');
        $this->post("/admin/pages/$id/revisions/$rid/schedule", ['apply_at' => self::local('+1 day 09:00')]);
        $this->assertNotNull($this->app->pages()->revision($id, $rid)['apply_at']);
        $this->assertStringContainsString('si applica il', $this->get("/admin/pages/$id/revisions")->body());

        $this->logout();
        $this->assertStringContainsString('home v1', $this->get('/')->body());
        $this->timePasses();
        $this->assertStringContainsString('home v2', $this->get('/')->body());
        $this->assertSame(0, $this->app->pages()->countPending($id));
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'page.proposal_scheduled_apply'"));

        // Cancel: an empty date.
        $rid = $this->app->pages()->propose($id, ['title' => 'Home', 'html' => '<p>home v3</p>'], $this->editorId, 'ai');
        $this->loginAs($this->editorId);
        $this->post("/admin/pages/$id/revisions/$rid/schedule", ['apply_at' => self::local('+1 day')]);
        $this->post("/admin/pages/$id/revisions/$rid/schedule", ['apply_at' => '']);
        $this->assertNull($this->app->pages()->revision($id, $rid)['apply_at']);
    }

    public function testViewerCannotSchedule(): void
    {
        $this->loginAs($this->createUser(Roles::VIEWER, 'viewer'));
        $this->assertSame(403, $this->newPage('nope', ['publish_at' => self::local('+1 day')])->status());
    }

    public function testRunsOnlyWhenSomethingIsDue(): void
    {
        $this->loginAs($this->editorId);
        $this->newPage('soon', ['publish_at' => self::local('+20 minutes')]);
        $this->newPage('later', ['publish_at' => self::local('+3 days')]);
        $next = (int)file_get_contents($this->app->storageDir() . '/cache/schedule-next');
        $this->assertSame(SiteTime::timestamp($this->page('soon')['publish_at']), $next, 'the next due moment is known without a query');
        $this->assertSame(['applied' => 0, 'published' => 0, 'unpublished' => 0, 'cancelled' => 0], $this->app->scheduler()->run());
    }

    // ---- MCP -----------------------------------------------------------------

    /**
     * @param list<string> $scopes
     */
    private function token(array $scopes): string
    {
        return $this->app->tokens()->create($this->editorId, 'test', $scopes, null)['token'];
    }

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

    public function testMcpSchedulesAndScheduledDraftsOnlyTakeProposals(): void
    {
        $publisher = $this->token(['pages:read', 'pages:write', 'pages:publish']);
        $writer = $this->token(['pages:read', 'pages:write']);
        $info = $this->call($publisher, 'site_info')['data'];
        $this->assertSame('Europe/Rome', $info['timezone']);

        $id = $this->call($publisher, 'create_page', ['title' => 'Saldi', 'html' => '<p>saldi v1</p>'])['data']['id'];
        $this->assertTrue($this->call($writer, 'schedule_page', ['id' => $id, 'publish_at' => self::local('+1 day')])['error'], 'needs pages:publish');
        $bad = $this->call($publisher, 'schedule_page', ['id' => $id, 'publish_at' => 'lunedì']);
        $this->assertTrue($bad['error']);
        $this->assertStringContainsString('Ora sul sito', $bad['text']);

        $s = $this->call($publisher, 'schedule_page', ['id' => $id, 'publish_at' => self::local('+1 day 09:00')]);
        $this->assertFalse($s['error'], $s['text']);
        $this->assertStringContainsString('andrà online il', $s['data']['message']);
        $this->assertStringEndsWith(':00', (string)$s['data']['publish_at']);
        $this->assertNotNull($this->call($publisher, 'list_pages')['data']['items'][0]['publish_at']);

        // Scheduled: a direct edit would go online unapproved, so it becomes a proposal.
        $u = $this->call($writer, 'update_page', ['id' => $id, 'html' => '<p>saldi v2</p>']);
        $this->assertFalse($u['data']['applied'], $u['text']);
        $this->assertStringContainsString('programmata', $u['data']['message']);
        $this->assertSame('<p>saldi v1</p>', $this->app->pages()->find($id)['html']);

        $rid = $u['data']['revision_id'];
        $p = $this->call($publisher, 'schedule_proposal', ['id' => $id, 'revision_id' => $rid, 'apply_at' => self::local('+1 day 08:00')]);
        $this->assertFalse($p['error'], $p['text']);
        $this->assertNotNull($this->call($publisher, 'get_page', ['id' => $id])['data']['pending_proposals'][0]['apply_at']);
        $this->assertTrue($this->call($publisher, 'schedule_proposal', ['id' => $id, 'revision_id' => 999, 'apply_at' => self::local('+1 day')])['error']);

        $this->timePasses();
        $this->assertStringContainsString('saldi v2', $this->get('/saldi')->body(), 'proposal applied, then page published');

        // Publishing now drops a pending date; unschedule with "".
        $id2 = $this->call($publisher, 'create_page', ['title' => 'Due', 'html' => '<p>2</p>'])['data']['id'];
        $this->call($publisher, 'schedule_page', ['id' => $id2, 'publish_at' => self::local('+2 days')]);
        $this->call($publisher, 'schedule_page', ['id' => $id2, 'publish_at' => '']);
        $this->assertNull($this->app->pages()->find($id2)['publish_at']);
        $this->call($publisher, 'schedule_page', ['id' => $id2, 'publish_at' => self::local('+2 days')]);
        $this->call($publisher, 'publish_page', ['id' => $id2]);
        $this->assertNull($this->app->pages()->find($id2)['publish_at']);
        $this->assertTrue($this->call($publisher, 'schedule_page', ['id' => $id2, 'publish_at' => self::local('+3 days')])['error'], 'already online');
        $this->assertFalse($this->call($publisher, 'schedule_page', ['id' => $id2, 'unpublish_at' => self::local('+3 days')])['error']);
    }

    public function testSnippetUsedByAScheduledPageTakesProposals(): void
    {
        $t = $this->token(['pages:read', 'pages:write', 'pages:publish', 'snippets:read', 'snippets:write']);
        $this->call($t, 'create_snippet', ['name' => 'Banner', 'key' => 'banner', 'html' => '<div>b1</div>']);
        $id = $this->call($t, 'create_page', ['title' => 'Evento', 'html' => '<!--snippet:banner-->'])['data']['id'];
        $this->assertTrue($this->call($t, 'update_snippet', ['key' => 'banner', 'id' => 1, 'html' => '<div>b2</div>'])['data']['applied'], 'draft only: direct');
        $this->call($t, 'schedule_page', ['id' => $id, 'publish_at' => self::local('+1 day')]);
        $this->assertFalse($this->call($t, 'update_snippet', ['key' => 'banner', 'id' => 1, 'html' => '<div>b3</div>'])['data']['applied'], 'scheduled: proposal');
    }

    public function testRevokedTokenOrRemovedPermissionCancelsWhatItScheduled(): void
    {
        $created = $this->app->tokens()->create($this->editorId, 'test', ['pages:read', 'pages:write', 'pages:publish'], null);
        $id = $this->call($created['token'], 'create_page', ['title' => 'Bomba', 'html' => '<p>x</p>'])['data']['id'];
        $this->assertFalse($this->call($created['token'], 'schedule_page', ['id' => $id, 'publish_at' => self::local('+1 day')])['error']);
        $this->assertSame($created['id'], (int)$this->app->pages()->find($id)['schedule_token_id']);
        $this->app->tokens()->revoke($created['id']);
        $this->timePasses();
        $this->assertSame(404, $this->get('/bomba')->status(), 'revoking the token defuses it');
        $this->assertStringContainsString('token_cannot_publish', (string)$this->app->db()->value("SELECT details FROM {audit_log} WHERE action = 'page.schedule_cancelled'"));

        $other = $this->app->tokens()->create($this->editorId, 'test2', ['pages:read', 'pages:write', 'pages:publish'], null);
        $this->call($other['token'], 'schedule_page', ['id' => $id, 'publish_at' => self::local('+1 day')]);
        $this->app->db()->run("UPDATE {api_tokens} SET scopes = 'pages:read pages:write' WHERE id = ?", [$other['id']]);
        $this->timePasses();
        $this->assertSame('draft', $this->app->pages()->find($id)['status'], 'removing pages:publish counts at once');
    }

    public function testScheduledProposalIsDroppedIfThePageChangedMeanwhile(): void
    {
        $this->loginAs($this->editorId);
        $this->newPage('home', ['status' => 'published']);
        $id = (int)$this->page('home')['id'];
        $rid = $this->app->pages()->propose($id, ['title' => 'Nuovo titolo', 'html' => '<p>home v1</p>'], $this->editorId, 'ai');
        $this->post("/admin/pages/$id/revisions/$rid/schedule", ['apply_at' => self::local('+1 day')]);
        $this->post('/admin/pages/' . $id, ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'lang' => 'it', 'html' => '<p>corretto a mano</p>']);
        $this->logout();
        $this->timePasses();
        $this->assertStringContainsString('corretto a mano', $this->get('/')->body(), 'the later fix is not undone');
        $this->assertSame(1, $this->app->pages()->countPending($id), 'the proposal stays, unscheduled, for a person to look at');
        $this->assertStringContainsString('page_changed', (string)$this->app->db()->value("SELECT details FROM {audit_log} WHERE action = 'page.schedule_cancelled'"));
    }

    public function testSnippetCalledByAPendingProposalChangesButTheApprovalNotices(): void
    {
        $t = $this->token(['pages:read', 'pages:write', 'snippets:read', 'snippets:write']);
        $this->loginAs($this->editorId);
        $this->newPage('home', ['status' => 'published']);
        $this->logout();
        $this->call($t, 'create_snippet', ['name' => 'Firma', 'key' => 'firma', 'html' => '<p>firma</p>']);
        $home = (int)$this->page('home')['id'];
        $this->call($t, 'update_page', ['id' => $home, 'html' => '<!--snippet:firma-->']);
        $rid = (int)$this->app->db()->value('SELECT id FROM {page_revisions} WHERE page_id = ? AND pending = 1', [$home]);
        $this->app->db()->run('UPDATE {page_revisions} SET created_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 60), $rid]);

        // Who approves opens the page with the apply button: the form carries the fragments as they are now.
        $this->loginAs($this->editorId);
        $list = $this->get('/admin/pages/' . $home . '/revisions')->body();
        $this->assertSame(1, preg_match('/name="snippets_seen" value="([0-9a-f]{64})"/', $list, $m));
        $seen = $m[1];

        // A fragment called only by a proposal still waiting is not online: the assistant changes it at once (0.44.0).
        $u = $this->call($t, 'update_snippet', ['key' => 'firma', 'html' => '<p>firma nuova</p>']);
        $this->assertTrue($u['data']['applied'], 'building a site, the new footer can change and be seen in the preview');
        $this->assertStringContainsString('firma nuova', $this->get('/admin/preview/' . $home . '/revisions/' . $rid . '/pagina')->body());

        // ...but the approval opened before that change is refused, and says why.
        $r = $this->post('/admin/pages/' . $home . '/revisions/' . $rid . '/restore', ['snippets_seen' => $seen]);
        $this->assertRedirectTo('/admin/pages/' . $home . '/revisions/' . $rid . '/diff', $r);
        $this->assertSame(1, (int)$this->app->db()->value('SELECT pending FROM {page_revisions} WHERE id = ?', [$rid]), 'not applied');
        $diff = $this->get('/admin/pages/' . $home . '/revisions/' . $rid . '/diff')->body();
        $this->assertStringContainsString('Cambiati dopo questa proposta: Firma', $diff);
        $this->assertSame(1, preg_match('/name="snippets_seen" value="([0-9a-f]{64})"/', $diff, $m2));
        $this->assertNotSame($seen, $m2[1]);
        $this->assertContains('page.proposal_snippets_changed', array_column($this->app->audit()->recent(10), 'action'));
        $this->assertRedirectTo('/admin/pages/' . $home . '/revisions/' . $rid . '/diff', $this->post('/admin/pages/' . $home . '/revisions/' . $rid . '/restore', []), 'no value = not seen: refused too');
        // With what the page shows now, it goes online.
        $this->assertRedirectTo('/admin/pages/' . $home . '/edit', $this->post('/admin/pages/' . $home . '/revisions/' . $rid . '/restore', ['snippets_seen' => $m2[1]]));
        $this->assertSame(0, (int)$this->app->db()->value('SELECT pending FROM {page_revisions} WHERE id = ?', [$rid]));
    }

    public function testSnippetCalledByAScheduledProposalTakesProposals(): void
    {
        $t = $this->token(['pages:read', 'pages:write', 'snippets:read', 'snippets:write']);
        $this->loginAs($this->editorId);
        $this->newPage('home', ['status' => 'published']);
        $this->logout();
        $this->call($t, 'create_snippet', ['name' => 'Firma', 'key' => 'firma', 'html' => '<p>firma</p>']);
        $home = (int)$this->page('home')['id'];
        $this->call($t, 'update_page', ['id' => $home, 'html' => '<!--snippet:firma-->']);
        $rid = (int)$this->app->db()->value('SELECT id FROM {page_revisions} WHERE page_id = ? AND pending = 1', [$home]);
        $this->app->db()->run('UPDATE {page_revisions} SET apply_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() + 86400), $rid]);
        $u = $this->call($t, 'update_snippet', ['key' => 'firma', 'html' => '<script>x</script>']);
        $this->assertFalse($u['data']['applied'], 'approved with a date: nobody looks again, so it cannot change behind it');
    }

    public function testAssistantCannotFillAKeyThatPagesOnlineCall(): void
    {
        $t = $this->token(['pages:read', 'pages:write', 'snippets:read', 'snippets:write']);
        $this->loginAs($this->editorId);
        $this->newPage('home', ['status' => 'published', 'html' => '<!--snippet:promo-->']);
        $this->logout();
        // The page calls a fragment that does not exist (deleted): whatever takes the key would be online at once.
        $c = $this->call($t, 'create_snippet', ['name' => 'Promo', 'key' => 'promo', 'html' => '<p>NON APPROVATO</p>']);
        $this->assertTrue($c['error'], 'no new fragment on a key pages online call');
        $this->assertStringContainsString('/home', $c['text']);
        $this->assertNull($this->app->snippets()->findByKey('promo'));
        $this->call($t, 'create_snippet', ['name' => 'Altro', 'key' => 'altro', 'html' => '<p>x</p>']);
        $rename = $this->call($t, 'update_snippet', ['id' => (int)$this->app->snippets()->findByKey('altro')['id'], 'key' => 'promo']);
        $this->assertTrue($rename['error'], 'nor by renaming one onto it');
        $this->assertStringNotContainsString('NON APPROVATO', $this->get('/home')->body());
    }

    public function testScheduledProposalIsCancelledIfAFragmentItCallsChanged(): void
    {
        $t = $this->token(['pages:read', 'pages:write', 'snippets:read', 'snippets:write']);
        $this->loginAs($this->editorId);
        $this->post('/admin/snippets', ['name' => 'Nota', 'key' => 'nota', 'html' => '<p>nota vista</p>', 'placement' => 'none', 'position' => 'top']);
        $this->newPage('home', ['status' => 'published']);
        $this->logout();
        $home = (int)$this->page('home')['id'];
        $rid = (int)$this->call($t, 'update_page', ['id' => $home, 'html' => '<!--snippet:nota-->'])['data']['revision_id'];
        $this->loginAs($this->editorId);
        preg_match('/name="snippets_seen" value="([^"]*)"/', $this->get('/admin/pages/' . $home . '/revisions')->body(), $m);
        $this->post('/admin/pages/' . $home . '/revisions/' . $rid . '/schedule', ['apply_at' => self::local('+1 day'), 'snippets_seen' => $m[1]]);
        $this->assertNotNull($this->app->pages()->revision($home, $rid)['apply_at']);
        // The fragment changes after the approval (here from the panel; an assistant could not: it is protected).
        $sid = (int)$this->app->snippets()->findByKey('nota')['id'];
        $this->app->snippets()->update($sid, ['name' => 'Nota', 'snippet_key' => 'nota', 'html' => '<p>nota cambiata</p>', 'css' => '', 'js' => ''], null);
        $this->logout();
        $this->timePasses();
        $this->get('/home');
        $this->assertSame(1, (int)$this->app->db()->value('SELECT pending FROM {page_revisions} WHERE id = ?', [$rid]), 'not applied');
        $this->assertStringNotContainsString('nota cambiata', $this->get('/home')->body());
        $this->assertContains('page.schedule_cancelled', array_column($this->app->audit()->recent(20), 'action'));
    }

    public function testTheMaintenancePageCountsAsOnline(): void
    {
        $t = $this->token(['pages:read', 'pages:write', 'snippets:read', 'snippets:write']);
        $this->loginAs($this->editorId);
        $this->newPage('presto', ['html' => '<p>Torniamo presto</p><!--snippet:avviso-->']);
        $this->logout();
        $id = (int)$this->page('presto')['id'];
        $this->app->tools()->save('maintenance', false, ['page_id' => $id]);
        $u = $this->call($t, 'update_page', ['id' => $id, 'html' => '<p>altro</p>', 'js' => 'window.x=1']);
        $this->assertFalse($u['data']['applied'], 'visitors may see it: a proposal, even as a draft');
        $c = $this->call($t, 'create_snippet', ['name' => 'Avviso', 'key' => 'avviso', 'html' => '<p>x</p>']);
        $this->assertTrue($c['error'], 'the fragments it calls are protected too');
    }

    public function testPublishingIsRefusedWhenAFragmentChangedWhileEditing(): void
    {
        $t = $this->token(['pages:read', 'pages:write', 'snippets:read', 'snippets:write']);
        $this->call($t, 'create_snippet', ['name' => 'Firma', 'key' => 'firma', 'html' => '<p>firma ok</p>']);
        $id = (int)$this->call($t, 'create_page', ['title' => 'Chi siamo', 'slug' => 'chi-siamo', 'html' => '<!--snippet:firma-->'])['data']['id'];
        $this->loginAs($this->editorId);
        preg_match('/name="opened_at" value="([^"]+)"/', $this->get('/admin/pages/' . $id . '/edit')->body(), $m);
        $this->assertNotEmpty($m[1] ?? '');
        $this->logout();
        $this->app->db()->run('UPDATE {snippets} SET updated_at = ? WHERE snippet_key = ?', [gmdate('Y-m-d H:i:s', time() + 2), 'firma']);
        $this->call($t, 'update_snippet', ['key' => 'firma', 'html' => '<p>FIRMA CAMBIATA</p>']);
        $this->app->db()->run('UPDATE {snippets} SET updated_at = ? WHERE snippet_key = ?', [gmdate('Y-m-d H:i:s', time() + 2), 'firma']);
        $this->loginAs($this->editorId);
        $r = $this->post('/admin/pages/' . $id, ['title' => 'Chi siamo', 'slug' => 'chi-siamo', 'status' => 'published', 'lang' => 'it', 'html' => '<!--snippet:firma-->', 'opened_at' => $m[1]]);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('è cambiato il frammento Firma', $r->body());
        $this->assertSame('draft', $this->page('chi-siamo')['status'], 'not published');
        preg_match('/name="opened_at" value="([^"]+)"/', $r->body(), $m2);
        $this->assertGreaterThanOrEqual($m[1], $m2[1], 'the form comes back with a new time');
    }

    public function testImplausibleMarkerDoesNotStopTheScheduler(): void
    {
        $this->loginAs($this->editorId);
        $this->newPage('presto', ['publish_at' => self::local('+1 day')]);
        $this->logout();
        $this->timePasses();
        file_put_contents($this->app->storageDir() . '/cache/schedule-next', '99999999999999999999');
        $this->assertSame(200, $this->get('/presto')->status());
    }
}
