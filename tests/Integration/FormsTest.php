<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Forms\FormFields;
use Aktora\Forms\Mailer;
use Aktora\Forms\Turnstile;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class FormsTest extends AppTestCase
{
    /** @var list<array{to:string,subject:string,body:string,headers:string}> */
    private array $sent = [];
    private bool $turnstileOk = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->setService('mailer', new Mailer('noreply@example.com', 'Test', function (string $to, string $subject, string $body, string $headers): bool {
            $this->sent[] = compact('to', 'subject', 'body', 'headers');
            return true;
        }));
        $this->app->setService('turnstile', new Turnstile(fn(string $url, array $post) => json_encode(['success' => $this->turnstileOk && $post['response'] === 'good-token'])));
        $this->app->settings()->set('turnstile_site_key', '1x00000000000000000000AA');
        $this->app->settings()->set('turnstile_secret', $this->app->crypto()->encrypt('1x0000000000000000000000000000000AA'));
    }

    private function createForm(array $overrides = []): int
    {
        $this->loginAs($this->createUser(Roles::EDITOR));
        $r = $this->post('/admin/forms', $overrides + [
            'name' => 'Contatti', 'slug' => 'contatti', 'fields' => FormFields::example(),
            'recipients' => 'info@example.com, sales@example.com', 'subject' => 'Nuovo contatto',
            'success_message' => 'Grazie!', 'success_url' => '', 'honeypot' => 'website',
            'turnstile' => '1', 'store' => '1', 'active' => '1',
        ]);
        $this->assertSame(303, $r->status(), strip_tags($r->body()));
        $this->logout();
        return (int)$this->app->forms()->findBySlug($overrides['slug'] ?? 'contatti')['id'];
    }

    /** @param array<string,string> $data */
    private function submit(array $data, array $headers = [], string $ip = '127.0.0.1'): \Aktora\Core\Response
    {
        return $this->request('POST', '/forms/contatti', $data, $headers + ['Origin' => 'http://localhost'], [], $ip);
    }

    private function goodData(): array
    {
        return ['nome' => 'Mario', 'email' => 'mario@example.com', 'telefono' => '+39 333 1234567', 'motivo' => 'Preventivo', 'messaggio' => "Ciao,\nvorrei un preventivo.", 'privacy' => '1', 'cf-turnstile-response' => 'good-token'];
    }

    public function testAdminValidation(): void
    {
        $this->loginAs($this->createUser(Roles::EDITOR));
        $r = $this->post('/admin/forms', ['name' => '', 'slug' => 'Bad Slug', 'fields' => 'not json', 'recipients' => 'nope', 'store' => '0']);
        $this->assertSame(422, $r->status());
        $this->assertSame(0, $this->app->forms()->count());

        $r = $this->post('/admin/forms', ['name' => 'X', 'slug' => 'x', 'fields' => json_encode([['name' => '_token', 'type' => 'text']]), 'store' => '1']);
        $this->assertSame(422, $r->status(), 'reserved field name');
        $r = $this->post('/admin/forms', ['name' => 'X', 'slug' => 'x', 'fields' => json_encode([['name' => 'website', 'type' => 'text']]), 'honeypot' => 'website', 'store' => '1']);
        $this->assertSame(422, $r->status(), 'honeypot clashes with a field');
        $r = $this->post('/admin/forms', ['name' => 'X', 'slug' => 'x', 'fields' => json_encode([['name' => 'nome', 'type' => 'text']]), 'success_url' => 'javascript:alert(1)', 'store' => '1']);
        $this->assertSame(422, $r->status(), 'unsafe redirect');
    }

    public function testViewerCannotManageForms(): void
    {
        $this->loginAs($this->createUser(Roles::VIEWER, 'viewer'));
        $this->assertSame(403, $this->get('/admin/forms')->status());
    }

    public function testHappyPathStoresAndEmails(): void
    {
        $id = $this->createForm();
        $r = $this->submit($this->goodData());
        $this->assertSame(200, $r->status());
        $this->assertStringContainsString('Grazie!', $r->body());

        $rows = $this->app->forms()->submissions($id);
        $this->assertCount(1, $rows);
        $this->assertSame('Mario', $rows[0]['fields']['nome']);
        $this->assertSame('sì', $rows[0]['fields']['privacy']);

        $this->assertCount(1, $this->sent);
        $this->assertSame('info@example.com, sales@example.com', $this->sent[0]['to']);
        $this->assertStringContainsString('Reply-To: mario@example.com', $this->sent[0]['headers']);
        $this->assertStringContainsString('Messaggio: Ciao,', $this->sent[0]['body']);
        $this->assertSame('Nuovo contatto', mb_decode_mimeheader($this->sent[0]['subject']), 'plain ASCII travels as it is, anything else as encoded words');
    }

    public function testJsonResponseForFetchClients(): void
    {
        $this->createForm();
        $r = $this->submit(['nome' => '', 'email' => 'bad', 'cf-turnstile-response' => 'good-token'], ['Accept' => 'application/json']);
        $this->assertSame(422, $r->status());
        $json = json_decode($r->body(), true);
        $this->assertFalse($json['ok']);
        $this->assertArrayHasKey('nome', $json['errors']);
        $this->assertArrayHasKey('email', $json['errors']);
        $this->assertArrayHasKey('messaggio', $json['errors']);

        $r = $this->submit($this->goodData(), ['Accept' => 'application/json']);
        $this->assertSame(200, $r->status());
        $this->assertTrue(json_decode($r->body(), true)['ok']);
    }

    public function testHoneypotFakesSuccessWithoutStoring(): void
    {
        $id = $this->createForm();
        $r = $this->submit($this->goodData() + ['website' => 'http://spam.example']);
        $this->assertSame(200, $r->status());
        $this->assertSame(0, $this->app->forms()->countSubmissions($id));
        $this->assertCount(0, $this->sent);
    }

    public function testTurnstileRequiredAndVerified(): void
    {
        $id = $this->createForm();
        $r = $this->submit(['cf-turnstile-response' => 'bad-token'] + $this->goodData());
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('anti-spam', $r->body());
        $this->assertSame(0, $this->app->forms()->countSubmissions($id));

        $r = $this->submit(array_diff_key($this->goodData(), ['cf-turnstile-response' => 1]));
        $this->assertSame(422, $r->status(), 'missing token');

        $this->turnstileOk = false;
        $this->assertSame(422, $this->submit($this->goodData())->status(), 'verifier says no');
    }

    public function testCrossSiteAndRateLimit(): void
    {
        $id = $this->createForm();
        $r = $this->request('POST', '/forms/contatti', $this->goodData(), ['Origin' => 'https://evil.example']);
        $this->assertSame(403, $r->status());
        $r = $this->request('POST', '/forms/contatti', $this->goodData(), []);
        $this->assertSame(403, $r->status(), 'no origin/referer');

        for ($i = 0; $i < 10; $i++) {
            $this->submit($this->goodData(), [], '203.0.113.5');
        }
        $this->assertSame(429, $this->submit($this->goodData(), [], '203.0.113.5')->status());
        $this->assertSame(200, $this->submit($this->goodData(), [], '203.0.113.6')->status());
        $this->assertSame(11, $this->app->forms()->countSubmissions($id));
    }

    public function testInactiveOrUnknownForm(): void
    {
        $id = $this->createForm();
        $this->assertSame(404, $this->request('POST', '/forms/nope', [], ['Origin' => 'http://localhost'])->status());
        $this->app->forms()->update($id, ['active' => 0]);
        $this->assertSame(404, $this->submit($this->goodData())->status());
    }

    public function testFieldValidationRules(): void
    {
        [$fields] = FormFields::parse(FormFields::example());
        [, $errors] = FormFields::validate($fields, ['nome' => str_repeat('a', 101), 'email' => 'x@y.z', 'telefono' => 'abc', 'motivo' => 'Hack', 'messaggio' => 'ok', 'privacy' => '']);
        $this->assertSame(['nome', 'telefono', 'motivo', 'privacy'], array_keys($errors));
        [$values, $errors] = FormFields::validate($fields, ['nome' => "Mario\nRossi", 'email' => 'm@example.com', 'messaggio' => "a\r\nb\x00c", 'privacy' => 'on']);
        $this->assertArrayHasKey('nome', $errors, 'newline in single-line field');
        $this->assertSame("a\nb" . "c", $values['messaggio'], 'CR normalised, NUL stripped');
    }

    public function testSubmissionsPageExportAndDelete(): void
    {
        $id = $this->createForm();
        $this->submit(['nome' => '=HYPERLINK("http://x")'] + $this->goodData());
        $this->loginAs($this->createUser(Roles::EDITOR, 'editor2'));
        $page = $this->get('/admin/forms/' . $id . '/submissions');
        $this->assertSame(200, $page->status());
        $this->assertStringContainsString('=HYPERLINK', $page->body());
        $this->assertStringContainsString('&quot;http://x&quot;', $page->body(), 'escaped');
        $this->assertStringContainsString('Nuovo', $page->body(), 'unread until opened');
        $this->assertStringContainsString('Rispondi', $page->body());

        // A stored address that is not an email never becomes a link; answers to removed fields stay visible.
        $this->app->forms()->addSubmission($id, ['nome' => '<b>x</b>', 'email' => 'javascript:alert(1)//@x', 'vecchio' => 'ancora qui'], '127.0.0.1', 'ua');
        $body = $this->get('/admin/forms/' . $id . '/submissions')->body();
        $this->assertStringNotContainsString('<b>x</b>', $body);
        $this->assertStringNotContainsString('mailto:javascript', $body);
        $this->assertStringContainsString('ancora qui', $body);
        $this->assertStringNotContainsString('badge-ok">Nuovo', $this->get('/admin/forms/' . $id . '/submissions')->body(), 'marked read once seen');

        $csv = $this->get('/admin/forms/' . $id . '/export');
        $this->assertSame('text/csv; charset=utf-8', $csv->header('Content-Type'));
        $this->assertStringContainsString("'=HYPERLINK", $csv->body(), 'formula neutralised');

        $sid = $this->app->forms()->submissions($id)[0]['id'];
        $this->post('/admin/forms/' . $id . '/submissions/' . $sid . '/delete');
        $this->assertSame(1, $this->app->forms()->countSubmissions($id));
        $this->post('/admin/forms/' . $id . '/delete');
        $this->assertSame(0, $this->app->forms()->count());
    }

    public function testTurnstileOnLogin(): void
    {
        $this->createUser(Roles::EDITOR, 'editor', 'CorrectHorse-Battery-9');
        $this->app->settings()->set('turnstile_on_login', '1');
        $page = $this->get('/admin/login');
        $this->assertStringContainsString('cf-turnstile', $page->body());
        $this->assertStringContainsString('https://challenges.cloudflare.com', (string)$page->header('Content-Security-Policy'));
        $this->assertSame(422, $this->post('/admin/login', ['login' => 'editor', 'password' => 'CorrectHorse-Battery-9'])->status());
        $this->assertRedirectTo('/admin', $this->post('/admin/login', ['login' => 'editor', 'password' => 'CorrectHorse-Battery-9', 'cf-turnstile-response' => 'good-token']));
    }

    public function testSettingsStoreSecretEncrypted(): void
    {
        $adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($adminId);
        $r = $this->post('/admin/settings', ['site_name' => 'S', 'home_slug' => 'home', 'turnstile_site_key' => '0x4AAAAAAAAAAAAAAAAAAAAA', 'turnstile_secret' => '0x4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAB', 'mail_from' => 'noreply@example.com']);
        $this->assertSame(303, $r->status(), strip_tags($r->body()));
        $this->assertNotSame('0x4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAB', $this->app->settings()->get('turnstile_secret'));
        $this->assertSame('0x4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAB', $this->app->turnstileSecret());
        $this->assertStringNotContainsString('0x4AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAB', $this->get('/admin/settings')->body(), 'secret never echoed back');
    }

    /** Without JavaScript the error page names each field by the label the visitor saw (WCAG 3.3.1). */
    public function testErrorPageUsesTheFieldLabels(): void
    {
        $this->createForm(['turnstile' => '0']);
        $this->logout();
        $data = $this->goodData();
        unset($data['privacy']);
        $r = $this->submit($data);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('Accetto la privacy policy:', $r->body());
        $this->assertStringNotContainsString('privacy:', $r->body());
    }
}
