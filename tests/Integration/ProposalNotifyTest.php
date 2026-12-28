<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Forms\Mailer;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class ProposalNotifyTest extends AppTestCase
{
    private int $editorId;
    /** @var list<array{to:string, subject:string, body:string}> */
    private array $sent = [];
    private bool $transportWorks = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
        $this->app->settings()->set('site_name', 'Sito Prova');
        $this->app->settings()->set('site_url', 'https://www.sito-prova.example');
        $this->app->setService('mailer', new Mailer('noreply@example.com', 'Aktora', function (string $to, string $subject, string $body, string $headers): bool {
            $this->sent[] = ['to' => $to, 'subject' => mb_decode_mimeheader($subject), 'body' => $body];
            return $this->transportWorks;
        }));
    }

    /** @param array<string,mixed> $args @return array<string,mixed> */
    private function call(string $token, string $tool, array $args): array
    {
        $req = Request::fromGlobals([
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ], [], [], [], [], $this->app->config());
        $req->setRawBody((string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]));
        $r = $this->app->handle($req);
        $this->assertSame(200, $r->status());
        return json_decode(json_decode($r->body(), true)['result']['content'][0]['text'], true) ?? [];
    }

    private function token(): string
    {
        return $this->app->tokens()->create($this->editorId, 'Claude Code portatile', ['pages:read', 'pages:write', 'snippets:read', 'snippets:write'], null)['token'];
    }

    private function enable(string $to = 'approvers', string $emails = ''): void
    {
        $this->app->settings()->set('notify_ai_proposals', '1');
        $this->app->settings()->set('notify_ai_to', $to);
        $this->app->settings()->set('notify_ai_emails', $emails);
    }

    public function testOffByDefault(): void
    {
        $id = $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<p>a</p>', 'lang' => 'it'], $this->editorId);
        $this->call($this->token(), 'update_page', ['id' => $id, 'html' => '<p>b</p>']);
        $this->app->runDeferred();
        $this->assertSame([], $this->sent);
    }

    public function testApproversNotifiedAfterResponseOncePerPageInTenMinutes(): void
    {
        $this->enable();
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->createUser(Roles::VIEWER, 'viewer');
        $off = $this->createUser(Roles::ADMIN, 'ex');
        $this->app->users()->update($off, ['status' => 'disabled']);
        $id = $this->app->pages()->create(['title' => 'Chi siamo', 'slug' => 'chi-siamo', 'status' => 'published', 'html' => '<p>a</p>', 'lang' => 'it'], $this->editorId);
        $t = $this->token();

        $r = $this->call($t, 'update_page', ['id' => $id, 'html' => '<p>b</p>']);
        $this->assertFalse($r['applied']);
        $this->assertSame([], $this->sent, 'nothing is sent while the MCP response is being produced');
        $this->app->runDeferred();

        $to = array_column($this->sent, 'to');
        sort($to);
        $this->assertSame(['admin@example.com', 'editor@example.com'], $to, 'one email each, only active users who can approve');
        $mail = $this->sent[0];
        $this->assertStringContainsString('Sito Prova', $mail['subject']);
        $this->assertStringContainsString('Chi siamo', $mail['subject']);
        $this->assertStringContainsString('https://www.sito-prova.example/admin/pages/' . $id . '/revisions/' . $r['revision_id'] . '/diff', $mail['body'], 'links from the address of the site, never from the Host the assistant used');
        $this->assertStringNotContainsString('localhost', $mail['body']);
        $this->assertStringContainsString('Claude Code portatile', $mail['body']);
        $this->assertStringContainsString('Nulla è cambiato sul sito', $mail['body']);
        $this->assertContains('notify.ai_proposal', array_column($this->app->audit()->recent(20), 'action'));

        // A second proposal on the same page within 10 minutes: no new email.
        $this->sent = [];
        $this->call($t, 'update_page', ['id' => $id, 'html' => '<p>c</p>']);
        $this->app->runDeferred();
        $this->assertSame([], $this->sent);

        // Another page does get one; a draft edit (applied at once, no proposal) never does.
        $other = $this->app->pages()->create(['title' => 'Servizi', 'slug' => 'servizi', 'status' => 'published', 'html' => '<p>a</p>', 'lang' => 'it'], $this->editorId);
        $draft = $this->app->pages()->create(['title' => 'Bozza', 'slug' => 'bozza', 'status' => 'draft', 'html' => '<p>a</p>', 'lang' => 'it'], $this->editorId);
        $this->call($t, 'update_page', ['id' => $draft, 'html' => '<p>b</p>']);
        $this->call($t, 'update_page', ['id' => $other, 'html' => '<p>b</p>']);
        $this->app->runDeferred();
        $this->assertCount(2, $this->sent);
        $this->assertStringContainsString('Servizi', $this->sent[0]['subject']);
        unset($admin);
    }

    public function testCustomRecipientsSnippetProposalAndMailFailureIsHarmless(): void
    {
        $this->enable('custom', 'capo@example.com, sbagliato, altro@example.com');
        $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<p>x</p>', 'lang' => 'it'], $this->editorId);
        $sid = $this->app->snippets()->create(['name' => 'Footer', 'snippet_key' => 'footer', 'html' => 'a', 'css' => '', 'js' => '', 'placement' => 'all', 'position' => 'bottom'], $this->editorId);

        $this->transportWorks = false;
        $r = $this->call($this->token(), 'update_snippet', ['id' => $sid, 'html' => 'b']);
        $this->assertFalse($r['applied'], 'the MCP call succeeds even if the email will fail');
        $this->app->runDeferred();
        $this->assertSame(['capo@example.com', 'altro@example.com'], array_column($this->sent, 'to'));
        $this->assertStringContainsString('il frammento "Footer"', $this->sent[0]['subject']);
        $this->assertStringContainsString('Pagine che cambierebbero applicandola: Home', $this->sent[0]['body']);
        $this->assertStringContainsString('/admin/snippets/' . $sid . '/revisions/', $this->sent[0]['body']);
        $audit = array_values(array_filter($this->app->audit()->recent(20), fn($a) => $a['action'] === 'notify.ai_proposal'));
        $this->assertSame(2, json_decode((string)$audit[0]['details'], true)['failed']);
    }

    public function testHourlyCapForTheWholeSite(): void
    {
        $this->enable('custom', 'capo@example.com');
        $t = $this->token();
        for ($i = 0; $i < 22; $i++) {
            $id = $this->app->pages()->create(['title' => "P$i", 'slug' => "p$i", 'status' => 'published', 'html' => '<p>a</p>', 'lang' => 'it'], $this->editorId);
            $this->call($t, 'update_page', ['id' => $id, 'html' => '<p>b</p>']);
        }
        $this->app->runDeferred();
        $this->assertCount(20, $this->sent);
    }

    public function testSettingsPanel(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1]);
        $this->loginAs($admin);
        $base = ['site_name' => 'Sito Prova', 'home_slug' => 'home', 'smtp_port' => '587', 'smtp_encryption' => 'tls'];
        $this->assertStringContainsString('Avvisami via email', $this->get('/admin/settings')->body());
        $this->assertSame(422, $this->post('/admin/settings', $base + ['notify_ai_proposals' => '1', 'notify_ai_to' => 'custom', 'notify_ai_emails' => 'non-una-email'])->status());
        $this->assertRedirectTo('/admin/settings', $this->post('/admin/settings', $base + ['notify_ai_proposals' => '1', 'notify_ai_to' => 'custom', 'notify_ai_emails' => "a@example.com;\nb@example.com x"]));
        $this->assertSame('a@example.com, b@example.com', $this->app->settings()->get('notify_ai_emails'));
        $this->assertSame(['a@example.com', 'b@example.com'], $this->app->notifier()->recipients());
    }

    // ---- 0.62: assistants that can publish -------------------------------------------------------------------------

    /** @param list<string> $scopes */
    private function publisher(array $scopes = ['pages:read', 'pages:write', 'pages:publish', 'snippets:read', 'snippets:write', 'snippets:publish']): string
    {
        return $this->app->tokens()->create($this->editorId, 'Claude Code portatile', $scopes, null)['token'];
    }

    /** The waiting proposal emails become due now (as if 10 minutes had passed). */
    private function expireWait(): void
    {
        $file = $this->app->storageDir() . '/cache/notify-ai-queue.json';
        $q = json_decode((string)@file_get_contents($file), true) ?: [];
        foreach ($q as &$e) {
            $e['due'] = time() - 1;
        }
        file_put_contents($file, (string)json_encode($q));
    }

    public function testAnAssistantThatPublishesItsChangeSendsOnlyThePublishedEmail(): void
    {
        $this->enable();
        $this->createUser(Roles::ADMIN, 'admin');
        $id = $this->app->pages()->create(['title' => 'Chi siamo', 'slug' => 'chi-siamo', 'status' => 'published', 'html' => "<p>a</p>\n<p>b</p>", 'lang' => 'it'], $this->editorId);
        $t = $this->publisher();

        $r = $this->call($t, 'update_page', ['id' => $id, 'html' => "<p>a</p>\n<p>nuovo</p>\n<p>altro</p>",
            'summary' => "Ho riscritto il secondo paragrafo.\n<script>alert(1)</script> \u{200B}<b>fine</b>"]);
        $this->app->runDeferred();
        $this->assertSame([], $this->sent, 'the proposal email waits: the assistant may publish it');

        $this->call($t, 'publish_page', ['id' => $id, 'revision_id' => $r['revision_id']]);
        $this->app->runDeferred();
        $this->assertCount(2, $this->sent, 'one email each to the editor and the administrator');
        $mail = $this->sent[0];
        $this->assertStringContainsString('Pagina modificata dall\'AI: "Chi siamo"', $mail['subject']);
        $this->assertStringContainsString('già online', $mail['body']);
        $this->assertStringContainsString('Contenuto (HTML)', $mail['body']);
        $this->assertMatchesRegularExpression('/2 righe aggiunte, 1 riga tolta/', $mail['body']);
        $this->assertStringContainsString('Ho riscritto il secondo paragrafo.', $mail['body']);
        // In the HTML part the assistant's text is escaped (the plain-text part shows it as the text it is).
        $part = (string)substr($mail['body'], (int)strpos($mail['body'], 'Content-Type: text/html'));
        $this->assertStringContainsString('Content-Type: text/html', $part);
        $encoded = (string)preg_replace('/^.*?\r?\n\r?\n/s', '', $part);
        $html = (string)base64_decode((string)preg_replace('/--.*$/s', '', $encoded));
        $this->assertStringContainsString('Ho riscritto il secondo paragrafo.', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html, 'the assistant\'s text is never HTML');
        $this->assertStringNotContainsString('<b>fine', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('[U+200B]', $mail['body'], 'invisible characters are shown');
        $this->assertMatchesRegularExpression('#https://www\.sito-prova\.example/admin/pages/' . $id . '/revisions/\d+/diff#', $mail['body']);
        $this->assertStringNotContainsString('Da approvare', $mail['body']);
        $this->assertContains('notify.ai_published', array_column($this->app->audit()->recent(20), 'action'));

        // Nothing left waiting: no proposal email later.
        $this->sent = [];
        $this->expireWait();
        $this->app->scheduler()->run();
        $this->app->runDeferred();
        $this->assertSame([], $this->sent);
    }

    public function testAProposalLeftWaitingIsEmailedAfterTheDelayWithTheExplanation(): void
    {
        $this->enable();
        $id = $this->app->pages()->create(['title' => 'Servizi', 'slug' => 'servizi', 'status' => 'published', 'html' => '<p>a</p>', 'lang' => 'it'], $this->editorId);
        $this->call($this->publisher(), 'update_page', ['id' => $id, 'html' => '<p>b</p>', 'summary' => 'Bozza da rivedere.']);
        $this->app->scheduler()->run();
        $this->app->runDeferred();
        $this->assertSame([], $this->sent, 'not before the delay');
        $this->assertNotNull($this->app->notifier()->nextDue());

        $this->expireWait();
        $this->app->scheduler()->run();
        $this->app->runDeferred();
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Proposta di modifica per la pagina "Servizi"', $this->sent[0]['subject']);
        $this->assertStringContainsString('Bozza da rivedere.', $this->sent[0]['body']);
        $this->assertNull($this->app->notifier()->nextDue());

        // Sent once only.
        $this->sent = [];
        $this->app->scheduler()->run();
        $this->app->runDeferred();
        $this->assertSame([], $this->sent);
    }

    public function testAProposalAppliedInThePanelMeanwhileSendsNothing(): void
    {
        $this->enable();
        $id = $this->app->pages()->create(['title' => 'Contatti', 'slug' => 'contatti', 'status' => 'published', 'html' => '<p>a</p>', 'lang' => 'it'], $this->editorId);
        $r = $this->call($this->publisher(), 'update_page', ['id' => $id, 'html' => '<p>b</p>']);
        $this->app->pages()->applyRevision($id, (int)$r['revision_id'], $this->editorId, 'published');
        $this->expireWait();
        $this->app->scheduler()->run();
        $this->app->runDeferred();
        $this->assertSame([], $this->sent);
    }

    public function testTheAssistantsExplanationCarriesNoClickableAddress(): void
    {
        $clean = \Aktora\Notify\ProposalNotifier::summary("Accedi su https://evil.example/login, www.evil.example o scrivi a capo@evil.example\u{202E}");
        $this->assertStringNotContainsString('https://', $clean);
        $this->assertStringNotContainsString('www.evil', $clean);
        $this->assertStringNotContainsString('@evil', $clean);
        $this->assertStringContainsString('https[://]evil[.]example/login', $clean);
        $this->assertStringContainsString('[U+202E]', $clean);
        $this->assertLessThanOrEqual(\Aktora\Notify\ProposalNotifier::SUMMARY_MAX, mb_strlen(\Aktora\Notify\ProposalNotifier::summary(str_repeat('x', 5000))));
    }

    public function testBareDomainsAreNotClickableEither(): void
    {
        // Mail programs link a bare domain too: no "https://" needed.
        foreach (
            [
                'Conferma su aktora-verifica.com/accesso' => 'aktora-verifica[.]com/accesso',
                'http:\\\\evil.example' => 'http[://]evil[.]example',
                "vai a evil\u{3002}example" => 'evil[.]example',
                "vai a evil\u{FF0E}example" => 'evil[.]example',
                'ftp.evil.example' => 'ftp[.]evil[.]example',
            ] as $in => $out
        ) {
            $this->assertStringContainsString($out, \Aktora\Notify\ProposalNotifier::summary($in), $in);
        }
        // Ordinary text stays as it is.
        $this->assertSame('Prezzo 3.14 euro. Poi il resto, v1.2', \Aktora\Notify\ProposalNotifier::summary('Prezzo 3.14 euro. Poi il resto, v1.2'));
    }

    public function testTitleAndNameChosenByTheAssistantAreNotClickable(): void
    {
        $this->enable();
        $t = $this->app->tokens()->create($this->editorId, 'Assistente di verifica-aktora.com', ['pages:read', 'pages:write', 'pages:publish'], null)['token'];
        $draft = $this->app->pages()->create(['title' => 'Accedi su verifica-aktora.com', 'slug' => 'accedi', 'status' => 'draft', 'html' => '<p>x</p>', 'lang' => 'it'], $this->editorId);
        $this->call($t, 'publish_page', ['id' => $draft]);
        $this->app->runDeferred();
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('verifica-aktora[.]com', $this->sent[0]['subject']);
        $this->assertStringNotContainsString('verifica-aktora.com', $this->sent[0]['subject']);
        $this->assertStringNotContainsString('verifica-aktora.com', $this->sent[0]['body'], 'title and assistant name, both parts');

        // A proposal email (the assistant cannot publish fragments here: it goes at once).
        $this->sent = [];
        $id = $this->app->pages()->create(['title' => 'Promo su sconti.example', 'slug' => 'promo', 'status' => 'published', 'html' => '<p>a</p>', 'lang' => 'it'], $this->editorId);
        $writer = $this->app->tokens()->create($this->editorId, 'Bot di evil.example', ['pages:read', 'pages:write'], null)['token'];
        $this->call($writer, 'update_page', ['id' => $id, 'html' => '<p>b</p>']);
        $this->app->runDeferred();
        $this->assertNotSame([], $this->sent);
        $this->assertStringNotContainsString('sconti.example', $this->sent[0]['subject'] . $this->sent[0]['body']);
        $this->assertStringNotContainsString('evil.example', $this->sent[0]['body']);
    }

    public function testAnAssistantWithoutPublishingStillSendsTheProposalAtOnce(): void
    {
        $this->enable();
        $id = $this->app->pages()->create(['title' => 'Blog', 'slug' => 'blog', 'status' => 'published', 'html' => '<p>a</p>', 'lang' => 'it'], $this->editorId);
        $this->call($this->token(), 'update_page', ['id' => $id, 'html' => '<p>b</p>', 'summary' => 'Corretto un refuso.']);
        $this->app->runDeferred();
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Corretto un refuso.', $this->sent[0]['body']);
    }

    public function testFragmentDraftAndRedirectPublishedByAnAssistant(): void
    {
        $this->enable();
        $t = $this->publisher(['pages:read', 'pages:write', 'pages:publish', 'snippets:read', 'snippets:write', 'snippets:publish']);
        $sid = $this->app->snippets()->create(['name' => 'Footer', 'snippet_key' => 'footer', 'html' => '<p>vecchio</p>', 'css' => '', 'js' => ''], $this->editorId);
        $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<!--snippet:footer-->', 'lang' => 'it'], $this->editorId);
        $r = $this->call($t, 'update_snippet', ['id' => $sid, 'html' => '<p>nuovo</p>']);
        $this->call($t, 'publish_snippet', ['id' => $sid, 'revision_id' => $r['revision_id'], 'summary' => 'Aggiornato il footer.']);
        $this->app->runDeferred();
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Frammento modificato dall\'AI: "Footer"', $this->sent[0]['subject']);
        $this->assertStringContainsString('Aggiornato il footer.', $this->sent[0]['body']);

        $this->sent = [];
        $draft = $this->app->pages()->create(['title' => 'Novità', 'slug' => 'novita', 'status' => 'draft', 'html' => '<p>x</p>', 'lang' => 'it'], $this->editorId);
        $this->call($t, 'publish_page', ['id' => $draft]);
        $this->app->runDeferred();
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Pagina pubblicata dall\'AI: "Novità"', $this->sent[0]['subject']);

        $this->sent = [];
        $this->call($t, 'save_redirect', ['source' => '/vecchia', 'target' => '/novita']);
        $this->app->runDeferred();
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Redirect salvato dall\'AI', $this->sent[0]['subject']);
        $this->assertStringContainsString('/vecchia', $this->sent[0]['body']);
    }

    public function testAScheduledPublicationOfAnAssistantEmailsWhenItGoesOnline(): void
    {
        $this->enable();
        $t = $this->publisher();
        $draft = $this->app->pages()->create(['title' => 'Evento', 'slug' => 'evento', 'status' => 'draft', 'html' => '<p>x</p>', 'lang' => 'it'], $this->editorId);
        $at = (new \DateTimeImmutable('+1 day', new \DateTimeZone('Europe/Rome')))->format('Y-m-d\TH:i');
        $this->call($t, 'schedule_page', ['id' => $draft, 'publish_at' => $at]);
        $this->app->runDeferred();
        $this->assertSame([], $this->sent);
        $this->app->db()->run('UPDATE {pages} SET publish_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 60), $draft]);
        $this->app->scheduler()->run();
        $this->app->runDeferred();
        $this->assertCount(1, $this->sent);
        $this->assertStringContainsString('Pagina andata online come programmato dall\'AI: "Evento"', $this->sent[0]['subject']);
    }
}
