<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

use Aktora\Security\ScriptScan;

/**
 * A small HTML tokenizer that follows the browser's rules where it matters for finding real tags: comments,
 * the raw text of script/style/textarea/title/iframe/noscript (and similar), quoted attribute values (a ">" inside
 * quotes does not end the tag), attribute names starting with "=", and the escaped states "<!--" and "<script" open
 * inside a script are never mistaken for markup. Linear and streaming (ScriptScan's rules): a large page costs
 * neither time nor memory. Not a full parser: enough to place code after the real <head>/<body>, to inspect pasted
 * tracking code and to rewrite the addresses of media.
 */
final class HtmlScan
{
    /** Elements whose content the browser reads as text, not markup. */
    public const RAW = ['script', 'style', 'textarea', 'title', 'xmp', 'noembed', 'noframes', 'iframe', 'noscript'];
    private const SPACE = " \t\n\f\r";

    /**
     * @return \Generator<int, array{offset:int, length:int, type:string, name:string, attrs:string, content:string}>
     *         type: comment, raw (an element of RAW with its content), open, close, other (doctype, bogus comment).
     *         A tag that never ends stops the walk: the browser drops it and everything after it.
     */
    public static function walk(string $html): \Generator
    {
        $n = strlen($html);
        $i = 0;
        while ($i < $n) {
            $lt = strpos($html, '<', $i);
            if ($lt === false) {
                return;
            }
            $next = $html[$lt + 1] ?? '';
            if (substr_compare($html, '<!--', $lt, 4) === 0) {
                if (substr_compare($html, '<!-->', $lt, 5) === 0) {
                    $end = $lt + 5;
                } elseif (substr_compare($html, '<!--->', $lt, 6) === 0) {
                    $end = $lt + 6;
                } else {
                    $close = strpos($html, '-->', $lt + 4);
                    $bang = strpos($html, '--!>', $lt + 4);
                    $end = match (true) {
                        $close === false && $bang === false => $n,
                        $bang !== false && ($close === false || $bang < $close) => $bang + 4,
                        default => (int)$close + 3,
                    };
                }
                yield ['offset' => $lt, 'length' => $end - $lt, 'type' => 'comment', 'name' => '', 'attrs' => '', 'content' => ''];
                $i = $end;
                continue;
            }
            $closing = $next === '/' && ctype_alpha($html[$lt + 2] ?? '');
            if ($closing || ctype_alpha($next)) {
                $nameStart = $lt + ($closing ? 2 : 1);
                $nameEnd = $nameStart + strcspn($html, self::SPACE . '/>', $nameStart);
                $tag = ScriptScan::tagEnd($html, $nameEnd);
                if ($tag === null) {
                    return;
                }
                [$attrs, $after] = $tag;
                $name = strtolower(substr($html, $nameStart, $nameEnd - $nameStart));
                if (!$closing && in_array($name, self::RAW, true)) {
                    [$contentEnd, $end] = $name === 'script' ? ScriptScan::scriptEnd($html, $after) : ScriptScan::rawEnd($html, $after, $name);
                    yield ['offset' => $lt, 'length' => $end - $lt, 'type' => 'raw', 'name' => $name, 'attrs' => $attrs, 'content' => substr($html, $after, $contentEnd - $after)];
                    $i = $end;
                    continue;
                }
                yield ['offset' => $lt, 'length' => $after - $lt, 'type' => $closing ? 'close' : 'open', 'name' => $name, 'attrs' => $attrs, 'content' => ''];
                $i = $after;
                continue;
            }
            if ($next === '!' || $next === '?' || $next === '/') {
                $gt = strpos($html, '>', $lt + 1);
                if ($gt === false) {
                    return;
                }
                yield ['offset' => $lt, 'length' => $gt + 1 - $lt, 'type' => 'other', 'name' => '', 'attrs' => '', 'content' => ''];
                $i = $gt + 1;
                continue;
            }
            $i = $lt + 1;
        }
    }

    /**
     * What is still open where $html ends: "tag" (a tag, an attribute value, an end tag), "comment", or the name of a
     * raw-text element (script, style, textarea…); null when the browser is back in plain text. Whatever comes next
     * (the next fragment, the layout) would otherwise be read as part of what was left open.
     */
    public static function openAtEnd(string $html): ?string
    {
        $n = strlen($html);
        $last = null;
        foreach (self::walk($html) as $t) {
            $last = $t;
        }
        $end = $last === null ? 0 : $last['offset'] + $last['length'];
        if ($end < $n) {
            // The walk stops only at a tag it cannot finish ("<x", "</x", "<!", "<?" without its end).
            return preg_match('/<[a-z!?\/]/i', $html, $m, 0, $end) === 1 ? 'tag' : null;
        }
        if ($last === null) {
            return null;
        }
        if ($last['type'] === 'comment') {
            $text = substr($html, $last['offset'], $last['length']);
            return str_ends_with($text, '-->') || str_ends_with($text, '--!>') ? null : 'comment';
        }
        if ($last['type'] !== 'raw') {
            return null;
        }
        // Where the text of the element ends: at the end of the input (never closed), or before an end tag that
        // must itself be finished.
        $nameEnd = $last['offset'] + 1 + strlen($last['name']);
        $open = ScriptScan::tagEnd($html, $nameEnd);
        $contentEnd = ($open === null ? $n : $open[1]) + strlen($last['content']);
        if ($contentEnd >= $n) {
            return $last['name'];
        }
        return ScriptScan::tagEnd($html, $contentEnd + 2 + strlen($last['name'])) === null ? 'tag' : null;
    }

    /**
     * Replaces the matches of $pattern (a marker such as <!--strumento:ricerca-->) that are whole comments in plain text,
     * at most $limit of them (-1: all). Inside an attribute value or a raw-text element the marker is text, and HTML put
     * there would be read as part of it: the text written after it could become a tag.
     * @param \Closure(list<string>): string $replace gets the match and its groups
     */
    public static function replaceComments(string $html, string $pattern, \Closure $replace, int $limit = -1): string
    {
        if (preg_match_all($pattern, $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) < 1) {
            return $html;
        }
        $comments = [];
        foreach (self::walk($html) as $t) {
            if ($t['type'] === 'comment') {
                $comments[$t['offset']] = $t['length'];
            }
        }
        $out = '';
        $cursor = 0;
        $done = 0;
        foreach ($matches as $m) {
            [$full, $offset] = $m[0];
            if (($limit >= 0 && $done >= $limit) || ($comments[$offset] ?? -1) !== strlen($full)) {
                continue;
            }
            $out .= substr($html, $cursor, $offset - $cursor) . $replace(array_map(static fn(array $g): string => (string)$g[0], $m));
            $cursor = $offset + strlen($full);
            $done++;
        }
        return $out . substr($html, $cursor);
    }

    /** @return list<array{offset:int, length:int, type:string, name:string, attrs:string, content:string}> */
    public static function tokens(string $html): array
    {
        return iterator_to_array(self::walk($html), false);
    }

    /**
     * Where the first real tag starts (open: $closing false) or the first real closing tag, or null.
     * @return array{offset:int, length:int}|null
     */
    public static function find(string $html, string $name, bool $closing = false): ?array
    {
        if (stripos($html, '<' . ($closing ? '/' : '') . $name) === false) {
            return null;
        }
        foreach (self::walk($html) as $t) {
            if ($t['name'] === $name && $t['type'] === ($closing ? 'close' : 'open')) {
                return ['offset' => $t['offset'], 'length' => $t['length']];
            }
        }
        return null;
    }

    /**
     * Attributes as the browser reads them: name (lowercase) => raw value (null for a bare attribute); a name seen
     * twice keeps the first value, as browsers do. A leading "=" belongs to the name, as in HTML. $duplicates and
     * $badNames report what does not look normal.
     * @param list<string> $duplicates
     * @param list<string> $badNames
     * @return array<string, string|null>
     */
    public static function attributes(string $s, array &$duplicates = [], array &$badNames = []): array
    {
        $attrs = [];
        preg_match_all(self::ATTRIBUTE, $s, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($all as $a) {
            $name = strtolower((string)$a[1]);
            if (preg_match('/^[a-z_:][a-z0-9_:.\-]*$/D', $name) !== 1) {
                $badNames[] = $name;
            }
            if (array_key_exists($name, $attrs)) {
                $duplicates[] = $name;
                continue;
            }
            $attrs[$name] = $a[3] ?? $a[4] ?? $a[5];
        }
        return $attrs;
    }

    /** One attribute: 1 name, 2 "=" with spaces, 3/4/5 value double-quoted, single-quoted, unquoted. */
    public const ATTRIBUTE = '/([^\s\/>][^\s\/>=]*+)(?:(\s*+=\s*+)(?:"([^"]*+)"|\'([^\']*+)\'|([^\s>]*+)))?+/';
}
