<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Auth\LoginLink;
use Aktora\Forms\Mailer;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Signing in with a link by email (LoginLink, LoginLinkController). */
final class LoginLinkTest extends AppTestCase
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
        $this->app->settings()->set('login_link_enabled', '1');
        $this->app->setService('mailer', new Mailer('noreply@example.it', 'Sito', function (string $to, string $subject, string $body): bool {
            $this->mails[] = ['to' => $to, 'subject' => (string)mb_decode_mimeheader($subject), 'body' => $body];
            return true;
        }));
    }

    private function ask(string $login, string $ip = '127.0.0.1'): \Aktora\Core\Response
    {
        $this->get('/admin/login/link');
        $r = $this->request('POST', '/admin/login/link', ['_token' => $this->app->csrf()->token(), 'login' => $login], [], [], $ip);
        $this->app->runDeferred();
        return $r;
    }

    /** @return array{0: string, 1: string} link token and code of the last email */
    private function fromMail(): array
    {
        $body = end($this->mails)['body'] ?? '';
        preg_match('#/admin/login/link/([A-Za-z0-9_-]{43})#', $body, $t);
        preg_match('#Codice\D{0,20}(\d{3}) (\d{3})#', $body, $c);
        return [$t[1] ?? '', isset($c[1]) ? $c[1] . $c[2] : ''];
    }

    private function open(string $token): \Aktora\Core\Response
    {
        $first = $this->get('/admin/login/link/' . $token);
        // From a webmail the session cookie (SameSite=Strict) would not follow a redirect: a page of this site
        // moves on by itself.
        $this->assertSame(200, $first->status());
        $this->assertStringContainsString('content="0;url=/admin/login/link/' . $token . '/apri"', $first->body());
        $this->assertRedirectTo('/admin/login/link/conferma', $this->get('/admin/login/link/' . $token . '/apri'));
        return $this->get('/admin/login/link/conferma');
    }

    private function signedIn(): bool
    {
        $this->app->auth()->refresh();
        return $this->app->auth()->user() !== null;
    }

    /** Another browser: its own session, without the mark of the one that asked. */
    private function otherBrowser(): ?string
    {
        $mine = $this->app->session()->get('login_link_browser');
        $this->app->session()->set('login_link_browser', bin2hex(random_bytes(32)));
        return is_string($mine) ? $mine : null;
    }

    public function testOffByDefaultAndOnlyWithMailServerAndSiteAddress(): void
    {
        $this->app->settings()->set('login_link_enabled', '0');
        $this->assertStringNotContainsString('Accedi con un link', $this->get('/admin/login')->body());
        $this->assertRedirectTo('/admin/login', $this->get('/admin/login/link'));
        $this->ask('mario');
        $this->assertSame([], $this->mails);

        $this->app->settings()->set('login_link_enabled', '1');
        $this->assertStringContainsString('Accedi con un link via email', $this->get('/admin/login')->body());
        $this->app->settings()->set('site_url', '');
        $this->assertStringNotContainsString('Accedi con un link', $this->get('/admin/login')->body(), 'no link without the site address');
        $this->ask('mario');
        $this->assertSame([], $this->mails);
    }

    public function testSignInWithTheLinkAndBackToThePageAskedFor(): void
    {
        $this->assertRedirectTo('/admin/login', $this->get('/admin/pages'));
        $known = $this->ask('mario@example.com');
        $unknown = $this->ask('nessuno@example.com');
        $strip = static fn(string $html): string => (string)preg_replace('/name="_token" value="[^"]*"|nonce="[^"]*"/', '', $html);
        $this->assertSame($strip($known->body()), $strip($unknown->body()), 'no way to tell whether the account exists');
        $this->assertCount(1, $this->mails);
        $this->assertSame('mario@example.com', $this->mails[0]['to']);
        [$token, $code] = $this->fromMail();
        $this->assertSame(43, strlen($token));
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertStringContainsString('https://www.example.it/admin/login/link/' . $token, $this->mails[0]['body']);
        $row = $this->app->db()->fetch('SELECT * FROM {login_links}');
        $this->assertNotNull($row);
        $this->assertStringNotContainsString($token, implode('|', array_map('strval', $row)), 'only keyed hashes are stored');
        $this->assertStringNotContainsString($code, (string)$row['code_hash']);

        $page = $this->open($token);
        $this->assertSame(200, $page->status());
        $this->assertStringContainsString('Accedi come mario', $page->body());
        $this->assertFalse($this->signedIn(), 'opening the link (a mail scanner does) signs nobody in');

        $done = $this->post('/admin/login/link/conferma');
        $this->assertRedirectTo('/admin/pages', $done, 'back to the page the user had started from');
        $this->assertTrue($this->signedIn());
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {login_links}'), 'spent and deleted');
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'login.success' AND details LIKE '%email_link%'"));

        $this->logout();
        $this->assertSame(410, $this->open($token)->status(), 'once only');
        $this->assertFalse($this->signedIn());
    }

    public function testAnotherBrowserNeedsTheCode(): void
    {
        $this->ask('mario');
        [$token, $code] = $this->fromMail();
        $mine = $this->otherBrowser();
        $elsewhere = $this->open($token);
        $this->assertStringContainsString('funziona solo nel browser', $elsewhere->body());
        $this->assertStringNotContainsString('Accedi come', $elsewhere->body());
        $this->post('/admin/login/link/conferma');
        $this->assertFalse($this->signedIn(), 'the link does not work in another browser');
        $this->assertSame(422, $this->post('/admin/login/link/codice', ['code' => $code])->status(), 'nor the code: it is typed where the link was asked for');
        $this->assertFalse($this->signedIn());

        $this->app->session()->set('login_link_browser', $mine);
        $this->assertRedirectTo('/admin', $this->post('/admin/login/link/codice', ['code' => substr($code, 0, 3) . ' ' . substr($code, 3)]));
        $this->assertTrue($this->signedIn());
    }

    public function testFiveWrongCodesEndTheLink(): void
    {
        $this->ask('mario');
        [, $code] = $this->fromMail();
        $wrong = str_pad((string)(((int)$code + 1) % 1000000), 6, '0', STR_PAD_LEFT);
        for ($i = 0; $i < LoginLink::CODE_TRIES; $i++) {
            $this->assertSame(422, $this->post('/admin/login/link/codice', ['code' => $wrong])->status());
        }
        $this->assertSame(422, $this->post('/admin/login/link/codice', ['code' => $code])->status());
        $this->assertStringContainsString('Nessun link valido', $this->post('/admin/login/link/codice', ['code' => $code])->body());
        $this->assertFalse($this->signedIn());
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {login_links}'));
    }

    public function testNotForAdministrators(): void
    {
        $this->createUser(Roles::ADMIN, 'capo');
        $this->ask('capo');
        $this->assertCount(1, $this->mails, 'the owner is told why nothing came');
        $this->assertStringContainsString('non disponibile', $this->mails[0]['subject']);
        $this->assertSame('', $this->fromMail()[0]);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {login_links}'));
    }

    public function testTwoFactorStillAsked(): void
    {
        $this->app->users()->update($this->editorId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('JBSWY3DPEHPK3PXP')]);
        $this->ask('mario');
        [$token] = $this->fromMail();
        $this->open($token);
        $this->assertRedirectTo('/admin/login/2fa', $this->post('/admin/login/link/conferma'));
        $this->assertFalse($this->signedIn(), 'the link only takes the place of the password');
    }

    public function testALinkIsNotAPasswordConfirmation(): void
    {
        $this->ask('mario');
        [$token] = $this->fromMail();
        $this->open($token);
        $this->post('/admin/login/link/conferma');
        $this->assertTrue($this->signedIn());
        $this->assertFalse($this->app->auth()->hasSudo(), 'reading a mailbox is not knowing the password');
        $refused = $this->post('/admin/passkey/options');
        $this->assertSame(403, $refused->status(), 'adding a passkey asks for the password first');
        $this->assertStringContainsString('/admin/reauth', $refused->body());

        $this->logout();
        $this->app->users()->update($this->editorId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('JBSWY3DPEHPK3PXP')]);
        $this->app->limiter()->clear('login-link-user', (string)$this->editorId);
        $this->ask('mario');
        [$token] = $this->fromMail();
        $this->open($token);
        $this->assertRedirectTo('/admin/login/2fa', $this->post('/admin/login/link/conferma'));
        $this->post('/admin/login/2fa', ['code' => $this->app->totp()->code('JBSWY3DPEHPK3PXP')]);
        $this->assertTrue($this->signedIn());
        $this->assertFalse($this->app->auth()->hasSudo(), 'not after the code either: the first step was the link');

        $this->logout();
        $this->app->users()->update($this->editorId, ['totp_enabled' => 0, 'totp_last_step' => null]);
        $this->request('POST', '/admin/login', ['_token' => $this->app->csrf()->token(), 'login' => 'mario', 'password' => 'CorrectHorse-Battery-9']);
        $this->assertTrue($this->signedIn());
        $this->assertTrue($this->app->auth()->hasSudo(), 'a login with the password still counts as a confirmation');
    }

    public function testUsersWithoutPassword(): void
    {
        $this->app->users()->update($this->editorId, ['has_password' => 0]);
        $this->ask('mario');
        [$token] = $this->fromMail();
        $this->open($token);
        $this->post('/admin/login/link/conferma');
        $this->assertTrue($this->signedIn());
    }

    public function testLimitsPerAccountAndPerAddress(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->ask('mario', '198.51.100.' . ($i + 1));
        }
        $this->assertCount(3, $this->mails, 'three links an hour per account');
        $this->createUser(Roles::EDITOR, 'luigi');
        for ($i = 0; $i < 6; $i++) {
            $this->ask('luigi', '203.0.113.9');
        }
        $this->assertCount(6, $this->mails, 'five requests an hour per address');
        $this->assertSame(1, (int)$this->app->db()->value('SELECT COUNT(*) FROM {login_links} WHERE user_id = ?', [$this->editorId]), 'only the newest link of an account works');
    }

    public function testLinksGoWithTheCredentialsAndTheAccount(): void
    {
        $this->ask('mario');
        $this->assertSame(1, (int)$this->app->db()->value('SELECT COUNT(*) FROM {login_links}'));
        $this->app->auth()->invalidateSessions($this->editorId);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {login_links}'), 'a change of password, code or role ends them');

        $this->app->limiter()->clear('login-link-user', (string)$this->editorId);
        $this->ask('mario');
        $this->app->users()->forgetEmailLinks($this->editorId);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {login_links}'), 'a new address ends them');

        $this->app->limiter()->clear('login-link-user', (string)$this->editorId);
        $this->ask('mario');
        $this->app->db()->run('UPDATE {login_links} SET expires_at = ?', [gmdate('Y-m-d H:i:s', time() - 60)]);
        [$token] = $this->fromMail();
        $this->assertSame(410, $this->open($token)->status(), 'expired');
        $this->app->loginLink()->purge();
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {login_links}'));

        $this->app->limiter()->clear('login-link-user', (string)$this->editorId);
        $this->ask('mario');
        $this->app->users()->delete($this->editorId);
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {login_links}'));
    }

    public function testTurnedOffAfterTheLinkWasSent(): void
    {
        $this->ask('mario');
        [$token, $code] = $this->fromMail();
        $this->app->settings()->set('login_link_enabled', '0');
        $this->assertSame(410, $this->open($token)->status());
        $this->post('/admin/login/link/conferma');
        $this->post('/admin/login/link/codice', ['code' => $code]);
        $this->assertFalse($this->signedIn());
    }

    public function testSettingsSwitch(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'capo');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->settings()->set('login_link_enabled', '0');
        $this->loginAs($admin);
        $this->assertStringContainsString('Accesso con un link via email', $this->get('/admin/settings')->body());
        $base = ['site_name' => 'Sito', 'home_slug' => 'home', 'smtp_enabled' => '1', 'smtp_host' => 'smtp.example.it', 'smtp_port' => '587', 'smtp_encryption' => 'tls', 'mail_from' => 'noreply@example.it', 'site_url' => 'https://www.example.it'];
        $this->assertRedirectTo('/admin/settings', $this->post('/admin/settings', $base + ['login_link_enabled' => '1']));
        $this->assertSame('1', $this->app->settings()->get('login_link_enabled'));
        $this->assertRedirectTo('/admin/settings', $this->post('/admin/settings', $base));
        $this->assertSame('0', $this->app->settings()->get('login_link_enabled'));

        $this->app->settings()->set('login_link_enabled', '1');
        $this->app->settings()->set('smtp_enabled', '0');
        $this->assertStringNotContainsString('Accesso con un link via email', $this->get('/admin/settings')->body(), 'hidden when it cannot work');
        $this->assertRedirectTo('/admin/settings', $this->post('/admin/settings', ['smtp_enabled' => '0'] + $base));
        $this->assertSame('1', $this->app->settings()->get('login_link_enabled'), 'a save without the box leaves it as it was');
    }
}
