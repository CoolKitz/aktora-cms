<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class AuthFlowTest extends AppTestCase
{
    private const PASS = 'CorrectHorse-Battery-9';

    public function testUnauthenticatedAdminRedirectsToLogin(): void
    {
        $this->assertRedirectTo('/admin/login', $this->get('/admin'));
        $this->assertRedirectTo('/admin/login', $this->get('/admin/pages'));
        $this->assertRedirectTo('/admin/login', $this->get('/admin/users/1/edit'));
    }

    public function testLoginMascot(): void
    {
        $body = $this->get('/admin/login')->body();
        $this->assertStringContainsString('<div class="auth-mascot" aria-hidden="true">', $body, 'decorative: hidden from screen readers');
        $this->assertStringContainsString('/assets/brand/mascot-open.webp', $body);
        $this->assertStringContainsString('/assets/brand/mascot-shy.webp', $body);
        foreach (['mascot-open.webp', 'mascot-shy.webp'] as $f) {
            $this->assertFileExists(dirname(__DIR__, 2) . '/public/assets/brand/' . $f);
        }
        $this->assertStringNotContainsString('auth-mascot', $this->get('/admin/forgot')->body(), 'only on the login page');
    }

    public function testInvalidCredentialsAndLockout(): void
    {
        $this->createUser(Roles::EDITOR, 'editor', self::PASS);
        for ($i = 0; $i < 3; $i++) {
            $r = $this->post('/admin/login', ['login' => 'editor', 'password' => 'wrong-password-x']);
            $this->assertSame(401, $r->status());
        }
        $r = $this->post('/admin/login', ['login' => 'editor', 'password' => self::PASS]);
        $this->assertSame(429, $r->status(), 'locked even with the right password');
        $this->assertNull($this->app->auth()->user());
    }

    public function testUserEnumerationTimingPathReturnsSameStatus(): void
    {
        $r1 = $this->post('/admin/login', ['login' => 'ghost', 'password' => 'whatever-123456']);
        $this->createUser(Roles::EDITOR, 'editor', self::PASS);
        $r2 = $this->post('/admin/login', ['login' => 'editor', 'password' => 'whatever-123456']);
        $this->assertSame($r1->status(), $r2->status());
        $this->assertSame(strip_tags($r1->body()), strip_tags(str_replace('editor', 'ghost', $r2->body())));
    }

    public function testEditorLogsInWithoutTwoFactor(): void
    {
        $this->createUser(Roles::EDITOR, 'editor', self::PASS);
        $r = $this->post('/admin/login', ['login' => 'editor@example.com', 'password' => self::PASS]);
        $this->assertRedirectTo('/admin', $r);
        $this->assertSame('editor', $this->app->auth()->user()['username']);
        $this->assertSame(200, $this->get('/admin')->status());
        $this->assertSame(200, $this->get('/admin/pages')->status());
        $this->assertSame(403, $this->get('/admin/users')->status(), 'editor cannot manage users');
        $this->assertSame(403, $this->get('/admin/audit')->status());
    }

    public function testAdminMustEnrollTotpThenLogin(): void
    {
        $this->createUser(Roles::ADMIN, 'admin', self::PASS);
        $r = $this->post('/admin/login', ['login' => 'admin', 'password' => self::PASS]);
        $this->assertRedirectTo('/admin/2fa/setup', $r);
        $this->assertNull($this->app->auth()->user(), 'not logged in before enrollment');
        $this->assertRedirectTo('/admin/2fa/setup', $this->get('/admin'));

        $setup = $this->get('/admin/2fa/setup');
        $this->assertSame(200, $setup->status());
        $secret = $this->app->session()->get('enroll_secret');
        $this->assertIsString($secret);

        $bad = $this->post('/admin/2fa/setup', ['code' => '000000']);
        $this->assertRedirectTo('/admin/2fa/setup', $bad);
        $this->assertNull($this->app->auth()->user());

        $ok = $this->post('/admin/2fa/setup', ['code' => $this->app->totp()->code($secret)]);
        $this->assertSame(200, $ok->status());
        $this->assertStringContainsString('codici di recupero', $ok->body());
        $this->assertNotNull($this->app->auth()->user());
        $this->assertSame(200, $this->get('/admin/users')->status());

        // Logout and log in again: now TOTP is required.
        $adminId = (int)$this->app->auth()->user()['id'];
        $this->post('/admin/logout');
        $this->assertNull($this->app->auth()->user());
        // Simulate time passing: the enrollment code's time step must not be reusable within the same 30s window.
        $this->app->users()->update($adminId, ['totp_last_step' => intdiv(time(), 30) - 5]);
        $r = $this->post('/admin/login', ['login' => 'admin', 'password' => self::PASS]);
        $this->assertRedirectTo('/admin/login/2fa', $r);
        $this->assertRedirectTo('/admin/login', $this->get('/admin'));

        $r = $this->post('/admin/login/2fa', ['code' => '123456']);
        $this->assertSame(401, $r->status());
        $code = $this->app->totp()->code($secret);
        $r = $this->post('/admin/login/2fa', ['code' => $code]);
        $this->assertRedirectTo('/admin', $r);
        $this->assertNotNull($this->app->auth()->user());

        // Replay of the same code is rejected on a new login.
        $this->post('/admin/logout');
        $this->post('/admin/login', ['login' => 'admin', 'password' => self::PASS]);
        $r = $this->post('/admin/login/2fa', ['code' => $code]);
        $this->assertSame(401, $r->status(), 'TOTP replay must fail');
    }

    public function testRecoveryCodeLogin(): void
    {
        $this->createUser(Roles::ADMIN, 'admin', self::PASS);
        $this->post('/admin/login', ['login' => 'admin', 'password' => self::PASS]);
        $this->get('/admin/2fa/setup');
        $secret = $this->app->session()->get('enroll_secret');
        $body = $this->post('/admin/2fa/setup', ['code' => $this->app->totp()->code($secret)])->body();
        preg_match_all('/[A-F0-9]{5}-[A-F0-9]{5}/', $body, $m);
        $m[0] = array_values(array_unique($m[0]));
        $this->assertCount(8, $m[0]);
        $this->post('/admin/logout');

        $this->post('/admin/login', ['login' => 'admin', 'password' => self::PASS]);
        $this->assertRedirectTo('/admin', $this->post('/admin/login/2fa', ['recovery' => $m[0][0]]));
        $this->post('/admin/logout');
        $this->post('/admin/login', ['login' => 'admin', 'password' => self::PASS]);
        $this->assertSame(401, $this->post('/admin/login/2fa', ['recovery' => $m[0][0]])->status(), 'recovery code is single use');
    }

    public function testDisabledUserCannotLogin(): void
    {
        $id = $this->createUser(Roles::EDITOR, 'editor', self::PASS);
        $this->app->users()->update($id, ['status' => 'disabled']);
        $this->assertSame(401, $this->post('/admin/login', ['login' => 'editor', 'password' => self::PASS])->status());
    }

    public function testOpenRedirectPrevented(): void
    {
        $this->createUser(Roles::EDITOR, 'editor', self::PASS);
        $this->app->session()->set('intended', 'https://evil.example');
        $this->assertRedirectTo('/admin', $this->post('/admin/login', ['login' => 'editor', 'password' => self::PASS]));
        $this->post('/admin/logout');
        $this->app->session()->set('intended', '/admin//evil.example');
        $this->assertRedirectTo('/admin', $this->post('/admin/login', ['login' => 'editor', 'password' => self::PASS]));
    }
}
