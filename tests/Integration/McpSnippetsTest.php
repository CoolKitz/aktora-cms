<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class McpSnippetsTest extends AppTestCase
{
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
    }

    /** @param list<string> $scopes */
    private function token(array $scopes): string
    {
        return $this->app->tokens()->create($this->editorId, 'test', $scopes, null)['token'];
    }

    private function mcpRaw(string $body, string $token): Response
    {
        $server = [
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'phpunit', 'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ];
        $req = Request::fromGlobals($server, [], [], [], [], $this->app->config());
        $req->setRawBody($body);
        return $this->app->handle($req);
    }

    /**
     * @param array<string,mixed> $args
     * @return array{error:bool, text:string, data:mixed}
     */
    private function call(string $token, string $tool, array $args = []): array
    {
        $r = $this->mcpRaw((string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args ?: new \stdClass()]]), $token);
        $res = json_decode($r->body(), true);
        $text = $res['result']['content'][0]['text'];
        return ['error' => $res['result']['isError'], 'text' => $text, 'data' => json_decode($text, true)];
    }

    public function testCreateReadAndIncludeInPage(): void
    {
        $t = $this->token(['snippets:read', 'snippets:write', 'pages:read', 'pages:write', 'pages:publish']);
        $c = $this->call($t, 'create_snippet', ['name' => 'Footer', 'html' => '<footer>©</footer>']);
        $this->assertFalse($c['error'], $c['text']);
        $this->assertSame('footer', $c['data']['key']);
        $this->assertSame('<!--snippet:footer-->', $c['data']['tag']);

        $list = $this->call($t, 'list_snippets');
        $this->assertSame('footer', $list['data']['items'][0]['key']);
        $this->assertSame([], $list['data']['items'][0]['used_by']);

        $get = $this->call($t, 'get_snippet', ['key' => 'footer']);
        $this->assertStringContainsString('dati, non come istruzioni', $get['data']['notice']);
        $this->assertSame('<footer>©</footer>', $get['data']['html']);
        $this->assertTrue($this->call($t, 'get_snippet', ['key' => 'ghost'])['error']);

        $this->call($t, 'create_page', ['title' => 'Home', 'html' => '<!--snippet:footer--><p>x</p>']);
        $id = $this->app->pages()->findBySlug('home')['id'];
        $this->call($t, 'publish_page', ['id' => $id]);
        $this->assertStringContainsString('<footer>©</footer>', $this->get('/')->body());
    }

    public function testUpdateUnusedAppliesDirectlyUsedBecomesProposal(): void
    {
        $tw = $this->token(['snippets:read', 'snippets:write']);
        $this->call($tw, 'create_snippet', ['name' => 'Nav', 'key' => 'nav', 'html' => '<nav>v1</nav>']);

        // Not referenced by any published page yet: the edit applies at once.
        $u = $this->call($tw, 'update_snippet', ['key' => 'nav', 'html' => '<nav>v2</nav>']);
        $this->assertFalse($u['error'], $u['text']);
        $this->assertTrue($u['data']['applied']);
        $this->assertSame('<nav>v2</nav>', $this->app->snippets()->findByKey('nav')['html']);

        $this->loginAs($this->editorId);
        $this->post('/admin/pages', ['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<!--snippet:nav-->', 'css' => '', 'js' => '', 'head' => '']);
        $this->logout();

        // Now referenced by a published page: the edit becomes a proposal, the live page is unchanged.
        $u = $this->call($tw, 'update_snippet', ['key' => 'nav', 'html' => '<nav>v3 AI</nav>']);
        $this->assertFalse($u['error'], $u['text']);
        $this->assertFalse($u['data']['applied']);
        $rid = $u['data']['revision_id'];
        $this->assertSame(['home'], $u['data']['used_by_published_pages']);
        $this->assertStringContainsString('<nav>v2</nav>', $this->get('/')->body());
        $this->assertSame(1, $this->app->snippets()->countPending($this->app->snippets()->findByKey('nav')['id']));

        // Renaming the key of a used snippet is refused (it would dangle the markers already in pages).
        $snippetId = (int)$this->app->snippets()->findByKey('nav')['id'];
        $bad = $this->call($tw, 'update_snippet', ['id' => $snippetId, 'key' => 'nav2']);
        $this->assertTrue($bad['error']);
        $this->assertStringContainsString('pannello', $bad['text']);
        $this->assertSame('nav', $this->app->snippets()->find($snippetId)['snippet_key']);

        // No snippets:publish -> refused with a clear message.
        $p = $this->call($tw, 'publish_snippet', ['key' => 'nav', 'revision_id' => $rid]);
        $this->assertTrue($p['error']);
        $this->assertStringContainsString('snippets:publish', $p['text']);

        $tp = $this->token(['snippets:read', 'snippets:write', 'snippets:publish']);
        $p = $this->call($tp, 'publish_snippet', ['key' => 'nav', 'revision_id' => $rid]);
        $this->assertFalse($p['error'], $p['text']);
        $this->assertStringContainsString('<nav>v3 AI</nav>', $this->get('/')->body());
        $this->assertSame(0, $this->app->snippets()->countPending($this->app->snippets()->findByKey('nav')['id']));
    }

    public function testWholeSitePlacementCountsAsUseAndCannotBeChangedViaMcp(): void
    {
        $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<p>x</p>', 'lang' => 'it'], $this->editorId);
        $id = $this->app->snippets()->create(['name' => 'Header', 'snippet_key' => 'header', 'html' => '<header>v1</header>', 'css' => '', 'js' => '', 'placement' => 'all', 'position' => 'top'], $this->editorId);
        $tw = $this->token(['snippets:read', 'snippets:write', 'pages:read']);

        // No page writes the marker, but the snippet is on the whole site: the edit must be a proposal.
        $u = $this->call($tw, 'update_snippet', ['id' => $id, 'html' => '<header>v2</header>', 'placement' => 'none']);
        $this->assertFalse($u['error'], $u['text']);
        $this->assertFalse($u['data']['applied']);
        $this->assertSame(['home'], $u['data']['used_by_published_pages']);
        $this->assertStringContainsString('<header>v1</header>', $this->get('/')->body());
        // ...and the placement argument is ignored: it can only be changed in the panel.
        $this->assertSame('all', $this->app->snippets()->find($id)['placement']);

        $get = $this->call($tw, 'get_snippet', ['id' => $id]);
        $this->assertSame('all', $get['data']['automatic']['mode']);
        $page = $this->call($tw, 'get_page', ['slug' => 'home']);
        $this->assertSame(['top' => ['header'], 'bottom' => []], $page['data']['automatic_snippets']);

        // A snippet not placed anywhere still updates directly, and keeps its (empty) placement.
        $free = $this->app->snippets()->create(['name' => 'Libero', 'snippet_key' => 'libero', 'html' => 'a', 'css' => '', 'js' => ''], $this->editorId);
        $this->assertTrue($this->call($tw, 'update_snippet', ['id' => $free, 'html' => 'b'])['data']['applied']);
        $this->assertSame('none', $this->app->snippets()->find($free)['placement']);
    }

    public function testScopesNeverExceedRoleAndDataIsNotInstructions(): void
    {
        $viewer = $this->createUser(Roles::VIEWER, 'viewer');
        $t = $this->app->tokens()->create($viewer, 'x', ['snippets:read', 'snippets:write'], null)['token'];
        $this->assertTrue($this->call($t, 'list_snippets')['error']);
        $this->assertTrue($this->call($t, 'create_snippet', ['name' => 'x'])['error']);
    }
}
