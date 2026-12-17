<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Forms\Turnstile;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Why a Turnstile check failed: kept, logged and said on the panel's pages. */
final class TurnstileRefusalTest extends AppTestCase
{
    /** @var string|false what the fake Cloudflare answers */
    private string|false $answer = '{"success":true}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser(Roles::EDITOR, 'mario');
        $this->app->setService('turnstile', new Turnstile(fn(string $url, array $post): string|false => $this->answer));
        $this->app->settings()->set('turnstile_site_key', '0x4AAAAAAAtest');
        $this->app->settings()->set('turnstile_secret', $this->app->crypto()->encrypt('0x4AAAAAAAsecret'));
        $this->app->settings()->set('turnstile_on_login', '1');
    }

    public function testReasons(): void
    {
        $cases = [
            ['', 'x', '{"success":true}', 'no-secret', 'chiave segreta'],
            ['s', '', '{"success":true}', 'no-response', 'non ha dato una risposta'],
            ['s', 'x', false, 'unreachable', 'contattare Cloudflare'],
            ['s', 'x', '{"success":false,"error-codes":["invalid-input-secret"]}', 'invalid-input-secret', 'chiave segreta'],
            ['s', 'x', '{"success":false,"error-codes":["timeout-or-duplicate"]}', 'timeout-or-duplicate', 'scaduta'],
            ['s', 'x', '{"success":false,"error-codes":["<script>","invalid-input-response"]}', 'invalid-input-response', 'non riconosce'],
            ['s', 'x', 'non json', 'bad-answer', 'rifiutato'],
        ];
        foreach ($cases as [$secret, $token, $answer, $reason, $words]) {
            $this->answer = $answer;
            $t = $this->app->turnstile();
            $this->assertFalse($t->verify($secret, $token));
            $this->assertSame($reason, $t->lastError());
            $this->assertStringContainsString($words, $t->refusalMessage());
            $this->assertStringContainsString('(codice: ' . $reason . ')', $t->refusalMessage());
        }
        $this->answer = '{"success":true}';
        $this->assertTrue($this->app->turnstile()->verify('s', 'x'));
        $this->assertSame('', $this->app->turnstile()->lastError());
    }

    public function testThePanelSaysWhyAndLogsIt(): void
    {
        $this->answer = '{"success":false,"error-codes":["invalid-input-secret"]}';
        $this->get('/admin/login');
        $r = $this->post('/admin/login', ['login' => 'mario', 'password' => 'CorrectHorse-Battery-9', 'cf-turnstile-response' => 'tok']);
        $this->assertSame(422, $r->status());
        $this->assertStringContainsString('chiave segreta di Turnstile', $r->body());
        $this->assertStringContainsString('codice: invalid-input-secret', $r->body());
        $row = $this->app->db()->fetch("SELECT details FROM {audit_log} WHERE action = 'login.turnstile_failed' ORDER BY id DESC LIMIT 1");
        $this->assertNotNull($row);
        $this->assertStringContainsString('invalid-input-secret', (string)$row['details']);

        $this->app->settings()->set('site_url', 'https://www.example.it');
        $this->app->settings()->set('smtp_enabled', '1');
        $this->app->settings()->set('smtp_host', 'smtp.example.it');
        $this->app->settings()->set('login_link_enabled', '1');
        $this->answer = '{"success":false,"error-codes":["timeout-or-duplicate"]}';
        $this->get('/admin/login/link');
        $link = $this->post('/admin/login/link', ['login' => 'mario', 'cf-turnstile-response' => 'tok']);
        $this->assertSame(422, $link->status());
        $this->assertStringContainsString('codice: timeout-or-duplicate', $link->body());
        $this->assertSame(1, (int)$this->app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'turnstile.failed' AND details LIKE '%login_link%'"));
        $forgot = $this->post('/admin/forgot', ['login' => 'mario', 'cf-turnstile-response' => '']);
        $this->assertStringContainsString('codice: no-response', $forgot->body());
    }
}
