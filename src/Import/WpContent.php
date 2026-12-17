<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Import;

use Aktora\Pages\PageValidator;

/**
 * Turns WordPress post content into plain HTML for an Aktora page, and finds/rewrites the addresses in it that
 * pointed at the old site (uploaded files, links between its pages).
 */
final class WpContent
{
    private const BLOCK_TAGS = 'table|thead|tfoot|caption|col|colgroup|tbody|tr|td|th|div|dl|dd|dt|ul|ol|li|pre|form|map|area|blockquote|address|math|style|script|p|h[1-6]|hr|fieldset|legend|section|article|aside|hgroup|header|footer|nav|figure|figcaption|details|menu|summary|iframe|video|audio|object|embed|picture|noscript|svg';

    /**
     * Block editor content loses its <!-- wp:… --> comments (reusable blocks are first replaced by their content);
     * classic editor content gets the paragraphs WordPress adds only when it displays a post. Null when the result
     * would exceed $maxBytes (a reusable block repeated many times) or the content cannot be processed.
     * @param array<int,string> $reusable reusable block id => its content
     */
    public static function toHtml(string $content, array $reusable = [], int $maxBytes = PageValidator::MAX_FIELD): ?string
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $blocks = str_contains($content, '<!-- wp:');
        $content = self::comments($content, $reusable, $maxBytes);
        if ($content === null) {
            return null;
        }
        if ($blocks) {
            $out = preg_replace("/\n{3,}/", "\n\n", $content);
            return $out === null ? null : trim($out);
        }
        return self::autop($content);
    }

    /**
     * One linear pass over the HTML comments (no regular expression that could backtrack on unclosed ones):
     * block comments and <!--more--> / <!--nextpage--> go, reusable blocks are put in, other comments stay.
     * @param array<int,string> $reusable
     */
    private static function comments(string $content, array $reusable, int $maxBytes): ?string
    {
        $out = '';
        $pos = 0;
        while (($start = strpos($content, '<!--', $pos)) !== false) {
            $end = strpos($content, '-->', $start + 4);
            if ($end === false) {
                break;
            }
            $out .= substr($content, $pos, $start - $pos);
            $pos = $end + 3;
            $body = trim(substr($content, $start + 4, $end - $start - 4));
            if (str_starts_with($body, 'wp:block') && preg_match('#^wp:block\s+(\{[^{}]{0,500}\})\s*/$#', $body, $m) === 1) {
                $attrs = json_decode($m[1], true);
                $ref = is_array($attrs) && is_int($attrs['ref'] ?? null) ? $attrs['ref'] : 0;
                $out .= $reusable[$ref] ?? '';
            } elseif (!str_starts_with($body, 'wp:') && !str_starts_with($body, '/wp:') && preg_match('#^(more|nextpage)\b#', $body) !== 1) {
                $out .= substr($content, $start, $end + 3 - $start);
            }
            if (strlen($out) > $maxBytes) {
                return null;
            }
        }
        $out .= substr($content, $pos);
        return strlen($out) > $maxBytes ? null : $out;
    }

    /**
     * Like WordPress's wpautop, simplified: blank lines separate paragraphs, single line breaks become <br>.
     * Null if the text cannot be processed.
     */
    public static function autop(string $text): ?string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if ($text === '') {
            return '';
        }
        // Preformatted and script/style content keeps its line breaks untouched. Found with a forward scan: an
        // element that is never closed keeps everything after it.
        $kept = [];
        $out = '';
        $pos = 0;
        while (preg_match('#<(pre|script|style|textarea)\b#i', $text, $m, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $start = $m[0][1];
            $close = stripos($text, '</' . $m[1][0], $start + 1);
            $gt = $close === false ? false : strpos($text, '>', $close);
            $stop = $gt === false ? strlen($text) : $gt + 1;
            $out .= substr($text, $pos, $start - $pos) . "\x01" . count($kept) . "\x01";
            $kept[] = substr($text, $start, $stop - $start);
            $pos = $stop;
        }
        $text = $out . substr($text, $pos);
        // A block-level tag always starts and ends its own paragraph (bounded tag length: no runaway backtracking).
        $text = preg_replace('#(<(?:' . self::BLOCK_TAGS . ')\b[^>]{0,2000}>)#i', "\n\n$1", $text);
        $text = $text === null ? null : preg_replace('#(</(?:' . self::BLOCK_TAGS . ')>)#i', "$1\n\n", $text);
        $chunks = $text === null ? false : preg_split("/\n\s*\n/", $text);
        if ($chunks === false) {
            return null;
        }
        $parts = [];
        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            if (preg_match('#^(</?(?:' . self::BLOCK_TAGS . ')\b|\x01\d+\x01$)#i', $chunk) === 1) {
                $parts[] = $chunk;
                continue;
            }
            $parts[] = '<p>' . str_replace("\n", "<br>\n", $chunk) . '</p>';
        }
        return preg_replace_callback("#\x01(\\d+)\x01#", static fn(array $m): string => $kept[(int)$m[1]] ?? '', implode("\n\n", $parts));
    }

    /** @return list<string> the shortcode names used ([gallery], [contact-form-7 …]), each once */
    public static function shortcodes(string $html): array
    {
        if (preg_match_all('#\[/?([a-zA-Z][\w\-]{1,40})(?:\s[^\]\n]{0,500})?/?\]#', $html, $m) === 0) {
            return [];
        }
        return array_slice(array_values(array_unique(array_map('strtolower', $m[1]))), 0, 20);
    }

    /**
     * Uploaded files of the old site referenced in the content: raw text as written => normalized address
     * (https, no query, no fragment). Absolute URLs on the old host (with or without www) and, for the site's own
     * host, root-relative paths.
     * @return array<string,string>
     */
    public static function uploadUrls(string $html, string $host, bool $relative = true): array
    {
        $host = strtolower((string)preg_replace('/^www\./i', '', $host));
        if ($host === '') {
            return [];
        }
        $found = [];
        $pattern = '#(?:https?:)?//(?:www\.)?' . preg_quote($host, '#') . '(?::\d+)?(/[^\s"\'<>()\\\\,]{0,300}?/?wp-content/uploads/[^\s"\'<>()\\\\,?\#]+)#i';
        if (preg_match_all($pattern, $html, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                $found[$hit[0]] = 'https://' . $host . self::cleanPath($hit[1]);
            }
        }
        if ($relative && preg_match_all('#(?<=["\'\s(=])(/wp-content/uploads/[^\s"\'<>()\\\\,?\#]+)#i', $html, $m) > 0) {
            foreach ($m[1] as $path) {
                $found[$path] = 'https://' . $host . self::cleanPath($path);
            }
        }
        return $found;
    }

    /**
     * Uploaded files the content takes from another domain (a CDN, i0.wp.com…): host => how many addresses.
     * @return array<string,int>
     */
    public static function otherUploadHosts(string $html, string $host): array
    {
        $bare = static fn(string $h): string => strtolower((string)preg_replace('/^www\./i', '', $h));
        $own = $bare($host);
        if (preg_match_all('#(?:https?:)?//([a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)+)(?::\d+)?/[^\s"\'<>()\\\\,]{0,300}?/?wp-content/uploads/[^\s"\'<>()\\\\,?\#]+#i', $html, $m) === 0) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $h) {
            $h = $bare($h);
            if ($h !== $own && strlen($h) <= 100) {
                $out[$h] = ($out[$h] ?? 0) + 1;
            }
        }
        return $out;
    }

    private static function cleanPath(string $path): string
    {
        return '/' . ltrim(rawurldecode($path), '/');
    }

    /**
     * The original file a size variant was cut from: foto-1024x768.jpg and foto-scaled.jpg come from foto.jpg.
     * @return list<string> candidates, most specific first
     */
    public static function originalCandidates(string $url): array
    {
        $out = [$url];
        $base = (string)preg_replace('#-\d{1,5}x\d{1,5}(\.[a-z0-9]{2,5})$#i', '$1', $url);
        if ($base !== $url) {
            $out[] = $base;
        }
        $unscaled = (string)preg_replace('#-scaled(\.[a-z0-9]{2,5})$#i', '$1', $base);
        if ($unscaled !== $base) {
            $out[] = $unscaled;
        }
        return $out;
    }

    /**
     * Rewrites the content for its new home: uploaded files to their Aktora media address (srcset/sizes dropped,
     * since only one file exists now), links to imported pages to their new path.
     * @param array<string,string> $files raw text (as found by uploadUrls) => new address
     * @param callable(string $href): ?string $link new address for an old link, or null to leave it
     * @return string|null null if the content cannot be processed
     */
    public static function rewrite(string $html, array $files, callable $link): ?string
    {
        if ($files !== []) {
            uksort($files, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            $html = strtr($html, $files);
        }
        $html = preg_replace_callback('#<img\b[^>]{0,5000}>#i', static function (array $m): string {
            return (string)preg_replace('#\s(?:srcset|sizes)\s*=\s*(?:"[^"]{0,5000}"|\'[^\']{0,5000}\'|[^\s>]{1,5000})#i', '', $m[0]);
        }, $html);
        if ($html === null) {
            return null;
        }
        return preg_replace_callback('#(\shref\s*=\s*)(["\'])(.{0,2000}?)\2#is', static function (array $m) use ($link): string {
            $new = $link(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $new === null ? $m[0] : $m[1] . $m[2] . htmlspecialchars($new, ENT_QUOTES, 'UTF-8') . $m[2];
        }, $html);
    }

    /** Plain text from a WordPress title or excerpt (entities decoded, tags and extra spaces removed). */
    public static function plain(string $text, int $max): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));
        return mb_substr($text, 0, $max);
    }
}
