<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Forms\FormFields;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class FormBuilderTest extends AppTestCase
{
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR);
    }

    /** @param array<string,mixed> $over */
    private function createForm(array $over = []): int
    {
        return $this->app->forms()->create($over + [
            'name' => 'Contatti', 'slug' => 'contatti',
            'fields' => (string)json_encode([
                ['name' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true, 'width' => 'half', 'placeholder' => 'Mario "Rossi"'],
                ['name' => 'motivo', 'label' => 'Motivo', 'type' => 'radio', 'options' => ['Preventivo', 'Altro'], 'required' => true],
                ['name' => 'giorno', 'label' => 'Giorno', 'type' => 'date', 'help' => 'Quando preferisci'],
            ]),
            'recipients' => '', 'subject' => '', 'success_message' => 'Grazie', 'success_url' => '', 'turnstile' => 0, 'honeypot' => 'website',
            'store' => 1, 'active' => 1, 'css' => '.aktora-form--contatti{gap:2rem}', 'submit_label' => 'Manda <ora>', 'placement' => 'none', 'position' => 'bottom',
        ]);
    }

    public function testFieldDefinitionsNewTypesAndAttributes(): void
    {
        [$fields, $errors] = FormFields::parse((string)json_encode([
            ['name' => 'a', 'type' => 'radio', 'options' => [' Uno ', '', 'Uno', 'Due']],
            ['name' => 'b', 'type' => 'date'],
            ['name' => 'c', 'type' => 'textarea', 'width' => 'half', 'placeholder' => 'scrivi', 'help' => 'aiuto'],
            ['name' => 'd', 'type' => 'hidden', 'required' => true, 'value' => 'home', 'help' => 'x'],
            ['name' => 'e', 'type' => 'checkbox', 'placeholder' => 'non serve'],
        ]));
        $this->assertSame([], $errors);
        $this->assertSame(['Uno', 'Due'], $fields[0]['options'], 'trimmed, deduplicated, empty dropped');
        $this->assertSame('full', $fields[2]['width'], 'a long text always takes the whole row');
        $this->assertSame(['scrivi', 'aiuto'], [$fields[2]['placeholder'], $fields[2]['help']]);
        $this->assertFalse($fields[3]['required'], 'a hidden field cannot be required');
        $this->assertSame(['home', ''], [$fields[3]['value'], $fields[3]['help']]);
        $this->assertSame('', $fields[4]['placeholder']);
        [, $errors] = FormFields::parse('[{"name":"x","type":"radio","options":[]}]');
        $this->assertNotSame([], $errors);
        [, $errors] = FormFields::parse((string)json_encode([['name' => 'x', 'type' => 'select', 'options' => range(1, 201)]]));
        $this->assertNotSame([], $errors, 'choice lists are capped');

        [$values, $errors] = FormFields::validate($fields, ['a' => 'Due', 'b' => '2026-02-30']);
        $this->assertSame('Due', $values['a']);
        $this->assertArrayHasKey('b', $errors);
        [, $errors] = FormFields::validate($fields, ['a' => 'Tre', 'b' => '2026-02-28']);
        $this->assertSame(['a'], array_keys($errors));
    }

    public function testMarkupIsStylableAndEscaped(): void
    {
        $id = $this->createForm();
        $html = \Aktora\Pages\Composer::formHtml($this->app, (array)$this->app->forms()->find($id), '');
        $this->assertStringContainsString('class="aktora-form aktora-form--contatti"', $html);
        $this->assertStringContainsString('class="aktora-field aktora-field--text aktora-field--half"', $html);
        $this->assertStringContainsString('placeholder="Mario &quot;Rossi&quot;"', $html);
        $this->assertStringContainsString('<span class="aktora-req" aria-hidden="true">*</span>', $html);
        $this->assertStringContainsString('<fieldset class="aktora-choices">', $html);
        $this->assertStringContainsString('aria-describedby="f-contatti-giorno-help"', $html);
        $this->assertStringContainsString('<small class="aktora-help" id="f-contatti-giorno-help">Quando preferisci</small>', $html);
        $this->assertStringContainsString('<button type="submit" class="aktora-submit">Manda &lt;ora&gt;</button>', $html);
    }

    public function testTagInPageWithCssInactiveAndUnknown(): void
    {
        $id = $this->createForm();
        $this->app->pages()->create(['title' => 'Contatti', 'slug' => 'contatti', 'status' => 'published', 'html' => '<h1>Scrivici</h1><!--form:contatti--><!--form:fantasma-->', 'css' => '.mio{}', 'lang' => 'it'], $this->editorId);
        $body = $this->get('/contatti')->body();
        $this->assertStringContainsString('<h1>Scrivici</h1><form method="post" action="/forms/contatti"', $body);
        $this->assertMatchesRegularExpression('#\.aktora-form--contatti\{gap:2rem\}\s*</style>\s*<style>\s*\.mio\{\}#', $body, 'form CSS first, page CSS (its own <style>) can override it');
        $this->assertStringContainsString('<!-- modulo "fantasma" non trovato -->', $body);

        // Saving the form in the panel refreshes the cached pages that show it.
        $this->loginAs($this->editorId);
        $form = (array)$this->app->forms()->find($id);
        $r = $this->post('/admin/forms/' . $id, ['name' => 'Contatti', 'slug' => 'contatti', 'fields' => $form['fields'], 'store' => '1', 'active' => '1', 'honeypot' => 'website', 'css' => '.nuovo{}', 'placement' => 'none', 'position' => 'bottom']);
        $this->assertSame(303, $r->status(), $r->body());
        $this->assertStringContainsString('.nuovo{}', $this->get('/contatti')->body());

        $this->app->forms()->update($id, ['active' => 0]);
        $this->app->pageCache()->clear();
        $body = $this->get('/contatti')->body();
        $this->assertStringNotContainsString('<form', $body);
        $this->assertStringContainsString('<!-- modulo "contatti" disattivato -->', $body);
    }

    public function testAutomaticPlacementOrderAroundHeaderAndFooter(): void
    {
        $this->app->snippets()->create(['name' => 'Header', 'snippet_key' => 'header', 'html' => '<header>H</header>', 'css' => '', 'js' => '', 'placement' => 'all', 'position' => 'top'], $this->editorId);
        $this->app->snippets()->create(['name' => 'Footer', 'snippet_key' => 'footer', 'html' => '<footer>F</footer>', 'css' => '', 'js' => '', 'placement' => 'all', 'position' => 'bottom'], $this->editorId);
        $home = $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<p>corpo</p>', 'lang' => 'it'], $this->editorId);
        $doc = $this->app->pages()->create(['title' => 'Doc', 'slug' => 'doc', 'status' => 'published', 'html' => '<!DOCTYPE html><html><head></head><body><p>doc</p></body></html>', 'lang' => 'it'], $this->editorId);
        $excluded = $this->app->pages()->create(['title' => 'Grazie', 'slug' => 'grazie', 'status' => 'published', 'html' => '<p>grazie</p>', 'lang' => 'it'], $this->editorId);
        $id = $this->createForm(['placement' => 'all', 'position' => 'bottom']);
        $this->app->forms()->setPageIds($id, [$excluded]);

        // Bottom form sits above the footer; header stays on top.
        $this->assertMatchesRegularExpression('#<header>H</header><p>corpo</p><form [^>]*aktora-form--contatti.*</form>\s*<footer>F</footer>#s', $this->get('/')->body());
        $this->assertMatchesRegularExpression('#<body><header>H</header><p>doc</p><form .*</form>\s*<footer>F</footer></body>#s', $this->get('/doc')->body());
        $this->assertStringNotContainsString('<form', $this->get('/grazie')->body());

        // Top: right below the header. A page that writes the tag itself does not get it twice.
        $this->app->forms()->update($id, ['position' => 'top']);
        $this->app->pages()->update($home, ['title' => 'Home', 'html' => '<p>corpo</p><!--form:contatti-->'], $this->editorId);
        $this->app->pageCache()->clear();
        $this->assertMatchesRegularExpression('#<body><header>H</header><form .*</form>\s*<p>doc</p>#s', $this->get('/doc')->body());
        $this->assertSame(1, substr_count($this->get('/')->body(), '<form '));

        // Only the chosen pages; an inactive form never appears.
        $this->app->forms()->update($id, ['placement' => 'pages']);
        $this->app->forms()->setPageIds($id, [$doc]);
        $this->app->pageCache()->clear();
        $this->assertStringContainsString('<form ', $this->get('/doc')->body());
        $this->assertStringNotContainsString('<form ', $this->get('/grazie')->body());
        $this->app->forms()->update($id, ['active' => 0]);
        $this->app->pageCache()->clear();
        $this->assertStringNotContainsString('<form ', $this->get('/doc')->body());

        // Deleting a page or the form cleans the links up.
        $this->app->pages()->delete($doc);
        $this->assertSame([], $this->app->forms()->pageIds($id));
        $this->app->forms()->setPageIds($id, [$home]);
        $this->app->forms()->delete($id);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {form_pages}'));
    }

    public function testPanelCreatePreviewAndSubmit(): void
    {
        $page = $this->app->pages()->create(['title' => 'Contatti', 'slug' => 'contatti-pagina', 'status' => 'published', 'html' => '<p>x</p>', 'lang' => 'it'], $this->editorId);
        $this->loginAs($this->editorId);
        $new = $this->get('/admin/forms/new')->body();
        $this->assertStringContainsString('data-form-builder', $new);
        $this->assertStringContainsString('data-add="radio"', $new);
        $this->assertStringContainsString('.aktora-form--contatti {', $new, 'a new form starts with the base style');

        $fields = (string)json_encode([
            ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'reply_to' => true],
            ['name' => 'quando', 'label' => 'Quando', 'type' => 'date'],
            ['name' => 'tipo', 'label' => 'Tipo', 'type' => 'radio', 'options' => ['A', 'B']],
        ]);
        $post = ['name' => 'Prenota', 'slug' => 'prenota', 'fields' => $fields, 'store' => '1', 'active' => '1', 'honeypot' => 'website', 'submit_label' => 'Prenota ora',
            'css' => '.aktora-form--prenota{color:red}', 'placement' => 'pages', 'position' => 'top', 'pages' => [(string)$page, '999']];

        // Preview of unsaved changes, in a sandbox, without saving anything.
        $p = $this->post('/admin/forms/preview', $post + ['slug' => '']);
        $this->assertSame(200, $p->status(), $p->body());
        $this->assertStringContainsString('Prenota ora', $p->body());
        $this->assertStringContainsString('.aktora-form--prenota{color:red}', $p->body());
        $this->assertStringContainsString('sandbox', (string)$p->header('Content-Security-Policy'));
        $this->assertSame(0, $this->app->forms()->count());
        $bad = $this->post('/admin/forms/preview', ['fields' => '[]'] + $post);
        $this->assertSame(422, $bad->status());

        $this->assertSame(303, $this->post('/admin/forms', $post)->status());
        $form = (array)$this->app->forms()->findBySlug('prenota');
        $this->assertSame(['pages', 'top', 'Prenota ora'], [$form['placement'], $form['position'], $form['submit_label']]);
        $this->assertSame([$page], $this->app->forms()->pageIds((int)$form['id']));
        $this->assertStringContainsString('Prenota ora', $this->get('/contatti-pagina')->body());
        $this->assertSame(200, $this->get('/admin/forms/' . $form['id'] . '/preview')->status());
        $this->assertStringContainsString('&lt;!--form:prenota--&gt;', $this->get('/admin/forms/' . $form['id'] . '/edit')->body());
        $this->assertStringContainsString('✉ Prenota', $this->get('/admin/pages/' . $page . '/edit')->body());

        // The new field types are accepted on submission.
        $this->logout();
        $r = $this->request('POST', '/forms/prenota', ['email' => 'a@example.com', 'quando' => '2026-12-01', 'tipo' => 'B'], ['Origin' => 'http://localhost', 'Accept' => 'application/json']);
        $this->assertSame(200, $r->status(), $r->body());
        $r = $this->request('POST', '/forms/prenota', ['email' => 'a@example.com', 'quando' => 'domani', 'tipo' => 'C'], ['Origin' => 'http://localhost', 'Accept' => 'application/json']);
        $this->assertSame(422, $r->status());
        $this->assertSame(['quando', 'tipo'], array_keys(json_decode($r->body(), true)['errors']));
    }

    public function testMcpShowsTheTag(): void
    {
        $id = $this->createForm(['placement' => 'all', 'position' => 'bottom']);
        $home = $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'status' => 'published', 'html' => '<p>x</p>', 'lang' => 'it'], $this->editorId);
        $t = $this->app->tokens()->create($this->editorId, 't', ['forms:read', 'pages:read'], null)['token'];
        $call = function (string $tool, array $args) use ($t): array {
            $req = Request::fromGlobals(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'SCRIPT_NAME' => '/index.php', 'SERVER_NAME' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $t], [], [], [], [], $this->app->config());
            $req->setRawBody((string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args ?: new \stdClass()]]));
            return json_decode(json_decode($this->app->handle($req)->body(), true)['result']['content'][0]['text'], true);
        };
        $snippet = $call('get_form_snippet', ['id' => $id]);
        $this->assertSame('<!--form:contatti-->', $snippet['tag']);
        $this->assertStringContainsString('aktora-form--contatti', $snippet['html']);
        $this->assertSame(['mode' => 'all', 'position' => 'bottom'], $call('list_forms', [])['items'][0]['automatic']);
        $this->assertSame(['top' => [], 'bottom' => ['contatti']], $call('get_page', ['id' => $home])['automatic_forms']);
    }
}
