<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Forms\Mailer;
use Aktora\Notify\Email;
use PHPUnit\Framework\TestCase;

final class EmailTest extends TestCase
{
    private function sample(): Email
    {
        return (new Email('Modulo di contatto', 'Nuovo messaggio dal modulo "Contatti"'))
            ->status('info', 'Nuovo messaggio')
            ->para('Visita https://example.com/pagina?a=1&b=2.')
            ->rows([['Nome', '<script>alert(1)</script>'], ['Messaggio', "riga uno\nriga due"]])
            ->facts([['IP', '198.51.100.0']])
            ->button('Guarda cosa cambia', 'https://example.com/diff', 'Tutte le revisioni', 'https://example.com/revisions')
            ->footer('Le notifiche si gestiscono in Impostazioni.');
    }

    public function testTextAndHtmlSayTheSameThings(): void
    {
        $text = $this->sample()->text();
        $this->assertStringContainsString('Nome: <script>alert(1)</script>', $text, 'the text part is plain text');
        $this->assertStringContainsString("Guarda cosa cambia:\nhttps://example.com/diff", $text);
        $this->assertStringContainsString("Tutte le revisioni:\nhttps://example.com/revisions", $text);
        $this->assertStringContainsString('IP: 198.51.100.0', $text);

        $html = $this->sample()->html('Studio <Rossi>', 'https://example.com/assets/brand/aktora-mail.png');
        $this->assertStringNotContainsString('<script>', $html, 'values never become markup');
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('Studio &lt;Rossi&gt;', $html);
        $this->assertStringContainsString('<a href="https://example.com/pagina?a=1&amp;b=2"', $html, 'addresses in text become links, without the final full stop');
        $this->assertStringContainsString('riga uno<br />', $html);
        $this->assertStringContainsString('prefers-color-scheme:dark', $html, 'dark mode follows the mail client');
        $this->assertStringContainsString('.ae-main,.ae-alt{float:none!important;clear:both!important}', $html, 'on a phone the second link goes under the button');
        $this->assertStringContainsString('src="https://example.com/assets/brand/aktora-mail.png"', $html);
    }

    public function testUnsafeAddressesAreDropped(): void
    {
        $html = (new Email('X', 'Y'))->button('Clicca', 'javascript:alert(1)')->para('vai su javascript:alert(1)')->html('S', 'data:image/png;base64,AAAA');
        $this->assertStringNotContainsString('href="javascript', $html);
        $this->assertStringNotContainsString('src="data:', $html, 'the logo only from a web address');
        $alt = (new Email('X', 'Y'))->button('Ok', 'https://example.com/', 'Altro', 'javascript:alert(1)')->html('S');
        $this->assertStringNotContainsString('javascript:', $alt);
        $this->assertStringContainsString('href="mailto:mario@example.com"', (new Email('X', 'Y'))->button('Rispondi', 'mailto:mario@example.com')->html('S'));
    }

    public function testMailerSendsHtmlWithItsTextTwin(): void
    {
        $sent = [];
        $mailer = new Mailer('noreply@example.com', 'Sito', function (string $to, string $subject, string $body, string $headers) use (&$sent): bool {
            $sent[] = compact('body', 'headers');
            return true;
        }, null, 'https://example.com/logo.png');
        $this->assertTrue($mailer->send(['a@example.com'], 'Oggetto', $this->sample()));
        $this->assertMatchesRegularExpression('#Content-Type: multipart/alternative; boundary="aktora-alt-[0-9a-f]+"#', $sent[0]['headers']);
        $this->assertStringContainsString("Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\nNuovo messaggio", $sent[0]['body']);
        $this->assertSame(1, preg_match('#Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+/=\r\n]+)--#', $sent[0]['body'], $m));
        $this->assertStringContainsString('src="https://example.com/logo.png"', (string)base64_decode((string)preg_replace('/\s+/', '', $m[1])));

        // With attachments: mixed, the alternative first, then the files.
        $mailer->send(['a@example.com'], 'Oggetto', $this->sample(), null, [['name' => 'r.csv', 'mime' => 'text/csv', 'data' => 'a,b']]);
        $this->assertStringContainsString('multipart/mixed', $sent[1]['headers']);
        $this->assertStringContainsString('Content-Type: multipart/alternative;', $sent[1]['body']);
        $this->assertStringContainsString('filename="r.csv"', $sent[1]['body']);

        // Plain text stays plain text.
        $mailer->send(['a@example.com'], 'Oggetto', 'Solo testo');
        $this->assertStringContainsString('Content-Type: text/plain', $sent[2]['headers']);
        $this->assertSame('Solo testo', $sent[2]['body']);
    }
}
