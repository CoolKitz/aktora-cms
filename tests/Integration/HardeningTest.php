<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Request;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class HardeningTest extends AppTestCase
{
    private const PASS = 'CorrectHorse-Battery-9';

    public function testSensitiveMutationsRequireRecentPassword(): void
    {
        $adminId = $this->createUser(Roles::ADMIN, 'admin', self::PASS);
        $this->app->users()->update($adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($adminId, sudo: false);

        $payload = ['email' => 'new@example.com', 'username' => 'newuser', 'role' => 'editor', 'password' => 'Another-Str0ng-Pass!'];
        $this->assertSame(403, $this->post('/admin/users', $payload)->status(), 'script running as the admin cannot create users');
        $this->assertSame(1, $this->app->users()->count());
        $this->assertSame(403, $this->post('/admin/settings', ['site_name' => 'x', 'home_slug' => 'home'])->status());
        $this->assertRedirectTo('/admin/reauth', $this->get('/admin/2fa/setup'));
        $this->assertSame(200, $this->get('/admin/users')->status(), 'read-only admin pages still work');

        $this->assertSame(401, $this->post('/admin/reauth', ['password' => 'wrong-password-xx'])->status());
        $this->assertRedirectTo('/admin/2fa/setup', $this->post('/admin/reauth', ['password' => self::PASS]), 'returns to the page that asked for it');
        $this->assertSame(303, $this->post('/admin/users', $payload)->status());
        $this->assertSame(2, $this->app->users()->count());
    }

    private function adminWithoutSudo(): void
    {
        $adminId = $this->createUser(Roles::ADMIN, 'admin', self::PASS);
        $this->app->users()->update($adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($adminId, sudo: false);
    }

    private function sendForm(string $path, string $referer): \Aktora\Core\Response
    {
        $headers = ['Origin' => 'http://localhost'] + ($referer !== '' ? ['Referer' => $referer] : []);
        return $this->request('POST', $path, ['_token' => $this->app->csrf()->token(), 'site_name' => 'x'], $headers);
    }

    public function testPasswordPromptLinksToConfirmationAndReturnsToTheFormPage(): void
    {
        $this->adminWithoutSudo();
        $r = $this->sendForm('/admin/seo', 'http://localhost/admin/seo?tab=orari');
        $this->assertSame(403, $r->status());
        $this->assertStringContainsString('<a class="btn" href="/admin/reauth">Conferma la password</a>', $r->body());

        $page = $this->get('/admin/reauth')->body();
        $this->assertStringContainsString('href="/admin/seo?tab=orari">Annulla</a>', $page, 'cancel goes back too');
        $this->assertRedirectTo('/admin/seo?tab=orari', $this->post('/admin/reauth', ['password' => self::PASS]));
    }

    public function testReturnPageNeverLeavesThePanel(): void
    {
        $this->adminWithoutSudo();
        // Another site, a protocol-relative trick, a non-panel page, the confirmation page itself: back to the
        // page the form was sent to (it is also a page), or the dashboard when it is not.
        foreach (['https://evil.example/admin/users', 'http://localhost//evil.example/admin', 'http://localhost/servizi', 'http://localhost/admin/reauth', ''] as $referer) {
            $this->sendForm('/admin/settings', $referer);
            $this->assertSame('/admin/settings', $this->app->session()->get('intended'), $referer);
        }
        $this->sendForm('/admin/seo/indexnow-key', 'http://localhost/admin/users\\@evil.example');
        $this->assertSame('/admin', $this->app->session()->get('intended'), 'a POST-only address is not a page');

        $this->assertNull(\Aktora\Core\App::adminReturnPath('/admin/../../x' . "\n"));
        $this->assertNull(\Aktora\Core\App::adminReturnPath('/administrator'));
        $this->assertSame('/admin?x=1', \Aktora\Core\App::adminReturnPath('/admin?x=1'));
    }

    public function testPagesThatNeedTheConfirmationKeepTheirQueryString(): void
    {
        $this->adminWithoutSudo();
        $this->assertRedirectTo('/admin/reauth', $this->get('/admin/privacy/export?q=mario@example.com'));
        $this->assertRedirectTo('/admin/privacy/export?q=mario%40example.com', $this->post('/admin/reauth', ['password' => self::PASS]));
    }

    public function testWrittenDataIsPutBackIntoTheFormAfterTheConfirmation(): void
    {
        $this->adminWithoutSudo();
        $post = ['_token' => $this->app->csrf()->token(), 'org_name' => 'Studio </script><script>alert(1)</script> & "Rossi"',
            'block' => ['gptbot', 'ccbot'], 'hours' => ['Monday' => [['open' => '09:00', 'close' => '13:00']]],
            'password' => 'non-va-conservata', 'current_password' => 'nemmeno'];
        $r = $this->request('POST', '/admin/seo', $post, ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/admin/seo']);
        $this->assertStringContainsString('completa i campi riservati', $r->body(), 'a password was typed: it is not kept');

        $this->assertRedirectTo('/admin/seo', $this->post('/admin/reauth', ['password' => self::PASS]));
        $page = $this->get('/admin/seo')->body();
        $this->assertSame(1, preg_match('#<script type="application/json" id="aktora-restore">(.*?)</script>#s', $page, $m));
        $this->assertStringNotContainsString('<script>alert', $m[1], 'markup in the data cannot leave the JSON block');
        $data = json_decode($m[1], true);
        $this->assertSame('/admin/seo', $data['action']);
        $this->assertSame($post['org_name'], $data['fields']['org_name']);
        $this->assertSame(['gptbot', 'ccbot'], $data['fields']['block']);
        $this->assertSame('09:00', $data['fields']['hours']['Monday'][0]['open']);
        foreach (['_token', 'password', 'current_password'] as $secret) {
            $this->assertArrayNotHasKey($secret, $data['fields']);
        }
        $this->assertFalse($data['auto'], 'not sent again by itself without the password that was typed');
        $this->assertStringContainsString('Abbiamo rimesso nel modulo i dati', $page);
        $this->assertStringNotContainsString('aktora-restore', $this->get('/admin/seo')->body(), 'put back only once');
    }

    public function testAFormWithNothingSecretIsSentAgainByItself(): void
    {
        $this->adminWithoutSudo();
        $post = ['_token' => $this->app->csrf()->token(), 'enabled' => '1', 'retention' => '6', 'access_password' => ''];
        $r = $this->request('POST', '/admin/tools/stats', $post, ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/admin/tools/stats']);
        $this->assertSame(403, $r->status());
        $this->assertStringContainsString('verrà completata da sola', $r->body());
        $this->assertFalse($this->app->tools()->enabled('stats'), 'nothing saved without the confirmation');
        $this->assertRedirectTo('/admin/tools/stats', $this->post('/admin/reauth', ['password' => self::PASS]));
        $page = $this->get('/admin/tools/stats')->body();
        $this->assertSame(1, preg_match('#<script type="application/json" id="aktora-restore">(.*?)</script>#s', $page, $m));
        $data = json_decode($m[1], true);
        $this->assertTrue($data['auto'], 'an empty secret field does not stop it');
        $this->assertSame('/admin/tools/stats', $data['action']);
        $this->assertStringContainsString('completo l&apos;operazione', $page);
    }

    public function testKeptFormOnlyOnItsOwnPageAndNotForever(): void
    {
        $this->adminWithoutSudo();
        $this->sendForm('/admin/settings', 'http://localhost/admin/settings');
        $this->assertStringNotContainsString('aktora-restore', $this->get('/admin/users')->body(), 'not on another page');
        $this->assertStringContainsString('aktora-restore', $this->get('/admin/settings')->body());

        $this->sendForm('/admin/settings', 'http://localhost/admin/settings');
        $pending = $this->app->session()->get('pending_form');
        $pending['at'] = time() - \Aktora\Core\App::PENDING_FORM_TTL - 1;
        $this->app->session()->set('pending_form', $pending);
        $this->assertStringNotContainsString('aktora-restore', $this->get('/admin/settings')->body(), 'expired');
        $this->assertNull($this->app->session()->get('pending_form'));
    }

    public function testReauthIsRateLimited(): void
    {
        $this->loginAs($this->createUser(Roles::EDITOR), sudo: false);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(401, $this->post('/admin/reauth', ['password' => 'nope-nope-nope'])->status());
        }
        $this->assertSame(429, $this->post('/admin/reauth', ['password' => self::PASS])->status());
    }

    public function testPasswordChangeInvalidatesOtherSessions(): void
    {
        $id = $this->createUser(Roles::EDITOR);
        $this->loginAs($id);
        $this->app->session()->set('login_at', time() - 10);
        $this->app->auth()->invalidateSessions($id);
        $this->assertNotNull($this->app->auth()->user(), 'the session that made the change survives');

        // A second, older session (simulated by rewinding login_at) is rejected.
        $this->app->session()->set('login_at', time() - 3600);
        $this->app->auth()->refresh();
        $this->assertNull($this->app->auth()->user());
    }

    public function testAdminEditingUserKicksThatUserOut(): void
    {
        $adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $editorId = $this->createUser(Roles::EDITOR, 'editor');
        $this->loginAs($adminId);
        $this->app->session()->set('login_at', time() - 10);
        $this->post('/admin/users/' . $editorId, ['email' => 'editor@example.com', 'username' => 'editor', 'role' => 'editor', 'status' => 'disabled']);
        $this->logout();
        $this->loginAs($editorId);
        $this->app->session()->set('login_at', time() - 3600);
        $this->assertNull($this->app->auth()->user());
    }

    public function testPerUserLockoutNeedsManyAttemptsFromAnotherIp(): void
    {
        $this->createUser(Roles::EDITOR, 'editor', self::PASS);
        for ($i = 0; $i < 3; $i++) {
            $this->post('/admin/login', ['login' => 'editor', 'password' => 'wrong-password-x'], ip: '203.0.113.9');
        }
        $this->assertSame(429, $this->post('/admin/login', ['login' => 'editor', 'password' => self::PASS], ip: '203.0.113.9')->status(), 'attacker IP is locked');
        $this->assertRedirectTo('/admin', $this->post('/admin/login', ['login' => 'editor', 'password' => self::PASS], ip: '198.51.100.5'), 'legitimate user from another IP still logs in');
    }

    public function testForwardedForTakesRightmostUntrustedHop(): void
    {
        $cfg = ['security' => ['trusted_proxies' => ['10.0.0.0/8'], 'trusted_proxy_header' => 'X-Forwarded-For']];
        $r = Request::fromGlobals(['REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 203.0.113.7, 10.2.2.2'], [], [], [], [], $cfg);
        $this->assertSame('203.0.113.7', $r->ip, 'client-supplied 6.6.6.6 is ignored');
        $r = Request::fromGlobals(['REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7'], [], [], [], [], $cfg);
        $this->assertSame('203.0.113.7', $r->ip);
        $r = Request::fromGlobals(['REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '10.1.1.1', 'HTTP_X_FORWARDED_FOR' => 'garbage'], [], [], [], [], $cfg);
        $this->assertSame('10.1.1.1', $r->ip);
        $r = Request::fromGlobals(['REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '10.1.1.1'], [], [], [], [], ['force_https' => true]);
        $this->assertTrue($r->secure);
    }

    public function testDecompressionBombRejectedBeforeDecoding(): void
    {
        // Minimal PNG: signature + IHDR claiming 20000x20000 pixels; never reaches imagecreatefromstring.
        $ihdr = pack('NN', 20000, 20000) . "\x08\x06\x00\x00\x00";
        $png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr));
        $p = $this->tmp . '/bomb.png';
        file_put_contents($p, $png);
        $r = $this->app->media()->store(['name' => 'bomb.png', 'tmp_name' => $p, 'error' => 0, 'size' => strlen($png)], null);
        $this->assertArrayHasKey('error', $r);
        $this->assertStringContainsString('megapixel', $r['error']);
    }

    public function testFontMustHaveWoffMagic(): void
    {
        $p = $this->tmp . '/x.woff';
        file_put_contents($p, random_bytes(200));
        $r = $this->app->media()->store(['name' => 'x.woff', 'tmp_name' => $p, 'error' => 0, 'size' => 200], null);
        $this->assertArrayHasKey('error', $r);
        file_put_contents($p, 'wOFF' . random_bytes(200));
        $r = $this->app->media()->store(['name' => 'x.woff', 'tmp_name' => $p, 'error' => 0, 'size' => 204], null);
        $this->assertArrayHasKey('id', $r);
    }

    public function testPreviewRunsInOpaqueOrigin(): void
    {
        $this->loginAs($this->createUser(Roles::EDITOR));
        $id = $this->app->pages()->create(['slug' => 'p', 'title' => 'P', 'status' => 'draft', 'html' => '<p>x</p>', 'js' => 'alert(1)'], null);
        $r = $this->get('/admin/preview/' . $id . '/pagina');
        $this->assertSame(200, $r->status());
        $this->assertStringStartsWith('sandbox allow-scripts', (string)$r->header('Content-Security-Policy'));
        $this->assertStringContainsString("frame-ancestors 'self'", (string)$r->header('Content-Security-Policy'), 'only the panel frames it');
        $frame = $this->get('/admin/preview/' . $id . '?vista=telefono&tema=scuro');
        $this->assertStringContainsString('sandbox="allow-scripts allow-forms allow-popups"', $frame->body(), 'the frame stays isolated after a link is followed');
        $this->assertStringContainsString('data-device="telefono"', $frame->body());
        $this->assertStringContainsString('data-scheme="scuro"', $frame->body());
        $this->assertStringNotContainsString('alert(1)', $frame->body(), 'the page code never runs in the panel page');
        $this->assertSame('DENY', $frame->header('X-Frame-Options'));
    }
}
