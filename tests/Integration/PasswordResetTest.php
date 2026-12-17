<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Forms\Mailer;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class PasswordResetTest extends AppTestCase
{
    /** @var list<array{to:string, subject:string, body:string}> */
    private array $mails = [];
    private int $editorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editorId = $this->createUser(Roles::EDITOR, 'mario');
        $this->app->settings()->set('site_url', 'https://www.example.it');
        $this->app->settings()->set('smtp_enabled', '1');
        $this->app->settings()->set('smtp_host', 'smtp.example.it');
        $this->app->setService('mailer', new Mailer('noreply@example.it', 'Sito', function (string $to, string $subject, string $body): bool {
            $this->mails[] = ['to' => $to, 'subject' => (string)mb_decode_mimeheader($subject), 'body' => $body];
            return true;
        }));
    }

    private function forgot(string $login, array $headers = []): \Aktora\Core\Response
    {
        $this->get('/admin/forgot');
        $r = $this->request('POST', '/admin/forgot', ['_token' => $this->app->csrf()->token(), 'login' => $login], $headers);
        $this->app->runDeferred();
        return $r;
    }

    private function tokenFromMail(int $index = -1): string
    {
        $mail = array_slice($this->mails, $index, 1)[0] ?? ['body' => ''];
        preg_match('#/admin/reset/([A-Za-z0-9_-]{43})#', $mail['body'], $m);
        return $m[1] ?? '';
    }

    private function resetWith(string $token, string $password, ?string $confirm = null): \Aktora\Core\Response
    {
        $this->get('/admin/reset/' . $token);
        return $this->post('/admin/reset', ['new_password' => $password, 'confirm_password' => $confirm ?? $password]);
    }

    public function testUnavailableWithoutMailServerOrSiteAddress(): void
    {
        $this->app->settings()->set('smtp_enabled', '0');
        $this->assertStringNotContainsString('Password dimenticata?', $this->get('/admin/login')->body());
        $this->assertStringContainsString('non è attivo', $this->get('/admin/forgot')->body());
        $this->forgot('mario');
        $this->assertSame([], $this->mails);
        $this->app->settings()->set('smtp_enabled', '1');
        $this->assertStringContainsString('Password dimenticata?', $this->get('/admin/login')->body());
    }

    public function testFullResetFlow(): void
    {
        $mcpToken = $this->app->tokens()->create($this->editorId, 'claude', ['pages:read'], null)['token'];
        $this->assertNotNull($this->app->tokens()->findUsable($mcpToken));
        sleep(1); // credentials changed after the token was created, not in the same second
        $known = $this->forgot('mario@example.com');
        $unknown = $this->forgot('nessuno@example.com');
        $strip = static fn(string $html): string => (string)preg_replace('/name="_token" value="[^"]*"|nonce="[^"]*"/', '', $html);
        $this->assertSame($strip($known->body()), $strip($unknown->body()), 'no way to tell whether the account exists');
        $this->assertCount(1, $this->mails);
        $this->assertSame('mario@example.com', $this->mails[0]['to']);
        $token = $this->tokenFromMail();
        $this->assertStringContainsString('https://www.example.it/admin/reset/' . $token, $this->mails[0]['body']);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {password_resets} WHERE token_hash = ?', [$token]), 'only the hash is stored');

        $open = $this->get('/admin/reset/' . $token);
        // Not an HTTP redirect: from a webmail the session cookie would not follow it (sameSiteHop).
        $this->assertSame(200, $open->status());
        $this->assertStringContainsString('content="0;url=/admin/reset"', $open->body());
        $this->assertStringContainsString('Account <strong>mario</strong>', $this->get('/admin/reset')->body());
        $this->assertSame(422, $this->post('/admin/reset', ['new_password' => 'Una-Frase-Lunga-2026', 'confirm_password' => 'diversa'])->status());
        $this->assertSame(422, $this->post('/admin/reset', ['new_password' => 'corta', 'confirm_password' => 'corta'])->status());
        $done = $this->post('/admin/reset', ['new_password' => 'Una-Frase-Lunga-2026', 'confirm_password' => 'Una-Frase-Lunga-2026']);
        $this->assertRedirectTo('/admin/login', $done);

        $user = $this->app->users()->find($this->editorId);
        $this->assertTrue($this->app->hasher()->verify('Una-Frase-Lunga-2026', (string)$user['password_hash']));
        $this->assertNotNull($user['auth_changed_at'], 'sessions and assistant tokens invalidated');
        $this->assertNull($this->app->tokens()->findUsable($mcpToken), 'assistant token no longer valid');
        $this->app->runDeferred();
        $this->assertStringContainsString('cambiata', end($this->mails)['subject']);

        $this->assertSame(410, $this->resetWith($token, 'Altra-Frase-Lunga-2026')->status(), 'single use');
    }

    public function testLinksExpireAndOnlyTheNewestWorks(): void
    {
        $this->forgot('mario');
        $first = $this->tokenFromMail();
        $this->forgot('mario');
        $second = $this->tokenFromMail();
        $this->assertNotSame($first, $second);
        $this->assertSame(410, $this->resetWith($first, 'Una-Frase-Lunga-2026')->status());
        $this->app->db()->run('UPDATE {password_resets} SET expires_at = ?', [gmdate('Y-m-d H:i:s', time() - 1)]);
        $this->assertSame(410, $this->resetWith($second, 'Una-Frase-Lunga-2026')->status());
        $this->assertSame(410, $this->get('/admin/reset')->status() === 410 ? 410 : 0);
    }

    public function testRequestsAreLimited(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->forgot('mario');
        }
        $this->assertCount(3, $this->mails, 'at most three links an hour per account');
        $other = $this->createUser(Roles::EDITOR, 'luigi');
        $this->forgot('luigi');
        $this->forgot('luigi');
        $this->assertCount(4, $this->mails, 'and five requests an hour per IP');
        $this->assertGreaterThan(0, $other);
    }

    public function testTheLinkNeverUsesTheRequestHost(): void
    {
        $this->forgot('mario', ['Host' => 'evil.example']);
        $this->assertStringContainsString('https://www.example.it/admin/reset/', $this->mails[0]['body']);
        $this->assertStringNotContainsString('evil', $this->mails[0]['body']);
    }

    public function testAdministratorsNeedTwoFactor(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'capo');
        $this->forgot('capo');
        $this->assertCount(1, $this->mails);
        $this->assertSame('', $this->tokenFromMail(), 'no link');
        $this->assertStringContainsString('chiedi a un altro amministratore', $this->mails[0]['body']);

        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('JBSWY3DPEHPK3PXP')]);
        $this->forgot('capo');
        $token = $this->tokenFromMail();
        $this->assertNotSame('', $token);
        $this->assertStringContainsString('codice della verifica in due passaggi', end($this->mails)['body']);
        $this->assertRedirectTo('/admin/login', $this->resetWith($token, 'Una-Frase-Lunga-2026'));
        $this->logout();
        $result = $this->app->auth()->attemptPassword('capo', 'Una-Frase-Lunga-2026', \Aktora\Core\Request::fromGlobals(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/login', 'REMOTE_ADDR' => '127.0.0.1'], [], [], [], []));
        $this->assertSame('2fa', $result['status'], 'the reset does not skip two-factor authentication');
    }

    public function testAdministratorSendsALinkFromUsers(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'capo');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        $this->assertStringContainsString('Invia link per reimpostare la password', $this->get('/admin/users/' . $this->editorId . '/edit')->body());
        $this->post('/admin/users/' . $this->editorId . '/send-reset');
        $this->app->runDeferred();
        $this->assertStringContainsString('Un amministratore', $this->mails[0]['body']);
        $this->assertNotSame('', $this->tokenFromMail());

        $other = $this->createUser(Roles::ADMIN, 'vice');
        $r = $this->post('/admin/users/' . $other . '/send-reset');
        $this->assertRedirectTo('/admin/users/' . $other . '/edit', $r);
        $this->app->runDeferred();
        $this->assertCount(1, $this->mails, 'not for an administrator without two-factor authentication');

        $this->loginAs($this->editorId);
        $this->assertSame(403, $this->post('/admin/users/' . $admin . '/send-reset')->status());
    }

    public function testChangingCredentialsCancelsPendingLinks(): void
    {
        $this->forgot('mario');
        $token = $this->tokenFromMail();
        $this->app->auth()->invalidateSessions($this->editorId);
        $this->assertSame(410, $this->resetWith($token, 'Una-Frase-Lunga-2026')->status());
    }

    public function testAdministratorButtonIsLimitedToo(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'capo');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/users/' . $this->editorId . '/send-reset');
        }
        $this->app->runDeferred();
        $this->assertCount(3, $this->mails);
    }
}
