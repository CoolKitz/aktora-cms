<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class CsrfAndHeadersTest extends AppTestCase
{
    public function testPostWithoutTokenIsRejected(): void
    {
        $r = $this->post('/admin/login', ['login' => 'x', 'password' => 'y'], withCsrf: false);
        $this->assertSame(419, $r->status());
    }

    public function testPostWithWrongTokenIsRejected(): void
    {
        $this->app->csrf()->token();
        $r = $this->request('POST', '/admin/login', ['_token' => str_repeat('a', 64), 'login' => 'x', 'password' => 'y'], ['Origin' => 'http://localhost']);
        $this->assertSame(419, $r->status());
    }

    public function testCrossOriginPostIsRejectedEvenWithToken(): void
    {
        $token = $this->app->csrf()->token();
        $r = $this->request('POST', '/admin/login', ['_token' => $token, 'login' => 'x', 'password' => 'y'], ['Origin' => 'https://evil.example']);
        $this->assertSame(419, $r->status());
        $r = $this->request('POST', '/admin/login', ['_token' => $token, 'login' => 'x', 'password' => 'y'], ['Referer' => 'https://evil.example/page']);
        $this->assertSame(419, $r->status());
    }

    public function testLogoutRequiresCsrf(): void
    {
        $this->loginAs($this->createUser(Roles::EDITOR));
        $this->assertSame(419, $this->post('/admin/logout', [], withCsrf: false)->status());
        $this->assertNotNull($this->app->auth()->user());
    }

    public function testAdminSecurityHeaders(): void
    {
        $r = $this->get('/admin/login');
        $h = $r->headers();
        $this->assertStringContainsString("default-src 'self'", $h['Content-Security-Policy']);
        $this->assertStringContainsString("frame-ancestors 'none'", $h['Content-Security-Policy']);
        $this->assertStringContainsString("'nonce-", $h['Content-Security-Policy']);
        $this->assertSame('DENY', $h['X-Frame-Options']);
        $this->assertSame('nosniff', $h['X-Content-Type-Options']);
        $this->assertSame('no-store, max-age=0', $h['Cache-Control']);
        $this->assertArrayHasKey('Referrer-Policy', $h);
        $this->assertArrayNotHasKey('Strict-Transport-Security', $h, 'no HSTS over http');
        // The nonce in the CSP must match the one used in the page.
        preg_match("/'nonce-([^']+)'/", $h['Content-Security-Policy'], $m);
        $this->assertStringContainsString('nonce="' . $m[1] . '"', $r->body());
    }

    public function testUnknownRouteAndMethods(): void
    {
        $this->assertSame(404, $this->get('/admin/nope')->status());
        $this->assertSame(405, $this->post('/admin/nope')->status());
        $this->assertSame(404, $this->get('/install')->status(), 'installer disabled after install');
        $this->assertSame(414, $this->get('/' . str_repeat('a/', 1500))->status());
    }

    public function testErrorPageDoesNotLeakDetails(): void
    {
        // Force a server error path: corrupt totp secret during 2FA verification.
        $id = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => 'corrupt']);
        $this->post('/admin/login', ['login' => 'admin', 'password' => 'CorrectHorse-Battery-9']);
        $r = $this->post('/admin/login/2fa', ['code' => '123456']);
        $this->assertSame(500, $r->status());
        $this->assertStringNotContainsString('RuntimeException', $r->body());
        $this->assertStringNotContainsString('/src/', $r->body());
    }
}
