<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Forms\Mailer;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/**
 * Global attack round 0.60 — area 1 (authentication). Each test is an attack the defence withstands, kept as a
 * regression. Password throttling, two-factor replay, password-reset links, single-use tokens, sudo gate and the
 * CSRF/same-origin check on the login form.
 */
final class AttackGlobalAuthTest extends AppTestCase
{
    private function loginRequest(string $ip, array $headers = []): Request
    {
        $server = [
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/admin/login', 'SCRIPT_NAME' => '/index.php',
            'SERVER_NAME' => 'localhost', 'REMOTE_ADDR' => $ip, 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'phpunit',
        ];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        return Request::fromGlobals($server, [], [], [], [], $this->app->config());
    }

    /**
     * The per-(user, IP) login throttle keys on the lower-cased, trimmed login, so an attacker cannot buy fresh
     * attempts (or step around a lockout) by changing the case of the letters or padding the name with spaces: every
     * ASCII spelling of the same name shares one bucket. (Holds identically on SQLite and MySQL/MariaDB: both lower
     * the name in SQL, and the limiter trims and lower-cases its key.)
     */
    public function testLoginLockoutNotBypassedByCaseOrSpacing(): void
    {
        $this->createUser(Roles::EDITOR, 'editor', 'CorrectHorse-Battery-9');
        $ip = '203.0.113.10';
        // config: login_max_attempts = 3 → per-(user, IP) cap is 3 before the lockout.
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('invalid', $this->app->auth()->attemptPassword('editor', 'nope', $this->loginRequest($ip))['status']);
        }
        $this->assertSame('locked', $this->app->auth()->attemptPassword('editor', 'nope', $this->loginRequest($ip))['status']);

        // Same account, same IP, correct password, but a different case/spacing spelling: still locked, and even the
        // right password does not get in.
        foreach (['EDITOR', '  editor', "Editor\t"] as $variant) {
            $this->assertSame(
                'locked',
                $this->app->auth()->attemptPassword($variant, 'CorrectHorse-Battery-9', $this->loginRequest($ip))['status'],
                'case/space variant must share the throttle: ' . json_encode($variant)
            );
        }
    }

    /**
     * MySQL/MariaDB compare names with an accent-insensitive collation, so "edïtör" finds the account "editor". The
     * login counters follow the account, not the typed text: once "editor" is locked from an IP, an accented spelling
     * from the same IP is locked too, even with the right password (on SQLite the accented spelling finds nobody, and
     * it still shares the counter of the plain spelling). The cross-IP account lock is shared the same way.
     */
    public function testLoginLockoutNotBypassedByAccentedSpelling(): void
    {
        $this->createUser(Roles::EDITOR, 'editor', 'CorrectHorse-Battery-9');
        $ip = '203.0.113.20';
        for ($i = 0; $i < 3; $i++) {
            $this->app->auth()->attemptPassword('editor', 'nope', $this->loginRequest($ip));
        }
        foreach (["ed\u{00EF}t\u{00F6}r", "edit\u{00F6}r", "EDIT\u{00D6}R", "edito\u{0308}r"] as $variant) {
            $this->assertSame(
                'locked',
                $this->app->auth()->attemptPassword($variant, 'CorrectHorse-Battery-9', $this->loginRequest($ip))['status'],
                'accented variant must share the throttle: ' . json_encode($variant)
            );
        }

        // The per-account lock (10x the per-IP cap, here 30 failures) counts every spelling together, from any IP.
        $this->createUser(Roles::EDITOR, 'mario', 'CorrectHorse-Battery-9');
        for ($i = 0; $i < 30; $i++) {
            $spelling = $i % 2 === 0 ? 'mario' : "m\u{00E0}r\u{00EC}o";
            $this->app->auth()->attemptPassword($spelling, 'nope', $this->loginRequest('198.51.100.' . intdiv($i, 3)));
        }
        $this->assertSame('locked', $this->app->auth()->attemptPassword("m\u{00C1}rio", 'CorrectHorse-Battery-9', $this->loginRequest('198.51.100.200'))['status']);
    }

    /**
     * The counters of a name that does not exist behave like those of one that does: its accented spellings share
     * them too, so the throttle does not reveal which accounts exist (and an unknown name still answers "invalid").
     */
    public function testLoginThrottleOfUnknownNameMatchesKnownOne(): void
    {
        $this->createUser(Roles::EDITOR, 'editor', 'CorrectHorse-Battery-9');
        $ip = '203.0.113.21';
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('invalid', $this->app->auth()->attemptPassword('ghost', 'nope', $this->loginRequest($ip))['status']);
        }
        $this->assertSame('locked', $this->app->auth()->attemptPassword("gh\u{00F6}st", 'nope', $this->loginRequest($ip))['status']);
        // A different name from the same IP is not affected (only 4 of the 12 per-IP attempts are spent).
        $this->assertSame('invalid', $this->app->auth()->attemptPassword('phantom', 'nope', $this->loginRequest($ip))['status']);
        $this->assertSame('invalid', $this->app->auth()->attemptPassword('editor', 'nope', $this->loginRequest($ip))['status']);
    }

    /** An unknown login and a wrong password are answered the same way, so the reply does not disclose which accounts exist. */
    public function testLoginDoesNotRevealWhoExists(): void
    {
        $this->createUser(Roles::EDITOR, 'editor', 'CorrectHorse-Battery-9');
        $real = $this->app->auth()->attemptPassword('editor', 'wrong-password', $this->loginRequest('203.0.113.11'));
        $ghost = $this->app->auth()->attemptPassword('ghost', 'wrong-password', $this->loginRequest('203.0.113.12'));
        $this->assertSame('invalid', $real['status']);
        $this->assertSame('invalid', $ghost['status']);
    }

    /**
     * A one-time code is tied to the time step it was generated for and that step is remembered: replaying the very
     * same code a second time (within its validity window) is refused.
     */
    public function testUsedTotpCodeCannotBeReplayed(): void
    {
        $id = $this->createUser(Roles::EDITOR, 'editor', 'CorrectHorse-Battery-9');
        $secret = $this->app->totp()->generateSecret();
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt($secret)]);

        $code = $this->app->totp()->code($secret);
        $req = $this->loginRequest('203.0.113.13');

        $this->app->session()->set('pending_2fa_user_id', $id);
        $this->app->session()->set('pending_at', time());
        $this->assertSame('ok', $this->app->auth()->verifyTotp($code, $req)['status']);

        // A second pending step with the identical code: the step is now <= the last used step, so it is rejected.
        $this->app->auth()->logout($req);
        $this->app->session()->set('user_id', $id); // pendingUser needs the account reachable; status active
        $this->app->session()->remove('user_id');
        $this->app->session()->set('pending_2fa_user_id', $id);
        $this->app->session()->set('pending_at', time());
        $this->assertSame('invalid', $this->app->auth()->verifyTotp($code, $req)['status']);
    }

    /**
     * The "forgotten password" link is built on the configured public address, never on the request's Host header,
     * so an attacker cannot have the reset link point at a host they control by sending a forged Host.
     */
    public function testPasswordResetLinkIgnoresHostHeader(): void
    {
        $mails = [];
        $this->app->setService('mailer', new Mailer('noreply@example.it', 'Sito', function (string $to, string $subject, string $body) use (&$mails): bool {
            $mails[] = $body;
            return true;
        }));
        $this->createUser(Roles::EDITOR, 'mario', 'CorrectHorse-Battery-9');
        $this->app->settings()->set('site_url', 'https://www.example.it');
        $this->app->settings()->set('smtp_enabled', '1');
        $this->app->settings()->set('smtp_host', 'smtp.example.it');

        // The forged Host even carries a matching Origin (so the CSRF same-origin check is satisfied): the link must
        // still come from the configured site address, not from the host the request declares.
        $this->request('POST', '/admin/forgot', ['_token' => $this->app->csrf()->token(), 'login' => 'mario'], ['Origin' => 'https://evil.attacker.test', 'Host' => 'evil.attacker.test']);
        $this->app->runDeferred();

        $this->assertNotEmpty($mails, 'a reset email was prepared');
        $body = end($mails);
        $this->assertStringContainsString('https://www.example.it/admin/reset/', $body);
        $this->assertStringNotContainsString('evil.attacker.test', $body);
    }

    /** A reset token is spent in the statement that checks it: it cannot set a second password. */
    public function testPasswordResetTokenIsSingleUse(): void
    {
        $id = $this->createUser(Roles::EDITOR, 'mario', 'CorrectHorse-Battery-9');
        $this->app->settings()->set('site_url', 'https://www.example.it');
        $this->app->settings()->set('smtp_enabled', '1');
        $this->app->settings()->set('smtp_host', 'smtp.example.it');

        // Issue a token the way an administrator-triggered reset does, then read it back through the public API.
        $reset = $this->app->passwordReset();
        $token = (new \ReflectionMethod($reset, 'issue'))->invoke($reset, $id, 'self');

        $this->assertNotNull($reset->userFor($token));
        $this->assertSame($id, $reset->complete($token, $this->app->hasher()->hash('A-Brand-New-Pass-1')));
        // Spent: neither a lookup nor a second completion works.
        $this->assertNull($reset->userFor($token));
        $this->assertNull($reset->complete($token, $this->app->hasher()->hash('Another-New-Pass-2')));
    }

    /**
     * Adding a passkey needs a recent password confirmation (sudo): with a session whose sudo has lapsed, the
     * mutation is refused and the user is sent to confirm; with sudo it goes through.
     */
    public function testSudoGateGuardsCredentialMutations(): void
    {
        $id = $this->createUser(Roles::EDITOR, 'editor', 'CorrectHorse-Battery-9');

        $this->loginAs($id, false); // signed in, but sudo lapsed
        $refused = $this->post('/admin/passkey/options', []);
        $this->assertSame(403, $refused->status());
        $this->assertStringContainsString('/admin/reauth', $refused->body());

        $this->loginAs($id, true); // recent confirmation
        $ok = $this->post('/admin/passkey/options', []);
        $this->assertSame(200, $ok->status());
        $this->assertStringContainsString('challenge', $ok->body());
    }

    /**
     * The login form is itself CSRF-protected: a submission without the session token, or carried by a cross-site
     * Origin, is refused (419), so a third-party page cannot silently log a victim into an attacker's account.
     */
    public function testLoginFormRequiresCsrfAndSameOrigin(): void
    {
        $this->createUser(Roles::EDITOR, 'editor', 'CorrectHorse-Battery-9');
        $token = $this->app->csrf()->token();

        $noToken = $this->request('POST', '/admin/login', ['login' => 'editor', 'password' => 'CorrectHorse-Battery-9'], ['Origin' => 'http://localhost']);
        $this->assertSame(419, $noToken->status());

        $crossOrigin = $this->request('POST', '/admin/login', ['_token' => $token, 'login' => 'editor', 'password' => 'CorrectHorse-Battery-9'], ['Origin' => 'https://evil.attacker.test']);
        $this->assertSame(419, $crossOrigin->status());
    }
}
