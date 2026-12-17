<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Forms\Mailer;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** "Statistiche" as files: CSV, PDF with charts, and the monthly email with both attached. */
final class StatsExportTest extends AppTestCase
{
    private int $adminId;
    /** @var list<array{to: string, subject: string, body: string, headers: string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->setService('mailer', new Mailer('noreply@example.com', 'Aktora', function (string $to, string $subject, string $body, string $headers): bool {
            $this->sent[] = ['to' => $to, 'subject' => mb_decode_mimeheader($subject), 'body' => $body, 'headers' => $headers];
            return true;
        }));
        $this->loginAs($this->adminId);
        $this->post('/admin/pages', ['title' => 'Servizi', 'slug' => 'servizi', 'status' => 'published', 'lang' => 'it', 'html' => '<p>x</p>']);
        $this->post('/admin/tools/stats', ['enabled' => '1', 'retention' => '13']);
        $this->logout();
        $this->seed();
    }

    /** Thirty days of numbers, as the counter would have written them. */
    private function seed(): void
    {
        $db = $this->app->db();
        $stats = $this->app->stats();
        $page = (int)$this->app->pages()->findBySlug('servizi')['id'];
        for ($i = 0; $i < 60; $i++) {
            $day = $stats->daysAgo($i);
            $db->insert('stats_days', ['day' => $day, 'views' => 30 + $i, 'visits' => 12 + ($i % 7), 'visitors' => 10, 'seconds' => 600]);
            $db->insert('stats_pages', ['day' => $day, 'page_id' => $page, 'views' => 20, 'visitors' => 8, 'seconds' => 400, 'timed' => 10]);
            foreach ([['ref', 'google.com', 6], ['device', 'mobile', 9], ['browser', 'Safari', 7], ['search', '=HYPERLINK("http://x")', 1]] as [$dim, $value, $n]) {
                $db->insert('stats_dims', ['day' => $day, 'dim' => $dim, 'value' => $value, 'visits' => $n]);
            }
        }
    }

    /** The text the content streams of a PDF draw (decompressed). */
    private static function pdfText(string $pdf): string
    {
        preg_match_all("#/Filter /FlateDecode >>\nstream\n(.*?)\nendstream#s", $pdf, $m);
        return implode("\n", array_map(static fn(string $z): string => (string)gzuncompress($z), $m[1]));
    }

    public function testCsv(): void
    {
        $this->loginAs($this->adminId);
        $r = $this->get('/admin/stats/export.csv?giorni=30');
        $this->assertSame(200, $r->status());
        $this->assertStringStartsWith('text/csv', (string)$r->header('Content-Type'));
        $this->assertStringContainsString('attachment; filename="statistiche-', (string)$r->header('Content-Disposition'));
        $csv = $r->body();
        $this->assertStringStartsWith("\u{FEFF}Statistiche;", $csv);
        $this->assertStringContainsString("Giorno;Visite;Visitatori;Pagine viste;Secondi di visita\r\n", $csv);
        $this->assertStringContainsString("Servizi;/servizi;600;240;40\r\n", $csv);
        $this->assertStringContainsString("Telefono;270\r\n", $csv);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://x\"\")\";30", $csv, 'a formula stays text');
        $this->assertSame(30 + 1, substr_count($csv, "\r\n" . date('Y')) + substr_count($csv, "\r\nTotale"), 'one row per day plus the total');
        $this->assertContains('stats.exported', array_column($this->app->audit()->recent(5), 'action'));
    }

    public function testPdf(): void
    {
        $this->app->settings()->set('org_name', 'Studio Rossi');
        $this->loginAs($this->adminId);
        $r = $this->get('/admin/stats/export.pdf?giorni=90');
        $this->assertSame(200, $r->status());
        $this->assertSame('application/pdf', $r->header('Content-Type'));
        $pdf = $r->body();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertSame(1, preg_match('#/Type /Pages /Kids \[[^\]]+\] /Count (\d+)#', $pdf, $m));
        $this->assertGreaterThanOrEqual(3, (int)$m[1], '90 days of table over several pages');
        $text = self::pdfText($pdf);
        foreach (['(Studio Rossi)', '(Statistiche del sito)', '(Visite giorno per giorno)', '(Pagine pi' . "\xF9" . ' viste)', '(Servizi)', '(Telefono)', '(Pagina 1 di ' . $m[1] . ')'] as $needle) {
            $this->assertStringContainsString($needle, $text);
        }
        // Every object of the cross-reference table where it says it is.
        $this->assertSame(1, preg_match('/startxref\n(\d+)\n/', $pdf, $x));
        $this->assertStringStartsWith('xref', substr($pdf, (int)$x[1]));
        preg_match_all('/^(\d{10}) 00000 n $/m', $pdf, $offsets);
        foreach ($offsets[1] as $i => $offset) {
            $this->assertMatchesRegularExpression('/^' . ($i + 1) . ' 0 obj/', substr($pdf, (int)$offset, 20));
        }
        // Empty statistics: still a valid report.
        $this->app->stats()->clear();
        $empty = $this->get('/admin/stats/export.pdf?giorni=7')->body();
        $this->assertStringEndsWith("%%EOF\n", $empty);
    }

    public function testPermissions(): void
    {
        $this->loginAs($this->createUser(Roles::VIEWER, 'lettore'));
        $this->assertSame(403, $this->get('/admin/stats/export.csv')->status());
        $this->logout();
        $this->assertSame(303, $this->get('/admin/stats/export.pdf')->status(), 'only signed in');
        $this->loginAs($this->createUser(Roles::EDITOR, 'redattore'));
        $this->assertSame(200, $this->get('/admin/stats/export.csv?giorni=7')->status());
    }

    public function testMonthlyEmail(): void
    {
        $export = $this->app->statsExport();
        $export->monthlyMailIfDue();
        $this->assertSame('', $this->app->settings()->get('stats_mail_month'), 'off unless chosen');

        $this->loginAs($this->adminId);
        $this->post('/admin/tools/stats', ['enabled' => '1', 'retention' => '13', 'email_monthly' => '1']);
        $this->logout();
        $this->assertTrue($this->app->tools()->config('stats')['email_monthly']);
        $export->monthlyMailIfDue();
        $this->app->runDeferred();
        $this->assertSame([], $this->sent, 'just switched on: nothing about a month never chosen');
        $lastMonth = (new \DateTimeImmutable($this->app->stats()->today()))->modify('first day of last month');
        $this->assertSame($lastMonth->format('Y-m'), $this->app->settings()->get('stats_mail_month'));

        // A month later.
        $this->app->settings()->set('stats_mail_month', $lastMonth->modify('-1 month')->format('Y-m'));
        $export->monthlyMailIfDue();
        $export->monthlyMailIfDue();
        $this->assertSame([], $this->sent, 'after the response');
        $this->app->runDeferred();
        $this->assertCount(1, $this->sent, 'once, to the administrator');
        $mail = $this->sent[0];
        $this->assertStringContainsString('Statistiche di', $mail['subject']);
        $this->assertStringContainsString('multipart/mixed', $mail['headers']);
        $this->assertStringContainsString('filename="statistiche-' . $lastMonth->format('Y-m') . '.pdf"', $mail['body']);
        $this->assertStringContainsString('filename="statistiche-' . $lastMonth->format('Y-m') . '.csv"', $mail['body']);
        $this->assertStringContainsString('Visite:', $mail['body']);
        $this->assertContains('notify.stats_monthly', array_column($this->app->audit()->recent(5), 'action'));
        $this->sent = [];
        $export->monthlyMailIfDue();
        $this->app->runDeferred();
        $this->assertSame([], $this->sent, 'not twice in the same month');
    }

    public function testPdfWriterBasics(): void
    {
        $pdf = new \Aktora\Pdf\PdfDocument();
        $pdf->text(10, 10, "Perché (sì) \\ 100 € «ok»\x01", 10);
        $out = $pdf->output('Prova');
        $text = self::pdfText($out);
        $this->assertStringContainsString('(Perch' . "\xE9" . ' \\(s' . "\xEC" . '\\) \\\\ 100 ' . "\x80" . ' ' . "\xAB" . 'ok' . "\xBB" . ' ) Tj', $text, 'WinAnsi, escaped, no control characters');
        $this->assertEqualsWithDelta(5.56 * 3, \Aktora\Pdf\PdfDocument::width('abc', 10) + 0.56, 1.0);
    }
}
