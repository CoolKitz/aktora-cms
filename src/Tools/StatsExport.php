<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;
use Aktora\I18n\PanelText;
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
        $rows[] = [PanelText::t('Statistiche'), $this->siteName(), PanelText::t('dal'), (string)$report['from'], PanelText::t('al'), (string)$report['to']];
        $rows[] = [];
        $rows[] = [PanelText::t('Giorno'), PanelText::t('Visite'), PanelText::t('Visitatori'), PanelText::t('Pagine viste'), PanelText::t('Secondi di visita')];
        foreach ($report['series'] as $day => $d) {
            $rows[] = [(string)$day, $d['visits'], $d['visitors'], $d['views'], $d['seconds']];
        }
        $t = $report['totals'];
        $rows[] = [PanelText::t('Totale'), $t['visits'], $t['visitors'], $t['views'], $t['seconds']];
        $rows[] = [];
        $rows[] = [PanelText::t('Pagina'), PanelText::t('Indirizzo'), PanelText::t('Pagine viste'), PanelText::t('Visitatori'), PanelText::t('Tempo medio sulla pagina (s)')];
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
            $rows[] = [$this->dimLabel($dim, $label), in_array($dim, ['search', 'search_none'], true) ? PanelText::t('Ricerche') : PanelText::t('Visite')];
            foreach ($list as $r) {
                $rows[] = [$this->dimValue($dim, (string)$r['value']), (int)$r['visits']];
            }
        }
        // Spreadsheets open a CSV with the list separator of their locale: ";" in Italian, "," in English.
        $sep = PanelText::lang() === 'en' ? ',' : ';';
        $out = "\u{FEFF}";
        foreach ($rows as $row) {
            $out .= implode($sep, array_map(static fn(mixed $v): string => self::cell($v, $sep), $row)) . "\r\n";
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

    private static function cell(mixed $v, string $sep): string
    {
        if (is_int($v)) {
            return (string)$v;
        }
        $v = str_replace(["\r", "\n"], ' ', (string)$v);
        if ($v !== '' && strpbrk($v[0], "=+-@\t") !== false) {
            $v = "'" . $v;
        }
        return str_contains($v, $sep) || str_contains($v, '"') ? '"' . str_replace('"', '""', $v) . '"' : $v;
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
            $pdf->text($M + $W, 38, PanelText::t('Statistiche del sito'), 11, self::INK, true, 'right');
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
        $num = static fn(int|float $n, int $dec = 0): string => PanelText::number((float)$n, $dec);

        $newPage();
        // The four numbers.
        $y = 92.0;
        $avg = $t['visits'] > 0 ? intdiv((int)$t['seconds'], (int)$t['visits']) : 0;
        $change = $previousVisits !== null && $previousVisits > 0 ? ($t['visits'] - $previousVisits) / $previousVisits * 100 : null;
        $kpi = [
            [PanelText::t('Visite'), $num($t['visits']), $change === null ? PanelText::t('nel periodo') : PanelText::t('{change} % sul periodo prima', ['change' => ($change >= 0 ? '+' : '−') . $num(abs($change))]), $change !== null && $change >= 0 ? '#0B7A53' : ($change === null ? self::MUTED : '#B42E2E')],
            [PanelText::t('Visitatori'), $num($t['visitors']), PanelText::t('somma dei giorni'), self::MUTED],
            [PanelText::t('Pagine viste'), $num($t['views']), $t['visits'] > 0 ? PanelText::t('{n} per visita', ['n' => $num($t['views'] / $t['visits'], 1)]) : '—', self::MUTED],
            [PanelText::t('Tempo medio'), $this->duration($avg), PanelText::t('di una visita, pagina visibile'), self::MUTED],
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
        $pdf->text($M, $y, PanelText::t('Visite giorno per giorno'), 12, self::INK, true);
        $pdf->text($M + $W, $y, PanelText::t('visite e visitatori'), 8, self::MUTED, false, 'right');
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
                $pdf->text($px, $cy + $ch + 13.0, $dt !== false ? $dt->format(PanelText::lang() === 'en' ? 'n/j' : 'j/n') : (string)$day, 7, self::MUTED, false, 'center');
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
                $pdf->text($pv[$peak][0] + ($near ? 4.0 : 0.0), $pv[$peak][1] - 7.0, PanelText::t('massimo: {n}', ['n' => $num($max)]), 7, self::INK, true, $near ? 'right' : 'center');
            }
        }
        $ly = $cy + $ch + 28.0;
        $pdf->rect($cx, $ly - 6.0, 12, 3, self::VIOLET);
        $pdf->text($cx + 16.0, $ly, PanelText::t('Visite'), 7.5, self::MUTED);
        $pdf->rect($cx + 60.0, $ly - 6.0, 12, 3, self::AZURE);
        $pdf->text($cx + 76.0, $ly, PanelText::t('Visitatori'), 7.5, self::MUTED);
        if ($n <= 92) {
            $pdf->rect($cx + 130.0, $ly - 8.0, 10, 8, '#F7F5FD', self::LINE);
            $pdf->text($cx + 144.0, $ly, PanelText::t('Sabato e domenica'), 7.5, self::MUTED);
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
            $pdf->text($M, $y, PanelText::t('Pagine più viste'), 12, self::INK, true);
            $pdf->text($M + $W, $y, PanelText::t('pagine viste'), 8, self::MUTED, false, 'right');
            $y = $this->bars($pdf, $M, $y + 14.0, $W, $rows, max(1, (int)$t['views']), self::VIOLET, self::SOFT) + 18.0;
        }

        // The other tables two by two.
        $pairs = [['ref', 'device'], ['browser', 'search'], ['utm_campaign', 'search_none']];
        $titles = ['ref' => PanelText::t('Da dove arrivano'), 'device' => PanelText::t('Dispositivi'), 'browser' => PanelText::t('Browser'), 'search' => PanelText::t('Parole cercate nel sito'), 'utm_campaign' => PanelText::t('Campagne'), 'search_none' => PanelText::t('Cercate senza risultati')];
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
        $cols = [[PanelText::t('Giorno'), 0.0, 'left'], [PanelText::t('Visite'), 210.0, 'right'], [PanelText::t('Visitatori'), 300.0, 'right'], [PanelText::t('Pagine viste'), 400.0, 'right'], [PanelText::t('Pagine per visita'), $W, 'right']];
        $head = function (float $y) use ($pdf, $cols, $M): float {
            $pdf->rect($M, $y, PdfDocument::W - 2.0 * $M, 16, self::SOFT, null, 3);
            foreach ($cols as [$label, $x, $al]) {
                $pdf->text($M + ($al === 'left' ? 8.0 : $x - 8.0), $y + 11.0, $label, 8, self::INK, true, $al);
            }
            return $y + 16.0;
        };
        $y = $ensure($y, 80.0);
        $pdf->text($M, $y, PanelText::t('Giorno per giorno'), 12, self::INK, true);
        $pdf->text($M + $W, $y, PanelText::t('la stessa tabella è nel file CSV'), 8, self::MUTED, false, 'right');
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
        $totals = [PanelText::t('Totale'), $num($t['visits']), $num($t['visitors']), $num($t['views']), $t['visits'] > 0 ? $num($t['views'] / $t['visits'], 1) : '—'];
        foreach ($cols as $c => [, $x, $al]) {
            $pdf->text($M + ($al === 'left' ? 8.0 : $x - 8.0), $y + 12.0, $totals[$c], 8, self::INK, true, $al);
        }

        // Footers, now that the number of pages is known.
        $of = $pdf->pageCount();
        $generated = PanelText::t('Statistiche senza cookie, senza indirizzi IP · generato da {brand} il {date}', ['brand' => \Aktora\Core\Brand::NAME, 'date' => $this->longDate($this->app->stats()->today())]);
        $pdf->eachPage(function (PdfDocument $doc, int $index) use ($M, $W, $of, $generated): void {
            $doc->text($M, PdfDocument::H - 24.0, $generated, 7.5, self::MUTED);
            $doc->text($M + $W, PdfDocument::H - 24.0, PanelText::t('Pagina {n} di {total}', ['n' => $index + 1, 'total' => $of]), 7.5, self::MUTED, false, 'right');
        });
        return $pdf->output(PanelText::t('Statistiche del sito · {site}', ['site' => $this->siteName()]));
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
            $pdf->text($x + $w, $y + 8.0, PanelText::number($value), 8.5, self::INK, true, 'right');
            $pdf->text($x + $w - 34.0, $y + 8.0, PanelText::number(100.0 * (float)$value / (float)max(1, $total)) . ' %', 7.5, self::MUTED, false, 'right');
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
        // Each administrator reads it in the language of their panel: one email built per language.
        $settings = $this->app->settings();
        $recipients = [];
        foreach ($this->app->users()->all() as $u) {
            if ($u['status'] === 'active' && \Aktora\Users\Roles::can((string)$u['role'], 'manage_settings')) {
                // all() leaves out the lang column: the full row has it.
                $recipients[App::panelLanguageOf($this->app->users()->find((int)$u['id']), $settings)][] = mb_strtolower((string)$u['email']);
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
        $slug = $first->format('Y-m');
        $mailer = $this->app->mailer()->withTimeout(15);
        $sent = 0;
        $total = 0;
        foreach ($recipients as $lang => $addresses) {
            $total += count($addresses);
            $sent += PanelText::inLanguage($lang, fn(): int => $this->sendMonthlyTo($mailer, $addresses, $report, $previous, $first, $slug));
        }
        $this->app->audit()->record(null, 'notify.stats_monthly', null, null, 'system', 'aktora', ['month' => $slug, 'sent' => $sent, 'failed' => $total - $sent]);
        return $sent > 0;
    }

    /**
     * The monthly email in the language of the moment, one copy per address; returns how many went.
     * @param list<string> $addresses
     * @param array<string,mixed> $report
     */
    private function sendMonthlyTo(\Aktora\Forms\Mailer $mailer, array $addresses, array $report, int $previous, \DateTimeImmutable $first, string $slug): int
    {
        $t = $report['totals'];
        $monthName = $this->monthName($first);
        $clean = static fn(string $v): string => trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v));
        $site = $clean($this->siteName());
        $num = static fn(int $n): string => PanelText::number($n);
        $top = [];
        foreach (array_slice($report['pages'], 0, 3) as $p) {
            [$title, $path] = $this->pageLabel($p);
            $top[] = $clean($title) . ($path !== '' ? ' (' . $path . ')' : '') . ': ' . $num((int)$p['views']);
        }
        $subject = PanelText::t('[{site}] Statistiche di {month}', ['site' => $site, 'month' => $monthName]);
        $change = $previous > 0 ? ($t['visits'] >= $previous ? '+' : '') . PanelText::number(($t['visits'] - $previous) / $previous * 100) . ' %' : '';
        $body = (new Email(PanelText::t('Statistiche'), PanelText::t('Le statistiche di {month}', ['month' => $monthName])))
            ->status($previous > 0 && $t['visits'] < $previous ? 'warn' : 'ok', $change !== '' ? PanelText::t('{change} di visite sul mese prima', ['change' => $change]) : PanelText::t('Rapporto del mese'))
            ->para(PanelText::t('Ecco le statistiche di {site} per {month}.', ['site' => $site, 'month' => $monthName]))
            ->facts([
                [PanelText::t('Visite'), $change !== '' ? PanelText::t('{n} ({change} sul mese prima)', ['n' => $num((int)$t['visits']), 'change' => $change]) : $num((int)$t['visits'])],
                [PanelText::t('Visitatori'), $num((int)$t['visitors'])],
                [PanelText::t('Pagine viste'), $num((int)$t['views'])],
            ])
            ->items($top, PanelText::t('Pagine più viste'), false)
            ->note(PanelText::t('In allegato il rapporto completo in PDF e i dati in CSV (si apre con Excel o Numbers).'))
            ->button(PanelText::t('Apri le statistiche'), $this->app->panelLink('/admin/stats'))
            ->footer(PanelText::t('Questa email si spegne in Strumenti → Statistiche senza cookie.'));
        $file = PanelText::t('statistiche-{month}', ['month' => $slug]);
        $attachments = [
            ['name' => $file . '.pdf', 'mime' => 'application/pdf', 'data' => $this->pdf($report, $previous > 0 ? $previous : null)],
            ['name' => $file . '.csv', 'mime' => 'text/csv', 'data' => $this->csv($report)],
        ];
        $sent = 0;
        foreach ($addresses as $address) {
            if ($mailer->send([$address], $subject, $body, null, $attachments)) {
                $sent++;
            }
        }
        return $sent;
    }

    // ---- helpers --------------------------------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $p
     * @return array{0: string, 1: string}
     */
    private function pageLabel(array $p): array
    {
        if ((int)$p['page_id'] === Stats::SEARCH_PAGE) {
            return [PanelText::t('Ricerca nel sito'), '/cerca'];
        }
        if ($p['title'] === null) {
            return [PanelText::t('Pagina eliminata'), ''];
        }
        $slug = (string)$p['slug'];
        return [(string)$p['title'], $slug === $this->app->settings()->get('home_slug', 'home') ? '/' : '/' . $slug];
    }

    private function dimValue(string $dim, string $value): string
    {
        return match (true) {
            $dim === 'device' => match ($value) {
                'desktop' => PanelText::t('Computer'),
                'mobile' => PanelText::t('Telefono'),
                'tablet' => PanelText::t('Tablet'),
                default => Stats::DEVICES[$value] ?? $value,
            },
            $value === Stats::DIRECT => PanelText::t('Accesso diretto'),
            $value === Stats::OTHERS => PanelText::t('Altri'),
            default => $value,
        };
    }

    /** The heading of a table of Stats::DIMS in the CSV, in the language of the panel (the constant stays Italian). */
    private function dimLabel(string $dim, string $label): string
    {
        return match ($dim) {
            'ref' => PanelText::t('Provenienza'),
            'utm_campaign' => PanelText::t('Campagna (utm_campaign)'),
            'device' => PanelText::t('Dispositivo'),
            'browser' => PanelText::t('Browser'),
            'search' => PanelText::t('Parole cercate'),
            'search_none' => PanelText::t('Ricerche senza risultati'),
            default => ucfirst($label),
        };
    }

    public function siteName(): string
    {
        $s = $this->app->settings();
        $name = trim($s->get('org_name', ''));
        return $name !== '' ? $name : trim($s->get('site_name', PanelText::t('Il sito')));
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

    /** "3 dicembre 2026", "December 3, 2026" */
    public function longDate(string $day): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($d === false) {
            return $day;
        }
        return PanelText::lang() === 'en' ? $d->format('F j, Y') : $d->format('j') . ' ' . self::MONTHS[(int)$d->format('n')] . ' ' . $d->format('Y');
    }

    /** "dicembre 2026", "December 2026" */
    private function monthName(\DateTimeImmutable $d): string
    {
        return PanelText::lang() === 'en' ? $d->format('F Y') : self::MONTHS[(int)$d->format('n')] . ' ' . $d->format('Y');
    }

    /** "giovedì 3 dicembre", "Thursday, December 3" */
    private function weekdayDate(string $day): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($d === false) {
            return $day;
        }
        return PanelText::lang() === 'en' ? $d->format('l, F j') : self::WEEKDAYS[(int)$d->format('N') - 1] . ' ' . $d->format('j') . ' ' . self::MONTHS[(int)$d->format('n')];
    }
}
