<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Forms\Mailer;
use Aktora\Mcp\Scopes;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** The author role: writes drafts, proposes changes to what is online, never publishes nor adds code. */
final class AuthorRoleTest extends AppTestCase
{
    private int $authorId;
    private int $editorId;
    /** @var list<array{to:string, subject:string}> */
    private array $mails = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->authorId = $this->createUser(Roles::AUTHOR, 'anna');
        $this->editorId = $this->createUser(Roles::EDITOR, 'edo');
        $this->app->settings()->set('site_url', 'https://www.example.it');
        $this->app->settings()->set('notify_ai_proposals', '1');
        $this->app->setService('mailer', new Mailer('noreply@example.it', 'Sito', function (string $to, string $subject, string $body): bool {
            $this->mails[] = ['to' => $to, 'subject' => (string)mb_decode_mimeheader($subject)];
            return true;
        }));
    }

    /** @param array<string,mixed> $fields */
    private function page(string $slug, string $status, array $fields = []): int
    {
        return $this->app->pages()->create($fields + ['title' => ucfirst($slug), 'slug' => $slug, 'status' => $status, 'lang' => 'it', 'html' => '<p>Testo</p>', 'css' => '', 'js' => '', 'head' => ''], $this->editorId);
    }

    /** @param array<string,mixed> $changes */
    private function save(int $id, array $changes): Response
    {
        $p = (array)$this->app->pages()->find($id);
        return $this->post('/admin/pages/' . $id, $changes + ['title' => $p['title'], 'slug' => $p['slug'], 'status' => $p['status'], 'lang' => $p['lang'], 'html' => $p['html'], 'css' => $p['css'], 'js' => $p['js'], 'head' => $p['head']]);
    }

    public function testCapabilities(): void
    {
        $this->assertTrue(Roles::can(Roles::AUTHOR, 'manage_pages'));
        $this->assertFalse(Roles::can(Roles::AUTHOR, 'publish_pages'));
        $this->assertFalse(Roles::can(Roles::AUTHOR, 'write_code'));
        $this->assertFalse(Roles::can(Roles::AUTHOR, 'manage_forms'));
        $this->assertTrue(Roles::can(Roles::EDITOR, 'write_code'));
        $this->assertSame('Autore', Roles::label(Roles::AUTHOR));
        $this->assertSame(['pages:read', 'pages:write', 'media:read', 'media:write', 'snippets:read', 'snippets:write'], Scopes::forRole(Roles::AUTHOR));
    }

    public function testDraftsWithoutCode(): void
    {
        $this->loginAs($this->authorId);
        $this->assertSame(403, $this->post('/admin/pages', ['title' => 'Nuova', 'slug' => 'nuova', 'status' => 'published', 'lang' => 'it', 'html' => '<p>x</p>'])->status());
        $refused = $this->post('/admin/pages', ['title' => 'Nuova', 'slug' => 'nuova', 'status' => 'draft', 'lang' => 'it', 'html' => '<p>x</p><img src=x onerror=alert(1)>']);
        $this->assertSame(422, $refused->status());
        $this->assertStringContainsString('onerror', $refused->body());
        $this->post('/admin/pages', ['title' => 'Nuova', 'slug' => 'nuova', 'status' => 'draft', 'lang' => 'it', 'html' => '<p>x</p>', 'js' => 'alert(1)', 'head' => '<script src="//evil"></script>', 'publish_at' => '2030-01-01T10:00']);
        $p = $this->app->pages()->findBySlug('nuova');
        $this->assertNotNull($p);
        $this->assertSame('', (string)$p['js'], 'JS and head are not the author\'s to write');
        $this->assertSame('', (string)$p['head']);
        $this->assertNull($p['publish_at'], 'nor a publication date');

        // Code someone else put in a draft stays; the author changes the text around it, adds none.
        $id = $this->page('bozza', 'draft', ['html' => '<p>Vecchio</p><script>conta()</script>', 'js' => 'init()']);
        $this->assertRedirectTo('/admin/pages/' . $id . '/edit', $this->save($id, ['html' => '<p>Nuovo</p><script>conta()</script>']));
        $this->assertSame('<p>Nuovo</p><script>conta()</script>', (string)$this->app->pages()->find($id)['html']);
        $this->assertSame('init()', (string)$this->app->pages()->find($id)['js']);
        $this->assertSame(422, $this->save($id, ['html' => '<p>Nuovo</p><script>conta()</script><a href="java&#x09;script:alert(1)">x</a>'])->status());
        $this->assertSame(422, $this->save($id, ['html' => '<p>Nuovo</p><script>conta()</script><script>conta()</script>'])->status(), 'a second copy is new code');
        $hidden = $this->save($id, ['html' => '<p>Nuovo</p><script>conta()</script><noscript><meta http-equiv="refresh" content="0;url=https://evil.example/"></noscript>']);
        $this->assertSame(422, $hidden->status(), 'what <noscript> holds is markup for browsers with scripting off');
        $this->assertStringContainsString('dentro &lt;noscript&gt;', $hidden->body());
        $this->assertRedirectTo('/admin/pages/' . $id . '/edit', $this->save($id, ['html' => '<p>Nuovo</p><script>conta()</script><noscript><p>Attiva JavaScript</p></noscript>']), 'plain text in <noscript> is fine');
        $this->assertStringNotContainsString('name="js"', $this->get('/admin/pages/' . $id . '/edit')->body());
    }

    public function testChangesToPagesOnlineBecomeProposals(): void
    {
        $id = $this->page('servizi', 'published');
        $this->loginAs($this->authorId);
        $this->assertStringContainsString('diventa una <strong>proposta</strong>', $this->get('/admin/pages/' . $id . '/edit')->body());
        $r = $this->save($id, ['html' => '<p>Testo migliore</p>', 'slug' => 'altro', 'status' => 'draft', 'title' => 'Servizi e prezzi']);
        $this->assertRedirectTo('/admin/pages/' . $id . '/revisions', $r);
        $page = $this->app->pages()->find($id);
        $this->assertSame('<p>Testo</p>', (string)$page['html'], 'the page online does not change');
        $this->assertSame('published', $page['status'], 'nor is it withdrawn');
        $this->assertSame('servizi', $page['slug'], 'nor moved');
        $this->assertSame(1, $this->app->pages()->countPending($id));
        $this->app->runDeferred();
        $this->assertSame(['edo@example.com'], array_column($this->mails, 'to'), 'whoever can publish is told');
        $rid = (int)$this->app->db()->value('SELECT id FROM {page_revisions} WHERE page_id = ? AND pending = 1', [$id]);
        $this->assertSame('author', $this->app->db()->value('SELECT source FROM {page_revisions} WHERE id = ?', [$rid]));

        $this->assertSame(403, $this->post('/admin/pages/' . $id . '/revisions/' . $rid . '/restore')->status(), 'the author does not apply it');
        $this->assertSame(403, $this->post('/admin/pages/' . $id . '/revisions/' . $rid . '/schedule', ['apply_at' => '2030-01-01T10:00'])->status());
        $this->assertSame(403, $this->post('/admin/pages/' . $id . '/delete')->status(), 'nor deletes a page online');
        $old = (int)$this->app->db()->value('SELECT id FROM {page_revisions} WHERE page_id = ? AND pending = 0', [$id]);
        $this->assertSame(403, $this->post('/admin/pages/' . $id . '/revisions/' . $old . '/restore')->status(), 'nor puts an old version online');
        $this->assertStringNotContainsString('>Applica<', $this->get('/admin/pages/' . $id . '/revisions')->body());

        $this->logout();
        $this->loginAs($this->editorId);
        $this->post('/admin/pages/' . $id . '/revisions/' . $rid . '/restore');
        $this->assertSame('<p>Testo migliore</p>', (string)$this->app->pages()->find($id)['html']);
        $this->app->runDeferred();
        $this->assertSame('anna@example.com', end($this->mails)['to']);
        $this->assertStringContainsString('Proposta applicata', end($this->mails)['subject']);
    }

    public function testAuthorsWithdrawOnlyTheirOwnProposals(): void
    {
        $id = $this->page('chi-siamo', 'published');
        $other = $this->app->pages()->propose($id, ['title' => 'Chi siamo', 'html' => '<p>AI</p>'], $this->editorId, 'ai');
        $this->loginAs($this->authorId);
        $this->save($id, ['html' => '<p>Mia</p>']);
        $mine = (int)$this->app->db()->value('SELECT id FROM {page_revisions} WHERE page_id = ? AND pending = 1 AND source = ?', [$id, 'author']);
        $this->assertSame(403, $this->post('/admin/pages/' . $id . '/revisions/' . $other . '/discard')->status());
        $this->assertRedirectTo('/admin/pages/' . $id . '/revisions', $this->post('/admin/pages/' . $id . '/revisions/' . $mine . '/discard'));
        $this->assertSame(1, $this->app->pages()->countPending($id));
    }

    public function testNoProposalMayBringCodeIn(): void
    {
        $id = $this->page('contatti', 'published', ['html' => '<p>a</p>']);
        $this->loginAs($this->authorId);
        $r = $this->save($id, ['html' => '<p>b</p><iframe srcdoc="<script>x</script>"></iframe>']);
        $this->assertSame(422, $r->status());
        $this->assertSame(0, $this->app->pages()->countPending($id));
        $this->save($id, ['html' => '<p>b</p>', 'js' => 'alert(1)']);
        $rev = $this->app->db()->fetch('SELECT js FROM {page_revisions} WHERE page_id = ? AND pending = 1', [$id]);
        $this->assertNotNull($rev);
        $this->assertSame('', (string)$rev['js'], 'the proposal keeps the page\'s JS as it is');
    }

    public function testDraftPublishedMeanwhileIsNotWithdrawn(): void
    {
        $id = $this->page('novita', 'draft');
        $this->app->pages()->update($id, ['status' => 'published'], $this->editorId);
        $this->loginAs($this->authorId);
        $this->save($id, ['html' => '<p>altro</p>', 'status' => 'draft']);
        $this->assertSame('published', $this->app->pages()->find($id)['status']);
        $this->assertSame('<p>Testo</p>', (string)$this->app->pages()->find($id)['html']);
        $this->assertSame(1, $this->app->pages()->countPending($id));
    }

    public function testSnippets(): void
    {
        $this->page('home', 'published', ['html' => '<!--snippet:menu--><p>x</p>']);
        $this->loginAs($this->authorId);
        $refused = $this->post('/admin/snippets', ['name' => 'Menu', 'key' => 'menu', 'html' => '<nav>m</nav>']);
        $this->assertSame(422, $refused->status(), 'a key a page online calls would go online by itself');
        $this->post('/admin/snippets', ['name' => 'Avviso', 'key' => 'avviso', 'html' => '<p>!</p>', 'placement' => 'all', 'position' => 'top', 'js' => 'alert(1)']);
        $s = $this->app->snippets()->findByKey('avviso');
        $this->assertNotNull($s);
        $this->assertSame('none', $s['placement'], 'never inserted by itself');
        $this->assertSame('', (string)$s['js']);

        $this->logout();
        $this->loginAs($this->editorId);
        $this->post('/admin/snippets', ['name' => 'Menu', 'key' => 'menu', 'html' => '<nav>m</nav>', 'js' => 'menu()']);
        $menu = $this->app->snippets()->findByKey('menu');
        $this->assertNotNull($menu);
        $this->logout();
        $this->loginAs($this->authorId);
        $r = $this->post('/admin/snippets/' . $menu['id'], ['name' => 'Menu', 'key' => 'menu', 'html' => '<nav>nuovo</nav>', 'placement' => 'all']);
        $this->assertRedirectTo('/admin/snippets/' . $menu['id'] . '/revisions', $r);
        $menu = $this->app->snippets()->find((int)$menu['id']);
        $this->assertSame('<nav>m</nav>', (string)$menu['html'], 'in use: a proposal');
        $this->assertSame('none', (string)$menu['placement']);
        $this->assertSame(1, $this->app->snippets()->countPending((int)$menu['id']));
        $this->assertSame(403, $this->post('/admin/snippets/' . $menu['id'] . '/delete')->status());
        $this->assertSame(422, $this->post('/admin/snippets/' . $s['id'], ['name' => 'Avviso', 'key' => 'menu', 'html' => '<p>!</p>'])->status(), 'nor renamed onto a key called online');
    }

    public function testMediaUsedOnTheSiteStays(): void
    {
        $p = $this->tmp . '/img.png';
        imagepng(imagecreatetruecolor(8, 8), $p);
        $used = (int)$this->app->media()->store(['name' => 'usata.png', 'type' => '', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)], null)['id'];
        imagepng(imagecreatetruecolor(8, 8), $p);
        $free = (int)$this->app->media()->store(['name' => 'libera.png', 'type' => '', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)], null)['id'];
        $this->page('galleria', 'published', ['html' => '<img src="/media/' . $used . '/usata.png">']);
        $this->loginAs($this->authorId);
        $this->assertSame(403, $this->post('/admin/media/' . $used . '/delete', ['confirm' => 'ELIMINA'])->status());
        $this->assertSame(403, $this->post('/admin/media/' . $used . '/visibility')->status());
        $this->assertSame(403, $this->post('/admin/media/delete-selected', ['ids' => [(string)$used, (string)$free], 'confirm' => 'ELIMINA'])->status());
        $this->assertNotNull($this->app->mediaRepo()->find($used));
        $this->post('/admin/media/' . $free . '/delete');
        $this->assertNull($this->app->mediaRepo()->find($free), 'a file nobody uses can go');
        $this->assertStringNotContainsString('/admin/media/' . $used . '/replace', $this->get('/admin/media')->body());
    }

    private function mcp(string $token, string $tool, array $args): array
    {
        $server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => 'localhost', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        $req = Request::fromGlobals($server, [], [], [], [], $this->app->config());
        $req->setRawBody((string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]));
        $res = json_decode($this->app->handle($req)->body(), true);
        return ['error' => (bool)($res['result']['isError'] ?? true), 'text' => (string)($res['result']['content'][0]['text'] ?? json_encode($res))];
    }

    public function testAssistantsOfAnAuthorHaveTheSameLimits(): void
    {
        $token = $this->app->tokens()->create($this->authorId, 'claude', ['pages:read', 'pages:write', 'pages:publish', 'snippets:write'], null)['token'];
        $id = $this->page('blog', 'published');
        $draft = $this->page('appunti', 'draft');
        $r = $this->mcp($token, 'create_page', ['title' => 'X', 'slug' => 'x', 'html' => '<p>x</p>', 'js' => 'alert(1)']);
        $this->assertTrue($r['error']);
        $this->assertStringContainsString('JavaScript', $r['text']);
        $this->assertTrue($this->mcp($token, 'update_page', ['id' => $draft, 'html' => '<p onclick="x()">y</p>'])['error']);
        $this->assertFalse($this->mcp($token, 'update_page', ['id' => $draft, 'html' => '<p>y</p>'])['error']);
        $p = $this->mcp($token, 'update_page', ['id' => $id, 'html' => '<p>nuovo</p>']);
        $this->assertFalse($p['error']);
        $this->assertSame('<p>Testo</p>', (string)$this->app->pages()->find($id)['html'], 'online: a proposal');
        $rid = (int)$this->app->db()->value('SELECT id FROM {page_revisions} WHERE page_id = ? AND pending = 1', [$id]);
        $this->assertTrue($this->mcp($token, 'publish_page', ['id' => $id, 'revision_id' => $rid])['error'], 'the author\'s role never had pages:publish');
    }
}
