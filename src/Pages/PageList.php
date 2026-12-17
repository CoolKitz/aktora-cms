<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

use Aktora\Core\App;
use Aktora\Media\MediaService;
use Aktora\Seo\Seo;

/**
 * Lists of pages under an address prefix, newest first: <!--elenco:blog--> (20), <!--elenco:blog 5-->,
 * <!--elenco:blog tutti--> (up to MAX). A blog is just pages under blog/; the list follows publications,
 * withdrawals and schedules by itself, since every page change clears the page cache.
 */
final class PageList
{
    public const DEFAULT = 20;
    public const MAX = 500;
    public const MARKER = '/<!--\s*elenco\s*:\s*([a-z0-9][a-z0-9\-\/]{0,119})(?:\s+(\d{1,3}|tutti))?\s*-->/i';
    private const MONTHS = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

    public function __construct(private App $app)
    {
    }

    /** The key a marker is looked up by (PageRenderer): "elenco:prefix:limit". */
    public static function key(string $prefix, string $limit): string
    {
        return 'elenco:' . self::prefix($prefix) . ':' . self::limit($limit);
    }

    public static function prefix(string $prefix): string
    {
        return trim(strtolower($prefix), '/');
    }

    public static function limit(string $limit): int
    {
        if (strtolower($limit) === 'tutti') {
            return self::MAX;
        }
        $n = (int)$limit;
        return $n > 0 ? min($n, self::MAX) : self::DEFAULT;
    }

    /** @return list<string> the prefixes listed by the markers in $html */
    public static function prefixesIn(string $html): array
    {
        if (!str_contains($html, '<!--') || preg_match_all(self::MARKER, $html, $m) === 0) {
            return [];
        }
        return array_values(array_unique(array_map([self::class, 'prefix'], $m[1])));
    }

    /**
     * The newest published pages under $prefix/ (the prefix page itself excluded).
     * @return list<array<string,mixed>>
     */
    public function pages(string $prefix, int $limit): array
    {
        $prefix = self::prefix($prefix);
        if (preg_match('#^[a-z0-9][a-z0-9\-/]*$#', $prefix) !== 1) {
            return [];
        }
        // The prefix only ever holds [a-z0-9-/] (marker syntax and slug rules), none of LIKE's wildcards.
        $like = $prefix . '/%';
        return $this->app->db()->fetchAll(
            "SELECT id, slug, title, meta_description, og_image_id, published_at, updated_at FROM {pages}
             WHERE status = 'published' AND no_index = 0 AND (access_hash IS NULL OR access_hash = '') AND slug LIKE ? ORDER BY COALESCE(published_at, updated_at) DESC, id DESC LIMIT " . max(1, min(self::MAX, $limit)),
            [$like]
        );
    }

    /** The HTML a marker becomes: a <ul> of links with date, description and sharing image. */
    public function render(string $prefix, int $limit): string
    {
        $pages = $this->pages($prefix, $limit);
        $class = 'aktora-list aktora-list--' . preg_replace('/[^a-z0-9-]/', '-', self::prefix($prefix));
        if ($pages === []) {
            return '<p class="' . $class . ' aktora-list--empty">' . htmlspecialchars($this->app->text()->t('list.empty'), ENT_QUOTES, 'UTF-8') . '</p>';
        }
        $images = $this->images(array_values(array_filter(array_map(static fn(array $p): int => (int)($p['og_image_id'] ?? 0), $pages))));
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out = '<ul class="' . $class . '">' . "\n";
        foreach ($pages as $p) {
            $url = $this->app->url('/' . (string)$p['slug']);
            $img = $images[(int)($p['og_image_id'] ?? 0)] ?? null;
            $date = (string)($p['published_at'] ?? '') !== '' ? (string)$p['published_at'] : (string)$p['updated_at'];
            $out .= '<li class="aktora-list__item">'
                . '<a class="aktora-list__link" href="' . $e($url) . '">'
                . ($img !== null ? '<img class="aktora-list__image" src="' . $e($img['url']) . '" alt="" loading="lazy"' . ($img['width'] > 0 ? ' width="' . $img['width'] . '" height="' . $img['height'] . '"' : '') . '>' : '')
                . '<span class="aktora-list__title">' . $e((string)$p['title']) . '</span></a>'
                . '<time class="aktora-list__date" datetime="' . $e($this->iso($date)) . '">' . $e($this->human($date)) . '</time>'
                . ((string)$p['meta_description'] !== '' ? '<p class="aktora-list__desc">' . $e((string)$p['meta_description']) . '</p>' : '')
                . "</li>\n";
        }
        return $out . '</ul>';
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{url:string, width:int, height:int}> public images usable in a list
     */
    private function images(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $ids = array_values(array_unique($ids));
        $rows = $this->app->db()->fetchAll('SELECT id, original_name, mime, visibility, width, height FROM {media} WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        $out = [];
        foreach ($rows as $m) {
            if ($m['visibility'] === 'public' && in_array((string)$m['mime'], Seo::SOCIAL_IMAGE_MIMES, true)) {
                $out[(int)$m['id']] = [
                    'url' => $this->app->url('/media/' . (int)$m['id'] . '/' . MediaService::publicFilename((string)$m['original_name'])),
                    'width' => (int)($m['width'] ?? 0),
                    'height' => (int)($m['height'] ?? 0),
                ];
            }
        }
        return $out;
    }

    private function local(string $utc): ?\DateTimeImmutable
    {
        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($this->app->time()->zoneName()));
        } catch (\Exception) {
            return null;
        }
    }

    private function iso(string $utc): string
    {
        return $this->local($utc)?->format('Y-m-d') ?? '';
    }

    private function human(string $utc): string
    {
        $d = $this->local($utc);
        if ($d === null) {
            return '';
        }
        // In the language of the page showing the list.
        $text = $this->app->text();
        $months = explode(',', $text->t('list.months'));
        $month = $months[(int)$d->format('n') - 1] ?? self::MONTHS[(int)$d->format('n') - 1];
        return $text->t('list.date', ['d' => $d->format('j'), 'm' => $month, 'y' => $d->format('Y')]);
    }

    /**
     * RSS 2.0 for a section; its own page gives title and description.
     * @param array<string,mixed> $section
     */
    public function feed(array $section, string $siteUrl, string $siteName): string
    {
        $x = static fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $prefix = self::prefix((string)$section['slug']);
        $abs = static fn(string $slug): string => rtrim($siteUrl, '/') . '/' . $slug;
        $title = (string)$section['title'] . ($siteName !== '' && $siteName !== (string)$section['title'] ? ' – ' . $siteName : '');
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel>' . "\n"
            . '<title>' . $x($title) . "</title>\n"
            . '<link>' . $x($abs($prefix)) . "</link>\n"
            . '<atom:link href="' . $x($abs($prefix . '/feed.xml')) . '" rel="self" type="application/rss+xml"/>' . "\n"
            . '<description>' . $x((string)($section['meta_description'] ?? '') !== '' ? (string)$section['meta_description'] : $title) . "</description>\n"
            . '<language>' . $x((string)($section['lang'] ?? 'it')) . "</language>\n";
        foreach ($this->pages($prefix, 20) as $p) {
            $date = (string)($p['published_at'] ?? '') !== '' ? (string)$p['published_at'] : (string)$p['updated_at'];
            $ts = strtotime($date . ' UTC');
            $out .= '<item><title>' . $x((string)$p['title']) . '</title>'
                . '<link>' . $x($abs((string)$p['slug'])) . '</link>'
                . '<guid isPermaLink="true">' . $x($abs((string)$p['slug'])) . '</guid>'
                . ($ts !== false ? '<pubDate>' . gmdate(DATE_RSS, $ts) . '</pubDate>' : '')
                . ((string)$p['meta_description'] !== '' ? '<description>' . $x((string)$p['meta_description']) . '</description>' : '')
                . "</item>\n";
        }
        return $out . "</channel></rss>\n";
    }
}
