<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Seo;

use Aktora\Core\App;

/**
 * llms.txt (a proposal from llmstxt.org, not a standard: no AI company has committed to reading it) and
 * llms-full.txt: the site's published pages for language models, as a Markdown index and as full text.
 * Off by default. Only pages that may be indexed and appear in the sitemap; URLs only from the configured
 * site address, never from the request.
 */
final class LlmsText
{
    public const SUMMARY_MAX = 300;
    public const DETAILS_MAX = 4000;
    /** Beyond this, llms-full.txt stops (with a note): it is rebuilt after every change to the site. */
    public const FULL_MAX_BYTES = 5_000_000;
    /** A page's HTML beyond this is left out of llms-full.txt: parsing it would cost more than it is worth. */
    public const PAGE_HTML_MAX = 1_000_000;
    /** HTML read for one llms-full.txt, all pages together: what is left after it is listed without its text. */
    public const INPUT_MAX_BYTES = 20_000_000;
    /** A shortcode ([name], [name attr="…"], [/name]): only plugins know what it shows to whom. */
    private const SHORTCODE = '/\[\/?[A-Za-z][\w\-]*(\s[^\]]*)?\/?\]/';
    private const SKIP = ['script', 'style', 'noscript', 'template', 'svg', 'canvas', 'iframe', 'object', 'embed',
        'form', 'nav', 'button', 'select', 'input', 'textarea', 'head', 'title', 'meta', 'link', 'video', 'audio', 'map'];
    private const BLOCKS = ['p', 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'blockquote', 'figure',
        'figcaption', 'address', 'table', 'ul', 'ol', 'dl', 'dt', 'dd', 'details', 'summary', 'body', 'html'];

    public function __construct(private App $app)
    {
    }

    public function available(): bool
    {
        $s = $this->app->settings();
        return $s->get('llms_enabled', '0') === '1' && $this->base() !== '';
    }

    /** llms.txt: the site in a few lines, then one link per page with its description. */
    public function index(): string
    {
        $out = $this->header();
        foreach ($this->groups() as $lang => $pages) {
            $out .= '## ' . ($lang === '' ? 'Pagine' : 'Pagine (' . $lang . ')') . "\n\n";
            foreach ($pages as $p) {
                $desc = self::line((string)($p['meta_description'] ?? ''));
                $out .= '- [' . self::linkText(self::title($p)) . '](' . $this->pageUrl((string)$p['slug']) . ')' . ($desc !== '' ? ': ' . $desc : '') . "\n";
            }
            $out .= "\n";
        }
        return rtrim($out) . "\n";
    }

    /** llms-full.txt: the same introduction, then the text of every page. */
    public function full(): string
    {
        $out = $this->header();
        $plugins = $this->app->plugins()->anyEnabled();
        $budget = self::INPUT_MAX_BYTES;
        foreach ($this->groups() as $pages) {
            foreach ($pages as $p) {
                // One page's HTML in memory at a time, within a total budget: a site of many heavy pages cannot
                // turn every request for this file into hundreds of megabytes read and parsed.
                $length = (int)($p['html_length'] ?? 0);
                if ($length > self::PAGE_HTML_MAX) {
                    $body = '(Pagina troppo grande per essere inclusa.)';
                } elseif ($length > $budget) {
                    $body = '(Testo non incluso: il sito supera il limite di lettura di questo file.)';
                } else {
                    $budget -= $length;
                    $html = (string)$this->app->pages()->publishedHtml((string)$p['slug']);
                    // With plugins on, a shortcode may hide or reveal content depending on the visitor (members
                    // only, prices…): the raw source is not what the public sees, so the text is left out.
                    $body = $plugins && preg_match(self::SHORTCODE, $html) === 1
                        ? '(Testo non incluso: la pagina contiene contenuti generati da un plugin.)'
                        : self::htmlToMarkdown($html, $this->base());
                }
                $desc = self::line((string)($p['meta_description'] ?? ''));
                $section = '## ' . self::title($p) . "\n\n" . 'Indirizzo: ' . $this->pageUrl((string)$p['slug']) . "\n\n"
                    . ($desc !== '' ? '> ' . $desc . "\n\n" : '') . ($body !== '' ? $body . "\n\n" : '');
                if (strlen($out) + strlen($section) > self::FULL_MAX_BYTES) {
                    return $out . "(Contenuto troncato: il file ha raggiunto il limite di 5 MB.)\n";
                }
                $out .= $section;
            }
        }
        return rtrim($out) . "\n";
    }

    private function header(): string
    {
        $s = $this->app->settings();
        $name = self::line($s->get('site_name', ''));
        if ($name === '') {
            $name = (string)parse_url($this->base(), PHP_URL_HOST);
        }
        $out = '# ' . $name . "\n\n";
        $summary = self::line($s->get('llms_summary', ''));
        if ($summary !== '') {
            $out .= '> ' . $summary . "\n\n";
        }
        $details = self::cleanText($s->get('llms_details', ''));
        if ($details !== '') {
            $out .= $details . "\n\n";
        }
        return $out;
    }

    /**
     * Pages by language (one group, keyed '', when the site has a single language), home first.
     * @return array<string, list<array<string,mixed>>>
     */
    private function groups(): array
    {
        $home = $this->app->settings()->get('home_slug', 'home');
        $pages = $this->app->pages()->publishedForLlms();
        usort($pages, static fn(array $a, array $b): int => [(string)$a['slug'] !== $home, (string)$a['slug']] <=> [(string)$b['slug'] !== $home, (string)$b['slug']]);
        $groups = [];
        foreach ($pages as $p) {
            $groups[(string)($p['lang'] ?? '')][] = $p;
        }
        return count($groups) > 1 ? $groups : ['' => $pages];
    }

    private function base(): string
    {
        $base = rtrim($this->app->settings()->get('site_url', ''), '/');
        return self::usableSiteUrl($base) ? $base : '';
    }

    /** The site addresses llms.txt can build links from (plain ASCII host and path, as page URLs are built). */
    public static function usableSiteUrl(string $url): bool
    {
        return preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~\-/]*)?$#', rtrim($url, '/')) === 1;
    }

    private function pageUrl(string $slug): string
    {
        return $slug === $this->app->settings()->get('home_slug', 'home') ? $this->base() . '/' : $this->base() . '/' . $slug;
    }

    /** @param array<string,mixed> $p */
    private static function title(array $p): string
    {
        $t = self::line((string)($p['title'] ?? ''));
        return $t !== '' ? $t : (string)$p['slug'];
    }

    /** One line of plain text: no line breaks, no control characters, spaces collapsed. */
    public static function line(string $text): string
    {
        return trim((string)preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', $text));
    }

    /** Multi-line plain text from the panel: Unix line ends, no control characters, at most one blank line in a row. */
    public static function cleanText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text);
        $text = implode("\n", array_map('rtrim', explode("\n", $text)));
        return trim((string)preg_replace("/\n{3,}/", "\n\n", $text));
    }

    private static function linkText(string $text): string
    {
        return str_replace(['[', ']'], ['\[', '\]'], $text);
    }

    /** Readable Markdown from a page's HTML: headings, paragraphs, lists, links, table rows; no scripts or forms. */
    public static function htmlToMarkdown(string $html, string $base): string
    {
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
        if (!$loaded) {
            return '';
        }
        $root = $doc->getElementsByTagName('body')->item(0) ?? $doc->documentElement;
        if ($root === null) {
            return '';
        }
        $md = self::node($root, $base, 0);
        $lines = array_map(static fn(string $l): string => trim((string)preg_replace('/[ \t]+/', ' ', $l)), explode("\n", $md));
        return trim((string)preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    private static function node(\DOMNode $n, string $base, int $depth): string
    {
        if ($n instanceof \DOMText) {
            return (string)preg_replace('/\s+/u', ' ', $n->wholeText);
        }
        if (!$n instanceof \DOMElement || $depth > 200) {
            return '';
        }
        $tag = strtolower($n->tagName);
        if (in_array($tag, self::SKIP, true)) {
            return '';
        }
        if ($tag === 'pre') {
            return "\n\n```\n" . trim($n->textContent, "\n") . "\n```\n\n";
        }
        if ($tag === 'img') {
            $alt = self::line($n->getAttribute('alt'));
            return $alt !== '' ? '[Immagine: ' . $alt . ']' : '';
        }
        if ($tag === 'br') {
            return "\n";
        }
        if ($tag === 'hr') {
            return "\n\n---\n\n";
        }
        $inner = '';
        foreach ($n->childNodes as $child) {
            $inner .= self::node($child, $base, $depth + 1);
        }
        if (preg_match('/^h([1-6])$/', $tag, $m) === 1) {
            $text = self::line($inner);
            return $text === '' ? '' : "\n\n" . str_repeat('#', min(6, (int)$m[1] + 2)) . ' ' . $text . "\n\n";
        }
        if ($tag === 'li') {
            return "\n- " . trim($inner);
        }
        if ($tag === 'tr') {
            return "\n" . rtrim(trim($inner), ' |');
        }
        if ($tag === 'td' || $tag === 'th') {
            return self::line($inner) . ' | ';
        }
        if ($tag === 'a') {
            $text = trim($inner);
            $href = self::absoluteHref($n->getAttribute('href'), $base);
            return $text !== '' && $href !== null && $text !== $href ? '[' . self::linkText($text) . '](' . $href . ')' : $text;
        }
        if (in_array($tag, self::BLOCKS, true)) {
            return "\n\n" . $inner . "\n\n";
        }
        return $inner;
    }

    /** Only web links (absolute https/http, or a path on this site); anything else (javascript:, mailto:, #) is dropped. */
    private static function absoluteHref(string $href, string $base): ?string
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, '//')) {
            return null;
        }
        if (preg_match('#^https?://#i', $href) !== 1) {
            if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $href) === 1) {
                return null;
            }
            $href = $base . '/' . ltrim($href, './');
        }
        $href = str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $href);
        return strlen($href) <= 2000 && filter_var($href, FILTER_VALIDATE_URL) !== false ? $href : null;
    }
}
