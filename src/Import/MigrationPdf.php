<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Import;

use Aktora\Core\App;
use Aktora\I18n\PanelText;
use Aktora\Pdf\PdfDocument;

/**
 * The migration report as a PDF: the list of what the old WordPress site did and what to do about each thing in
 * Aktora, to keep or to hand to a client. Code itself stays in the panel (only its name and what it seems to do
 * are printed here).
 */
final class MigrationPdf
{
    private const VIOLET = '#6C3DF0';
    private const AZURE = '#0EA5E9';
    private const INK = '#1A1440';
    private const MUTED = '#6B6590';
    private const LINE = '#E4DEF7';
    private const SOFT = '#EEE8FD';
    private const WARN = '#B45309';
    private const M = 42.0;
    private const BOTTOM = 60.0;
    /** Longest text printed for one entry, and most redirects listed: the panel has the rest. */
    private const MAX_TEXT = 400;
    private const MAX_RULES = 200;

    private PdfDocument $pdf;
    private float $y = 0.0;
    private string $headerLeft = '';
    private string $headerRight = '';

    public function __construct(private App $app)
    {
        $this->pdf = new PdfDocument();
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $m WordPressImport::migration()
     */
    public function render(array $job, array $m): string
    {
        $this->headerLeft = WpContent::plain((string)($job['site_title'] ?: PanelText::t('Sito WordPress')), 120);
        $this->headerRight = (string)$job['base_url'];
        $this->newPage();
        $a = $m['analysis'];

        $this->heading(PanelText::t('Rapporto di migrazione da WordPress'), 16);
        $read = ['brand' => \Aktora\Core\Brand::NAME, 'date' => $this->onDate((string)$job['created_at'])];
        $this->para($m['auth']
            ? PanelText::t('Cosa fa il vecchio sito oltre alle pagine, e cosa usare al suo posto in {brand}. Letto {date} con la password per le applicazioni dell\'utente "{user}".', $read + ['user' => (string)$m['wp_user']])
            : PanelText::t('Cosa fa il vecchio sito oltre alle pagine, e cosa usare al suo posto in {brand}. Letto {date} senza password per le applicazioni: plugin, snippet e redirect dei plugin non letti.', $read), 9.5, self::MUTED);
        foreach ($m['notes'] as $note) {
            $this->para((string)$note, 9, self::WARN);
        }

        $this->section($m['plugins_from_api'] ? PanelText::t('Plugin') : PanelText::t('Plugin (dedotti dai file che le pagine caricano)'));
        if ($m['plugins'] === []) {
            $this->para(PanelText::t('Nessun plugin trovato.'), 9.5, self::MUTED);
        }
        $status = ['active' => PanelText::t('attivo'), 'network-active' => PanelText::t('attivo in rete'), 'inactive' => PanelText::t('non attivo'), 'seen' => PanelText::t('visto nelle pagine')];
        foreach ($m['plugins'] as $p) {
            $this->item((string)$p['name'] . ' · ' . ($status[$p['status']] ?? (string)$p['status']), ($p['what'] !== '' ? $p['what'] . '. ' : '') . $p['aktora']);
        }

        if ($m['snippets'] !== []) {
            $this->section(PanelText::t('Codice personalizzato'));
            $types = ['php' => 'PHP', 'js' => 'JavaScript', 'css' => 'CSS', 'html' => 'HTML', 'cond' => PanelText::t('Condizione')];
            foreach ($m['snippets'] as $s) {
                $meta = $s['meta'];
                $notes = array_merge((array)($meta['hints'] ?? []), (array)($meta['warnings'] ?? []));
                if ($s['result_id'] !== null) {
                    $notes[] = PanelText::t('Importato come frammento "{slug}" (non inserito in nessuna pagina).', ['slug' => (string)$s['slug']]);
                } elseif (!empty($meta['importable']) && $notes === []) {
                    $notes[] = PanelText::t('Da valutare: se serve ancora, si può importare come frammento dal pannello.');
                }
                $this->item((string)$s['title'] . ' · ' . ($types[$meta['type'] ?? ''] ?? '') . (($meta['source'] ?? '') === 'code-snippets' ? ' · ' . ($s['wp_status'] === 'active' ? PanelText::t('attivo') : PanelText::t('non attivo')) : ''), implode(' ', array_map('strval', $notes)));
            }
        }

        if ($m['rules'] !== []) {
            $this->section(PanelText::t('Redirect del plugin Redirection'));
            $imported = count(array_filter($m['rules'], static fn(array $r): bool => $r['result_id'] !== null));
            $this->para($imported > 0
                ? PanelText::t('{n} redirect letti, {ok} importati in {brand}.', ['n' => count($m['rules']), 'ok' => $imported, 'brand' => \Aktora\Core\Brand::NAME])
                : PanelText::t('{n} redirect letti.', ['n' => count($m['rules'])]), 9.5, self::MUTED);
            $refused = array_values(array_filter($m['rules'], static fn(array $r): bool => ($r['meta']['reason'] ?? null) !== null));
            foreach (array_slice($refused, 0, self::MAX_RULES) as $r) {
                $this->item((string)$r['link'], PanelText::t('Non importabile: {reason}.', ['reason' => (string)$r['meta']['reason']]));
            }
            if (count($refused) > self::MAX_RULES) {
                $this->para(PanelText::t('… e altri {n} non importabili: l\'elenco completo è nel pannello.', ['n' => count($refused) - self::MAX_RULES]), 9, self::MUTED);
            }
        }

        $this->section(PanelText::t('Cosa mostrano le pagine pubbliche'));
        if ($a['sampled'] === []) {
            $this->para(PanelText::t('Nessuna pagina pubblica letta.'), 9.5, self::MUTED);
        } else {
            $this->para(PanelText::t('Analizzate {n} pagine: la home e un campione di pagine pubblicate.', ['n' => count($a['sampled'])]), 9.5, self::MUTED);
            foreach ($a['verification'] as $v) {
                $this->item(PanelText::t('Verifica: {service}', ['service' => (string)$v['service']]), PanelText::t('Tag {name} = {content}. Copialo nel campo head della home di {brand}.', ['name' => (string)$v['name'], 'content' => (string)$v['content'], 'brand' => \Aktora\Core\Brand::NAME]));
            }
            foreach ($a['tracking'] as $t) {
                $this->item((string)$t['label'] . ' ' . (string)$t['id'], $t['todo'] === 'aktora' ? PanelText::t('Inserisci l\'ID in Monitoraggio e pixel.') : (string)$t['todo']);
            }
            foreach ($a['consent'] as $c) {
                $this->item(PanelText::t('Banner del consenso: {what}', ['what' => (string)$c]), PanelText::t('In {brand} il consenso si imposta in Monitoraggio e pixel.', ['brand' => \Aktora\Core\Brand::NAME]));
            }
            if ((int)$a['jsonld']['count'] > 0) {
                $n = (int)$a['jsonld']['count'];
                $vars = ['n' => $n, 'types' => implode(', ', array_slice($a['jsonld']['types'], 0, 12)), 'brand' => \Aktora\Core\Brand::NAME];
                $this->item(PanelText::t('Dati strutturati (JSON-LD)'), match (true) {
                    $n === 1 && $a['jsonld']['types'] !== [] => PanelText::t('1 blocco: {types}. {brand} li genera da SEO e condivisione.', $vars),
                    $n === 1 => PanelText::t('1 blocco. {brand} li genera da SEO e condivisione.', $vars),
                    $a['jsonld']['types'] !== [] => PanelText::t('{n} blocchi: {types}. {brand} li genera da SEO e condivisione.', $vars),
                    default => PanelText::t('{n} blocchi. {brand} li genera da SEO e condivisione.', $vars),
                });
            }
            if ($a['themes'] !== []) {
                $this->item(PanelText::t('Tema: {themes}', ['themes' => implode(', ', $a['themes'])]), count($a['themes']) > 1 ? PanelText::t('Più di un tema: di solito un tema figlio, con personalizzazioni in functions.php invisibili all\'API.') : '');
            }
            foreach ($a['generators'] as $g) {
                $this->item(PanelText::t('Generato da: {name}', ['name' => (string)$g]), '');
            }
            foreach ($a['theme_files'] as $f) {
                $this->item(PanelText::t('File JavaScript del tema'), (string)$f);
            }
            foreach ($a['external'] as $o) {
                $this->item(PanelText::t('Script da un altro sito: {origin}', ['origin' => (string)$o]), PanelText::t('Se serve ancora, va ammesso in Sicurezza del sito.'));
            }
        }

        $this->section(PanelText::t('Cosa resta invisibile'));
        foreach (MigrationReport::invisible() as $line) {
            $this->item('', $line);
        }

        $of = $this->pdf->pageCount();
        $foot = PanelText::t('Generato da {brand} {date}', ['brand' => \Aktora\Core\Brand::NAME, 'date' => $this->onDate($this->app->db()->now())]);
        $this->pdf->eachPage(function (PdfDocument $doc, int $i) use ($of, $foot): void {
            $doc->text(self::M, PdfDocument::H - 24.0, $foot, 7.5, self::MUTED);
            $doc->text(PdfDocument::W - self::M, PdfDocument::H - 24.0, PanelText::t('Pagina {n} di {total}', ['n' => $i + 1, 'total' => $of]), 7.5, self::MUTED, false, 'right');
        });
        return $this->pdf->output(PanelText::t('Rapporto di migrazione · {site}', ['site' => $this->headerLeft]));
    }

    private function newPage(): void
    {
        $W = PdfDocument::W - 2.0 * self::M;
        $this->pdf->addPage();
        $this->pdf->rect(0, 0, PdfDocument::W * 0.62, 6, self::VIOLET);
        $this->pdf->rect(PdfDocument::W * 0.62, 0, PdfDocument::W * 0.38, 6, self::AZURE);
        $this->pdf->textFit(self::M, 38, $this->headerLeft, $W * 0.55, 14, self::INK, true);
        $this->pdf->textFit(self::M, 52, $this->headerRight, $W * 0.55, 9, self::MUTED);
        $this->pdf->text(self::M + $W, 38, PanelText::t('Migrazione ad {brand}', ['brand' => \Aktora\Core\Brand::NAME]), 10, self::INK, true, 'right');
        $this->pdf->line(self::M, 66, self::M + $W, 66, self::LINE, 0.8);
        $this->y = 92.0;
    }

    private function ensure(float $need): void
    {
        if ($this->y + $need > PdfDocument::H - self::BOTTOM) {
            $this->newPage();
        }
    }

    private function heading(string $text, float $size): void
    {
        $this->ensure($size * 2.0);
        $this->pdf->text(self::M, $this->y, $text, $size, self::INK, true);
        $this->y += $size + 8.0;
    }

    private function section(string $title): void
    {
        $this->ensure(48.0);
        $this->y += 10.0;
        $W = PdfDocument::W - 2.0 * self::M;
        $this->pdf->rect(self::M, $this->y - 13.0, $W, 20.0, self::SOFT, null, 3);
        $this->pdf->text(self::M + 8.0, $this->y + 1.0, $title, 11, self::INK, true);
        $this->y += 22.0;
    }

    private function para(string $text, float $size, string $color, float $indent = 0.0, bool $bold = false): void
    {
        if (mb_strlen($text) > self::MAX_TEXT) {
            $text = mb_substr($text, 0, self::MAX_TEXT) . '…';
        }
        $W = PdfDocument::W - 2.0 * self::M - $indent;
        foreach ($this->wrap($text, $W, $size, $bold) as $line) {
            $this->ensure($size + 4.0);
            $this->pdf->text(self::M + $indent, $this->y, $line, $size, $color, $bold);
            $this->y += $size + 3.5;
        }
        $this->y += 3.0;
    }

    /** A title in bold and its explanation below, indented; kept together on one page when short. */
    private function item(string $title, string $text): void
    {
        $W = PdfDocument::W - 2.0 * self::M - 12.0;
        $lines = ($title !== '' ? count($this->wrap($title, $W, 9.5, true)) : 0) + ($text !== '' ? count($this->wrap($text, $W, 9, false)) : 0);
        if ($lines <= 8) {
            $this->ensure((float)$lines * 13.0 + 6.0);
        }
        $this->pdf->circle(self::M + 3.0, $this->y - 3.0, 1.6, self::VIOLET);
        if ($title !== '') {
            $this->para($title, 9.5, self::INK, 12.0, true);
            $this->y -= 3.0;
        }
        if ($text !== '') {
            $this->para($text, 9, self::MUTED, 12.0);
        }
        $this->y += 3.0;
    }

    /** @return list<string> */
    private function wrap(string $text, float $width, float $size, bool $bold): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            // A word longer than the line (an address) is cut where it must be: one pass over its characters.
            if (PdfDocument::width($word, $size, $bold) > $width) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $piece = '';
                $w = 0.0;
                foreach (mb_str_split($word) as $ch) {
                    $cw = PdfDocument::width($ch, $size, $bold);
                    if ($piece !== '' && $w + $cw > $width) {
                        $lines[] = $piece;
                        $piece = '';
                        $w = 0.0;
                    }
                    $piece .= $ch;
                    $w += $cw;
                }
                $word = $piece;
            }
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && PdfDocument::width($try, $size, $bold) > $width) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        return $lines;
    }

    /** "il 3 dicembre 2026", "l'8 dicembre 2026", "on December 3, 2026" */
    private function onDate(string $utc): string
    {
        $d = $this->date($utc);
        if (PanelText::lang() === 'en') {
            return 'on ' . $d;
        }
        return (str_starts_with($d, '8 ') || str_starts_with($d, '11 ') ? 'l\'' : 'il ') . $d;
    }

    private function date(string $utc): string
    {
        $months = ['', 'gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];
        try {
            $d = (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($this->app->time()->zoneName()));
        } catch (\Throwable) {
            return $utc;
        }
        if (PanelText::lang() === 'en') {
            return $d->format('F j, Y');
        }
        return $d->format('j') . ' ' . $months[(int)$d->format('n')] . ' ' . $d->format('Y');
    }
}
