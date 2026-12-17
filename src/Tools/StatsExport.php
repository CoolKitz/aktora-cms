<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;
use Aktora\Notify\Email;
use Aktora\Pdf\PdfDocument;

/**
 * "Statistiche" as files: a CSV for spreadsheets and a PDF report with charts (the one approved on 25/11/2026,
 * in the violet, lilac and azure of the logo). Only totals: nothing about single visitors.
 */
final class StatsExport
{
    private const VIOLET = '#6C3DF0';
    private const AZURE = '#0EA5E9';
    private const LILAC = '#A78BFA';
    private const SOFT = '#EEE8FD';
    private const AZURE_SOFT = '#E0F2FE';
    private const INK = '#1A1440';
    private const MUTED = '#6B6590';
    private const LINE = '#E4DEF7';
    private const MONTHS = ['', 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
    private const WEEKDAYS = ['lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica'];
    private const M = 42.0;

    public function __construct(private App $app)
    {
    }

    // ---- CSV ------------------------------------------------------------------------------------------------------

    /**
     * Semicolon-separated (Excel and Numbers in Italian open it as it is), UTF-8 with BOM, one block per table.
     * Cells that a spreadsheet would read as a formula start with an apostrophe.
     * @param array<string,mixed> $report Stats::report()/reportRange()
     */
    public function csv(array $report): string
    {
        $rows = [];
        $rows[] = ['Statistiche', $this->siteName(), 'dal', (string)$report['from'], 'al', (string)$report['to']];
        $rows[] = [];
        $rows[] = ['Giorno', 'Visite', 'Visitatori', 'Pagine viste', 'Secondi di visita'];
        foreach ($report['series'] as $day => $d) {
            $rows[] = [(string)$day, $d['visits'], $d['visitors'], $d['views'], $d['seconds']];
        }
        $t = $report['totals'];
        $rows[] = ['Totale', $t['visits'], $t['visitors'], $t['views'], $t['seconds']];
        $rows[] = [];
        $rows[] = ['Pagina', 'Indirizzo', 'Pagine viste', 'Visitatori', 'Tempo medio sulla pagina (s)'];
        foreach ($report['pages'] as $p) {
            [$title, $path] = $this->pageLabel($p);
            $timed = (int)($p['timed'] ?? 0);
            $rows[] = [$title, $path, (int)$p['views'], (int)$p['visitors'], $timed > 0 ? (int)round((int)$p['seconds'] / $timed) : ''];
        }
        foreach (Stats::DIMS as $dim => $label) {
            $list = $report['dims'][$dim] ?? [];
            if ($list === []) {
                continue;
            }
            $rows[] = [];
            $rows[] = [ucfirst($label), in_array($dim, ['search', 'search_none'], true) ? 'Ricerche' : 'Visite'];
            foreach ($list as $r) {
                $rows[] = [$this->dimValue($dim, (string)$r['value']), (int)$r['visits']];
            }
        }
        $out = "\u{FEFF}";
        foreach ($rows as $row) {
            $out .= implode(';', array_map(static fn(mixed $v): string => self::cell($v), $row)) . "\r\n";
        }
        return self::csvText($out);
    }

    /**
     * The CSV is sent as text/csv, as a download, with nosniff (Response::file headers, StatsController::export):
     * no browser renders it as a page, so site texts in it (names, pages, sources) need no HTML escaping.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function csvText(string $csv): string
    {
        return $csv;
    }

    private static function cell(mixed $v): string
    {
        if (is_int($v)) {
            return (string)$v;
        }
        $v = str_replace(["\r", "\n"], ' ', (string)$v);
        if ($v !== '' && strpbrk($v[0], "=+-@\t") !== false) {
            $v = "'" . $v;
        }
        return str_contains($v, ';') || str_contains($v, '"') ? '"' . str_replace('"', '""', $v) . '"' : $v;
    }

    // ---- PDF ------------------------------------------------------------------------------------------------------

    /** @param array<string,mixed> $report */
    public function pdf(array $report, ?int $previousVisits = null): string
    {
        $pdf = new PdfDocument();
        $W = PdfDocument::W - 2.0 * self::M;
        $M = self::M;
        $t = $report['totals'];
        $series = $report['series'];
        $days = array_keys($series);
        $range = $this->longDate((string)$report['from']) . ' – ' . $this->longDate((string)$report['to']);
        $logo = $this->logoJpeg();
        $newPage = function () use ($pdf, $logo, $range, $M, $W): void {
            $pdf->addPage();
            $pdf->rect(0, 0, PdfDocument::W * 0.62, 6, self::VIOLET);
            $pdf->rect(PdfDocument::W * 0.62, 0, PdfDocument::W * 0.38, 6, self::AZURE);
            $x = $M;
            if ($logo !== null) {
                $pdf->jpeg($logo, $M, 26, 30);
                $x += 40.0;
            }
            $pdf->textFit($x, 40, $this->siteName(), $W * 0.55, 17, self::INK, true);
            $pdf->textFit($x, 54, $this->siteHost(), $W * 0.5, 9, self::MUTED);
            $pdf->text($M + $W, 38, 'Statistiche del sito', 11, self::INK, true, 'right');
            $pdf->text($M + $W, 52, $range, 9, self::MUTED, false, 'right');
            $pdf->line($M, 70, $M + $W, 70, self::LINE, 0.8);
        };
        $ensure = function (float $y, float $need) use ($newPage): float {
            if ($y + $need > PdfDocument::H - 50.0) {
                $newPage();
                return 96.0;
            }
            return $y;
        };
        $num = static fn(int|float $n, int $dec = 0): string => number_format((float)$n, $dec, ',', '.');

        $newPage();
        // The four numbers.
        $y = 92.0;
        $avg = $t['visits'] > 0 ? intdiv((int)$t['seconds'], (int)$t['visits']) : 0;
        $change = $previousVisits !== null && $previousVisits > 0 ? ($t['visits'] - $previousVisits) / $previousVisits * 100 : null;
        $kpi = [
            ['Visite', $num($t['visits']), $change === null ? 'nel periodo' : ($change >= 0 ? '+' : '−') . $num(abs($change)) . ' % sul periodo prima', $change !== null && $change >= 0 ? '#0B7A53' : ($change === null ? self::MUTED : '#B42E2E')],
            ['Visitatori', $num($t['visitors']), 'somma dei giorni', self::MUTED],
            ['Pagine viste', $num($t['views']), $t['visits'] > 0 ? $num($t['views'] / $t['visits'], 1) . ' per visita' : '—', self::MUTED],
            ['Tempo medio', $this->duration($avg), 'di una visita, pagina visibile', self::MUTED],
        ];
        $bw = ($W - 30.0) / 4.0;
        foreach ($kpi as $i => [$label, $value, $note, $noteColor]) {
            $bx = $M + (float)$i * ($bw + 10.0);
            $pdf->rect($bx, $y, $bw, 64, '#FFFFFF', self::LINE, 6);
            $pdf->rect($bx + 10.0, $y + 9.0, 18, 3, $i % 2 === 0 ? self::VIOLET : self::AZURE, null, 1.5);
            $pdf->text($bx + 10.0, $y + 24.0, $label, 8.5, self::MUTED);
            $pdf->text($bx + 10.0, $y + 44.0, $value, 18, self::INK, true);
            $pdf->textFit($bx + 10.0, $y + 57.0, $note, $bw - 16.0, 7, $noteColor, $noteColor !== self::MUTED);
        }

        // Visits day by day.
        $y = 186.0;
        $pdf->text($M, $y, 'Visite giorno per giorno', 12, self::INK, true);
        $pdf->text($M + $W, $y, 'visite e visitatori', 8, self::MUTED, false, 'right');
        $cx = $M + 28.0;
        $cy = $y + 16.0;
        $cw = $W - 28.0;
        $ch = 150.0;
        $values = array_map(static fn(array $d): int => (int)$d['visits'], array_values($series));
        $max = max(1, ...($values === [] ? [1] : $values));
        $pow = 10 ** (int)floor(log10($max));
        $top = $max <= $pow ? $pow : ($max <= 2 * $pow ? 2 * $pow : ($max <= 5 * $pow ? 5 * $pow : 10 * $pow));
        $n = count($days);
        $step = $n > 1 ? $cw / (float)($n - 1) : $cw;
        foreach ($days as $i => $day) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$day);
            if ($n <= 92 && $dt !== false && (int)$dt->format('N') >= 6) {
                $pdf->rect($cx + (float)$i * $step - $step / 2.0, $cy, $step, $ch, '#F7F5FD');
            }
        }
        for ($g = 0; $g <= 4; $g++) {
            $gy = $cy + $ch - $ch * (float)$g / 4.0;
            $pdf->line($cx, $gy, $cx + $cw, $gy, $g === 0 ? '#C9C0EE' : self::LINE, $g === 0 ? 0.8 : 0.5, $g !== 0);
            $pdf->text($cx - 6.0, $gy + 3.0, $num($top * $g / 4), 7, self::MUTED, false, 'right');
        }
        $pv = [];
        $pu = [];
        $labelEvery = max(1, (int)ceil($n / 7));
        foreach ($days as $i => $day) {
            $px = $n > 1 ? $cx + (float)$i * $step : $cx + $cw / 2.0;
            $pv[] = [$px, $cy + $ch - $ch * (float)$series[$day]['visits'] / (float)$top];
            $pu[] = [$px, $cy + $ch - $ch * (float)$series[$day]['visitors'] / (float)$top];
            if ($i % $labelEvery === 0 || $i === $n - 1) {
                $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$day);
                $pdf->text($px, $cy + $ch + 13.0, $dt !== false ? $dt->format('j/n') : (string)$day, 7, self::MUTED, false, 'center');
            }
        }
        if (count($pv) > 1) {
            $pdf->area($pv, $cy + $ch, '#E9E2FD');
            $pdf->polyline($pu, self::AZURE, 1.3);
            $pdf->polyline($pv, self::VIOLET, 1.8);
            $peak = array_search($max, $values, true);
            if (is_int($peak)) {
                $near = $pv[$peak][0] > $cx + $cw - 40.0;
                $pdf->circle($pv[$peak][0], $pv[$peak][1], 2.6, self::VIOLET);
                $pdf->text($pv[$peak][0] + ($near ? 4.0 : 0.0), $pv[$peak][1] - 7.0, 'massimo: ' . $num($max), 7, self::INK, true, $near ? 'right' : 'center');
            }
        }
        $ly = $cy + $ch + 28.0;
        $pdf->rect($cx, $ly - 6.0, 12, 3, self::VIOLET);
        $pdf->text($cx + 16.0, $ly, 'Visite', 7.5, self::MUTED);
        $pdf->rect($cx + 60.0, $ly - 6.0, 12, 3, self::AZURE);
        $pdf->text($cx + 76.0, $ly, 'Visitatori', 7.5, self::MUTED);
        if ($n <= 92) {
            $pdf->rect($cx + 130.0, $ly - 8.0, 10, 8, '#F7F5FD', self::LINE);
            $pdf->text($cx + 144.0, $ly, 'Sabato e domenica', 7.5, self::MUTED);
        }

        // Most viewed pages.
        $y = $ly + 30.0;
        $rows = [];
        foreach (array_slice($report['pages'], 0, 10) as $p) {
            [$title, $path] = $this->pageLabel($p);
            $rows[] = [$title, $path, (int)$p['views']];
        }
        if ($rows !== []) {
            $y = $ensure($y, 40.0 + 17.0 * (float)count($rows));
            $pdf->text($M, $y, 'Pagine più viste', 12, self::INK, true);
            $pdf->text($M + $W, $y, 'pagine viste', 8, self::MUTED, false, 'right');
            $y = $this->bars($pdf, $M, $y + 14.0, $W, $rows, max(1, (int)$t['views']), self::VIOLET, self::SOFT) + 18.0;
        }

        // The other tables two by two.
        $pairs = [['ref', 'device'], ['browser', 'search'], ['utm_campaign', 'search_none']];
        $titles = ['ref' => 'Da dove arrivano', 'device' => 'Dispositivi', 'browser' => 'Browser', 'search' => 'Parole cercate nel sito', 'utm_campaign' => 'Campagne', 'search_none' => 'Cercate senza risultati'];
        $half = ($W - 24.0) / 2.0;
        foreach ($pairs as $k => $pair) {
            $lists = [];
            foreach ($pair as $dim) {
                $list = array_slice($report['dims'][$dim] ?? [], 0, 8);
                if ($list !== []) {
                    $lists[$dim] = array_map(fn(array $r): array => [$this->dimValue($dim, (string)$r['value']), (int)$r['visits']], $list);
                }
            }
            if ($lists === []) {
                continue;
            }
            $y = $ensure($y, 36.0 + 17.0 * (float)max(array_map('count', $lists)));
            $col = 0;
            $bottom = $y;
            foreach ($lists as $dim => $list) {
                $x = $M + (float)$col * ($half + 24.0);
                $pdf->text($x, $y, $titles[$dim], 12, self::INK, true);
                $total = max(1, array_sum(array_column($list, 1)));
                $color = ($k + $col) % 2 === 0 ? [self::LILAC, self::SOFT] : [self::AZURE, self::AZURE_SOFT];
                $bottom = max($bottom, $this->bars($pdf, $x, $y + 14.0, $half, $list, $total, $color[0], $color[1]));
                $col++;
            }
            $y = $bottom + 18.0;
        }

        // Day by day table.
        $cols = [['Giorno', 0.0, 'left'], ['Visite', 210.0, 'right'], ['Visitatori', 300.0, 'right'], ['Pagine viste', 400.0, 'right'], ['Pagine per visita', $W, 'right']];
        $head = function (float $y) use ($pdf, $cols, $M): float {
            $pdf->rect($M, $y, PdfDocument::W - 2.0 * $M, 16, self::SOFT, null, 3);
            foreach ($cols as [$label, $x, $al]) {
                $pdf->text($M + ($al === 'left' ? 8.0 : $x - 8.0), $y + 11.0, $label, 8, self::INK, true, $al);
            }
            return $y + 16.0;
        };
        $y = $ensure($y, 80.0);
        $pdf->text($M, $y, 'Giorno per giorno', 12, self::INK, true);
        $pdf->text($M + $W, $y, 'la stessa tabella è nel file CSV', 8, self::MUTED, false, 'right');
        $y = $head($y + 14.0);
        $i = 0;
        foreach ($series as $day => $d) {
            if ($y + 14.0 > PdfDocument::H - 50.0) {
                $newPage();
                $y = $head(96.0);
            }
            if ($i % 2 === 1) {
                $pdf->rect($M, $y, $W, 14, '#FAF8FF');
            }
            $cells = [$this->weekdayDate((string)$day), $num($d['visits']), $num($d['visitors']), $num($d['views']), $d['visits'] > 0 ? $num($d['views'] / $d['visits'], 1) : '—'];
            foreach ($cols as $c => [, $x, $al]) {
                $pdf->text($M + ($al === 'left' ? 8.0 : $x - 8.0), $y + 10.0, $cells[$c], 8, self::INK, false, $al);
            }
            $y += 14.0;
            $i++;
        }
        if ($y + 16.0 > PdfDocument::H - 50.0) {
            $newPage();
            $y = 96.0;
        }
        $pdf->line($M, $y, $M + $W, $y, self::LINE);
        $totals = ['Totale', $num($t['visits']), $num($t['visitors']), $num($t['views']), $t['visits'] > 0 ? $num($t['views'] / $t['visits'], 1) : '—'];
        foreach ($cols as $c => [, $x, $al]) {
            $pdf->text($M + ($al === 'left' ? 8.0 : $x - 8.0), $y + 12.0, $totals[$c], 8, self::INK, true, $al);
        }

        // Footers, now that the number of pages is known.
        $of = $pdf->pageCount();
        $generated = ('Statistiche senza cookie, senza indirizzi IP · generato da ' . \Aktora\Core\Brand::NAME . ' il ') . $this->longDate($this->app->stats()->today());
        $pdf->eachPage(function (PdfDocument $doc, int $index) use ($M, $W, $of, $generated): void {
            $doc->text($M, PdfDocument::H - 24.0, $generated, 7.5, self::MUTED);
            $doc->text($M + $W, PdfDocument::H - 24.0, 'Pagina ' . ($index + 1) . ' di ' . $of, 7.5, self::MUTED, false, 'right');
        });
        return $pdf->output('Statistiche del sito · ' . $this->siteName());
    }

    /**
     * Horizontal bars: label (and a grey second label), bar, percentage, number. Returns the y after the last one.
     * @param list<array{0: string, 1: string|int, 2?: int}> $rows
     */
    private function bars(PdfDocument $pdf, float $x, float $y, float $w, array $rows, int $total, string $color, string $soft): float
    {
        $values = array_map(static fn(array $r): int => (int)$r[count($r) - 1], $rows);
        $max = max(1, ...$values);
        $labelW = $w * 0.42;
        foreach ($rows as $i => $r) {
            $value = $values[$i];
            $pdf->textFit($x, $y + 8.0, (string)$r[0], $labelW - 6.0, 8.5, self::INK);
            if (count($r) === 3) {
                $tw = PdfDocument::width((string)$r[0], 8.5);
                if ($tw < $labelW - 30.0) {
                    $pdf->textFit($x + $tw + 6.0, $y + 8.0, (string)$r[1], $labelW - $tw - 12.0, 7.5, self::MUTED);
                }
            }
            $barX = $x + $labelW;
            $barW = $w - $labelW - 62.0;
            $pdf->rect($barX, $y, $barW, 10, $soft, null, 2);
            $pdf->rect($barX, $y, max(3.0, $barW * (float)$value / (float)$max), 10, $color, null, 2);
            $pdf->text($x + $w, $y + 8.0, number_format($value, 0, ',', '.'), 8.5, self::INK, true, 'right');
            $pdf->text($x + $w - 34.0, $y + 8.0, number_format(100.0 * (float)$value / (float)max(1, $total), 0, ',', '.') . ' %', 7.5, self::MUTED, false, 'right');
            $y += 17.0;
        }
        return $y;
    }

    // ---- monthly email ---------------------------------------------------------------------------------------------

    /**
     * With "Statistiche senza cookie" on and its monthly email chosen: the first request of a month (public or
     * panel) claims last month's report and sends it after the response, PDF and CSV attached, to the active
     * administrators. Cheap when there is nothing to do (one setting read); sent once even under parallel requests.
     */
    public function monthlyMailIfDue(): void
    {
        $tools = $this->app->tools();
        if (!$tools->enabled('stats') || empty($tools->config('stats')['email_monthly'])) {
            return;
        }
        $today = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->app->stats()->today());
        if ($today === false) {
            return;
        }
        $first = $today->modify('first day of last month');
        $month = $first->format('Y-m');
        $settings = $this->app->settings();
        $last = $settings->get('stats_mail_month', '');
        if ($last === $month) {
            return;
        }
        if ($last === '') {
            // Just switched on: the first email comes at the start of next month, not for a month never counted.
            $settings->set('stats_mail_month', $month);
            return;
        }
        if (!$this->claim($last, $month)) {
            return;
        }
        $from = $first->format('Y-m-d');
        $to = $today->modify('last day of last month')->format('Y-m-d');
        $this->app->defer(function () use ($from, $to, $first): void {
            $this->sendMonthly($from, $to, $first);
        });
    }

    /** Compare-and-set on the setting: only the request that moves it from $old to $new sends. */
    private function claim(string $old, string $new): bool
    {
        $db = $this->app->db();
        $k = $db->quoteIdent('key');
        $won = $db->run("UPDATE {settings} SET value = ? WHERE $k = ? AND value = ?", [$new, 'stats_mail_month', $old])->rowCount() === 1;
        if ($won) {
            $this->app->settings()->set('stats_mail_month', $new);
        }
        return $won;
    }

    public function sendMonthly(string $from, string $to, \DateTimeImmutable $first): bool
    {
        $recipients = [];
        foreach ($this->app->users()->all() as $u) {
            if ($u['status'] === 'active' && \Aktora\Users\Roles::can((string)$u['role'], 'manage_settings')) {
                $recipients[] = mb_strtolower((string)$u['email']);
            }
        }
        if ($recipients === []) {
            return false;
        }
        $stats = $this->app->stats();
        $report = $stats->reportRange($from, $to);
        $days = count($report['series']);
        $before = $first->modify('-' . $days . ' day');
        $previous = $stats->visitsBetween($before->format('Y-m-d'), $first->modify('-1 day')->format('Y-m-d'));
        $t = $report['totals'];
        $monthName = self::MONTHS[(int)$first->format('n')] . ' ' . $first->format('Y');
        $clean = static fn(string $v): string => trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v));
        $site = $clean($this->siteName());
        $num = static fn(int $n): string => number_format($n, 0, ',', '.');
        $top = [];
        foreach (array_slice($report['pages'], 0, 3) as $p) {
            [$title, $path] = $this->pageLabel($p);
            $top[] = $clean($title) . ($path !== '' ? ' (' . $path . ')' : '') . ': ' . $num((int)$p['views']);
        }
        $subject = "[$site] Statistiche di $monthName";
        $change = $previous > 0 ? ($t['visits'] >= $previous ? '+' : '') . number_format(($t['visits'] - $previous) / $previous * 100, 0, ',', '.') . ' %' : '';
        $body = (new Email('Statistiche', 'Le statistiche di ' . $monthName))
            ->status($previous > 0 && $t['visits'] < $previous ? 'warn' : 'ok', $change !== '' ? $change . ' di visite sul mese prima' : 'Rapporto del mese')
            ->para("Ecco le statistiche di $site per $monthName.")
            ->facts([
                ['Visite', $num((int)$t['visits']) . ($change !== '' ? ' (' . $change . ' sul mese prima)' : '')],
                ['Visitatori', $num((int)$t['visitors'])],
                ['Pagine viste', $num((int)$t['views'])],
            ])
            ->items($top, 'Pagine più viste', false)
            ->note('In allegato il rapporto completo in PDF e i dati in CSV (si apre con Excel o Numbers).')
            ->button('Apri le statistiche', $this->app->panelLink('/admin/stats'))
            ->footer('Questa email si spegne in Strumenti → Statistiche senza cookie.');
        $slug = $first->format('Y-m');
        $attachments = [
            ['name' => "statistiche-$slug.pdf", 'mime' => 'application/pdf', 'data' => $this->pdf($report, $previous > 0 ? $previous : null)],
            ['name' => "statistiche-$slug.csv", 'mime' => 'text/csv', 'data' => $this->csv($report)],
        ];
        $mailer = $this->app->mailer()->withTimeout(15);
        $sent = 0;
        foreach ($recipients as $address) {
            if ($mailer->send([$address], $subject, $body, null, $attachments)) {
                $sent++;
            }
        }
        $this->app->audit()->record(null, 'notify.stats_monthly', null, null, 'system', 'aktora', ['month' => $slug, 'sent' => $sent, 'failed' => count($recipients) - $sent]);
        return $sent > 0;
    }

    // ---- helpers --------------------------------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $p
     * @return array{0: string, 1: string}
     */
    private function pageLabel(array $p): array
    {
        if ((int)$p['page_id'] === Stats::SEARCH_PAGE) {
            return ['Ricerca nel sito', '/cerca'];
        }
        if ($p['title'] === null) {
            return ['Pagina eliminata', ''];
        }
        $slug = (string)$p['slug'];
        return [(string)$p['title'], $slug === $this->app->settings()->get('home_slug', 'home') ? '/' : '/' . $slug];
    }

    private function dimValue(string $dim, string $value): string
    {
        return match (true) {
            $dim === 'device' => Stats::DEVICES[$value] ?? $value,
            $value === Stats::DIRECT => 'Accesso diretto',
            $value === Stats::OTHERS => 'Altri',
            default => $value,
        };
    }

    public function siteName(): string
    {
        $s = $this->app->settings();
        $name = trim($s->get('org_name', ''));
        return $name !== '' ? $name : trim($s->get('site_name', 'Il sito'));
    }

    private function siteHost(): string
    {
        $host = (string)parse_url($this->app->settings()->get('site_url', ''), PHP_URL_HOST);
        return (string)preg_replace('/^www\./', '', $host);
    }

    /** The logo of "SEO e condivisione" as a small JPEG on white (PNG/WebP/GIF converted with GD). */
    private function logoJpeg(): ?string
    {
        $id = (int)$this->app->settings()->get('org_logo', '0');
        $row = $id > 0 ? $this->app->mediaRepo()->find($id) : null;
        if ($row === null || !str_starts_with((string)$row['mime'], 'image/')) {
            return null;
        }
        $path = $this->app->media()->absolutePath((string)$row['filename']);
        $bytes = $path !== null && is_file($path) && filesize($path) <= 5_000_000 ? (string)file_get_contents($path) : '';
        if ($bytes === '' || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1.0, 240.0 / (float)max($w, $h, 1));
        $nw = max(1, (int)round((float)$w * $scale));
        $nh = max(1, (int)round((float)$h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, (int)imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($dst, null, 88);
        return (string)ob_get_clean();
    }

    private function duration(int $s): string
    {
        if ($s < 60) {
            return $s . ' s';
        }
        return intdiv($s, 60) . ' min' . ($s % 60 > 0 ? ' ' . ($s % 60) . ' s' : '');
    }

    public function longDate(string $day): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        return $d === false ? $day : $d->format('j') . ' ' . self::MONTHS[(int)$d->format('n')] . ' ' . $d->format('Y');
    }

    private function weekdayDate(string $day): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        return $d === false ? $day : self::WEEKDAYS[(int)$d->format('N') - 1] . ' ' . $d->format('j') . ' ' . self::MONTHS[(int)$d->format('n')];
    }
}
