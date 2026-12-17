<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Style\SiteStyle;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class SiteStyleTest extends AppTestCase
{
    private int $adminId;
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->editorId = $this->createUser(Roles::EDITOR);
    }

    /** @param array<string,mixed> $extra */
    private function page(string $slug, array $extra = []): int
    {
        $this->loginAs($this->editorId);
        $this->post('/admin/pages', $extra + ['title' => ucfirst($slug), 'slug' => $slug, 'status' => 'published', 'lang' => 'it', 'html' => '<h1>Ciao</h1>', 'css' => 'h1{color:red}', 'js' => 'pagina();']);
        $this->logout();
        return (int)$this->app->pages()->findBySlug($slug)['id'];
    }

    /** @param array<string,mixed> $style */
    private function saveStyle(array $style): \Aktora\Core\Response
    {
        $this->loginAs($this->adminId);
        $r = $this->post('/admin/style', $style);
        $this->logout();
        return $r;
    }

    private function font(string $visibility = 'public'): int
    {
        return $this->app->mediaRepo()->create(['filename' => '2026/11/' . bin2hex(random_bytes(16)) . '.woff2', 'original_name' => 'Montserrat-Bold.woff2', 'mime' => 'font/woff2', 'size' => 100, 'width' => null, 'height' => null, 'hash' => 'x', 'visibility' => $visibility, 'user_id' => null]);
    }

    public function testPagesAreUnchangedUntilAStyleIsSet(): void
    {
        $this->page('home');
        $html = $this->get('/')->body();
        $this->assertStringNotContainsString(':root{', $html);
        $this->assertSame(1, substr_count($html, '<style>'));
    }

    public function testVariablesBaseStyleAndOrder(): void
    {
        $this->page('home');
        $this->app->db()->insert('snippets', ['snippet_key' => 'footer', 'name' => 'Footer', 'html' => '<footer>f</footer>', 'css' => 'footer{color:blue}', 'js' => 'frammento();', 'created_at' => $this->app->db()->now(), 'updated_at' => $this->app->db()->now()]);
        $this->app->db()->update('pages', ['html' => '<h1>Ciao</h1><!--snippet:footer-->'], ['slug' => 'home']);
        $this->assertSame(303, $this->saveStyle([
            'colors' => ['primario' => '#6C3DF0', 'testo' => '#1a1440', 'link' => ''],
            'levels' => ['testo' => ['family' => 'system-serif', 'weight' => '', 'size' => '18px'], 'h1' => ['family' => '', 'weight' => '800', 'size' => '2,5rem']],
            'css' => '.globale{margin:0}', 'js' => 'globale();',
        ])->status());
        $html = $this->get('/')->body();
        $this->assertStringContainsString(':root{--colore-primario:#6c3df0;--colore-testo:#1a1440;--font-testo:Georgia, "Times New Roman", Times, serif;--dimensione-testo:18px;--peso-h1:800;--dimensione-h1:2.5rem}', $html);
        $this->assertStringNotContainsString('body{', $html, 'base style is off by default');
        $order = [strpos($html, ':root{'), strpos($html, '.globale{'), strpos($html, 'footer{color:blue}'), strpos($html, 'h1{color:red}')];
        $this->assertSame($order, array_values(array_filter($order)) === $order ? $order : [], 'all present');
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order, 'variables, global CSS, snippet CSS, page CSS');
        $this->assertLessThan(strpos($html, 'pagina();'), strpos($html, 'globale();'));

        $this->saveStyle(['colors' => ['primario' => '#6c3df0', 'testo' => '#1a1440'], 'levels' => ['h1' => ['weight' => '800']], 'base' => '1']);
        $html = $this->get('/')->body();
        $this->assertStringContainsString('body{color:var(--colore-testo)}', $html);
        $this->assertStringContainsString('h1{font-weight:var(--peso-h1)}', $html);
        $this->assertStringContainsString('{background-color:var(--colore-primario)}', $html, 'buttons');
        $this->assertStringNotContainsString('h2{', $html, 'nothing written for levels left empty');
    }

    public function testPagesCanOptOut(): void
    {
        $this->page('landing', ['no_site_style' => '1']);
        $this->saveStyle(['colors' => ['primario' => '#123456'], 'js' => 'globale();']);
        $html = $this->get('/landing')->body();
        $this->assertStringNotContainsString('--colore-primario', $html);
        $this->assertStringNotContainsString('globale();', $html);
        $this->assertSame(1, (int)$this->app->pages()->findBySlug('landing')['no_site_style']);
    }

    public function testFontsFromMedia(): void
    {
        $this->page('home');
        $public = $this->font();
        $private = $this->font('private');
        $this->saveStyle([
            'fonts' => [['media' => (string)$public, 'family' => 'Montserrat', 'weight' => '700', 'style' => 'italic'], ['media' => (string)$private, 'family' => 'Segreto', 'weight' => '400']],
            'levels' => ['h1' => ['family' => 'Montserrat'], 'h2' => ['family' => 'Segreto']],
        ]);
        $html = $this->get('/')->body();
        $v = $this->app->mediaVariants()->version((array)$this->app->mediaRepo()->find($public));
        $this->assertStringContainsString('@font-face{font-family:"Montserrat";src:url("/media/' . $public . '/montserrat-bold.woff2?v=' . $v . '") format("woff2");font-weight:700;font-style:italic;font-display:swap}', $html);
        $this->assertStringContainsString('--font-h1:"Montserrat", system-ui', $html);
        $this->assertStringNotContainsString('Segreto', $html, 'a private file cannot be served to visitors');
    }

    public function testValidationRejectsWhatCouldBreakTheCss(): void
    {
        [, $errors] = SiteStyle::normalize([
            'colors' => ['primario' => 'red;}body{display:none'],
            'fonts' => [['media' => '1', 'family' => 'Mont"serrat;}']],
            'levels' => ['h1' => ['family' => 'Inesistente', 'size' => 'calc(1px)'], 'h2' => ['weight' => '1000']],
            'css' => str_repeat('a', SiteStyle::CODE_MAX + 1),
        ]);
        $this->assertCount(5, $errors);
        $r = $this->saveStyle(['colors' => ['primario' => 'rosso']]);
        $this->assertSame(422, $r->status());
        $this->assertCount(0, $this->app->siteStyle()->history());
    }

    public function testGlobalCodeCannotLeaveItsElement(): void
    {
        $this->page('home');
        $this->saveStyle(['css' => 'a{}</style><script>alert(1)</script>', 'js' => 'x();</script><script>alert(2)</script>']);
        $html = $this->get('/')->body();
        $this->assertStringNotContainsString('</style><script>alert(1)', $html);
        $this->assertStringNotContainsString('</script><script>alert(2)', $html);
    }

    public function testPermissionsPreviewHistoryAndCache(): void
    {
        $this->page('home');
        $this->loginAs($this->editorId);
        $this->assertSame(403, $this->get('/admin/style')->status());
        $this->loginAs($this->adminId, false);
        $this->assertSame(200, $this->get('/admin/style')->status());
        $this->assertSame(403, $this->post('/admin/style', ['colors' => ['primario' => '#111111']])->status(), 'saving needs the password');

        $preview = $this->post('/admin/style/preview', ['colors' => ['primario' => '#abcdef'], 'preview_page' => '0', 'js' => 'globale();']);
        $this->assertSame(200, $preview->status());
        $this->assertStringContainsString('--colore-primario:#abcdef', $preview->body());
        $this->assertStringContainsString('sandbox', (string)$preview->header('Content-Security-Policy'), 'global JS runs away from the admin');
        $this->assertCount(0, $this->app->siteStyle()->history(), 'a preview saves nothing');

        $this->get('/');
        $this->saveStyle(['colors' => ['primario' => '#111111']]);
        $this->assertStringContainsString('#111111', $this->get('/')->body(), 'saving clears the page cache');
        $this->saveStyle(['colors' => ['primario' => '#222222']]);
        $first = (int)$this->app->siteStyle()->history()[1]['id'];

        $this->loginAs($this->adminId, false);
        $this->assertSame(403, $this->post('/admin/style/' . $first . '/restore')->status());
        $this->loginAs($this->adminId);
        $this->assertSame(303, $this->post('/admin/style/' . $first . '/restore')->status());
        $this->assertStringContainsString('#111111', $this->get('/')->body());
        $this->assertCount(3, $this->app->siteStyle()->history());
    }

    public function testFullDocumentsKeepTheCodeExactlyAsWritten(): void
    {
        $this->page('doc', ['html' => '<!DOCTYPE html><html><head><title>T</title></head><body><p>x</p></body></html>', 'css' => '@import url("pagina.css");', 'js' => 'var p = "C:\\\\dir"; "a1".replace(/(\\d)/, "[$1]"); `${1}`;']);
        $this->saveStyle(['css' => '.g{content:"$0 \\\\ $1"}', 'js' => 'globale("$1 \\\\");']);
        $html = $this->get('/doc')->body();
        $this->assertStringContainsString('var p = "C:\\\\dir"; "a1".replace(/(\\d)/, "[$1]"); `${1}`;', $html);
        $this->assertStringContainsString('.g{content:"$0 \\\\ $1"}', $html);
        $this->assertStringContainsString('globale("$1 \\\\");', $html);
        $this->assertMatchesRegularExpression('#<style>\s*@import url\("pagina\.css"\);#', $html, 'the page CSS starts its own stylesheet: @import still works');
    }

    public function testEachLayerIsItsOwnElement(): void
    {
        $this->page('home');
        $this->saveStyle(['css' => '/* commento mai chiuso', 'js' => 'var x = "<!--<script>";']);
        $html = $this->get('/')->body();
        $this->assertSame(2, substr_count($html, '<style>'), 'site and page');
        $this->assertSame(2, substr_count($html, "<script>\n"), 'site and page (the third "<script>" is the text inside the JS string)');
        $this->assertStringContainsString('"<\\!--<script>"', $html, '"<!--" cannot switch the parser into the state where </script> stops working');
        $this->assertStringContainsString('h1{color:red}', $html);
    }

    public function testAssistantSeesOnlyRealVariablesAndUsableFonts(): void
    {
        $private = $this->font('private');
        $this->saveStyle(['css' => ':root{--non-mia:1}', 'fonts' => [['media' => (string)$private, 'family' => 'Segreto']], 'levels' => ['h1' => ['family' => 'Segreto']]]);
        $info = $this->app->siteStyle()->forAssistant();
        $this->assertSame([], $info['variables']);
        $this->assertSame([], $info['fonts']);
    }

    public function testAssistantReadsTheVariables(): void
    {
        $this->saveStyle(['colors' => ['primario' => '#6c3df0'], 'levels' => ['h1' => ['family' => 'system-sans']]]);
        $info = $this->app->siteStyle()->forAssistant();
        $this->assertSame('#6c3df0', $info['variables']['--colore-primario']);
        $this->assertArrayHasKey('--font-h1', $info['variables']);
        $this->assertFalse($info['base_style']);
    }
}
