<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

/**
 * What in a piece of HTML runs code in the visitor's browser: script elements, event handler attributes (on…=),
 * javascript:/vbscript:/data:text/html addresses in any attribute, srcdoc frames, object/embed/applet, base and
 * meta refresh. Read as the browser reads it (HtmlScan). Used for the roles without write_code: they may change the
 * text around code someone else put in a page, never add their own.
 *
 * Where the browser may read the HTML differently from HtmlScan, the HTML counts as code too (fail safe):
 * - HTML left open at the end (a tag, an attribute, a comment, a raw-text element): a page and its fragments are
 *   put together, and what follows would be read as part of it;
 * - a "<" inside style, title, textarea, iframe, xmp, noembed, noframes: inside SVG or MathML (also opened by a
 *   page around a fragment) these are not raw text and the "<" is markup;
 * - a CDATA section with a ">" before its "]]>": inside SVG/MathML it ends at "]]>", elsewhere at the first ">".
 */
final class ActiveContent
{
    private const TAGS = ['object', 'embed', 'applet', 'base'];
    /** Raw text in HTML, markup inside SVG/MathML (script and noscript are looked at on their own). */
    private const FOREIGN_RAW = ['style', 'textarea', 'title', 'xmp', 'noembed', 'noframes', 'iframe'];
    /** Nested <noscript> read as markup; deeper ones count as code when they hold markup. */
    private const NOSCRIPT_DEPTH = 3;

    /** @return list<string> one entry per active item, comparable between two versions of a page */
    public static function items(string $html, int $depth = 0): array
    {
        $out = [];
        foreach (HtmlScan::walk($html) as $t) {
            if ($t['type'] === 'raw' && $t['name'] === 'script') {
                $out[] = 'script|' . trim($t['attrs']) . '|' . $t['content'];
                continue;
            }
            // With scripting off (some browsers, crawlers, link previews) and inside SVG/MathML <noscript> holds
            // real markup: a meta refresh, a <base> or a handler in it works there.
            if ($t['type'] === 'raw' && $t['name'] === 'noscript') {
                if ($depth < self::NOSCRIPT_DEPTH) {
                    foreach (self::items($t['content'], $depth + 1) as $inner) {
                        $out[] = 'noscript|' . $inner;
                    }
                } elseif (str_contains($t['content'], '<')) {
                    $out[] = 'markup|noscript|' . $t['content'];
                }
            }
            if ($t['type'] === 'raw' && in_array($t['name'], self::FOREIGN_RAW, true) && self::holdsMarkup($t['content'])) {
                $out[] = 'markup|' . $t['name'] . '|' . $t['content'];
            }
            if (
                $t['type'] === 'other' && str_starts_with(substr($html, $t['offset'], 9), '<![CDATA[')
                && !str_ends_with(substr($html, $t['offset'], $t['length']), ']]>')
            ) {
                $out[] = 'cdata|' . substr($html, $t['offset'], $t['length']);
            }
            if ($t['type'] !== 'open' && $t['type'] !== 'raw') {
                continue;
            }
            $attrs = HtmlScan::attributes($t['attrs']);
            if (in_array($t['name'], self::TAGS, true)) {
                $out[] = 'tag|' . $t['name'] . '|' . trim($t['attrs']);
            }
            if ($t['name'] === 'meta' && strtolower(trim((string)($attrs['http-equiv'] ?? ''))) === 'refresh') {
                $out[] = 'refresh|' . trim($t['attrs']);
            }
            foreach ($attrs as $name => $value) {
                $name = (string)$name; // an attribute named "1" is an int key
                if (str_starts_with($name, 'on') || ($name === 'srcdoc' && $t['name'] === 'iframe')) {
                    $out[] = 'attr|' . $t['name'] . '|' . $name . '|' . (string)$value;
                    continue;
                }
                if ($value !== null && self::dangerousAddress($value)) {
                    $out[] = 'url|' . $t['name'] . '|' . $name . '|' . $value;
                }
            }
        }
        $open = HtmlScan::openAtEnd($html);
        if ($open !== null) {
            $out[] = 'open|' . $open;
        }
        return $out;
    }

    /**
     * The active items of $after that $before does not have (each counted: one more copy of a script is new).
     * @return list<string>
     */
    public static function added(string $before, string $after): array
    {
        $left = array_count_values(self::items($before));
        $new = [];
        foreach (self::items($after) as $item) {
            if (($left[$item] ?? 0) > 0) {
                $left[$item]--;
            } else {
                $new[] = $item;
            }
        }
        return $new;
    }

    /** A short, readable name of what an item is, for the message that refuses it. */
    public static function describe(string $item): string
    {
        if (str_starts_with($item, 'noscript|')) {
            return \Aktora\I18n\PanelText::t('{what} dentro <noscript>', ['what' => self::describe(substr($item, 9))]);
        }
        $p = explode('|', $item);
        return match ($p[0]) {
            'script' => \Aktora\I18n\PanelText::t('uno <script>'),
            'attr' => \Aktora\I18n\PanelText::t('l\'attributo {attr} su <{tag}>', ['attr' => $p[2] ?? '', 'tag' => $p[1] ?? '']),
            'url' => \Aktora\I18n\PanelText::t('un indirizzo javascript: (o simile) in {attr} su <{tag}>', ['attr' => $p[2] ?? '', 'tag' => $p[1] ?? '']),
            'tag' => \Aktora\I18n\PanelText::t('un elemento <{tag}>', ['tag' => $p[1] ?? '']),
            'refresh' => \Aktora\I18n\PanelText::t('un <meta http-equiv="refresh">'),
            'markup' => \Aktora\I18n\PanelText::t('il segno < dentro <{tag}> (in SVG e MathML diventa HTML vero)', ['tag' => $p[1] ?? '']),
            'cdata' => \Aktora\I18n\PanelText::t('una sezione <![CDATA[ … ]]> che contiene >'),
            'open' => match ($p[1] ?? '') {
                'tag' => \Aktora\I18n\PanelText::t('un tag o un attributo lasciato aperto alla fine (chiudi il tag e le virgolette)'),
                'comment' => \Aktora\I18n\PanelText::t('un commento <!-- lasciato aperto alla fine (chiudilo con -->)'),
                default => \Aktora\I18n\PanelText::t('un <{tag}> lasciato aperto alla fine (chiudilo con </{tag}>)', ['tag' => $p[1] ?? '']),
            },
            default => \Aktora\I18n\PanelText::t('codice'),
        };
    }

    /** A "<" in raw text, outside whole CDATA sections (text in SVG/MathML too). Unsure (regex failure): yes. */
    private static function holdsMarkup(string $text): bool
    {
        if (!str_contains($text, '<')) {
            return false;
        }
        $rest = preg_replace('/<!\[CDATA\[.*?\]\]>/s', '', $text);
        return $rest === null || str_contains($rest, '<');
    }

    /** As the browser reads an address: character references decoded, spaces and control characters ignored. */
    private static function dangerousAddress(string $raw): bool
    {
        // Numeric references count even without their ";" (&#106avascript:) and with any number of leading zeros
        // (&#00000106avascript:), as browsers read them; too large a number is one character, not a "j".
        $raw = (string)preg_replace_callback('/&#(x[0-9a-f]+|[0-9]+);?/i', static function (array $m): string {
            $hex = str_starts_with(strtolower($m[1]), 'x');
            $digits = ltrim($hex ? substr($m[1], 1) : $m[1], '0');
            if (strlen($digits) > ($hex ? 6 : 7)) {
                return "\u{FFFD}";
            }
            $n = $hex ? (int)hexdec($digits === '' ? '0' : $digits) : (int)$digits;
            return $n > 0 && $n < 0x110000 ? (string)mb_chr($n, 'UTF-8') : '';
        }, $raw);
        $value = strtolower((string)preg_replace('/[\x00-\x20\x7F]+/', '', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return str_contains($value, 'javascript:') || str_contains($value, 'vbscript:') || str_contains($value, 'data:text/html');
    }
}
