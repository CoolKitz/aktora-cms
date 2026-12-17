<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Auth\GoogleLogin;
use Aktora\Forms\Mailer;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class GoogleLoginTest extends AppTestCase
{
    private const CLIENT = '123456789012-abcdefghij0123456789abcdefghij01.apps.googleusercontent.com';
    /** @var list<array{to:string, subject:string, body:string}> */
    private array $mails = [];
    /** @var array<string,mixed> claims Google will "return" next */
    private array $claims = [];
    /** @var list<array<string,string>> */
    private array $exchanges = [];
    private int $editorId;
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $s = $this->app->settings();
        $s->set('site_url', 'https://www.example.it');
        $s->set('smtp_enabled', '1');
        $s->set('smtp_host', 'smtp.example.it');
        $s->set('google_client_id', self::CLIENT);
        $s->set('google_client_secret', $this->app->crypto()->encrypt('GOCSPX-segreto-di-prova'));
        $this->app->setService('mailer', new Mailer('noreply@example.it', 'Sito', function (string $to, string $subject, string $body): bool {
            $this->mails[] = ['to' => $to, 'subject' => (string)mb_decode_mimeheader($subject), 'body' => $body];
            return true;
        }));
        $this->app->googleLogin()->useHttp(function (string $url, array $fields): string|false {
            $this->exchanges[] = $fields + ['url' => $url];
            $flow = $this->app->session()->get('google_flow_seen');
            $claims = $this->claims + ['nonce' => is_string($flow) ? $flow : ''];
            return (string)json_encode(['access_token' => 'x', 'id_token' => self::jwt($claims)]);
        });
        $this->editorId = $this->createUser(Roles::EDITOR, 'mario');
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('JBSWY3DPEHPK3PXP')]);
    }

    /** @param array<string,mixed> $claims */
    private static function jwt(array $claims): string
    {
        $b = static fn(array $a): string => rtrim(strtr(base64_encode((string)json_encode($a)), '+/', '-_'), '=');
        return $b(['alg' => 'RS256', 'kid' => 'k']) . '.' . $b($claims) . '.firma';
    }

    /** @param array<string,mixed> $overrides */
    private function googleSays(string $sub, string $email, array $overrides = []): void
    {
        $this->claims = $overrides + ['iss' => 'https://accounts.google.com', 'aud' => self::CLIENT, 'sub' => $sub, 'email' => $email, 'email_verified' => true, 'iat' => time(), 'exp' => time() + 3600];
    }

    /**
     * Follows a round trip: the start response (redirect to Google), Google's redirect back to the callback, the
     * callback's same-site hop to finish. Returns finish's response.
     */
    private function roundTrip(\Aktora\Core\Response $start): \Aktora\Core\Response
    {
        $location = (string)$start->header('Location');
        $this->assertStringStartsWith(GoogleLogin::AUTH_URL . '?', $location, 'start must go to Google: ' . substr(strip_tags($start->body()), 0, 200));
        parse_str((string)parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('https://www.example.it/oauth/google/callback', $q['redirect_uri']);
        $flow = $this->app->session()->get('google_flow');
        $this->app->session()->set('google_flow_seen', is_array($flow) ? $flow['nonce'] : '');
        $callback = $this->get('/oauth/google/callback?state=' . rawurlencode((string)$q['state']) . '&code=codice-123');
        $this->assertSame(200, $callback->status());
        $this->assertSame('no-referrer', $callback->header('Referrer-Policy'));
        $this->assertSame(1, preg_match('#content="0;url=([^"]+)"#', $callback->body(), $m));
        $next = html_entity_decode($m[1]);
        $this->assertStringStartsWith('/admin/login/google/finish?', $next);
        return $this->get($next);
    }

    public function testButtonOnlyWhenConfigured(): void
    {
        $login = $this->get('/admin/login');
        $this->assertStringContainsString('Accedi con Google', $login->body());
        // The buttons that are forms (link, confirm, invitation) end in a redirect to Google: form-action covers it.
        $this->assertStringContainsString("form-action 'self' https://accounts.google.com;", (string)$login->header('Content-Security-Policy'));
        $this->app->settings()->set('google_client_secret', '');
        $login = $this->get('/admin/login');
        $this->assertStringNotContainsString('Accedi con Google', $login->body());
        $this->assertStringContainsString("form-action 'self';", (string)$login->header('Content-Security-Policy'));
        $this->assertRedirectTo('/admin/login', $this->get('/admin/login/google'));
    }

    public function testLoginWithALinkedAccountKeepsTheSecondFactor(): void
    {
        $this->app->users()->update($this->editorId, ['google_sub' => '1001', 'google_email' => 'mario@gmail.com']);
        $this->googleSays('1001', 'mario@gmail.com');
        $r = $this->roundTrip($this->get('/admin/login/google'));
        $this->assertRedirectTo('/admin', $r);
        $this->assertSame($this->editorId, $this->app->auth()->user()['id'] ?? null);
        $this->assertSame('codice-123', $this->exchanges[0]['code']);
        $this->assertNotEmpty($this->exchanges[0]['code_verifier']);

        $this->logout();
        $this->app->users()->update($this->adminId, ['google_sub' => '2002', 'google_email' => 'admin@gmail.com']);
        $this->googleSays('2002', 'admin@gmail.com');
        $r = $this->roundTrip($this->get('/admin/login/google'));
        $this->assertRedirectTo('/admin/login/2fa', $r);
        $this->assertNull($this->app->auth()->user(), 'Google alone does not open the panel to an administrator');
    }

    public function testAnUnlinkedAccountOrMatchingEmailIsNotEnough(): void
    {
        // Same email as mario, but this Google account was never linked: no automatic linking by email.
        $this->googleSays('9999', 'mario@example.com');
        $r = $this->roundTrip($this->get('/admin/login/google'));
        $this->assertRedirectTo('/admin/login', $r);
        $this->assertNull($this->app->auth()->user());
        $this->assertStringContainsString('non è collegato', $this->get('/admin/login')->body());
    }

    public function testStateAndTokenChecks(): void
    {
        $this->app->users()->update($this->editorId, ['google_sub' => '1001']);
        $this->get('/admin/login/google');
        $r = $this->get('/admin/login/google/finish?state=altro&code=x');
        $this->assertRedirectTo('/admin/login', $r);
        $this->assertNull($this->app->auth()->user());
        $this->assertSame([], $this->exchanges, 'no code exchange without the right state');

        foreach ([['aud' => 'altro-client'], ['iss' => 'https://evil.example'], ['exp' => time() - 3600], ['email_verified' => false], ['nonce' => 'sbagliato']] as $bad) {
            $this->googleSays('1001', 'mario@gmail.com', $bad);
            $r = $this->roundTrip($this->get('/admin/login/google'));
            $this->assertRedirectTo('/admin/login', $r);
            $this->assertNull($this->app->auth()->user(), (string)json_encode($bad));
        }
        $now = time();
        $ok = ['iss' => 'accounts.google.com', 'aud' => self::CLIENT, 'exp' => $now + 60, 'iat' => $now, 'nonce' => 'n', 'sub' => '1', 'email' => 'a@b.it', 'email_verified' => true];
        $this->assertNull(GoogleLogin::problem($ok, self::CLIENT, 'n', $now));
        $this->assertSame('audience', GoogleLogin::problem(['aud' => [self::CLIENT, 'x'], 'azp' => 'x'] + $ok, self::CLIENT, 'n', $now));
        $this->assertNull(GoogleLogin::claims('a.b'));
        $this->assertNull(GoogleLogin::claims(self::jwt(['alg' => 'none']) . '.x'), 'alg none');
    }

    public function testCallbackDoesNotTouchTheSessionAndFiltersParameters(): void
    {
        $r = $this->get('/oauth/google/callback?state=%22%3E%3Cscript%3E&code=ok');
        $this->assertStringNotContainsString('<script', $r->body());
        $this->assertStringContainsString('state=&amp;code=ok', $r->body());
        $this->assertNull($r->header('Set-Cookie'));
    }

    public function testLinkFromProfileNeedsAConfirmationAndOneUserPerAccount(): void
    {
        $this->loginAs($this->editorId, false);
        $this->assertSame(403, $this->post('/admin/profile/google')->status());
        $this->loginAs($this->editorId);
        $this->googleSays('1001', 'mario@gmail.com');
        $r = $this->roundTrip($this->post('/admin/profile/google'));
        $this->assertRedirectTo('/admin/profile', $r);
        $this->assertSame('1001', $this->app->users()->find($this->editorId)['google_sub']);
        $this->app->runDeferred();
        $this->assertStringContainsString('Account Google collegato', end($this->mails)['subject']);

        $this->logout();
        $this->loginAs($this->adminId);
        $this->googleSays('1001', 'mario@gmail.com');
        $this->roundTrip($this->post('/admin/profile/google'));
        $this->assertNull($this->app->users()->find($this->adminId)['google_sub'], 'already linked to mario');
    }

    public function testConfirmationWithGoogleAsksTheCodeWithTwoFactor(): void
    {
        $this->app->users()->update($this->editorId, ['google_sub' => '1001']);
        $this->loginAs($this->editorId, false);
        $this->googleSays('1001', 'mario@gmail.com');
        $this->roundTrip($this->post('/admin/reauth/google'));
        $this->assertTrue($this->app->auth()->hasSudo());

        $this->logout();
        $this->app->users()->update($this->adminId, ['google_sub' => '2002']);
        $this->loginAs($this->adminId, false);
        $this->googleSays('1001', 'mario@gmail.com');
        $this->roundTrip($this->post('/admin/reauth/google'));
        $this->assertFalse($this->app->auth()->hasSudo(), 'another Google account does not confirm');
        $this->googleSays('2002', 'admin@gmail.com');
        $r = $this->roundTrip($this->post('/admin/reauth/google'));
        $this->assertRedirectTo('/admin/reauth', $r);
        $this->assertFalse($this->app->auth()->hasSudo());
        $this->assertStringContainsString('Codice a 6 cifre', $this->get('/admin/reauth')->body());
        $this->assertSame(401, $this->post('/admin/reauth/code', ['code' => '000000'])->status());
        $this->post('/admin/reauth/code', ['code' => $this->app->totp()->code('JBSWY3DPEHPK3PXP')]);
        $this->assertTrue($this->app->auth()->hasSudo());
    }

    private function inviteToken(): string
    {
        $this->app->runDeferred();
        preg_match('#/admin/invito/([A-Za-z0-9_-]{43})#', end($this->mails)['body'] ?? '', $m);
        return $m[1] ?? '';
    }

    public function testInvitationWithPassword(): void
    {
        $this->loginAs($this->adminId);
        $this->assertStringNotContainsString('name="password"', $this->get('/admin/users/new')->body());
        $r = $this->post('/admin/users', ['email' => 'Luca@Example.it', 'username' => 'luca', 'role' => Roles::EDITOR]);
        $this->assertRedirectTo('/admin/users', $r);
        $luca = $this->app->users()->findByLogin('luca');
        $this->assertSame(0, (int)$luca['has_password']);
        $this->app->runDeferred();
        $this->assertSame('luca@example.it', end($this->mails)['to']);
        $token = $this->inviteToken();
        $this->assertNotSame('', $token);
        $this->assertStringContainsString('invito in attesa', $this->get('/admin/users')->body());
        $this->logout();

        $open = $this->get('/admin/invito/' . $token);
        $this->assertSame(200, $open->status());
        $this->assertStringContainsString('content="0;url=/admin/invito"', $open->body());
        $page = $this->get('/admin/invito')->body();
        $this->assertStringContainsString('Collega il mio account Google', $page);
        $this->assertSame(422, $this->post('/admin/invito', ['new_password' => 'corta', 'confirm_password' => 'corta'])->status());
        $r = $this->post('/admin/invito', ['new_password' => 'Una-Frase-Lunga-42', 'confirm_password' => 'Una-Frase-Lunga-42']);
        $this->assertRedirectTo('/admin', $r);
        $this->assertSame((int)$luca['id'], $this->app->auth()->user()['id'] ?? null);
        $this->assertSame(1, (int)$this->app->users()->find((int)$luca['id'])['has_password']);
        $this->logout();
        $this->get('/admin/invito/' . $token);
        $this->assertSame(410, $this->get('/admin/invito')->status(), 'single use');
    }

    public function testInvitedAdministratorLinksGoogleThenSetsUpTwoFactor(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/users', ['email' => 'anna@example.it', 'username' => 'anna', 'role' => Roles::ADMIN]);
        $token = $this->inviteToken();
        $anna = $this->app->users()->findByLogin('anna');
        $this->post('/admin/users/' . $anna['id'] . '/send-invite');
        $this->assertNotSame($token, $this->inviteToken(), 'a new invitation');
        $this->get('/admin/invito/' . $token);
        $this->assertSame(410, $this->get('/admin/invito')->status(), 'the old one no longer works');
        $token = $this->inviteToken();
        $this->logout();

        $this->get('/admin/invito/' . $token);
        $this->googleSays('3003', 'anna@gmail.com');
        $r = $this->roundTrip($this->post('/admin/invito/google'));
        $this->assertRedirectTo('/admin/2fa/setup', $r);
        $anna = $this->app->users()->find((int)$anna['id']);
        $this->assertSame('3003', $anna['google_sub']);
        $this->assertSame(0, (int)$anna['has_password']);
        $this->assertNull($this->app->auth()->user(), 'not in the panel before setting up 2FA');
        $this->assertNotNull($this->app->auth()->pendingUser('enroll'));
    }

    public function testWithoutEmailTheAdministratorSetsThePassword(): void
    {
        $this->app->settings()->set('smtp_enabled', '0');
        $this->loginAs($this->adminId);
        $this->assertStringContainsString('name="password"', $this->get('/admin/users/new')->body());
        $this->assertSame(422, $this->post('/admin/users', ['email' => 'x@example.it', 'username' => 'xxx', 'role' => Roles::EDITOR])->status());
    }

    public function testGoogleOnlyUserSetsAPasswordAfterConfirmingAndCannotUnlinkBefore(): void
    {
        $this->app->users()->update($this->editorId, ['google_sub' => '1001', 'has_password' => 0]);
        $this->loginAs($this->editorId);
        $this->post('/admin/profile/google/unlink');
        $this->assertSame('1001', $this->app->users()->find($this->editorId)['google_sub']);
        $this->loginAs($this->editorId, false);
        $this->assertRedirectTo('/admin/reauth', $this->post('/admin/profile/password', ['new_password' => 'Una-Frase-Lunga-42', 'confirm_password' => 'Una-Frase-Lunga-42']));
        $reauth = $this->get('/admin/reauth')->body();
        $this->assertStringNotContainsString('name="password"', $reauth);
        $this->assertStringContainsString('Conferma con Google', $reauth);
        $this->loginAs($this->editorId);
        $this->post('/admin/profile/password', ['new_password' => 'Una-Frase-Lunga-42', 'confirm_password' => 'Una-Frase-Lunga-42']);
        $this->assertSame(1, (int)$this->app->users()->find($this->editorId)['has_password']);
    }

    public function testSettingsValidateAndShowTheRedirectAddress(): void
    {
        $this->loginAs($this->adminId);
        $page = $this->get('/admin/settings')->body();
        $this->assertStringContainsString('https://www.example.it/oauth/google/callback', $page);
        $this->assertFalse(GoogleLogin::validClientId('evil.example'));
        $this->assertTrue(GoogleLogin::validClientId(self::CLIENT));
    }

    /** Attack round F1: a corrected email or a suspension ends the links already sent. */
    public function testChangingEmailOrStatusEndsOldLinks(): void
    {
        $this->loginAs($this->adminId);
        $this->post('/admin/users', ['email' => 'anna@gmial.com', 'username' => 'anna', 'role' => Roles::ADMIN]);
        $old = $this->inviteToken();
        $anna = $this->app->users()->findByLogin('anna');
        $this->post('/admin/users/' . $anna['id'], ['email' => 'anna@gmail.com', 'username' => 'anna', 'role' => Roles::ADMIN, 'status' => 'active']);
        $new = $this->inviteToken();
        $this->assertNotSame($old, $new);
        $this->assertSame('anna@gmail.com', end($this->mails)['to']);
        $this->post('/admin/users/' . $anna['id'], ['email' => 'anna@gmail.com', 'username' => 'anna', 'role' => Roles::ADMIN, 'status' => 'disabled']);
        $this->post('/admin/users/' . $anna['id'], ['email' => 'anna@gmail.com', 'username' => 'anna', 'role' => Roles::ADMIN, 'status' => 'active']);
        $this->logout();
        foreach ([$old, $new] as $token) {
            $this->get('/admin/invito/' . $token);
            $this->assertSame(410, $this->get('/admin/invito')->status());
        }
        $this->loginAs($this->adminId);
        $this->post('/admin/users/' . $anna['id'] . '/delete');
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {user_invites} WHERE user_id = ?', [(int)$anna['id']]));
    }

    /** F7 and F2: a password added to a Google-only account is announced; unlinking ends the other sessions. */
    public function testPasswordAddedIsAnnouncedAndUnlinkEndsOtherSessions(): void
    {
        $this->app->users()->update($this->editorId, ['google_sub' => '1001', 'has_password' => 0, 'password_set_at' => null]);
        $this->loginAs($this->editorId);
        $this->post('/admin/profile/password', ['new_password' => 'Una-Frase-Lunga-42', 'confirm_password' => 'Una-Frase-Lunga-42']);
        $this->app->runDeferred();
        $this->assertStringContainsString('Password aggiunta', end($this->mails)['subject']);
        $this->assertNotNull($this->app->users()->find($this->editorId)['password_set_at']);

        $before = $this->app->users()->find($this->editorId)['auth_changed_at'];
        sleep(1);
        $this->post('/admin/profile/google/unlink');
        $after = $this->app->users()->find($this->editorId);
        $this->assertNull($after['google_sub']);
        $this->assertNotSame($before, $after['auth_changed_at'], 'other sessions are invalidated');
        $this->assertNotNull($this->app->auth()->user(), 'the current one stays');
    }

    /** F5 and the "clear password" option. */
    public function testAdminUnlinkCannotLockOutOneselfAndCanClearThePassword(): void
    {
        $this->app->users()->update($this->adminId, ['google_sub' => '2002', 'has_password' => 0]);
        $this->loginAs($this->adminId);
        $this->post('/admin/users/' . $this->adminId . '/google-unlink');
        $this->assertSame('2002', $this->app->users()->find($this->adminId)['google_sub']);

        $this->app->users()->update($this->editorId, ['google_sub' => '1001']);
        $this->assertStringContainsString('Azzera anche la password', $this->get('/admin/users/' . $this->editorId . '/edit')->body());
        $this->post('/admin/users/' . $this->editorId . '/google-unlink', ['clear_password' => '1']);
        $mario = $this->app->users()->find($this->editorId);
        $this->assertNull($mario['google_sub']);
        $this->assertSame(0, (int)$mario['has_password']);
        $this->assertTrue(\Aktora\Auth\Invitation::pending($mario));
        $this->logout();
        $this->assertSame(401, $this->post('/admin/login', ['login' => 'mario', 'password' => 'CorrectHorse-Battery-9'])->status());
    }

    /** F3: another site sending the browser to finish neither cancels the flow nor counts as a failed login. */
    public function testForeignFinishDoesNotCancelTheFlowNorLockTheLogin(): void
    {
        $this->app->users()->update($this->editorId, ['google_sub' => '1001']);
        $start = $this->get('/admin/login/google');
        for ($i = 0; $i < 25; $i++) {
            $this->get('/admin/login/google/finish?state=falso&code=x');
        }
        $this->assertSame(0, $this->app->limiter()->used('login-ip', '127.0.0.1', 900));
        $this->assertSame(0, $this->app->limiter()->used('google-ip', '127.0.0.1', 900));
        $this->googleSays('1001', 'mario@gmail.com');
        $this->assertRedirectTo('/admin', $this->roundTrip($start));
    }

    public function testTokenEndpointErrorObjectIsHandled(): void
    {
        $this->app->googleLogin()->useHttp(static fn(): string => '{"error":{"code":400,"message":"bad"}}');
        $r = $this->roundTrip($this->get('/admin/login/google'));
        $this->assertRedirectTo('/admin/login', $r);
    }
}
