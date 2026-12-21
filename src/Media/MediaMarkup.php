<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Media;

use Aktora\Core\App;
use Aktora\Pages\HtmlScan;

/**
 * What a public page gets about its media when it is rendered: every address of a public file of this site carries
 * the file's version (?v=…, so the browser may keep it for a year and a replacement still shows at once), and every
 * <img> of an image of the media gets a srcset of its reduced copies, a sizes when missing, and its width and height
 * when it has neither (room kept while it loads).
 *
 * Only attribute values that are exactly an address of the media, as written (nothing is decoded: an address
 * spelled with character references is left alone), and url() in CSS are touched, keeping their quotes; scripts,
 * comments and text stay as they are. The document is read as the browser reads it (HtmlScan), as a stream.
 */
final class MediaMarkup
{
    private const URL_ATTRS = ['src', 'href', 'poster', 'content', 'data-src'];
    private const SET_ATTRS = ['srcset', 'data-srcset', 'imagesrcset'];
    /** Zero specificity: any height the page's own CSS gives wins; otherwise the width/height added keep the ratio. */
    public const DIM_CSS = '<style>:where(img[data-aktora-dim]){height:auto}</style>';
    private const MAX_FILES = 300;
    /** Larger documents are served as they are: the rewrite must never be what makes a page slow. */
    private const MAX_BYTES = 5_000_000;
    /** id / name, then only w and v in the query (& or &amp;), then a plain fragment. */
    private const ADDRESS = '~^(\d{1,10})/([A-Za-z0-9._-]+)(?:\?((?:[wv]=[0-9A-Za-z]{0,64})(?:(?:&amp;|&)[wv]=[0-9A-Za-z]{0,64})*))?(#[A-Za-z0-9._\~-]*)?$~D';

    /** @var array<int, array<string,mixed>> */
    private array $files = [];
    /** @var list<string> */
    private array $prefixes = [];

    public function __construct(private App $app)
    {
    }

    public function apply(string $html): string
    {
        if (strlen($html) > self::MAX_BYTES || !str_contains($html, '/media/') || preg_match_all('~/media/(\d{1,10})/~', $html, $mm) === false) {
            return $html;
        }
        $ids = array_slice(array_values(array_unique(array_map('intval', $mm[1]))), 0, self::MAX_FILES);
        $this->files = array_filter($this->app->mediaRepo()->findMany($ids), static fn(array $m): bool => $m['visibility'] === 'public');
        if ($this->files === []) {
            return $html;
        }
        $this->prefixes = $this->prefixes();
        $out = '';
        $pos = 0;
        $picture = 0;
        $dims = false;
        foreach (HtmlScan::walk($html) as $t) {
            if ($t['name'] === 'picture') {
                $picture = $t['type'] === 'open' ? $picture + 1 : ($t['type'] === 'close' ? max(0, $picture - 1) : $picture);
            }
            if ($t['type'] === 'open' && str_contains($t['attrs'], '/media/')) {
                $new = '<' . substr($html, $t['offset'] + 1, strlen($t['name'])) . $this->attributes($t['name'], $t['attrs'], $picture > 0, $dims) . '>';
            } elseif ($t['type'] === 'raw' && $t['name'] === 'style' && str_contains($t['content'], '/media/')) {
                $new = $this->css(substr($html, $t['offset'], $t['length']), false);
            } else {
                continue;
            }
            if ($new !== substr($html, $t['offset'], $t['length'])) {
                $out .= substr($html, $pos, $t['offset'] - $pos) . $new;
                $pos = $t['offset'] + $t['length'];
            }
        }
        $out .= substr($html, $pos);
        if ($dims) {
            $head = HtmlScan::find($out, 'head', true);
            $out = $head !== null ? substr_replace($out, self::DIM_CSS, $head['offset'], 0) : $out . self::DIM_CSS;
        }
        return $out;
    }

    /** The attributes of one tag with the addresses of media rewritten, plus what an <img> of the media lacks. */
    private function attributes(string $tag, string $attrs, bool $inPicture, bool &$dims): string
    {
        /** @var array<string, string|null> $seen raw values as written */
        $seen = [];
        $new = (string)preg_replace_callback(HtmlScan::ATTRIBUTE, function (array $a) use (&$seen): string {
            $name = strtolower((string)$a[1]);
            if (array_key_exists($name, $seen)) {
                return (string)$a[0];
            }
            $quote = $a[3] !== null ? '"' : ($a[4] !== null ? "'" : '');
            $raw = $a[3] ?? $a[4] ?? $a[5];
            $seen[$name] = $raw;
            if ($raw === null) {
                return (string)$a[0];
            }
            $rewritten = match (true) {
                in_array($name, self::URL_ATTRS, true) => $this->url($raw, true),
                in_array($name, self::SET_ATTRS, true) => $this->set($raw),
                $name === 'style' => $this->css($raw, true),
                default => $raw,
            };
            if ($rewritten === $raw) {
                return (string)$a[0];
            }
            // The rewritten addresses have no quotes, but an unquoted value may hold some around them
            // (style=x:url(/media/1/a.jpg)"onload=…): put in quotes, that text would close them and become an attribute.
            $q = $quote !== '' ? $quote : '"';
            if (str_contains($rewritten, $q)) {
                return (string)$a[0];
            }
            return $a[1] . $a[2] . $q . $rewritten . $q;
        }, $attrs, -1, $count, PREG_UNMATCHED_AS_NULL);
        if ($tag !== 'img' || !is_string($seen['src'] ?? null)) {
            return $new;
        }
        $src = $this->parse($seen['src']);
        if ($src === null || $src['w'] !== null) {
            return $new;
        }
        $m = $src['file'];
        $add = '';
        $variants = $this->app->mediaVariants();
        $widths = array_values(array_filter(MediaVariants::widthsFor($m), static fn(int $w): bool => !$variants->heavy($m, $w)));
        if (!$inPicture && $widths !== [] && !array_key_exists('srcset', $seen)) {
            $v = $variants->version($m);
            $set = array_map(fn(int $w): string => $src['base'] . '?w=' . $w . '&amp;v=' . $v . ' ' . $w . 'w', $widths);
            $set[] = $src['base'] . '?v=' . $v . ' ' . (int)$m['width'] . 'w';
            $add .= ' srcset="' . implode(', ', $set) . '"';
            if (!array_key_exists('sizes', $seen)) {
                $lazy = strtolower(trim((string)($seen['loading'] ?? ''))) === 'lazy';
                $add .= ' sizes="' . ($lazy ? 'auto, 100vw' : '100vw') . '"';
            }
        }
        if (!array_key_exists('width', $seen) && !array_key_exists('height', $seen) && (int)$m['width'] > 0 && (int)$m['height'] > 0) {
            $add .= ' width="' . (int)$m['width'] . '" height="' . (int)$m['height'] . '" data-aktora-dim';
            $dims = true;
        }
        if ($add === '') {
            return $new;
        }
        // Before a closing "/" (<img … />), which must stay last.
        return preg_match('~^(.*?)(\s*/\s*)$~s', $new, $p) === 1 ? $p[1] . $add . $p[2] : $new . $add;
    }

    /**
     * One address, as written: with the current version when it is a public file of the media, otherwise as it was.
     * $inAttribute: the result goes inside an attribute ("&" written "&amp;").
     */
    private function url(string $value, bool $inAttribute): string
    {
        $p = $this->parse($value);
        if ($p === null) {
            return $value;
        }
        return $p['base'] . '?' . ($p['w'] !== null ? 'w=' . $p['w'] . ($inAttribute ? '&amp;' : '&') : '') . 'v=' . $this->app->mediaVariants()->version($p['file']) . $p['fragment'];
    }

    /** A srcset read as the HTML standard does (the address ends at a space): only the addresses change. */
    private function set(string $value): string
    {
        $out = '';
        $n = strlen($value);
        $i = 0;
        while ($i < $n) {
            $skip = strspn($value, " \t\n\f\r,", $i);
            $out .= substr($value, $i, $skip);
            $i += $skip;
            if ($i >= $n) {
                break;
            }
            $len = strcspn($value, " \t\n\f\r", $i);
            $address = substr($value, $i, $len);
            $commas = strlen($address) - strlen(rtrim($address, ','));
            $bare = substr($address, 0, strlen($address) - $commas);
            $out .= $this->url($bare, true) . substr($address, strlen($bare));
            $i += $len;
            if ($commas === 0) {
                // Descriptors up to the next comma outside parentheses, kept as they are.
                $start = $i;
                $depth = 0;
                while ($i < $n && ($value[$i] !== ',' || $depth > 0)) {
                    $depth += $value[$i] === '(' ? 1 : ($value[$i] === ')' ? -1 : 0);
                    $i++;
                }
                $out .= substr($value, $start, $i - $start);
            }
        }
        return $out;
    }

    private function css(string $value, bool $inAttribute): string
    {
        return (string)preg_replace_callback('~url\(\s*(["\']?)([^"\'()\s]+)\1\s*\)~i', fn(array $m): string => 'url(' . $m[1] . $this->url($m[2], $inAttribute) . $m[1] . ')', $value);
    }

    /**
     * @return array{file: array<string,mixed>, base: string, w: ?int, fragment: string}|null
     */
    private function parse(string $url): ?array
    {
        foreach ($this->prefixes as $prefix) {
            if (strncasecmp($url, $prefix, strlen($prefix)) !== 0) {
                continue;
            }
            if (preg_match(self::ADDRESS, substr($url, strlen($prefix)), $m, PREG_UNMATCHED_AS_NULL) !== 1) {
                return null;
            }
            $file = $this->files[(int)$m[1]] ?? null;
            if ($file === null) {
                return null;
            }
            $w = null;
            foreach (preg_split('/&amp;|&/', $m[3] ?? '') ?: [] as $pair) {
                if (str_starts_with($pair, 'w=')) {
                    $digits = substr($pair, 2);
                    if (!ctype_digit($digits) || strlen($digits) > 5) {
                        return null;
                    }
                    $w = (int)$digits;
                }
            }
            return ['file' => $file, 'base' => substr($url, 0, strlen($prefix)) . $m[1] . '/' . $m[2], 'w' => $w, 'fragment' => $m[4] ?? ''];
        }
        return null;
    }

    /**
     * How an address of the media may start: from the root of this site, or the site's address (letters, digits and
     * . : - / only, so nothing written back can leave its quotes).
     * @return list<string>
     */
    private function prefixes(): array
    {
        $out = [$this->app->url('/media/')];
        $site = rtrim($this->app->settings()->get('site_url', ''), '/');
        if (preg_match('#^https?:(//[A-Za-z0-9.:-]+)(/[A-Za-z0-9._~/-]*)?$#D', $site, $m) === 1) {
            $out[] = $site . '/media/';
            $out[] = $m[1] . ($m[2] ?? '') . '/media/';
        }
        return array_values(array_filter(array_unique($out), static fn(string $p): bool => preg_match('#^[A-Za-z0-9.:/_~-]+$#D', $p) === 1));
    }
}
