<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Seo;

use Aktora\I18n\PanelText;

/**
 * A light, heuristic read of the published pages' own title/description/HTML (as stored, not rendered: content
 * coming only from automatic snippets or forms is not seen here) to flag common SEO rough edges. Advisory only:
 * nothing here blocks saving or publishing a page.
 */
final class PageCheck
{
    private const MIN_TITLE = 10;
    private const MAX_TITLE = 60;
    private const MIN_DESCRIPTION = 50;
    private const MAX_DESCRIPTION = 160;

    /**
     * @param list<array<string,mixed>> $pages published pages: id, slug, title, meta_title, meta_description, html, no_index
     * @return list<array{page: array<string,mixed>, issues: list<string>, excluded: bool}>
     */
    public static function run(array $pages): array
    {
        $titles = self::duplicates($pages, static fn(array $p): string => (string)($p['meta_title'] !== '' && $p['meta_title'] !== null ? $p['meta_title'] : $p['title']));
        $descriptions = self::duplicates($pages, static fn(array $p): string => (string)($p['meta_description'] ?? ''));

        $out = [];
        foreach ($pages as $p) {
            $excluded = (int)($p['no_index'] ?? 0) === 1;
            $out[] = ['page' => $p, 'issues' => $excluded ? [] : self::issuesFor($p, $titles, $descriptions), 'excluded' => $excluded];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $p
     * @param array<string,int> $titles
     * @param array<string,int> $descriptions
     * @return list<string>
     */
    private static function issuesFor(array $p, array $titles, array $descriptions): array
    {
        $issues = [];
        $title = trim((string)($p['meta_title'] !== '' && $p['meta_title'] !== null ? $p['meta_title'] : $p['title']));
        $len = mb_strlen($title);
        if ($title === '') {
            $issues[] = PanelText::t('Titolo mancante.');
        } elseif ($len < self::MIN_TITLE) {
            $issues[] = PanelText::t('Titolo molto corto ({n} caratteri).', ['n' => $len]);
        } elseif ($len > self::MAX_TITLE) {
            $issues[] = PanelText::t('Titolo lungo ({n} caratteri): Google lo taglia oltre i {max} circa.', ['n' => $len, 'max' => self::MAX_TITLE]);
        }
        if ($title !== '' && ($titles[mb_strtolower($title)] ?? 0) > 1) {
            $issues[] = PanelText::t('Titolo uguale a quello di un\'altra pagina.');
        }

        $desc = trim((string)($p['meta_description'] ?? ''));
        $dlen = mb_strlen($desc);
        if ($desc === '') {
            $issues[] = PanelText::t('Meta description mancante.');
        } elseif ($dlen < self::MIN_DESCRIPTION) {
            $issues[] = PanelText::t('Meta description molto corta ({n} caratteri).', ['n' => $dlen]);
        } elseif ($dlen > self::MAX_DESCRIPTION) {
            $issues[] = PanelText::t('Meta description lunga ({n} caratteri): Google la taglia oltre i {max} circa.', ['n' => $dlen, 'max' => self::MAX_DESCRIPTION]);
        }
        if ($desc !== '' && ($descriptions[mb_strtolower($desc)] ?? 0) > 1) {
            $issues[] = PanelText::t('Meta description uguale a quella di un\'altra pagina.');
        }

        $html = (string)($p['html'] ?? '');
        $h1 = preg_match_all('/<h1[\s>]/i', $html);
        if ($h1 === 0) {
            $issues[] = PanelText::t('Nessun titolo H1 nel contenuto (solo nel codice di questa pagina: non conta quello di un frammento automatico).');
        } elseif ($h1 !== false && $h1 > 1) {
            $issues[] = PanelText::t('{n} titoli H1 nel contenuto: di solito ce ne vuole uno solo.', ['n' => $h1]);
        }

        $scripts = 0;
        foreach (\Aktora\Security\ScriptScan::walk($html . (string)($p['head'] ?? '')) as $t) {
            $scripts += $t['type'] === 'script' ? 1 : 0;
        }
        if ($scripts > \Aktora\Security\PublicCsp::HASHES_MAX) {
            $issues[] = PanelText::t('{n} script nell\'HTML: oltre {max} la protezione di "Sicurezza del sito" non può riconoscerli uno per uno e li ammette in blocco (protezione ridotta).', ['n' => $scripts, 'max' => \Aktora\Security\PublicCsp::HASHES_MAX]);
        }
        $handlers = \Aktora\Security\PublicCsp::countInlineHandlers($html . (string)($p['head'] ?? ''));
        if ($handlers > 0) {
            $issues[] = $handlers === 1
                ? PanelText::t('1 attributo come onclick= o link javascript:: con la protezione di "Sicurezza del sito" attiva smettono di funzionare (sposta il codice nel JS della pagina).')
                : PanelText::t('{n} attributi come onclick= o link javascript:: con la protezione di "Sicurezza del sito" attiva smettono di funzionare (sposta il codice nel JS della pagina).', ['n' => $handlers]);
        }

        $noAlt = self::imagesWithoutAlt($html);
        if ($noAlt > 0) {
            $issues[] = $noAlt === 1 ? PanelText::t('1 immagine senza testo alternativo.') : PanelText::t('{n} immagini senza testo alternativo.', ['n' => $noAlt]);
        }
        return $issues;
    }

    private static function imagesWithoutAlt(string $html): int
    {
        if (preg_match_all('/<img\b[^>]*>/i', $html, $tags) === false) {
            return 0;
        }
        $count = 0;
        foreach ($tags[0] as $tag) {
            if (preg_match('/\balt\s*=\s*(["\'])(.*?)\1/is', $tag, $m) !== 1 || trim($m[2]) === '') {
                $count++;
            }
        }
        return $count;
    }

    /**
     * How many published pages share the same (lower-cased) value, keyed by that value.
     * @param list<array<string,mixed>> $pages
     * @param callable(array<string,mixed>): string $read
     * @return array<string,int>
     */
    private static function duplicates(array $pages, callable $read): array
    {
        $seen = [];
        foreach ($pages as $p) {
            $v = trim($read($p));
            if ($v !== '') {
                $key = mb_strtolower($v);
                $seen[$key] = ($seen[$key] ?? 0) + 1;
            }
        }
        return $seen;
    }
}
