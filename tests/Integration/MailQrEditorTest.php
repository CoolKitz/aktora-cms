<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Forms\Mailer;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class MailQrEditorTest extends AppTestCase
{
    /** @var resource|null */
    private $proc = null;
    private string $transcript = '';

    protected function tearDown(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc);
            proc_close($this->proc);
        }
        parent::tearDown();
    }

    private function startFakeSmtp(bool $rejectAuth = false): int
    {
        $portFile = $this->tmp . '/smtp.port';
        $this->transcript = $this->tmp . '/smtp.log';
        $cmd = [PHP_BINARY, dirname(__DIR__) . '/fixtures/fake-smtp.php', $portFile, $this->transcript];
        if ($rejectAuth) {
            $cmd[] = 'reject-auth';
        }
        $this->proc = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        // The file may exist before the port is written into it (file_put_contents is not atomic): wait for the number.
        $port = 0;
        for ($i = 0; $i < 250 && $port === 0; $i++) {
            usleep(20000);
            $port = (int)@file_get_contents($portFile);
        }
        $this->assertGreaterThan(0, $port, 'fake SMTP server did not start');
        return $port;
    }

    private function transcript(): string
    {
        // Wait for the fake server to finish (it may still be writing the transcript when the file appears).
        for ($i = 0; $i < 150; $i++) {
            $running = is_resource($this->proc) && proc_get_status($this->proc)['running'];
            if (!$running && is_file($this->transcript)) {
                break;
            }
            usleep(20000);
        }
        return (string)@file_get_contents($this->transcript);
    }

    public function testSmtpDeliveryWithAuthAndEncodedHeaders(): void
    {
        $port = $this->startFakeSmtp();
        $mailer = new Mailer('noreply@example.com', 'Sito Città', null, [
            'host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'username' => 'info@example.com', 'password' => 'segreta',
        ]);
        $ok = $mailer->send(['info@example.com', 'not-an-email'], "Nuovo messaggio è arrivato\r\nBcc: evil@example.com", "Ciao,\nriga due", 'mario@example.com');
        $this->assertTrue($ok, $mailer->lastError());
        $log = $this->transcript();
        $this->assertStringContainsString('AUTH PLAIN', $log);
        $this->assertStringContainsString(base64_encode("\0info@example.com\0segreta"), $log);
        $this->assertStringContainsString('MAIL FROM:<noreply@example.com>', $log);
        $this->assertStringContainsString('RCPT TO:<info@example.com>', $log);
        $this->assertStringNotContainsString('not-an-email', $log);
        $this->assertStringContainsString('Reply-To: mario@example.com', $log);
        $this->assertMatchesRegularExpression('/^Subject: =\?utf-8\?/mi', $log, 'non-ASCII subject is encoded');
        $this->assertStringNotContainsString("\nBcc: evil@example.com", $log, 'no header injection through the subject');
        $this->assertStringNotContainsString('RCPT TO:<evil@example.com>', $log);
    }

    public function testSmtpAuthFailureIsReported(): void
    {
        $port = $this->startFakeSmtp(rejectAuth: true);
        $mailer = new Mailer('noreply@example.com', 'X', null, ['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'username' => 'u', 'password' => 'wrong']);
        $this->assertFalse($mailer->send(['info@example.com'], 's', 'b'));
        $this->assertStringContainsString('authenticate', strtolower($mailer->lastError()));
        $this->assertStringNotContainsString('wrong', $mailer->lastError(), 'password never echoed');
    }

    public function testSilentSmtpServerTimesOut(): void
    {
        // Listening but never accepting: the TCP handshake succeeds and the greeting never comes.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server);
        $port = (int)substr(strrchr((string)stream_socket_get_name($server, false), ':') ?: ':0', 1);
        $mailer = (new Mailer('noreply@example.com', 'X', null, ['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'username' => '', 'password' => '']))->withTimeout(1);
        $start = microtime(true);
        $this->assertFalse($mailer->send(['info@example.com'], 's', 'b'));
        $this->assertLessThan(5, microtime(true) - $start, 'the reply wait is bounded by the timeout, not 300 s');
        fclose($server);
    }

    public function testFormEmailCarriesTheShortenedIp(): void
    {
        $port = $this->startFakeSmtp();
        foreach (['mail_from' => 'noreply@example.com', 'smtp_enabled' => '1', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string)$port, 'smtp_encryption' => 'none'] as $key => $value) {
            $this->app->settings()->set($key, $value);
        }
        $this->app->forms()->create([
            'slug' => 'c', 'name' => 'C', 'fields' => json_encode([['name' => 'nome', 'type' => 'text']]), 'recipients' => 'info@example.com', 'subject' => '',
            'success_message' => '', 'success_url' => '', 'turnstile' => 0, 'honeypot' => 'website', 'store' => 0, 'active' => 1,
        ]);
        $this->request('POST', '/forms/c', ['nome' => 'x'], ['Origin' => 'http://localhost'], [], '198.51.100.123');
        $log = quoted_printable_decode(str_replace("\r\n", "\n", $this->transcript()));
        $this->assertStringContainsString('IP: 198.51.100.0', $log);
        $this->assertStringNotContainsString('198.51.100.123', $log);
    }

    public function testSettingsStoreSmtpPasswordEncryptedAndTestEmailUsesSmtp(): void
    {
        $adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($adminId);
        $port = $this->startFakeSmtp();

        $bad = $this->post('/admin/settings', ['site_name' => 'S', 'home_slug' => 'home', 'smtp_enabled' => '1', 'smtp_host' => 'bad host!', 'smtp_port' => '99999', 'smtp_encryption' => 'rot13']);
        $this->assertSame(422, $bad->status());

        $r = $this->post('/admin/settings', [
            'site_name' => 'S', 'home_slug' => 'home', 'mail_from' => 'noreply@example.com',
            'smtp_enabled' => '1', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string)$port, 'smtp_encryption' => 'none',
            'smtp_username' => 'info@example.com', 'smtp_password' => 'Password-Smtp-1',
        ]);
        $this->assertSame(303, $r->status(), strip_tags($r->body()));
        $this->assertNotSame('Password-Smtp-1', $this->app->settings()->get('smtp_password'));
        $this->assertSame('Password-Smtp-1', $this->app->decryptSetting('smtp_password'));
        $this->assertStringNotContainsString('Password-Smtp-1', $this->get('/admin/settings')->body());

        // Saving again without a password keeps the stored one.
        $this->post('/admin/settings', ['site_name' => 'S', 'home_slug' => 'home', 'mail_from' => 'noreply@example.com', 'smtp_enabled' => '1', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string)$port, 'smtp_encryption' => 'none', 'smtp_username' => 'info@example.com']);
        $this->assertSame('Password-Smtp-1', $this->app->decryptSetting('smtp_password'));

        $r = $this->post('/admin/settings/test-email');
        $this->assertRedirectTo('/admin/settings', $r);
        $this->assertStringContainsString('RCPT TO:<admin@example.com>', $this->transcript());
        $this->assertContains('settings.mail_test', array_column($this->app->audit()->recent(3), 'action'));
    }

    public function testTotpSetupShowsLocalQrCode(): void
    {
        $this->createUser(Roles::ADMIN, 'admin', 'CorrectHorse-Battery-9');
        $this->post('/admin/login', ['login' => 'admin', 'password' => 'CorrectHorse-Battery-9']);
        $page = $this->get('/admin/2fa/setup');
        $this->assertSame(200, $page->status());
        $this->assertMatchesRegularExpression('#<img src="data:image/svg\+xml;base64,[A-Za-z0-9+/=]+"#', $page->body());
        preg_match('#data:image/svg\+xml;base64,([A-Za-z0-9+/=]+)#', $page->body(), $m);
        $this->assertStringContainsString('<svg', (string)base64_decode($m[1]));
        $svg = (string)base64_decode($m[1]);
        foreach (['href', '<image', 'url(', '<script', '<foreignObject'] as $needle) {
            $this->assertStringNotContainsString($needle, $svg, 'no external resources or scripts in the QR SVG');
        }
        $this->assertStringContainsString("img-src 'self' data:", (string)$page->header('Content-Security-Policy'));
    }

    public function testTotpSetupWithoutQrWhenTheAddressIsTooLong(): void
    {
        // The longest the panel allows still fits (level L): 100 characters of 4 bytes, 12 once in the address, twice.
        $this->app->settings()->set('site_name', str_repeat('𝔄', 100));
        $this->createUser(Roles::ADMIN, 'admin', 'CorrectHorse-Battery-9');
        $this->post('/admin/login', ['login' => 'admin', 'password' => 'CorrectHorse-Battery-9']);
        $this->assertStringContainsString('data:image/svg+xml', $this->get('/admin/2fa/setup')->body());
        $this->post('/admin/logout');
        // Beyond what the panel allows (a name written into the database by hand): the page still works.
        $this->app->settings()->set('site_name', str_repeat('𝔄', 130));
        $this->post('/admin/login', ['login' => 'admin', 'password' => 'CorrectHorse-Battery-9']);
        $page = $this->get('/admin/2fa/setup');
        $this->assertSame(200, $page->status());
        $body = html_entity_decode($page->body(), ENT_QUOTES);
        $this->assertStringNotContainsString('data:image/svg+xml', $body);
        $this->assertStringContainsString('troppo lungo per un codice QR', $body);
        $this->assertStringContainsString('<details class="mt-s" open>', $body, 'the key to type in is shown at once');
    }

    public function testCodeEditorLoadedOnlyWhereNeeded(): void
    {
        $this->loginAs($this->createUser(Roles::EDITOR));
        $editor = $this->get('/admin/pages/new')->body();
        $this->assertMatchesRegularExpression('#<script nonce="[^"]+" src="/assets/editor\.js\?v=[^"]+"></script>#', $editor);
        foreach (['html', 'css', 'js'] as $lang) {
            $this->assertStringContainsString('data-lang="' . $lang . '"', $editor);
        }
        $this->assertStringNotContainsString('editor.js', $this->get('/admin')->body());
        // Forms: visual field editor (its own script), code editor only for the form's CSS.
        $forms = $this->get('/admin/forms/new')->body();
        $this->assertStringContainsString('data-lang="css"', $forms);
        $this->assertMatchesRegularExpression('#<script nonce="[^"]+" src="/assets/form-builder\.js\?v=[^"]+"></script>#', $forms);
        $this->assertStringNotContainsString('form-builder.js', $editor);
        $this->assertFileExists(dirname(__DIR__, 2) . '/public/assets/form-builder.js');
        $this->assertFileExists(dirname(__DIR__, 2) . '/public/assets/editor.js');
    }
}
