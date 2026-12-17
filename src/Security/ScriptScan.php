<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

/**
 * Walks an HTML document the way a browser tokenizes it, for what the public Content-Security-Policy needs: the
 * tags (with their attributes) and the exact text of every <script>. Linear (strpos/strcspn, no regex over the
 * whole document), so a megabyte of script or text costs milliseconds and can never hit the PCRE limits.
 *
 * Follows the HTML rules that decide where a script ends: comments outside scripts, quoted attribute values (a ">"
 * inside quotes does not end the tag), end tags like </script/> or </script x>, and the escaped and double-escaped
 * states that "<!--" and "<script" open inside a script. The other raw-text elements (style, textarea, title…)
 * are skipped as text.
 */
final class ScriptScan
{
    /** Elements whose content is text up to their own end tag (script is handled apart). */
    private const RAW = ['style', 'textarea', 'title', 'xmp', 'noembed', 'noframes', 'iframe', 'noscript'];
    private const SPACE = " \t\n\f\r";

    /**
     * @return \Generator<int, array{type: string, name: string, attrs: string, content: string}>
     *         type "tag" (an opening tag: name, raw attributes) or "script" (attrs and the text as the browser reads it)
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
                    $i = $lt + 5;
                } elseif (substr_compare($html, '<!--->', $lt, 6) === 0) {
                    $i = $lt + 6;
                } else {
                    $end = strpos($html, '-->', $lt + 4);
                    $bang = strpos($html, '--!>', $lt + 4);
                    if ($end === false && $bang === false) {
                        return;
                    }
                    $i = $bang !== false && ($end === false || $bang < $end) ? $bang + 4 : (int)$end + 3;
                }
                continue;
            }
            if ($next === '/' && ctype_alpha($html[$lt + 2] ?? '')) {
                $nameEnd = $lt + 2 + strcspn($html, self::SPACE . '/>', $lt + 2);
                $tag = self::tagEnd($html, $nameEnd);
                if ($tag === null) {
                    return;
                }
                $i = $tag[1];
                continue;
            }
            if (ctype_alpha($next)) {
                $nameEnd = $lt + 1 + strcspn($html, self::SPACE . '/>', $lt + 1);
                $name = strtolower(substr($html, $lt + 1, $nameEnd - $lt - 1));
                $tag = self::tagEnd($html, $nameEnd);
                if ($tag === null) {
                    return;
                }
                [$attrs, $after] = $tag;
                yield ['type' => 'tag', 'name' => $name, 'attrs' => $attrs, 'content' => ''];
                if ($name === 'script') {
                    [$contentEnd, $i] = self::scriptEnd($html, $after);
                    yield ['type' => 'script', 'name' => 'script', 'attrs' => $attrs, 'content' => self::text(substr($html, $after, $contentEnd - $after))];
                } elseif (in_array($name, self::RAW, true)) {
                    $i = self::rawEnd($html, $after, $name)[1];
                } else {
                    $i = $after;
                }
                continue;
            }
            if ($next === '!' || $next === '?' || $next === '/') {
                $gt = strpos($html, '>', $lt + 1);
                if ($gt === false) {
                    return;
                }
                $i = $gt + 1;
                continue;
            }
            $i = $lt + 1;
        }
    }

    /**
     * Reads the attributes of a tag from $pos (just after its name) to its ">", with quoted values.
     * @return array{0: string, 1: int}|null raw attributes and the position after ">"; null when the tag never ends
     */
    public static function tagEnd(string $html, int $pos): ?array
    {
        $start = $pos;
        $n = strlen($html);
        while ($pos < $n) {
            $pos += strspn($html, self::SPACE . '/', $pos);
            if ($pos >= $n) {
                return null;
            }
            if ($html[$pos] === '>') {
                return [substr($html, $start, $pos - $start), $pos + 1];
            }
            // Attribute name (a leading "=" belongs to the name, as in HTML).
            $pos += 1 + strcspn($html, self::SPACE . '/>=', $pos + 1);
            $pos += strspn($html, self::SPACE, $pos);
            if (($html[$pos] ?? '') !== '=') {
                continue;
            }
            $pos++;
            $pos += strspn($html, self::SPACE, $pos);
            $q = $html[$pos] ?? '';
            if ($q === '"' || $q === "'") {
                $close = strpos($html, $q, $pos + 1);
                if ($close === false) {
                    return null;
                }
                $pos = $close + 1;
            } else {
                $pos += strcspn($html, self::SPACE . '>', $pos);
            }
        }
        return null;
    }

    /** Whether "</$name" or "<$name" (as $prefix) starts at $pos and is followed by a space, "/" or ">". */
    private static function tagAt(string $html, int $pos, string $prefix): bool
    {
        $len = strlen($prefix);
        $next = $html[$pos + $len] ?? '';
        return $next !== '' && substr_compare($html, $prefix, $pos, $len, true) === 0 && strpbrk($next, self::SPACE . '/>') !== false;
    }

    /**
     * Where the text of a script ends and where the document goes on after its end tag.
     * @return array{0: int, 1: int}
     */
    public static function scriptEnd(string $html, int $pos): array
    {
        $n = strlen($html);
        $state = 'data';
        while ($pos < $n) {
            if ($state === 'data') {
                $lt = strpos($html, '<', $pos);
                if ($lt === false) {
                    return [$n, $n];
                }
                if (substr_compare($html, '<!--', $lt, 4) === 0) {
                    // "<!-->" closes at once; otherwise the script is in the escaped state.
                    $state = ($html[$lt + 4] ?? '') === '>' ? 'data' : 'escaped';
                    $pos = $lt + 4;
                    continue;
                }
                if (self::tagAt($html, $lt, '</script')) {
                    return [$lt, self::afterEndTag($html, $lt + 8)];
                }
                $pos = $lt + 1;
                continue;
            }
            $lt = strpos($html, '<', $pos);
            $dash = strpos($html, '-->', $pos);
            if ($dash !== false && ($lt === false || $dash < $lt)) {
                $state = 'data';
                $pos = $dash + 3;
                continue;
            }
            if ($lt === false) {
                return [$n, $n];
            }
            if ($state === 'escaped') {
                if (self::tagAt($html, $lt, '</script')) {
                    return [$lt, self::afterEndTag($html, $lt + 8)];
                }
                if (self::tagAt($html, $lt, '<script')) {
                    $state = 'double';
                    $pos = $lt + 7;
                    continue;
                }
            } elseif (self::tagAt($html, $lt, '</script')) {
                $state = 'escaped';
                $pos = $lt + 8;
                continue;
            }
            $pos = $lt + 1;
        }
        return [$n, $n];
    }

    private static function afterEndTag(string $html, int $pos): int
    {
        $tag = self::tagEnd($html, $pos);
        return $tag === null ? strlen($html) : $tag[1];
    }

    /**
     * Where the text of a raw-text element (style, textarea…) ends and where the document goes on after its end tag.
     * @return array{0: int, 1: int}
     */
    public static function rawEnd(string $html, int $pos, string $name): array
    {
        $n = strlen($html);
        while (($lt = stripos($html, '</' . $name, $pos)) !== false) {
            if (self::tagAt($html, $lt, '</' . $name)) {
                return [$lt, self::afterEndTag($html, $lt + 2 + strlen($name))];
            }
            $pos = $lt + 1;
        }
        return [$n, $n];
    }

    /** The text of a script as the browser hashes it: line breaks as \n, NUL and invalid UTF-8 as U+FFFD. */
    private static function text(string $s): string
    {
        $s = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", "\u{FFFD}"], $s);
        if (!mb_check_encoding($s, 'UTF-8')) {
            $old = mb_substitute_character();
            mb_substitute_character(0xFFFD);
            $s = (string)mb_convert_encoding($s, 'UTF-8', 'UTF-8');
            mb_substitute_character($old);
        }
        return $s;
    }

    /**
     * Attributes as name (lowercase) => value with character references decoded; the first of a repeated name wins.
     * @return array<string, string>
     */
    public static function attributeValues(string $attrs): array
    {
        $out = [];
        $pos = 0;
        $n = strlen($attrs);
        while ($pos < $n) {
            $pos += strspn($attrs, self::SPACE . '/', $pos);
            if ($pos >= $n) {
                break;
            }
            $nameLen = 1 + strcspn($attrs, self::SPACE . '/>=', $pos + 1);
            $name = strtolower(substr($attrs, $pos, $nameLen));
            $pos += $nameLen;
            $pos += strspn($attrs, self::SPACE, $pos);
            $value = '';
            if (($attrs[$pos] ?? '') === '=') {
                $pos++;
                $pos += strspn($attrs, self::SPACE, $pos);
                $q = $attrs[$pos] ?? '';
                if ($q === '"' || $q === "'") {
                    $close = strpos($attrs, $q, $pos + 1);
                    $close = $close === false ? $n : $close;
                    $value = substr($attrs, $pos + 1, $close - $pos - 1);
                    $pos = $close + 1;
                } else {
                    $len = strcspn($attrs, self::SPACE . '>', $pos);
                    $value = substr($attrs, $pos, $len);
                    $pos += $len;
                }
            }
            if (!array_key_exists($name, $out)) {
                $out[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $out;
    }
}
