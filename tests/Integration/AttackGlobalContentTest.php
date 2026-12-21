<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\View;
use Aktora\Forms\FormFields;
use Aktora\Forms\Mailer;
use Aktora\Forms\Turnstile;
use Aktora\Pages\ActiveContent;
use Aktora\Pages\HtmlScan;
use Aktora\Pages\PageRenderer;
use Aktora\Security\PublicCsp;
use Aktora\Security\SecurityHeaders;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/**
 * Giro d'attacco globale 0.60 (contenuti): the check of active content for the roles without write_code read
 * against Chrome's HTML parser, public forms, the public and panel Content-Security-Policy.
 */
final class AttackGlobalContentTest extends AppTestCase
{
    private const H = 'onerror="alert(1)"';

    /**
     * HTML that HtmlScan read as harmless while Chrome built an event handler or a <script> from it (checked in
     * headless Chrome, DOM and execution): SVG/MathML parse style, title, textarea, iframe, xmp, noembed as markup.
     * @return array<string, array{0: string}>
     */
    public static function foreignContent(): array
    {
        return [
            'svg style' => ['<svg><style><img src=x ' . self::H . '></style></svg>'],
            'svg title' => ['<svg><title><img src=x ' . self::H . '></title></svg>'],
            'svg iframe' => ['<svg><iframe><img src=x ' . self::H . '></iframe></svg>'],
            'svg noembed' => ['<svg><noembed><img src=x ' . self::H . '></noembed></svg>'],
            'svg noframes' => ['<svg><noframes><img src=x ' . self::H . '></noframes></svg>'],
            'svg xmp' => ['<svg><xmp><img src=x ' . self::H . '></xmp></svg>'],
            'svg textarea' => ['<svg><textarea><img src=x ' . self::H . '></textarea></svg>'],
            'svg self-closing style' => ['<svg><style/><img src=x ' . self::H . '></style></svg>'],
            'svg style, attribute over the end tag' => ['<svg><style><img src=x alt="</style>" ' . self::H . '>'],
            'svg style holding a script' => ['<svg><style><script>alert(1)</script></style></svg>'],
            'math style' => ['<math><mtext><table><mglyph><style><img src=x ' . self::H . '></style></mglyph></table></mtext></math>'],
            'svg CDATA hiding a comment' => ['<svg><![CDATA[ > <!-- ]]><img src=x ' . self::H . '> -->'],
            'four nested noscript in svg' => ['<svg><noscript><noscript><noscript><noscript><img src=x ' . self::H . '></noscript></svg>'],
            'noscript, attribute over its end tag' => ['<svg><noscript><img src=x alt="</noscript>" ' . self::H . '>'],
        ];
    }

    /**
     * HTML left open at its end: the page or fragment that comes next is read as part of it.
     * @return array<string, array{0: string}>
     */
    public static function leftOpen(): array
    {
        return [
            'tag' => ['<p>x</p><img src=x '],
            'attribute value' => ['<p>x</p><img src=x alt="'],
            'single-quoted value' => ["<img alt='"],
            'tag name' => ['<p>x</p><im'],
            'end tag' => ['<p>x</p></p'],
            'end tag attribute' => ['<textarea></textarea x="'],
            'comment' => ['<p>x</p><!-- nota'],
            'bogus comment' => ['<p>x</p><!doctype'],
            'textarea' => ['<textarea>'],
            'style' => ['<style>p{color:red}'],
            'title' => ['<title>'],
            'script (from an author: refused anyway)' => ['<script>'],
        ];
    }

    /**
     * What authors write every day, also with SVG and MathML: never refused.
     * @return array<string, array{0: string}>
     */
    public static function normalHtml(): array
    {
        return [
            'text' => ['<h2>Titolo</h2><p>Testo con <strong>grassetto</strong>, <a href="/contatti">un link</a> e a &lt; b.</p>'],
            'text with a lone <' => ['<p>3 < 5 e 5 > 3</p>'],
            'table and list' => ['<table><tr><td>1</td></tr></table><ul><li>a</li></ul>'],
            'image and figure' => ['<figure><img src="/media/a.jpg" alt="A"><figcaption>Una foto</figcaption></figure>'],
            'svg icon' => ['<svg viewBox="0 0 24 24" aria-hidden="true"><title>Icona</title><desc>Una freccia</desc><path d="M5 12h14"/></svg>'],
            'svg with style' => ['<svg viewBox="0 0 10 10"><style>.a{fill:red}</style><circle class="a" r="4"/></svg>'],
            'svg style in CDATA' => ['<svg viewBox="0 0 10 10"><style><![CDATA[ .a{fill:red} ]]></style><circle class="a" r="4"/></svg>'],
            'svg CDATA text' => ['<svg><text><![CDATA[ciao]]></text></svg>'],
            'svg link' => ['<svg><a href="/pagina"><text>vai</text></a></svg>'],
            'math' => ['<math><mi>x</mi><mo>=</mo><mn>2</mn></math>'],
            'markers' => ['<!--snippet:menu--><p>x</p><!--form:contatti--><!-- elenco:blog 5 -->'],
            'comment' => ['<!-- nota per la redazione --><p>x</p>'],
            'noscript text' => ['<noscript><p>Attiva JavaScript</p></noscript>'],
            'textarea text' => ['<textarea>Scrivi qui</textarea>'],
            'iframe embed' => ['<iframe src="https://www.youtube-nocookie.com/embed/x" title="Video"></iframe>'],
            'full document' => ["<!DOCTYPE html>\n<html><head><title>Pagina</title><style>body{margin:0}</style></head><body><p>x</p></body></html>\n"],
            'empty' => [''],
            'only text' => ['Solo testo'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignContent')]
    public function testForeignContentCountsAsCode(string $html): void
    {
        $this->assertNotSame([], ActiveContent::items($html), 'Chrome builds a handler or a script from this');
        $this->assertNotSame([], ActiveContent::added('<p>prima</p>', '<p>prima</p>' . $html));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('leftOpen')]
    public function testHtmlLeftOpenCountsAsCode(string $html): void
    {
        $this->assertNotNull(HtmlScan::openAtEnd($html));
        $this->assertNotSame([], ActiveContent::added('', $html));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('normalHtml')]
    public function testNormalHtmlIsNeverRefused(string $html): void
    {
        $this->assertNull(HtmlScan::openAtEnd($html));
        $this->assertSame([], ActiveContent::items($html));
    }

    public function testMessagesNameWhatToFix(): void
    {
        $this->assertStringContainsString('aperto alla fine', ActiveContent::describe(ActiveContent::items('<img alt="')[0]));
        $this->assertStringContainsString('commento', ActiveContent::describe(ActiveContent::items('<!-- x')[0]));
        $this->assertStringContainsString('<textarea>', ActiveContent::describe(ActiveContent::items('<textarea>')[0]));
        $this->assertStringContainsString('<style>', ActiveContent::describe(ActiveContent::items('<svg><style><b>x</b></style></svg>')[0]));
        $this->assertStringContainsString('CDATA', ActiveContent::describe(ActiveContent::items('<svg><![CDATA[ a > b ]]></svg>')[0]));
    }

    /**
     * Each piece accepted on its own, the page built from them ran code in Chrome: a marker inside an attribute or
     * inside raw text, a fragment left open at its end. Markers are replaced only where they are real comments,
     * and a fragment left open is not inserted.
     * @return array<string, array{0: string, 1: string, 2: string}> page, fragment, what must not appear
     */
    public static function composition(): array
    {
        return [
            'marker in an attribute' => ['<img src=x alt="<!--snippet:s-->">', 'x" ' . self::H . ' y="', 'onerror="alert(1)" y='],
            'marker in style' => ['<style><!--snippet:s--><script>alert(1)</script></style>', '</style>', '<style></style>'],
            'marker in textarea' => ['<textarea><!--snippet:s--><img src=x ' . self::H . '></textarea>', '</textarea>', '<textarea></textarea>'],
            'fragment open in a tag' => ['<!--snippet:s-->' . self::H . '>', '<img src=x ', '<img src=x'],
            'fragment open in a comment' => ['<!--snippet:s--><p title="--><img src=x ' . self::H . '>">', '<!--', '<!--<p'],
            'fragment open in textarea' => ['<!--snippet:s--><p title="</textarea><img src=x ' . self::H . '>">', '<textarea>', '<textarea><p'],
            'fragment open in style' => ['<!--snippet:s--><p title="</style><script>alert(1)</script>">', '<style>', '<style><p'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('composition')]
    public function testPageAndFragmentsAreNotFusedIntoCode(string $page, string $fragment, string $fused): void
    {
        // The fragment open at its end is refused when an author saves it; the render must hold even for one
        // saved before (or by someone else).
        $html = (new PageRenderer())->render(['html' => $page, 'title' => 'T', 'lang' => 'it'], '', [], ['s' => ['html' => $fragment, 'css' => '', 'js' => '']]);
        $this->assertStringNotContainsString($fused, $html);
    }

    public function testMarkersThatAreRealCommentsStillWork(): void
    {
        $html = (new PageRenderer())->render(['html' => '<h1>T</h1><!--snippet:s--><p>fine</p>', 'title' => 'T', 'lang' => 'it'], '', [], ['s' => ['html' => '<div class="box"><a href="/x">link</a></div>', 'css' => '.box{}', 'js' => 'menu()']]);
        $this->assertStringContainsString('<h1>T</h1><div class="box"><a href="/x">link</a></div><p>fine</p>', $html);
        $this->assertStringContainsString('menu()', $html);
        $open = (new PageRenderer())->render(['html' => '<!--snippet:s--><p>x</p>', 'title' => 'T', 'lang' => 'it'], '', [], ['s' => ['html' => '<img alt="', 'css' => '', 'js' => 'menu()']]);
        $this->assertStringContainsString('non inserito', $open);
        $this->assertStringNotContainsString('menu()', $open, 'nor its code');
    }

    /** The same rules through the panel and the assistants, for pages and fragments. */
    public function testAuthorsThroughThePanelAndTheAssistant(): void
    {
        $author = $this->createUser(Roles::AUTHOR, 'anna');
        $this->loginAs($author);
        $svg = $this->post('/admin/pages', ['title' => 'Nuova', 'slug' => 'nuova', 'status' => 'draft', 'lang' => 'it', 'html' => '<p>x</p><svg><style><img src=x ' . self::H . '></style></svg>']);
        $this->assertSame(422, $svg->status());
        $this->assertStringContainsString('dentro &lt;style&gt;', $svg->body());
        $open = $this->post('/admin/snippets', ['name' => 'Pezzo', 'key' => 'pezzo', 'html' => '<img src=x ']);
        $this->assertSame(422, $open->status());
        $this->assertNull($this->app->snippets()->findByKey('pezzo'));
        $ok = $this->post('/admin/pages', ['title' => 'Icona', 'slug' => 'icona', 'status' => 'draft', 'lang' => 'it', 'html' => '<p>x</p><svg viewBox="0 0 10 10"><title>Icona</title><circle r="4"/></svg>']);
        $this->assertSame(303, $ok->status(), strip_tags($ok->body()));
        $this->logout();

        $token = $this->app->tokens()->create($author, 'claude', ['pages:read', 'pages:write', 'snippets:write'], null)['token'];
        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        $req = \Aktora\Core\Request::fromGlobals($server, [], [], [], [], $this->app->config());
        $req->setRawBody((string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_page', 'arguments' => ['title' => 'X', 'slug' => 'x', 'html' => '<svg><![CDATA[ > <!-- ]]><img src=x ' . self::H . '> -->']]]));
        $res = json_decode($this->app->handle($req)->body(), true);
        $this->assertTrue((bool)($res['result']['isError'] ?? false));
        $this->assertStringContainsString('CDATA', (string)($res['result']['content'][0]['text'] ?? ''));
    }

    // ---- content saved before 0.60.1 ---------------------------------------------------------------------------

    /** An editor with a token that may publish, for the assistant's publish_page/publish_snippet. */
    private function mcpAs(int $userId, string $tool, array $args): array
    {
        $token = $this->app->tokens()->create($userId, 'claude', ['pages:read', 'pages:write', 'pages:publish', 'snippets:write', 'snippets:publish'], null)['token'];
        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        $req = \Aktora\Core\Request::fromGlobals($server, [], [], [], [], $this->app->config());
        $req->setRawBody((string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]));
        return (array)json_decode($this->app->handle($req)->body(), true);
    }

    /**
     * A proposal an author saved before 0.60.1 (written here straight into the database, as the old check let it
     * through) is checked again when it is opened and applied, whoever applies it: the panel, the assistant and the
     * scheduler never put it online. A proposal of someone who may write code still applies.
     */
    public function testOldAuthorProposalsAreCheckedWhenApplied(): void
    {
        $editor = $this->createUser(Roles::EDITOR, 'edo');
        $author = $this->createUser(Roles::AUTHOR, 'anna');
        $bad = '<p>nuovo</p><svg><style><img src=x ' . self::H . '></style></svg>';
        $pageId = $this->app->pages()->create(['slug' => 'online', 'title' => 'Online', 'status' => 'published', 'lang' => 'it', 'html' => '<p>online</p>', 'css' => '', 'js' => '', 'head' => ''], $editor);
        $page = $this->app->pages()->find($pageId) ?? [];
        $fields = array_intersect_key($page, array_flip(\Aktora\Pages\PageRepository::PROPOSABLE));
        $rid = $this->app->pages()->propose($pageId, ['html' => $bad] + $fields, $author, 'author');

        $this->loginAs($editor);
        $diff = $this->get("/admin/pages/$pageId/revisions/$rid/diff");
        $this->assertSame(200, $diff->status());
        $this->assertStringContainsString('Non si può applicare', $diff->body());
        $this->assertStringNotContainsString("/revisions/$rid/restore", $diff->body(), 'no apply button');
        $this->assertStringNotContainsString("/revisions/$rid/restore", $this->get("/admin/pages/$pageId/revisions")->body());
        $r = $this->post("/admin/pages/$pageId/revisions/$rid/restore");
        $this->assertSame(403, $r->status());
        $this->assertSame('<p>online</p>', $this->app->pages()->find($pageId)['html'] ?? null);

        $res = $this->mcpAs($editor, 'publish_page', ['id' => $pageId, 'revision_id' => $rid]);
        $this->assertTrue((bool)($res['result']['isError'] ?? false));
        $this->assertStringContainsString('Non si può applicare', (string)($res['result']['content'][0]['text'] ?? ''));
        $this->assertSame('<p>online</p>', $this->app->pages()->find($pageId)['html'] ?? null);

        $db = $this->app->db();
        $db->run('UPDATE {page_revisions} SET apply_at = ?, apply_user_id = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 60), $editor, $rid]);
        $done = $this->app->scheduler()->run();
        $this->assertSame(1, $done['cancelled']);
        $this->assertStringContainsString('proposal_code', (string)$db->value("SELECT details FROM {audit_log} WHERE action = 'page.schedule_cancelled' ORDER BY id DESC"));
        $this->assertSame('<p>online</p>', $this->app->pages()->find($pageId)['html'] ?? null);

        // Fragments: same rule.
        $snippetId = $this->app->snippets()->create(['name' => 'Pezzo', 'snippet_key' => 'pezzo', 'html' => '<p>pezzo</p>', 'css' => '', 'js' => ''], $editor);
        $srid = $this->app->snippets()->propose($snippetId, ['name' => 'Pezzo', 'html' => '<img src=x ', 'css' => '', 'js' => ''], $author, 'author');
        $this->assertStringContainsString('Non si può applicare', $this->get("/admin/snippets/$snippetId/revisions/$srid/diff")->body());
        $this->assertSame(403, $this->post("/admin/snippets/$snippetId/revisions/$srid/restore")->status());
        $res = $this->mcpAs($editor, 'publish_snippet', ['id' => $snippetId, 'revision_id' => $srid]);
        $this->assertTrue((bool)($res['result']['isError'] ?? false));
        $this->assertStringContainsString('Non si può applicare', (string)($res['result']['content'][0]['text'] ?? ''));
        $this->assertSame('<p>pezzo</p>', $this->app->snippets()->find($snippetId)['html'] ?? null);

        // Someone who may write code: the proposal applies as before; so does a harmless author proposal.
        $mine = $this->app->pages()->propose($pageId, ['html' => '<p>x</p><script>menu()</script>'] + $fields, $editor, 'ai');
        $this->assertSame(303, $this->post("/admin/pages/$pageId/revisions/$mine/restore")->status());
        $this->assertSame('<p>x</p><script>menu()</script>', $this->app->pages()->find($pageId)['html'] ?? null);
        $page = $this->app->pages()->find($pageId) ?? [];
        $ok = $this->app->pages()->propose($pageId, ['html' => '<p>testo</p><script>menu()</script>'] + array_intersect_key($page, array_flip(\Aktora\Pages\PageRepository::PROPOSABLE)), $author, 'author');
        $this->assertSame(303, $this->post("/admin/pages/$pageId/revisions/$ok/restore")->status());
        $this->assertSame('<p>testo</p><script>menu()</script>', $this->app->pages()->find($pageId)['html'] ?? null);
    }

    /**
     * Pages, fragments and proposals saved before 0.60.1 with what the check refuses today are listed on the
     * dashboard of the administrators, with links; nothing is changed by itself. Code written by those who may
     * (a <script>) is not listed.
     */
    public function testStoredContentIsListedForAdministrators(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'ada');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $editor = $this->createUser(Roles::EDITOR, 'edo');
        $author = $this->createUser(Roles::AUTHOR, 'anna');
        $bad = '<svg><style><img src=x ' . self::H . '></style></svg>';
        $mk = fn(string $slug, string $html): int => $this->app->pages()->create(['slug' => $slug, 'title' => ucfirst($slug), 'status' => 'published', 'lang' => 'it', 'html' => $html, 'css' => '', 'js' => '', 'head' => ''], $editor);
        $old = $mk('vecchia', '<p>x</p>' . $bad);
        $mk('menu', '<p>x</p><script>menu()</script>');
        $clean = $mk('pulita', '<p>pulita</p>');
        $page = $this->app->pages()->find($clean) ?? [];
        $rid = $this->app->pages()->propose($clean, ['html' => '<p>x</p><img src=x ' . self::H . '>'] + array_intersect_key($page, array_flip(\Aktora\Pages\PageRepository::PROPOSABLE)), $author, 'author');
        $snippet = $this->app->snippets()->create(['name' => 'Aperto', 'snippet_key' => 'aperto', 'html' => '<p>x</p><img alt="', 'css' => '', 'js' => ''], $editor);

        $found = \Aktora\Pages\StoredCode::find($this->app);
        $this->assertSame(["/admin/pages/$old/edit", "/admin/pages/$clean/revisions/$rid/diff", "/admin/snippets/$snippet/edit"], array_column($found, 'url'));

        $this->loginAs($admin);
        $body = $this->get('/admin')->body();
        $this->assertStringContainsString('3 contenuti salvati contengono HTML', $body);
        foreach (["/admin/pages/$old/edit", "/admin/pages/$clean/revisions/$rid/diff", "/admin/snippets/$snippet/edit"] as $link) {
            $this->assertStringContainsString('href="' . $link . '"', $body);
        }
        $this->assertSame('<p>x</p>' . $bad, $this->app->pages()->find($old)['html'] ?? null, 'nothing changed');
        $this->loginAs($editor);
        $this->assertStringNotContainsString('contenuti salvati contengono', $this->get('/admin')->body(), 'administrators only');
        // Kept in the cache until something changes: once the page is fixed, it leaves the list.
        $this->app->pages()->update($old, ['html' => '<p>corretta</p>'] + ($this->app->pages()->find($old) ?? []), $admin);
        $this->assertSame(["/admin/pages/$clean/revisions/$rid/diff", "/admin/snippets/$snippet/edit"], array_column(\Aktora\Pages\StoredCode::find($this->app), 'url'));
    }

    // ---- public forms ------------------------------------------------------------------------------------------

    /** @var list<array{to:string,subject:string,body:string,headers:string}> */
    private array $sent = [];

    private function form(): int
    {
        $this->app->setService('mailer', new Mailer('noreply@example.com', 'Test', function (string $to, string $subject, string $body, string $headers): bool {
            $this->sent[] = compact('to', 'subject', 'body', 'headers');
            return true;
        }));
        $this->app->setService('turnstile', new Turnstile(fn(string $url, array $post) => json_encode(['success' => $post['response'] === 'good-token'])));
        $this->app->settings()->set('turnstile_site_key', '1x00000000000000000000AA');
        $this->app->settings()->set('turnstile_secret', $this->app->crypto()->encrypt('1x0000000000000000000000000000000AA'));
        $this->loginAs($this->createUser(Roles::EDITOR));
        $r = $this->post('/admin/forms', ['name' => 'Contatti', 'slug' => 'contatti', 'fields' => FormFields::example(),
            'recipients' => 'info@example.com', 'subject' => 'Nuovo contatto', 'success_message' => 'Grazie!', 'success_url' => '',
            'honeypot' => 'website', 'turnstile' => '1', 'store' => '1', 'active' => '1']);
        $this->assertSame(303, $r->status(), strip_tags($r->body()));
        $this->logout();
        return (int)$this->app->forms()->findBySlug('contatti')['id'];
    }

    /** @param array<string,mixed> $data */
    private function send(array $data, array $headers = ['Origin' => 'http://localhost']): \Aktora\Core\Response
    {
        return $this->request('POST', '/forms/contatti', $data + ['nome' => 'Mario', 'email' => 'mario@example.com', 'messaggio' => 'Ciao', 'privacy' => '1', 'cf-turnstile-response' => 'good-token'], $headers);
    }

    public function testFormOriginChecks(): void
    {
        $id = $this->form();
        $this->assertSame(403, $this->send([], ['Origin' => 'https://localhost.evil.example'])->status());
        $this->assertSame(403, $this->send([], ['Origin' => 'null'])->status(), 'sandboxed frames send "null"');
        $this->assertSame(403, $this->send([], ['Referer' => 'https://evil.example/localhost'])->status());
        $this->assertSame(403, $this->send([], ['Origin' => 'https://evil.example', 'Referer' => 'http://localhost/'])->status(), 'Origin wins over Referer');
        $this->assertSame(200, $this->send([], ['Referer' => 'http://localhost/contatti'])->status());
        $this->assertSame(1, $this->app->forms()->countSubmissions($id));
    }

    /**
     * FIXED (informative): the origin check compared the host name only, so a page on another port or scheme of the
     * same host (another application on :9999) could post into the forms. Now scheme, host and port must match.
     */
    public function testFormOriginMustMatchSchemeAndPort(): void
    {
        $id = $this->form();
        $this->assertSame(403, $this->send([], ['Origin' => 'http://localhost:9999'])->status(), 'another port');
        $this->assertSame(403, $this->send([], ['Origin' => 'https://localhost'])->status(), 'another scheme');
        $this->assertSame(403, $this->send([], ['Referer' => 'http://localhost:9999/contatti'])->status());
        $this->assertSame(200, $this->send([], ['Origin' => 'http://localhost:80'])->status(), 'the default port written out');
        $this->assertSame(1, $this->app->forms()->countSubmissions($id));
    }

    /**
     * FIXED (informative): the answer of Cloudflare was not checked for the page the challenge was solved on. A
     * token solved on another domain allowed for the same site key is refused; the site, its www twin and the
     * panel's own address are accepted.
     */
    public function testTurnstileTokenMustBeSolvedOnTheSite(): void
    {
        $id = $this->form();
        $answer = 'evil.example';
        $this->app->setService('turnstile', new Turnstile(function (string $url, array $post) use (&$answer): string {
            return (string)json_encode(['success' => true, 'hostname' => $answer]);
        }));
        $this->assertSame(422, $this->send([])->status(), 'solved on another domain');
        foreach (['localhost', 'www.localhost', 'LOCALHOST'] as $answer) {
            $this->assertSame(200, $this->send([])->status(), $answer);
        }
        $this->app->settings()->set(\Aktora\Security\PanelAddress::SETTING, 'https://pannello.localhost');
        $answer = 'pannello.localhost';
        $this->assertSame(200, $this->send([])->status(), 'the panel host');
        $this->assertSame(4, $this->app->forms()->countSubmissions($id));
    }

    public function testFormValuesOutOfShape(): void
    {
        $id = $this->form();
        $this->assertSame(422, $this->send(['nome' => ['a', 'b']])->status(), 'an array is no value');
        $this->assertSame(422, $this->send(['email' => ['x' => 'a@b.it']])->status());
        $this->assertSame(422, $this->send(['nome' => str_repeat('a', 101)])->status(), 'over the field\'s maximum');
        $this->assertSame(422, $this->send(['motivo' => 'Altro<script>'])->status(), 'not one of the choices');
        $this->assertSame(422, $this->send(['cf-turnstile-response' => ['good-token']])->status());
        $this->assertSame(422, $this->send(['nome' => "Mario\r\nBcc: x@evil.example"])->status(), 'a line break only in a textarea');
        $this->assertSame(0, $this->app->forms()->countSubmissions($id));
        $this->assertSame([], $this->sent);
    }

    /** Nothing a visitor writes reaches the headers of the email, nor becomes a link or markup in it. */
    public function testFormEmailCarriesNoVisitorHeadersNorMarkup(): void
    {
        $this->form();
        foreach (["mario@example.com\r\nBcc: x@evil.example", "mario@example.com\nBcc: x@evil.example", "mario@example.com%0d%0aBcc:x@evil.example", '"a\"b"@example.com', 'a?bcc=x@example.com'] as $bad) {
            $this->send(['email' => $bad]);
        }
        foreach ($this->sent as $m) {
            $this->assertStringNotContainsString('Reply-To', $m['headers']);
            $this->assertStringNotContainsString('evil', $m['headers'] . $m['subject']);
        }
        $this->sent = [];
        $r = $this->send(['nome' => '<a href="https://evil.example">Clicca</a>', 'messaggio' => "<img src=https://evil.example/t.gif>\nhttps://evil.example/x\n<script>alert(1)</script>"]);
        $this->assertSame(200, $r->status());
        $this->assertCount(1, $this->sent);
        $m = $this->sent[0];
        $this->assertSame('Nuovo contatto', mb_decode_mimeheader($m['subject']));
        $this->assertStringContainsString('Reply-To: mario@example.com', $m['headers']);
        $html = '';
        foreach (explode("\r\n--", $m['body']) as $part) {
            if (str_contains($part, 'text/html')) {
                $html = (string)base64_decode(substr($part, (int)strpos($part, "\r\n\r\n") + 4));
            }
        }
        $this->assertStringContainsString('&lt;a href=&quot;https://evil.example&quot;&gt;', $html);
        $this->assertStringNotContainsString('<img src=https://evil', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('href="https://evil', $html, 'no link built from a visitor\'s value');
    }

    public function testHoneypotAndRateLimit(): void
    {
        $id = $this->form();
        $this->assertSame(200, $this->send(['website' => 'x'])->status());
        $this->assertSame(0, $this->app->forms()->countSubmissions($id));
        $this->assertSame([], $this->sent);
        for ($i = 0; $i < 9; $i++) {
            $this->send(['cf-turnstile-response' => 'bad']);
        }
        $this->assertSame(429, $this->send([])->status(), 'refused attempts count too, the honeypot included');
    }

    // ---- Content-Security-Policy -------------------------------------------------------------------------------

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

    public function testPublicPolicyStaysStrictWhateverIsStored(): void
    {
        $this->app->settings()->set('csp_mode', 'enforce');
        // Stored as is in the settings (a restored backup, a direct write): every entry must still be one origin.
        $this->app->settings()->set('csp_extra', (string)json_encode([
            'script' => ["https://a.example; script-src * 'unsafe-inline'", "'unsafe-eval'", '*', 'https:', 'data:', 'https://*.github.io', 'https://ok.example/x.js', "https://b.example\r\nX-Evil: 1"],
            'connect' => ['wss://x.example', 'http://plain.example'],
            'frame' => ['javascript:alert(1)', 'https://*.co.uk'],
            'form' => ["https://c.example 'self'"],
        ]));
        $h = (new PublicCsp($this->app))->header('<p>x</p>', true, true);
        $this->assertStringNotContainsString("\n", $h);
        $d = self::directives($h);
        $this->assertSame(["'self'", 'https://ok.example'], $d['script-src']);
        $this->assertSame(["'self'"], $d['default-src']);
        $this->assertSame(["'self'"], $d['base-uri']);
        $this->assertSame(["'self'"], $d['frame-ancestors']);
        $this->assertSame(["'none'"], $d['object-src']);
        $this->assertSame(["'self'"], $d['form-action']);
        $this->assertSame(["'self'"], $d['frame-src']);
        foreach ($d as $name => $list) {
            if (!in_array($name, ['style-src', 'img-src', 'font-src', 'media-src'], true)) {
                $this->assertNotContains('https:', $list, $name);
                $this->assertNotContains('*', $list, $name);
                $this->assertNotContains("'unsafe-inline'", $list, $name);
                $this->assertNotContains("'unsafe-eval'", $list, $name);
            }
        }
    }

    public function testPanelPolicyAndEmbeddedJson(): void
    {
        $d = self::directives(SecurityHeaders::adminCsp('bm9uY2U='));
        $this->assertSame(["'self'", "'nonce-bm9uY2U='"], $d['script-src']);
        $this->assertSame(["'none'"], $d['base-uri']);
        $this->assertSame(["'none'"], $d['frame-ancestors']);
        $this->assertSame(["'self'"], $d['form-action']);
        $this->assertSame(["'none'"], $d['object-src']);

        // #aktora-text: a text that tries to close its <script> stays JSON text.
        $json = View::jsonScript((string)json_encode(['a' => '</script><script>alert(1)</script><!--', "b'" => '&"']));
        $this->assertStringNotContainsString('<', $json);
        $this->assertStringNotContainsString('>', $json);
        $this->assertSame(['a' => '</script><script>alert(1)</script><!--', "b'" => '&"'], json_decode($json, true));

        // data-field-defaults: built from the site's texts, written as an attribute value.
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        $r = $this->get('/admin/forms/new');
        $this->assertSame(200, $r->status());
        $this->assertSame(1, preg_match('/data-field-defaults="([^"]*)"/', $r->body(), $m));
        $this->assertIsArray(json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true));
    }

    // ---- differential fuzzing against Chrome (12/2026): what the public page does to the HTML after the check ----

    /**
     * Event handlers and javascript: addresses of a rendered page as the browser builds them (Dom\HTMLDocument, the
     * HTML5 parser, from PHP 8.4); null before 8.4, where the string checks of each test stand alone.
     * @return list<string>|null
     */
    private static function liveCode(string $html): ?array
    {
        if (!class_exists(\Dom\HTMLDocument::class)) {
            return null;
        }
        $out = [];
        foreach (\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('body *') as $el) {
            foreach ($el->attributes as $a) {
                if (str_starts_with($a->name, 'on') || str_contains(strtolower((string)preg_replace('/[\x00-\x20]+/', '', $a->value)), 'javascript:')) {
                    $out[] = strtolower($el->tagName) . '[' . $a->name . ']';
                }
            }
        }
        return $out;
    }

    private function publicImage(): int
    {
        $p = $this->tmp . '/fuzz.jpg';
        imagejpeg(imagecreatetruecolor(900, 600), $p, 90);
        return (int)$this->app->media()->store(['name' => 'foto.jpg', 'type' => '', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)], null, 'public')['id'];
    }

    private function publicPage(string $slug, string $html): string
    {
        $this->app->pages()->create(['slug' => $slug, 'title' => 'T', 'status' => 'published', 'html' => $html, 'css' => '', 'js' => '', 'lang' => 'it'], null);
        return $this->get('/' . $slug)->body();
    }

    /**
     * A tool tag (<!--strumento:ricerca-->, indice, recensioni, lingue) inside an attribute value is text: put there,
     * the tool's HTML closed the attribute and the text after it (an <img onerror> the check read as text) became a tag.
     */
    public function testToolTagsInsideAnAttributeStayText(): void
    {
        foreach (['search', 'toc'] as $tool) {
            $this->app->tools()->save($tool, true, $this->app->tools()->config($tool));
        }
        foreach (['ricerca', 'indice'] as $i => $tag) {
            $html = '<h2>a</h2><p title="<!--strumento:' . $tag . '--><img src=x onerror=alert(1)>">x</p>';
            $this->assertSame([], ActiveContent::items($html), 'an Author may save it');
            $out = $this->publicPage('in-attributo-' . $i, $html);
            $this->assertStringContainsString('title="<!--strumento:' . $tag . '--><img src=x onerror=alert(1)>"', $out, $tag);
            $this->assertSame([], self::liveCode($out) ?? [], $tag);
        }
        $out = $this->publicPage('normale', '<h2>a</h2><!--strumento:indice--><p>x</p><!--strumento:ricerca-->');
        $this->assertStringContainsString('aktora-toc', $out);
        $this->assertStringContainsString('aktora-search', $out);
    }

    /**
     * An unquoted style may hold a quote after the media address (style=x:url(/media/1/a.jpg)"onload=…): versioned
     * and put in quotes, that text closed them and became an attribute. Such a value is left as it was written.
     */
    public function testAnUnquotedValueWithAQuoteIsNotRewrittenIntoQuotes(): void
    {
        $id = $this->publicImage();
        foreach (['<img src=/media/' . $id . '/foto.jpg style=x:url(/media/' . $id . '/foto.jpg)"onload=alert(1)//>', '<svg style=x:url(/media/' . $id . '/foto.jpg)"onload=alert(1)//></svg>'] as $i => $html) {
            $this->assertSame([], ActiveContent::items($html), 'an Author may save it');
            $out = $this->publicPage('stile-' . $i, $html);
            $this->assertStringContainsString('style=x:url(/media/' . $id . '/foto.jpg)"onload=alert(1)/', $out, 'left as written');
            $this->assertSame([], self::liveCode($out) ?? []);
        }
        $out = $this->publicPage('stile-normale', '<p style=background:url(/media/' . $id . '/foto.jpg)>y</p>');
        $this->assertSame(1, preg_match('#<p style="background:url\(/media/' . $id . '/foto\.jpg\?v=[0-9a-f]+\)">#', $out), 'an ordinary unquoted style is still versioned');
    }

    /** Numeric references are read with any number of leading zeros, as browsers read them. */
    public function testNumericReferencesWithManyZerosAreRead(): void
    {
        foreach (['<a href="&#00000106avascript:alert(1)">x</a>', '<a href="javascri&#x00000070t:alert(1)">x</a>', '<a href="&#0000000000000106;avascript:alert(1)">x</a>'] as $html) {
            $this->assertNotSame([], ActiveContent::items($html), $html);
        }
        $this->assertSame([], ActiveContent::items('<a href="/pagina?x=&#00000065;&#x0000000041">x</a>'), 'other characters spelled that way are fine');
        $this->assertSame([], ActiveContent::items('<a href="&#99999999999106avascript:x">x</a>'), 'too large a number is one character, not a "j"');
    }

    /** An attribute named with digits (<p 1>) is an int key: the check reads it instead of failing. */
    public function testAttributesNamedWithDigitsDoNotBreakTheCheck(): void
    {
        $this->assertSame([], ActiveContent::items('<p 1 2024="x">y</p>'));
        $this->assertNotSame([], ActiveContent::items('<p 1 onclick="alert(1)">y</p>'));
        $this->assertSame(0, PublicCsp::countInlineHandlers('<p 1 2="x">y</p>'));
    }
}
