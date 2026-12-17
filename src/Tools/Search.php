<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;

/**
 * "Ricerca nel sito": the published pages meant to be found (not noindex, not protected, not excluded in the
 * tool) with their title, description and visible text. Words are matched without case or accents, every word
 * must appear, the title weighs most. The database's full-text index answers (SearchIndex: FTS5 or FULLTEXT, any
 * size of site, relevance from the database); when the database has none, or the index is still being built after
 * a large change, the older engine answers: an index in the page cache searched in PHP, with a size limit.
 */
final class Search
{
    public const CACHE_KEY = 'search-index-2.json';
    public const QUERY_MAX = 100;
    public const TERMS_MAX = 8;
    public const PER_PAGE = 20;
    /** Text kept per page, and HTML read for the whole index: what is left out is simply not searchable. */
    private const TEXT_MAX = 60_000;
    private const PAGE_HTML_MAX = 1_000_000;
    private const INPUT_MAX_BYTES = 20_000_000;
    private const SKIP = ['script', 'style', 'noscript', 'template', 'svg', 'canvas', 'iframe', 'object', 'embed',
        'form', 'nav', 'button', 'select', 'input', 'textarea', 'head', 'title', 'meta', 'link', 'video', 'audio', 'map'];
    private const BLOCKS = ['p', 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'blockquote', 'figure',
        'figcaption', 'li', 'td', 'th', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'br', 'dt', 'dd', 'summary', 'details'];
    /** One character for one character, so that positions in the folded text are positions in the original. */
    private const FOLD = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'ñ' => 'n', 'ç' => 'c', 'ß' => 's',
        '’' => "'", '‘' => "'", '`' => "'",
    ];

    public function __construct(private App $app)
    {
    }

    /** Lower case without accents, same length in characters as the input. */
    public static function fold(string $text): string
    {
        $out = '';
        foreach (mb_str_split($text) as $ch) {
            $low = mb_strtolower($ch);
            $out .= mb_strlen($low) === 1 ? (self::FOLD[$low] ?? $low) : $ch;
        }
        return $out;
    }

    /**
     * The words searched: at most 8, each of at least 2 characters, folded.
     * @return list<string>
     */
    public static function terms(string $query): array
    {
        $query = mb_substr(trim($query), 0, self::QUERY_MAX);
        if (!mb_check_encoding($query, 'UTF-8')) {
            return [];
        }
        $words = preg_split('/[^\p{L}\p{N}\']+/u', self::fold($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($words as $w) {
            $w = trim($w, "'");
            if (mb_strlen($w) >= 2 && !in_array($w, $out, true)) {
                $out[] = $w;
            }
        }
        return array_slice($out, 0, self::TERMS_MAX);
    }

    /**
     * The same words as terms(), as typed (case and accents kept, curly apostrophes made straight): for the
     * database's index, which folds both what it stores and what it is asked with its own rules. Folding here first
     * would break words it does not fold the same way ("Straße", "København").
     * @return list<string>
     */
    public static function words(string $query): array
    {
        $query = mb_substr(trim($query), 0, self::QUERY_MAX);
        if (!mb_check_encoding($query, 'UTF-8')) {
            return [];
        }
        $query = strtr($query, ['’' => "'", '‘' => "'", '`' => "'"]);
        $out = [];
        $seen = [];
        foreach (preg_split('/[^\p{L}\p{N}\']+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
            $w = trim($w, "'");
            $key = self::fold($w);
            if (mb_strlen($w) >= 2 && !isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $w;
            }
        }
        return array_slice($out, 0, self::TERMS_MAX);
    }

    /**
     * Pages containing every word, best first.
     * @return array{total:int, results: list<array{slug:string, title:string, snippet:string, highlighted:string}>}
     */
    public function search(string $query, int $limit, int $offset = 0, ?string $lang = null): array
    {
        $terms = self::terms($query);
        if ($terms === []) {
            return ['total' => 0, 'results' => []];
        }
        // Checked again at query time: a page protected a moment ago is never shown, even by an index built just
        // before the password was set.
        $protected = array_flip($this->app->pageAccess()->protectedSlugs());
        $fromIndex = $this->app->searchIndex()->query(self::words($query), $lang, $this->hiddenIds(), $limit, $offset);
        if ($fromIndex !== null) {
            $out = [];
            foreach ($fromIndex['rows'] as $r) {
                if (isset($protected[$r['slug']])) {
                    continue;
                }
                // Only a short stretch around the first word found is folded and highlighted, never the whole page.
                [$text, $before, $after] = self::around($r['body'], $terms);
                $entry = ['id' => $r['page_id'], 'slug' => $r['slug'], 'title' => $r['title'], 'description' => $r['description'], 'text' => $text,
                    'ft' => self::fold($r['title']), 'fd' => self::fold($r['description']), 'fx' => self::fold($text)];
                [$snippet, $highlighted] = self::snippet($entry, $terms, $before, $after);
                $out[] = ['slug' => $r['slug'], 'title' => $r['title'], 'snippet' => $snippet, 'highlighted' => $highlighted];
            }
            return ['total' => $fromIndex['total'], 'results' => $out];
        }
        $scored = [];
        foreach ($this->index() as $entry) {
            if (isset($protected[$entry['slug']]) || ($lang !== null && ($entry['lang'] ?? '') !== '' && $entry['lang'] !== $lang)) {
                continue;
            }
            $score = 0;
            foreach ($terms as $t) {
                $inTitle = substr_count($entry['ft'], $t);
                $inDesc = substr_count($entry['fd'], $t);
                $inText = substr_count($entry['fx'], $t);
                if ($inTitle + $inDesc + $inText === 0) {
                    continue 2;
                }
                $score += min($inTitle, 3) * 20 + min($inDesc, 3) * 6 + min($inText, 20);
                if (preg_match('/(^|[^\p{L}\p{N}])' . preg_quote($t, '/') . '/u', $entry['ft']) === 1) {
                    $score += 10;
                }
            }
            $scored[] = [$score, $entry];
        }
        usort($scored, static fn(array $a, array $b): int => [$b[0], $a[1]['title']] <=> [$a[0], $b[1]['title']]);
        $out = [];
        foreach (array_slice($scored, max(0, $offset), max(1, $limit)) as [, $entry]) {
            [$snippet, $highlighted] = self::snippet($entry, $terms);
            $out[] = ['slug' => $entry['slug'], 'title' => $entry['title'], 'snippet' => $snippet, 'highlighted' => $highlighted];
        }
        return ['total' => count($scored), 'results' => $out];
    }

    /**
     * A short excerpt around the first word found (the description when the words are only in the title), as
     * plain text and as escaped HTML with the words in <mark>.
     * @param array{id:int, slug:string, lang?:string, title:string, description:string, text:string, ft:string, fd:string, fx:string} $entry
     * @param list<string> $terms
     * @param bool $cutBefore $cutAfter the text is a stretch of a longer one (an "…" goes on that side)
     * @return array{0:string, 1:string}
     */
    private static function snippet(array $entry, array $terms, bool $cutBefore = false, bool $cutAfter = false): array
    {
        $source = $entry['text'];
        $folded = $entry['fx'];
        $pos = null;
        foreach ($terms as $t) {
            $p = mb_strpos($folded, $t);
            if ($p !== false && ($pos === null || $p < $pos)) {
                $pos = $p;
            }
        }
        if ($pos === null || mb_strlen($source) !== mb_strlen($folded)) {
            if ($entry['description'] !== '') {
                $source = $entry['description'];
                $folded = $entry['fd'];
            }
            $pos = 0;
        }
        $start = max(0, $pos - 60);
        if ($start > 0) {
            $space = mb_strpos($source, ' ', $start);
            $start = $space !== false && $space < $pos ? $space + 1 : $start;
        }
        $length = 200;
        $plain = mb_substr($source, $start, $length);
        $fold = mb_substr($folded, $start, $length);
        if ($start + $length < mb_strlen($source)) {
            $cut = mb_strrpos($plain, ' ');
            if ($cut !== false && $cut > 120) {
                $plain = mb_substr($plain, 0, $cut);
                $fold = mb_substr($fold, 0, $cut);
            }
        }
        $fromText = $source === $entry['text'];
        $prefix = $start > 0 || ($fromText && $cutBefore) ? '… ' : '';
        $suffix = $start + mb_strlen($plain) < mb_strlen($source) || ($fromText && $cutAfter) ? ' …' : '';
        // Highlight: mark the folded positions of every word in the original characters, then escape piece by piece.
        $marks = array_fill(0, mb_strlen($plain), false);
        if (mb_strlen($fold) === mb_strlen($plain)) {
            foreach ($terms as $t) {
                $offset = 0;
                $len = mb_strlen($t);
                while (($p = mb_strpos($fold, $t, $offset)) !== false) {
                    for ($i = $p; $i < $p + $len && $i < count($marks); $i++) {
                        $marks[$i] = true;
                    }
                    $offset = $p + $len;
                }
            }
        }
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '';
        $chars = mb_str_split($plain);
        $run = '';
        $marked = false;
        foreach ($chars as $i => $ch) {
            if ($marks[$i] !== $marked) {
                $html .= $marked ? '<mark>' . $e($run) . '</mark>' : $e($run);
                $run = '';
                $marked = $marks[$i];
            }
            $run .= $ch;
        }
        $html .= $marked ? '<mark>' . $e($run) . '</mark>' : $e($run);
        return [$prefix . $plain . $suffix, $e($prefix) . $html . $e($suffix)];
    }

    /**
     * Pages never shown right now, whatever the index says: protected by a password, or excluded in the tool.
     * @return list<int>
     */
    private function hiddenIds(): array
    {
        $excluded = $this->app->tools()->config('search')['excluded'] ?? [];
        $ids = is_array($excluded) ? array_map('intval', $excluded) : [];
        foreach ($this->app->db()->fetchAll("SELECT id FROM {pages} WHERE access_hash IS NOT NULL AND access_hash <> ''") as $r) {
            $ids[] = (int)$r['id'];
        }
        return array_values(array_unique($ids));
    }

    /**
     * A stretch of about 600 characters of $text around the first word found (the beginning when none is): the
     * search for it is one pass of a regular expression that ignores case and accents, as fold() does.
     * @param list<string> $terms folded
     * @return array{0: string, 1: bool, 2: bool} the stretch, whether text was cut before and after it
     */
    private static function around(string $text, array $terms): array
    {
        $first = null;
        foreach ($terms as $t) {
            if (preg_match('/' . self::accentPattern($t) . '/iu', $text, $m, PREG_OFFSET_CAPTURE) === 1 && ($first === null || $m[0][1] < $first)) {
                $first = $m[0][1];
            }
        }
        $start = max(0, ($first ?? 0) - 240);
        $piece = mb_strcut($text, $start, 900);
        return [$piece, $start > 0, $start + strlen($piece) < strlen($text)];
    }

    /** A folded word as a pattern that also matches its accented and upper-case forms (the inverse of fold()). */
    private static function accentPattern(string $folded): string
    {
        static $variants = null;
        if ($variants === null) {
            $variants = [];
            foreach (self::FOLD as $from => $to) {
                $variants[$to][] = $from;
            }
        }
        $out = '';
        foreach (mb_str_split($folded) as $ch) {
            $alts = $variants[$ch] ?? [];
            $out .= $alts === [] ? preg_quote($ch, '/') : '(?:' . preg_quote($ch, '/') . '|' . implode('|', array_map(static fn(string $a): string => preg_quote($a, '/'), $alts)) . ')';
        }
        return $out;
    }

    /** @return list<array{id:int, slug:string, lang?:string, title:string, description:string, text:string, ft:string, fd:string, fx:string}> */
    private function index(): array
    {
        $cache = $this->app->pageCache();
        $raw = $cache->get(self::CACHE_KEY);
        $data = $raw !== null ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            $data = $this->build();
            $cache->put(self::CACHE_KEY, (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        /** @var list<array{id:int, slug:string, lang?:string, title:string, description:string, text:string, ft:string, fd:string, fx:string}> $data */
        return $data;
    }

    /** @return list<array{id:int, slug:string, lang?:string, title:string, description:string, text:string, ft:string, fd:string, fx:string}> */
    private function build(): array
    {
        $excluded = $this->app->tools()->config('search')['excluded'] ?? [];
        $rows = $this->app->db()->fetchAll(
            "SELECT id, slug, lang, title, meta_title, meta_description, LENGTH(html) AS html_length FROM {pages}
             WHERE status = 'published' AND no_index = 0 AND (access_hash IS NULL OR access_hash = '') AND slug <> '404' ORDER BY slug ASC"
        );
        $budget = self::INPUT_MAX_BYTES;
        $out = [];
        foreach ($rows as $r) {
            if (in_array((int)$r['id'], is_array($excluded) ? $excluded : [], true)) {
                continue;
            }
            $length = (int)$r['html_length'];
            $text = '';
            if ($length <= self::PAGE_HTML_MAX && $length <= $budget) {
                $budget -= $length;
                $text = mb_substr(self::plainText((string)$this->app->pages()->publishedHtml((string)$r['slug'])), 0, self::TEXT_MAX);
            }
            $title = self::line((string)$r['title']) !== '' ? self::line((string)$r['title']) : self::line((string)$r['meta_title']);
            $description = self::line((string)($r['meta_description'] ?? ''));
            $out[] = [
                'id' => (int)$r['id'], 'slug' => (string)$r['slug'], 'lang' => \Aktora\I18n\SiteText::base((string)$r['lang']), 'title' => $title !== '' ? $title : (string)$r['slug'],
                'description' => $description, 'text' => $text,
                'ft' => self::fold($title . ' ' . self::line((string)$r['meta_title'])), 'fd' => self::fold($description), 'fx' => self::fold($text),
            ];
        }
        return $out;
    }

    private static function line(string $text): string
    {
        return trim((string)preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', $text));
    }

    /** What a reader sees of a page's own HTML, on one line: no scripts, forms, menus, markers or shortcodes. */
    public static function plainText(string $html): string
    {
        $html = (string)preg_replace('/\[\/?[A-Za-z][\w\-]*(\s[^\]]*)?\/?\]/', ' ', $html);
        if (trim($html) === '' || !mb_check_encoding($html, 'UTF-8')) {
            return '';
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $loaded ? ($doc->getElementsByTagName('body')->item(0) ?? $doc->documentElement) : null;
        return $root === null ? '' : self::line(self::node($root, 0));
    }

    private static function node(\DOMNode $n, int $depth): string
    {
        if ($n instanceof \DOMText) {
            return $n->data;
        }
        if (!$n instanceof \DOMElement || $depth > 200) {
            return '';
        }
        $tag = strtolower($n->tagName);
        if (in_array($tag, self::SKIP, true)) {
            return '';
        }
        if ($tag === 'img') {
            return ' ' . $n->getAttribute('alt') . ' ';
        }
        $inner = '';
        foreach ($n->childNodes as $child) {
            $inner .= self::node($child, $depth + 1);
        }
        return in_array($tag, self::BLOCKS, true) ? ' ' . $inner . ' ' : $inner;
    }
}
