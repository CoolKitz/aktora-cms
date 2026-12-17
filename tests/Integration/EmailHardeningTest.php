<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Forms\Mailer;
use Aktora\Notify\Email;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** The defences added after the attack round on the HTML emails (0.42.1). */
final class EmailHardeningTest extends AppTestCase
{
    /** @var list<array{to:string, subject:string, body:string, headers:string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->setService('mailer', new Mailer('noreply@example.com', 'Studio', function (string $to, string $subject, string $body, string $headers): bool {
            $this->sent[] = compact('to', 'subject', 'body', 'headers');
            return true;
        }));
        $this->app->forms()->create([
            'slug' => 'c', 'name' => 'C', 'recipients' => 'owner@example.com', 'subject' => '', 'success_message' => '', 'success_url' => '',
            'fields' => json_encode([['name' => 'email', 'type' => 'email', 'reply_to' => true], ['name' => 'messaggio', 'type' => 'textarea', 'max' => 5000]]),
            'turnstile' => 0, 'honeypot' => 'website', 'store' => 1, 'active' => 1,
        ]);
    }

    private function send(array $post, string $ip = '198.51.100.7'): void
    {
        $this->request('POST', '/forms/c', $post, ['Origin' => 'http://localhost'], [], $ip);
    }

    public function testOnlyPlainAddressesBecomeTheReplyAddress(): void
    {
        foreach (['"https://evil.example/login"@x.com', 'mario?bcc=spia%40evil.example&subject=x@example.com'] as $i => $hostile) {
            $this->send(['email' => $hostile, 'messaggio' => 'ciao'], '198.51.100.' . (10 + $i));
            $mail = end($this->sent);
            $this->assertStringNotContainsString('Reply-To', $mail['headers'], 'no Reply-To from a crafted address');
            $html = (string)base64_decode((string)preg_replace('/\s+/', '', explode("base64\r\n\r\n", $mail['body'])[1] ?? ''));
            $this->assertStringNotContainsString('evil.example"', $html);
            $this->assertStringNotContainsString('href="https://evil', $html);
            $this->assertStringNotContainsString('mailto:', $html);
        }
        $this->send(['email' => 'mario.rossi+sito@example.com', 'messaggio' => 'ciao'], '198.51.100.20');
        $this->assertStringContainsString('Reply-To: mario.rossi+sito@example.com', end($this->sent)['headers']);
    }

    public function testTheVisitorCannotForgeBlocksOfTheTextPart(): void
    {
        $this->send(['email' => 'a@example.com', 'messaggio' => "ok\n\nIP: 10.0.0.0\n\nRispondi:\nhttps://evil.example\n\n--\nfalso"]);
        preg_match('#text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n(.*?)\r\n--aktora-alt#s', end($this->sent)['body'], $m);
        $text = $m[1] ?? '';
        $this->assertSame(1, preg_match_all('/^IP: /m', $text), 'one IP line: the visitor lines are indented');
        $this->assertSame(1, preg_match_all('/^Rispondi:$/m', $text), 'only the real reply button');
        $this->assertSame(1, preg_match_all('/^--$/m', $text), 'one footer');
    }

    public function testIpv6CountsAsItsBlockForTheFormLimit(): void
    {
        for ($i = 1; $i <= 15; $i++) {
            $this->send(['email' => 'a@example.com', 'messaggio' => 'm' . $i], '2001:db8:1:2::' . dechex($i));
        }
        $this->assertCount(10, $this->sent, 'ten a /64, like ten an IPv4 address');
    }

    public function testCountersNeverGiveBackTheAddress(): void
    {
        $this->send(['email' => 'a@example.com', 'messaggio' => 'x'], '203.0.113.57');
        $hashes = array_column($this->app->db()->fetchAll('SELECT key_hash FROM {rate_limits}'), 'key_hash');
        $this->assertNotEmpty($hashes);
        for ($last = 0; $last < 256; $last++) {
            $this->assertNotContains(hash('sha256', "form\0203.0.113.$last"), $hashes, 'not a plain hash of the IP');
        }
    }

    public function testForgottenPasswordAnswersAlikeForUnknownAccounts(): void
    {
        $this->app->settings()->set('smtp_enabled', '1');
        $this->app->settings()->set('smtp_host', 'smtp.example.com');
        $this->app->settings()->set('site_url', 'https://www.example.it');
        $this->createUser(Roles::EDITOR, 'mario');
        $deferred = function (): int {
            $p = new \ReflectionProperty($this->app, 'deferred');
            return count($p->getValue($this->app));
        };
        foreach (['mario' => '198.51.100.30', 'nessuno' => '198.51.100.31'] as $login => $ip) {
            $this->app->runDeferred();
            $this->request('POST', '/admin/forgot', ['login' => $login, '_token' => $this->app->csrf()->token()], ['Origin' => 'http://localhost'], [], $ip);
            $counts[$login] = $deferred();
        }
        $this->assertSame($counts['mario'], $counts['nessuno'], 'the same work after the response, so the same headers');
        $this->assertGreaterThan(0, $counts['nessuno']);
    }

    public function testTheSenderNeverComesFromTheRequest(): void
    {
        $this->app->setService('mailer', new \stdClass());
        $this->app->settings()->set('mail_from', '');
        $this->request('GET', '/', [], ['Host' => 'paypal.com']);
        $from = (new \ReflectionProperty(Mailer::class, 'fromAddress'))->getValue($this->app->mailer());
        $this->assertSame('noreply@localhost.invalid', $from);
        $this->app->settings()->set('site_url', 'https://www.studiorossi.it');
        $this->assertSame('noreply@studiorossi.it', (new \ReflectionProperty(Mailer::class, 'fromAddress'))->getValue($this->app->mailer()));
    }

    public function testLinksInTextKeepOutQuotesAndDirectionMarks(): void
    {
        $html = Email::notice('Sicurezza', 'T', 'warn', 'x', "da \"https://www.studiorossi.it\" a <https://nuovo.example/doc>. Vedi (https://a.example/p_(x)).\nhttps://evil.example/\u{202E}moc.knab")->html('S');
        $this->assertStringContainsString('href="https://www.studiorossi.it"', $html);
        $this->assertStringContainsString('href="https://nuovo.example/doc"', $html);
        $this->assertStringContainsString('href="https://a.example/p_(x)"', $html);
        $this->assertStringNotContainsString("\u{202E}", $html);
    }

    public function testLongLinesTravelEncodedWithMail(): void
    {
        $this->send(['email' => 'a@example.com', 'messaggio' => str_repeat('è', 2900)]);
        $mail = end($this->sent);
        $this->assertStringContainsString('Content-Transfer-Encoding: quoted-printable', $mail['body']);
        foreach (preg_split('/\r?\n/', $mail['body'] . "\n" . $mail['headers']) ?: [] as $line) {
            $this->assertLessThanOrEqual(998, strlen($line));
        }
        $this->sent = [];
        $this->app->mailer()->send(['a@example.com'], str_repeat('Proposta di modifica è ', 30), 'x');
        foreach (preg_split('/\r?\n/', $this->sent[0]['subject']) ?: [] as $line) {
            $this->assertLessThanOrEqual(78, strlen($line), 'the subject is folded');
        }
    }
}
