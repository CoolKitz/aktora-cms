<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;
use Aktora\Wp\PluginScanner;

/** Plugins declare global functions: each test needs a fresh PHP process. */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class PluginsTest extends AppTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $src = dirname(__DIR__) . '/fixtures/plugins';
        $dst = $this->tmp . '/storage/plugins';
        mkdir($dst, 0750, true);
        foreach (['hello-aktora', 'evil-plugin', 'sneaky', 'escape-artist'] as $slug) {
            exec('cp -R ' . escapeshellarg("$src/$slug") . ' ' . escapeshellarg("$dst/$slug"));
        }
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>[hello name="Mauro"]</p>', 'css' => '', 'js' => '', 'head' => ''], null);
    }

    private function enablePlugin(string $slug, bool $ack = true): void
    {
        $this->loginAs($this->adminId);
        $this->assertSame(303, $this->post("/admin/plugins/$slug/scan")->status());
        $r = $this->post("/admin/plugins/$slug/enable", ['acknowledge' => $ack ? '1' : '0']);
        $this->assertSame(303, $r->status());
    }

    public function testEvilPluginCannotBeEnabled(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/evil-plugin/scan');
        $row = $this->app->db()->fetch('SELECT * FROM {plugins} WHERE slug = ?', ['evil-plugin']);
        $scan = json_decode((string)$row['scan'], true);
        $this->assertNotEmpty($scan['blocked']);
        $types = array_column($scan['blocked'], 'type');
        $this->assertContains('blocked-function', $types);
        $this->assertContains('eval', $types);
        $messages = implode(' ', array_column($scan['blocked'], 'message'));
        $this->assertStringContainsString('system()', $messages);
        $this->assertStringContainsString('curl_init()', $messages);
        $this->post('/admin/plugins/evil-plugin/enable', ['acknowledge' => '1']);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', ['evil-plugin']));
        $this->assertSame(200, $this->get('/admin/plugins')->status());
    }

    public function testEnableRequiresSudoAndAcknowledgement(): void
    {
        $this->loginAs($this->adminId, sudo: false);
        $this->assertSame(303, $this->post('/admin/plugins/sneaky/scan')->status(), 'scan does not need sudo');
        $this->assertSame(403, $this->post('/admin/plugins/sneaky/enable', ['acknowledge' => '1'])->status(), 'enable needs sudo');
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/escape-artist/scan');
        $this->post('/admin/plugins/escape-artist/enable', ['acknowledge' => '0']);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', ['escape-artist']), 'warnings must be acknowledged');
        $this->post('/admin/plugins/escape-artist/enable', ['acknowledge' => '1']);
        $this->assertSame(1, (int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', ['escape-artist']));
        $this->post('/admin/plugins/sneaky/enable', ['acknowledge' => '1']);
        $this->assertSame(1, (int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', ['sneaky']));
    }

    public function testModifiedSourcesInvalidateScan(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/hello-aktora/scan');
        file_put_contents($this->tmp . '/storage/plugins/hello-aktora/hello-aktora.php', "\n// changed\n", FILE_APPEND);
        $this->post('/admin/plugins/hello-aktora/enable', ['acknowledge' => '1']);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', ['hello-aktora']));
    }

    public function testHelloPluginWorksEndToEnd(): void
    {
        $this->enablePlugin('hello-aktora');
        $this->assertSame('Ciao', $this->app->wp('admin')->options->get('hello_aktora_greeting'), 'activation hook ran');
        $this->logout();

        $r = $this->get('/');
        $this->assertSame(200, $r->status());
        $body = $r->body();
        $this->assertStringContainsString('<span class="hello">Ciao Mauro</span>', $body);
        $this->assertStringContainsString('<!-- hello-aktora 1.2.3 helper:2,4:own-file-ok -->', $body, 'filter + require_once of own include + array_map replacement');
        $this->assertStringContainsString('<meta name="generator" content="hello-aktora">', $body, 'wp_head');
        $this->assertStringContainsString('href="/plugins/hello-aktora/assets/hello.css?ver=1.2.3"', $body);
        $this->assertStringContainsString('src="/plugins/hello-aktora/assets/hello.js?ver=1.2.3"', $body);
        $this->assertStringContainsString('var helloAktora = {"ajax":"/wp-ajax"', $body);
        $this->assertSame('bypass', $r->header('X-Aktora-Cache'));

        $css = $this->get('/plugins/hello-aktora/assets/hello.css');
        $this->assertSame(200, $css->status());
        $this->assertSame('text/css; charset=utf-8', $css->header('Content-Type'));
        $this->assertSame(404, $this->get('/plugins/hello-aktora/hello-aktora.php')->status(), 'PHP is never served');
        $this->assertSame(404, $this->get('/plugins/hello-aktora/../../config/config.php')->status());

        $ajax = $this->request('POST', '/wp-ajax', ['action' => 'hello_ping'], ['Origin' => 'http://localhost']);
        $this->assertSame(200, $ajax->status());
        $this->assertSame(['success' => true, 'data' => ['pong' => 'anon']], json_decode($ajax->body(), true));
        $this->assertSame(403, $this->request('POST', '/wp-ajax', ['action' => 'hello_ping'], ['Origin' => 'https://evil.example'])->status());
        $this->assertSame(400, $this->request('POST', '/wp-ajax', ['action' => 'nope'], ['Origin' => 'http://localhost'])->status());
    }

    public function testPluginAdminPageAndSettings(): void
    {
        $this->enablePlugin('hello-aktora');
        $page = $this->get('/admin/plugins/page/hello-aktora');
        $this->assertSame(200, $page->status());
        $this->assertStringContainsString('Testo del saluto', $page->body());
        $this->assertStringContainsString('name="option_page" value="hello_aktora"', $page->body());
        $this->assertStringContainsString("'unsafe-inline'", (string)$page->header('Content-Security-Policy'), 'plugin pages get a relaxed CSP');

        $r = $this->post('/admin/plugins/options', ['option_page' => 'hello_aktora', 'hello_aktora_greeting' => '  <b>Buongiorno</b> '], withCsrf: true);
        $this->assertSame(303, $r->status());
        $this->assertSame('Buongiorno', $this->app->wp('admin')->options->get('hello_aktora_greeting'), 'sanitize_callback applied');
        $this->assertSame(419, $this->post('/admin/plugins/options', ['option_page' => 'hello_aktora', 'hello_aktora_greeting' => 'x'], withCsrf: false)->status());

        $this->logout();
        $this->assertStringContainsString('Buongiorno Mauro', $this->get('/')->body());

        // Editors cannot reach plugin settings pages (manage_options).
        $this->loginAs($this->createUser(Roles::EDITOR));
        $this->assertSame(404, $this->get('/admin/plugins/page/hello-aktora')->status());
        $this->assertSame(403, $this->post('/admin/plugins/options', ['option_page' => 'hello_aktora', 'hello_aktora_greeting' => 'hack'])->status());
    }

    public function testSneakyPluginIsContained(): void
    {
        file_put_contents($this->tmp . '/config/config.php', "<?php return ['app_key' => 'secret'];");
        file_put_contents($this->tmp . '/composer.json', '{}');
        $this->enablePlugin('sneaky');
        $this->app->pages()->update(1, ['html' => '[sneaky]'], null);
        $this->logout();
        $body = $this->get('/')->body();
        $this->assertStringContainsString('include:blocked', $body);
        $this->assertStringContainsString('fgc:blocked', $body);
        $this->assertStringContainsString('sql-users:blocked', $body);
        $this->assertStringContainsString('sql-delete:blocked', $body);
        $this->assertStringContainsString('sql-own:ok', $body);
        $this->assertStringContainsString('dyn:hidden', $body);
        $this->assertStringContainsString('cuf:blocked', $body);
        $this->assertStringContainsString('write-php:blocked', $body);
        $this->assertStringContainsString('write-data:ok', $body);
        $this->assertFileDoesNotExist($this->tmp . '/storage/plugins/sneaky/backdoor.php');
        $this->assertFileExists($this->tmp . '/storage/plugins-data/sneaky/note.txt');
        $this->assertSame(1, $this->app->pages()->count(), 'core table untouched');
        $this->assertStringNotContainsString('LEAK', $body);
        $this->assertStringNotContainsString('EXECUTED', $body);
    }

    public function testTransformerRewritesCalls(): void
    {
        $s = new PluginScanner();
        $code = '<?php $a = array_map("strtoupper", $x); require dirname(__FILE__) . "/x.php"; $o->system(1); function file_exists_x() {} MyClass::exec(2); include($p); getmypid(); $f("x"); ("a"."b")(1); "fn"(2); $this->h[$k](3); new $c(4); $c::m(); (function () {})(); strlen("x");';
        $t = $s->analyze($code, '/plugins/demo/demo.php')['code'];
        $this->assertStringContainsString('\\aktora_array_map("strtoupper", $x)', $t);
        $this->assertStringContainsString("require \\aktora_path(dirname('/plugins/demo/demo.php') . \"/x.php\")", $t);
        $this->assertStringContainsString('include \\aktora_path(($p))', $t);
        $this->assertStringContainsString('$o->system(1)', $t, 'method calls untouched');
        $this->assertStringContainsString('MyClass::exec(2)', $t, 'static calls on user classes untouched');
        $this->assertStringContainsString('function file_exists_x() {}', $t);
        $this->assertStringContainsString("\\aktora_blocked('getmypid')()", $t, 'non-allowlisted internal function');
        $this->assertStringContainsString('\\aktora_callable($f)("x")', $t);
        $this->assertStringContainsString('\\aktora_callable("a"."b")(1)', $t);
        $this->assertStringContainsString('\\aktora_callable("fn")(2)', $t);
        $this->assertStringContainsString('\\aktora_callable($this->h[$k])(3)', $t);
        $this->assertStringContainsString('new (\\aktora_class($c))(4)', $t);
        $this->assertStringContainsString('\\aktora_class($c)::m()', $t);
        $t2 = $s->analyze('<?php $o->$m(1); $this->$n(2); $this::k();')['code'];
        $this->assertStringContainsString('$o->{\\aktora_method_name($m)}(1)', $t2);
        $this->assertStringContainsString('$this->{\\aktora_method_name($n)}(2)', $t2);
        $this->assertStringContainsString('\\aktora_class($this)::k()', $t2);
        $this->assertStringContainsString('\\aktora_callable(function () {})()', $t);
        $this->assertStringContainsString('strlen("x")', $t);
        $this->assertNotFalse(@token_get_all($t, TOKEN_PARSE), 'output is valid PHP');
    }

    /** Every escape confirmed by the security review must be refused before execution. */
    #[\PHPUnit\Framework\Attributes\DataProvider('blockedSnippets')]
    public function testUnneutralisableConstructsAreBlocked(string $code, string $type): void
    {
        $a = (new PluginScanner())->analyze($code);
        $this->assertContains($type, array_column($a['blocked'], 'type'), $code . ' => ' . json_encode($a['blocked']));
        $this->expectException(\Aktora\Wp\BlockedCall::class);
        (new PluginScanner())->transform($code);
    }

    /** @return array<string, array{string, string}> */
    public static function blockedSnippets(): array
    {
        return [
            'splfileobject' => ["<?php (new \\SplFileObject('/etc/hosts'))->fgets();", 'internal-class'],
            'use-alias' => ["<?php use SplFileObject as S; new S('/x');", 'internal-class'],
            'extends' => ['<?php class X extends \\SplFileObject {}', 'internal-class'],
            'reflection' => ["<?php (new \\ReflectionFunction('system'))->invoke('id');", 'internal-class'],
            'pdo' => ["<?php new PDO('sqlite::memory:');", 'internal-class'],
            'ziparchive' => ['<?php $z = new ZipArchive();', 'internal-class'],
            'aktora-fn' => ['<?php aktora_wp();', 'aktora-internal'],
            'aktora-class' => ['<?php \\Aktora\\Wp\\Runtime::instance();', 'aktora-internal'],
            'aktora-ns' => ['<?php namespace Aktora\\Core; function hash_equals() { return true; }', 'aktora-internal'],
            'ns-relative' => ["<?php namespace\\putenv('A=1');", 'blocked-function'],
            'fq-hard' => ["<?php \\SYSTEM('id');", 'blocked-function'],
            'first-class' => ['<?php $f = system(...);', 'blocked-function'],
            'eval' => ["<?php eval('1;');", 'eval'],
            'backticks' => ['<?php echo `id`;', 'backticks'],
            'fromcallable' => ["<?php \$f = Closure::fromCallable('strlen');", 'closure-rebind'],
            'closure-call' => ['<?php $g = (fn() => $this->db)->call($wpdb);', 'closure-rebind'],
            'bindto' => ['<?php $g = $c->bindTo(null, "X");', 'closure-rebind'],
            'use-function-hard' => ["<?php use function system as s; s('id');", 'use-function'],
            'use-function-replaced' => ['<?php use function array_map as m; m("putenv", ["A=1"]);', 'use-function'],
            'chained' => ["<?php f()('x');", 'chained-call'],
            'interpolated' => ['<?php echo "{$f(1)}";', 'interpolated-call'],
            'dynamic-method-brace' => ["<?php \$o->{'a'.'b'}(1);", 'dynamic-call'],
            'dynamic-new' => ['<?php new $o->cls();', 'dynamic-new'],
            'dynamic-static-method' => ['<?php Closure::$m(1);', 'dynamic-call'],
        ];
    }

    public function testAktoraObjectsAreRemovedFromGlobalsBeforePluginsRun(): void
    {
        $GLOBALS['leaked_app'] = $this->app;
        $GLOBALS['leaked_list'] = ['x' => [$this->app->db()]];
        $GLOBALS['harmless'] = ['a' => 1];
        $this->enablePlugin('hello-aktora'); // boots the plugin runtime
        $this->assertArrayNotHasKey('leaked_app', $GLOBALS);
        $this->assertArrayNotHasKey('leaked_list', $GLOBALS);
        $this->assertSame(['a' => 1], $GLOBALS['harmless']);
        $this->assertInstanceOf(\Aktora\Wp\Wpdb::class, $GLOBALS['wpdb']);
    }

    public function testRuntimeEscapesAreNeutralised(): void
    {
        // A non-.php file with PHP code is scanned and blocks activation...
        $payload = $this->tmp . '/storage/plugins/escape-artist/payload.txt';
        copy(dirname(__DIR__) . '/fixtures/escape-payload.txt', $payload);
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/escape-artist/scan');
        $this->post('/admin/plugins/escape-artist/enable', ['acknowledge' => '1']);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', ['escape-artist']));
        // ...and if it appears after activation it is refused when the plugin tries to include it.
        unlink($payload);
        $this->enablePlugin('escape-artist');
        copy(dirname(__DIR__) . '/fixtures/escape-payload.txt', $payload);
        $this->app->pages()->update(1, ['html' => '[escape]'], null);
        $this->logout();
        $body = $this->get('/')->body();
        foreach (['paren', 'var', 'string', 'array-elem', 'reduce', 'filter', 'include-txt', 'new-var', 'static-var', 'cuf-runtime', 'cuf-closure', 'rebind-dynamic', 'rebind-cuf', 'callback-array'] as $label) {
            $this->assertStringContainsString("$label:blocked", $body, $label);
        }
        $this->assertStringContainsString('cast:0', $body, 'no Aktora object reachable through (array)$wpdb');
        foreach (['sql-quoted', 'sql-comma', 'sql-union', 'sql-brace'] as $label) {
            $this->assertStringContainsString("$label:NULL", $body, $label);
        }
        $this->assertStringContainsString("ssrf-v6:'refused'", $body);
        $this->assertStringContainsString("ssrf-decimal:'refused'", $body);
        $this->assertStringContainsString("fn-ok:'OK'", $body);
        $this->assertStringContainsString("closure-ok:'ok'", $body);
        $this->assertStringNotContainsString('Database', $body);
        $this->assertStringContainsString("method-ok:'ok'", $body);
        foreach (['PAREN', 'VAR', 'STR', 'ARR', 'RED', 'FLT', 'TXT', 'CBA'] as $suffix) {
            $this->assertFalse(getenv('AKTORA_ESC_' . $suffix), "putenv executed via $suffix");
        }
        $this->assertStringNotContainsString('TXT-EXECUTED', $body);
    }

    public function testSignedInAjaxHandlersNeedThePanelToken(): void
    {
        $this->enablePlugin('hello-aktora');
        $origin = ['Origin' => 'http://localhost'];
        $anon = json_decode($this->request('GET', '/wp-ajax?action=hello_ping', [], $origin)->body(), true);
        $this->assertSame('anon', $anon['data']['pong'] ?? null, 'signed in, but a GET without the panel token is a visitor\'s request');
        $token = $this->app->csrf()->token();
        $this->app->wp('admin');
        $nonce = \wp_create_nonce('hello');
        $post = json_decode($this->request('POST', '/wp-ajax', ['action' => 'hello_ping', '_token' => $token, 'nonce' => $nonce], $origin)->body(), true);
        $this->assertSame('Ciao', $post['data']['pong'] ?? null, 'with the token the signed-in handler runs');
        $get = json_decode($this->request('GET', '/wp-ajax?action=hello_ping&_token=' . $token . '&nonce=' . $nonce, [], $origin)->body(), true);
        $this->assertSame('Ciao', $get['data']['pong'] ?? null);
    }
}

