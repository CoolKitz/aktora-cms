<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

final class PageRenderer
{
    /**
     * Bound on the bytes snippet substitution adds to a render. A page's html and a snippet's html are each
     * already capped at 2 MB on save (PageValidator/SnippetValidator::MAX_FIELD), but nothing bounds
     * marker-count × snippet-size: a ~2 MB page made of ~110,000 copies of a marker for a ~2 MB snippet would
     * ask PHP to build a ~200 GB string and crash the worker on an unrecoverable out-of-memory fatal — one
     * that repeats on every future visit, since a render that never completes is never cached. Once this
     * budget is spent, further markers are left as literal, inert text instead of being substituted.
     */
    private const MAX_SNIPPET_EXPANSION = 8 * 1024 * 1024;

    /**
     * @param array<string,mixed> $page
     * @param list<array{lang:string, url:string}> $alternates hreflang links (including the page itself)
     * @param array<string, array{html:string, css:string, js:string}> $snippets what the markers in $page['html']
     *        point to: `<!--snippet:key-->` looks up "key", `<!--form:slug-->` looks up "form:slug" (see
     *        Composer::fragmentsFor). Markers inside a fragment, inside an attribute value or inside raw text (style, textarea…) are
     *        left as literal text, and a fragment whose HTML is left open at its end is not inserted (one level only: no
     *        recursion, so no cycles are possible)
     * @param list<array{key:string, html:string}> $seoTags canonical, Open Graph, Twitter and JSON-LD (see Seo::tags)
     */
    public function render(array $page, string $siteName = '', array $alternates = [], array $snippets = [], array $seoTags = []): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = (string)($page['html'] ?? '');
        $head = trim((string)($page['head'] ?? ''));
        $snippetCss = '';
        $snippetJs = '';
        if (str_contains($html, '<!--')) {
            [$html, $snippetCss, $snippetJs] = self::resolveSnippets($html, $snippets);
        }
        // One <style> and one <script> per layer, in this order: site style (Composer::withSiteStyle), snippets and
        // forms, the page. Each later layer can override the earlier ones, and each stays a stylesheet/script of
        // its own: an @import keeps working, an unclosed comment or a script error stays in its layer.
        $styles = array_values(array_filter(array_map('trim', [(string)($page['site_css'] ?? ''), $snippetCss, (string)($page['css'] ?? '')]), static fn(string $c): bool => $c !== ''));
        $scripts = array_values(array_filter(array_map('trim', [(string)($page['site_js'] ?? ''), $snippetJs, (string)($page['js'] ?? '')]), static fn(string $c): bool => $c !== ''));
        $lang = (string)($page['lang'] ?? 'it');
        if (!PageRepository::isValidLang($lang)) {
            $lang = 'it';
        }

        $links = '';
        if (count($alternates) > 1) {
            foreach ($alternates as $a) {
                $links .= '<link rel="alternate" hreflang="' . $e($a['lang']) . '" href="' . $e($a['url']) . "\">\n";
            }
        }
        $links = trim($links);

        $styleTag = implode("\n", array_map(static fn(string $c): string => self::styleTag($c), $styles));
        $scriptTag = implode("\n", array_map(static fn(string $c): string => self::scriptTag($c), $scripts));
        $footer = trim((string)($page['footer_html'] ?? ''));
        if ($footer !== '') {
            $scriptTag = trim($scriptTag . "\n" . $footer);
        }
        // Monitoring and pixels (Composer::withTracking): early in <head>, right after <body>, last before </body>.
        $trackHead = trim((string)($page['tracking_head'] ?? ''));
        $trackStart = trim((string)($page['tracking_body_start'] ?? ''));
        $trackEnd = trim((string)($page['tracking_body_end'] ?? ''));
        // Strumenti (contact button, notice) before the tracking code and the consent banner.
        $toolsEnd = trim((string)($page['tools_body_end'] ?? ''));
        if ($toolsEnd !== '') {
            $scriptTag = trim($scriptTag . "\n" . $toolsEnd);
        }
        if ($trackEnd !== '') {
            $scriptTag = trim($scriptTag . "\n" . $trackEnd);
        }

        if (preg_match('/^\s*(<!doctype|<html)/i', $html) === 1) {
            // Respect a lang attribute written by the author; add ours only when missing.
            $html = preg_replace_callback('#<html\b([^>]*)>#i', static function (array $m) use ($lang, $e): string {
                return preg_match('/\blang\s*=/i', $m[1]) === 1 ? $m[0] : '<html lang="' . $e($lang) . '"' . $m[1] . '>';
            }, $html, 1) ?? $html;
            $authorHead = preg_match('#<head\b.*?</head>#is', $html, $hm) === 1 ? $hm[0] : '';
            $seo = self::missingTags($seoTags, $authorHead . "\n" . $head);
            // Only real tags count (HtmlScan): a "<body>" in an attribute, a comment or a script is text, and code
            // placed there would escape the place it was put in (for tracking: run before consent). Missing tags
            // fall back to the nearest safe place instead of dropping the code. Inserted as plain text: as a regex
            // replacement, "\\" and "$1" in the code would be rewritten. Last position first.
            if ($scriptTag !== '') {
                $html = self::place($html, $scriptTag, [['body', true, false], ['html', true, false]], false);
            }
            if ($trackStart !== '') {
                $html = self::place($html, $trackStart, [['body', false, true], ['head', true, true], ['html', false, true]], true);
            }
            $headInject = trim($seo . "\n" . $links . "\n" . $head . "\n" . $styleTag);
            if ($headInject !== '') {
                $html = self::place($html, $headInject, [['head', true, false], ['head', false, true], ['html', false, true]], true);
            }
            if ($trackHead !== '') {
                $html = self::place($html, $trackHead, [['head', false, true], ['head', true, false], ['html', false, true]], true);
            }
            return $html;
        }

        $title = (string)(($page['meta_title'] ?? '') !== '' ? $page['meta_title'] : ($page['title'] ?? ''));
        if ($siteName !== '' && $title !== $siteName) {
            $title .= ' – ' . $siteName;
        }
        $desc = (string)($page['meta_description'] ?? '');

        return "<!DOCTYPE html>\n<html lang=\"" . $e($lang) . "\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . ($trackHead !== '' ? $trackHead . "\n" : '')
            . '<title>' . $e($title) . "</title>\n"
            . ($desc !== '' ? '<meta name="description" content="' . $e($desc) . "\">\n" : '')
            . (($seo = self::missingTags($seoTags, $head)) !== '' ? $seo . "\n" : '')
            . ($links !== '' ? $links . "\n" : '')
            . ($head !== '' ? $head . "\n" : '')
            . ($styleTag !== '' ? $styleTag . "\n" : '')
            . "</head>\n<body>\n" . ($trackStart !== '' ? $trackStart . "\n" : '') . $html . "\n"
            . ($scriptTag !== '' ? $scriptTag . "\n" : '')
            . "</body>\n</html>\n";
    }

    /**
     * Sharing tags not already written by the author (in a full document's head or in the page's head field):
     * the author's version wins, so nothing is duplicated.
     * @param list<array{key:string, html:string}> $tags
     */
    private static function missingTags(array $tags, string $authorHead): string
    {
        $out = [];
        foreach ($tags as $t) {
            $key = $t['key'];
            if ($key === 'canonical') {
                $present = preg_match('/<link\b[^>]*\brel\s*=\s*["\']?canonical\b/i', $authorHead) === 1;
            } elseif (str_starts_with($key, 'link:')) {
                // An icon the author already declared wins over the site icon ("icon" also matches "shortcut icon").
                $rel = substr($key, 5) === 'icon' ? '(?:shortcut\s+)?icon' : preg_quote(substr($key, 5), '/');
                $present = preg_match('/<link\b[^>]*\brel\s*=\s*["\']?' . $rel . '["\'\s>]/i', $authorHead) === 1;
            } elseif ($key !== '') {
                $present = preg_match('/<meta\b[^>]*\b(?:property|name)\s*=\s*["\']?' . preg_quote($key, '/') . '["\'\s>]/i', $authorHead) === 1;
            } else {
                $present = false;
            }
            if (!$present) {
                $out[] = $t['html'];
            }
        }
        return implode("\n", $out);
    }

    /**
     * CSS inside <style> is raw text: the only way out of the element is a closing tag, which is neutralised
     * here (case-insensitively), so nothing in $css can become markup.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function styleTag(string $css): string
    {
        return "<style>\n" . str_ireplace('</style', '<\\/style', $css) . "\n</style>";
    }

    /**
     * JS inside <script> is raw text too: "</script" would close it, and "<!--" (followed later by "<script")
     * would put the parser in a state where the real closing tag no longer closes it. Both are escaped in a
     * way that means the same to JavaScript.
     */
    private static function scriptTag(string $js): string
    {
        return "<script>\n" . str_replace('<!--', '<\\!--', str_ireplace('</script', '<\\/script', $js)) . "\n</script>";
    }

    /**
     * $insert placed at the first of $anchors found as a real tag: [name, closing tag?, after it (else before)].
     * None found: right after the doctype (or at the very start) when $early, otherwise at the end.
     * @param list<array{0:string, 1:bool, 2:bool}> $anchors
     */
    private static function place(string $html, string $insert, array $anchors, bool $early): string
    {
        foreach ($anchors as [$name, $closing, $after]) {
            $tag = HtmlScan::find($html, $name, $closing);
            if ($tag !== null) {
                $at = $after ? $tag['offset'] + $tag['length'] : $tag['offset'];
                return substr($html, 0, $at) . ($after ? "\n" . $insert : $insert . "\n") . substr($html, $at);
            }
        }
        if (!$early) {
            return $html . "\n" . $insert;
        }
        $at = preg_match('/^\s*<!doctype[^>]*>/i', $html, $m) === 1 ? strlen($m[0]) : 0;
        return substr($html, 0, $at) . "\n" . $insert . "\n" . substr($html, $at);
    }

    /**
     * @param array<string, array{html:string, css:string, js:string}> $snippets
     * @return array{0:string, 1:string, 2:string} html with markers replaced, combined css, combined js
     *         (each referenced snippet contributes its css/js at most once, however many times it is used)
     */
    private static function resolveSnippets(string $html, array $snippets): array
    {
        if (preg_match_all('/<!--\s*(snippet|form|elenco)\s*:\s*([a-z0-9][a-z0-9\-\/]{0,119})(?:\s+(\d{1,3}|tutti))?\s*-->/i', $html, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return [$html, '', ''];
        }
        // Only a marker that is a real comment in plain text is replaced: inside an attribute value or a raw-text
        // element (style, textarea…) a fragment would be read as part of it, not as the HTML that was checked.
        $comments = [];
        foreach (HtmlScan::walk($html) as $t) {
            if ($t['type'] === 'comment') {
                $comments[$t['offset']] = $t['length'];
            }
        }
        $usedCss = [];
        $usedJs = [];
        $spent = 0;
        $out = '';
        $cursor = 0;
        foreach ($matches[0] as $i => [$full, $offset]) {
            $out .= substr($html, $cursor, $offset - $cursor);
            $cursor = $offset + strlen($full);
            if (($comments[$offset] ?? -1) !== strlen($full)) {
                $out .= $full;
                continue;
            }
            $kind = strtolower($matches[1][$i][0]);
            $isForm = $kind === 'form';
            $name = strtolower($matches[2][$i][0]);
            $key = match ($kind) {
                'form' => 'form:' . $name,
                'elenco' => PageList::key($name, $matches[3][$i][0] ?? ''),
                default => $name,
            };
            $snippet = $snippets[$key] ?? null;
            if ($snippet === null) {
                $out .= '<!-- ' . ($kind === 'elenco' ? 'elenco' : ($isForm ? 'modulo' : 'frammento')) . ' "' . $name . '" non trovato -->';
                continue;
            }
            if ($spent > self::MAX_SNIPPET_EXPANSION) {
                $out .= $full; // budget already spent: leave this (and every later) marker untouched
                continue;
            }
            $spent += strlen($snippet['html']);
            if ($spent > self::MAX_SNIPPET_EXPANSION) {
                $out .= '<!-- troppi frammenti inclusi: pagina troppo grande -->';
                continue;
            }
            if (HtmlScan::openAtEnd($snippet['html']) !== null) {
                // Left open at its end (a tag, an attribute, a comment…): the page after it would be read as part
                // of it, so text that was checked as text could become an attribute or a tag.
                $out .= '<!-- ' . ($isForm ? 'modulo' : 'frammento') . ' "' . $name . '" non inserito: il suo HTML resta aperto alla fine -->';
                continue;
            }
            if ($snippet['css'] !== '') {
                $usedCss[$key] = $snippet['css'];
            }
            if ($snippet['js'] !== '') {
                $usedJs[$key] = $snippet['js'];
            }
            $out .= $snippet['html'];
        }
        $out .= substr($html, $cursor);
        return [$out, implode("\n", $usedCss), implode("\n", $usedJs)];
    }
}
