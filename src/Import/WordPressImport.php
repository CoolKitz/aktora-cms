<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Import;

use Aktora\Core\App;
use Aktora\I18n\PanelText;
use Aktora\Media\MediaService;
use Aktora\Pages\PageRepository;
use Aktora\Pages\PageValidator;

/**
 * A WordPress import, in three moments: the export is read into the database (createFromFile), the user picks
 * what to bring over (start), then the work runs in short steps (step) so no request outlives a shared host's
 * time limit: files first, then the pages (with their addresses rewritten), then redirects, then the blog page.
 * Everything arrives as a draft.
 */
final class WordPressImport
{
    public const MAX_FILE_BYTES = 100 * 1024 * 1024;
    public const MAX_CONTENT = 5000;
    public const MAX_MEDIA = 2000;
    public const BLOG_PREFIX = 'blog';
    private const STEP_SECONDS = 20;
    private const CONTENT_STATUSES = ['publish', 'draft', 'pending', 'future', 'private'];
    public const PHASES = ['media' => 'Download dei file', 'pages' => 'Creazione delle pagine', 'code' => 'Frammenti dal vecchio sito', 'redirects' => 'Redirect dai vecchi indirizzi', 'finish' => 'Conclusione'];
    /** Other domains the content takes files from (a CDN…): at most this many are offered. */
    private const MAX_HOSTS = 20;

    /** The name of a phase in the language of the panel (PHASES stays the list of the phases). */
    public static function phaseLabel(string $phase): string
    {
        return match ($phase) {
            'media' => \Aktora\I18n\PanelText::t('Download dei file'),
            'pages' => \Aktora\I18n\PanelText::t('Creazione delle pagine'),
            'code' => \Aktora\I18n\PanelText::t('Frammenti dal vecchio sito'),
            'redirects' => \Aktora\I18n\PanelText::t('Redirect dai vecchi indirizzi'),
            'finish' => \Aktora\I18n\PanelText::t('Conclusione'),
            default => \Aktora\I18n\PanelText::t('In corso'),
        };
    }

    /** @var null|\Closure(string, int): SafeFetcher */
    private ?\Closure $fetcherFactory;
    /** @var array<int, array<string,string>> per import, while a step runs: old file address => new one */
    private array $fileCache = [];
    /** @var array<int, array{paths: array<string,string>, ids: array<int,string>}> per import: old page address => new */
    private array $linkCache = [];

    /** @param null|\Closure(string $host, int $maxBytes): SafeFetcher $fetcherFactory */
    public function __construct(private App $app, ?\Closure $fetcherFactory = null)
    {
        $this->fetcherFactory = $fetcherFactory;
    }

    /** @return \Closure(string $host, int $maxBytes): SafeFetcher */
    public function fetcherFor(): \Closure
    {
        return $this->fetcherFactory ?? static fn(string $host, int $maxBytes): SafeFetcher => new SafeFetcher($host, $maxBytes);
    }

    public function rest(): WpRestImport
    {
        return new WpRestImport($this->app, $this, $this->fetcherFor());
    }

    // ---- 1. reading the export ------------------------------------------------------------------------------

    /**
     * @return array{0: ?int, 1: ?string} the new import, or an error for the user
     */
    public function createFromFile(string $path, string $originalName, ?int $userId): array
    {
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            return [null, PanelText::t('File vuoto o non leggibile.')];
        }
        if ($size > self::MAX_FILE_BYTES) {
            return [null, PanelText::t('File troppo grande (al massimo {n} MB).', ['n' => intdiv(self::MAX_FILE_BYTES, 1048576)])];
        }
        $head = (string)@file_get_contents($path, false, null, 0, 1024);
        if (preg_match('/^\s*(<\?xml|<rss\b|<!--)/', ltrim($head, "\xEF\xBB\xBF")) !== 1) {
            return [null, PanelText::t('Il file non è un XML: serve il file prodotto da WordPress in Strumenti → Esporta.')];
        }
        @set_time_limit(120);
        $db = $this->app->db();
        $now = $db->now();
        $counts = ['content' => 0, 'ignored' => []];
        try {
            $id = $db->transaction(function () use ($db, $path, $originalName, $userId, $now, &$counts): int {
                $id = $db->insert('imports', [
                    'user_id' => $userId, 'original_name' => mb_substr(self::line($originalName), 0, 255), 'site_title' => null,
                    'base_url' => '', 'status' => 'ready', 'phase' => null, 'options' => null, 'report' => null,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $channel = (new WxrReader())->read($path, function (array $item) use ($db, $id, &$counts): void {
                    $type = (string)($item['post_type'] ?? '');
                    $status = (string)($item['status'] ?? '');
                    $wpId = self::wpId($item['post_id'] ?? 0);
                    if (in_array($type, ['page', 'post'], true) && in_array($status, self::CONTENT_STATUSES, true)) {
                        if (++$counts['content'] > self::MAX_CONTENT) {
                            throw new \RuntimeException(PanelText::t('Troppe pagine e articoli (al massimo {n}).', ['n' => self::MAX_CONTENT]));
                        }
                        $content = (string)$item['content'];
                        $date = (string)($item['post_date_gmt'] ?? '');
                        if ($date === '' || str_starts_with($date, '0000')) {
                            $date = (string)($item['post_date'] ?? '');
                        }
                        $meta = (array)$item['meta'];
                        $db->insert('import_items', [
                            'import_id' => $id, 'kind' => $type, 'wp_id' => $wpId, 'parent_wp_id' => self::wpId($item['post_parent'] ?? 0),
                            'wp_status' => $status, 'title' => WpContent::plain((string)$item['title'], 255),
                            'slug' => mb_substr((string)($item['post_name'] ?? ''), 0, 191), 'link' => mb_substr((string)$item['link'], 0, 1000),
                            // A date in the future (a post scheduled on WordPress) is not kept: the page gets the
                            // date it is actually published in Aktora.
                            'date_gmt' => preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date) === 1 && !str_starts_with($date, '0000') && $date <= gmdate('Y-m-d H:i:s') ? $date : null,
                            'content' => strlen($content) > PageValidator::MAX_FIELD ? '' : $content,
                            'meta' => (string)json_encode([
                                'excerpt' => WpContent::plain((string)$item['excerpt'], 500),
                                'desc' => WpContent::plain((string)($meta['_yoast_wpseo_metadesc'] ?? $meta['rank_math_description'] ?? ''), 500),
                                'seo_title' => WpContent::plain((string)($meta['_yoast_wpseo_title'] ?? $meta['rank_math_title'] ?? ''), 255),
                                'thumb' => self::wpId($meta['_thumbnail_id'] ?? 0),
                                'too_big' => strlen($content) > PageValidator::MAX_FIELD,
                            ], JSON_INVALID_UTF8_SUBSTITUTE),
                            // Only what was online is ticked by default: drafts and private posts can be added by hand.
                            'selected' => $status === 'publish' ? 1 : 0, 'done' => 0, 'result_id' => null, 'note' => null,
                        ]);
                    } elseif ($type === 'attachment') {
                        $url = (string)($item['attachment_url'] ?? '');
                        if ($url !== '' && strlen($url) <= 1000) {
                            $db->insert('import_items', [
                                'import_id' => $id, 'kind' => 'media', 'wp_id' => $wpId, 'parent_wp_id' => 0, 'wp_status' => null,
                                'title' => mb_substr(rawurldecode(basename((string)parse_url($url, PHP_URL_PATH))), 0, 255),
                                'slug' => null, 'link' => $url, 'date_gmt' => null, 'content' => null, 'meta' => null,
                                'selected' => 0, 'done' => 0, 'result_id' => null, 'note' => null,
                            ]);
                        }
                    } elseif ($type === 'wp_block' && $status === 'publish') {
                        $db->insert('import_items', [
                            'import_id' => $id, 'kind' => 'block', 'wp_id' => $wpId, 'parent_wp_id' => 0, 'wp_status' => $status,
                            'title' => WpContent::plain((string)$item['title'], 255), 'slug' => null, 'link' => null, 'date_gmt' => null,
                            'content' => mb_substr((string)$item['content'], 0, PageValidator::MAX_FIELD), 'meta' => null,
                            'selected' => 0, 'done' => 1, 'result_id' => null, 'note' => null,
                        ]);
                    } elseif ($type !== '' && !in_array($type, ['page', 'post', 'wp_block', 'revision'], true)) {
                        // Trashed posts, automatic drafts and revisions are left out silently: only other kinds of
                        // content (menus, products…) are worth mentioning.
                        $counts['ignored'][$type] = ($counts['ignored'][$type] ?? 0) + 1;
                    }
                });
                $base = rtrim($channel['base_url'], '/');
                if (strlen($base) > 250 || preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[^\s]*)?$#', $base) !== 1) {
                    throw new \RuntimeException(PanelText::t('Indirizzo del sito d\'origine non valido nel file ({url}).', ['url' => mb_substr($base, 0, 100)]));
                }
                if ($counts['content'] === 0) {
                    throw new \RuntimeException(PanelText::t('Il file non contiene pagine né articoli da importare.'));
                }
                $db->update('imports', [
                    'site_title' => mb_substr(WpContent::plain($channel['title'], 255), 0, 255), 'base_url' => $base,
                    'options' => (string)json_encode(['language' => $channel['language'], 'ignored' => $counts['ignored']]),
                ], ['id' => $id]);
                $this->prepare($id, $base, $channel['language']);
                return $id;
            });
        } catch (\RuntimeException $e) {
            return [null, $e->getMessage()];
        } catch (\Throwable $e) {
            $this->app->logger()->error('WordPress import: reading failed: ' . $e->getMessage());
            return [null, PanelText::t('Il file non è stato letto per un errore imprevisto: i dettagli sono nel registro degli errori del server.')];
        }
        return [$id, null];
    }

    /**
     * After reading: final slugs (pages keep their WordPress hierarchy, posts go under blog/), content turned into
     * plain HTML, and the uploaded files each item needs recorded (attachments, or files found only in the content,
     * also on other domains: those are downloaded only if the user allows each domain). With $until it stops when
     * the time is up and can be called again: it goes on with the items not prepared yet. Returns whether all are
     * prepared (the import is then ready).
     * @internal for this class and WpRestImport
     */
    public function prepare(int $id, string $base, string $language, ?float $until = null): bool
    {
        $db = $this->app->db();
        $host = (string)parse_url($base, PHP_URL_HOST);
        $reusable = [];
        foreach ($db->fetchAll("SELECT wp_id, content FROM {import_items} WHERE import_id = ? AND kind = 'block'", [$id]) as $b) {
            $reusable[(int)$b['wp_id']] = WpContent::toHtml((string)$b['content']) ?? '';
        }
        $media = [];
        foreach ($db->fetchAll("SELECT id, wp_id, link, meta FROM {import_items} WHERE import_id = ? AND kind = 'media'", [$id]) as $m) {
            // Files on other domains were recorded by an earlier round under their normalized address.
            $key = $m['meta'] !== null && isset(json_decode((string)$m['meta'], true)['host']) ? (string)$m['link'] : self::mediaKey((string)$m['link'], $host);
            if ($key !== null) {
                $media[$key] = (int)$m['id'];
            }
        }
        $pages = $db->fetchAll("SELECT id, kind, wp_id, parent_wp_id, slug, title, meta FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post') ORDER BY id", [$id]);
        $byWpId = [];
        $taken = [];
        foreach ($pages as &$p) {
            $meta = (array)json_decode((string)$p['meta'], true);
            $p['prepared'] = !empty($meta['prepared']);
            if ($p['prepared']) {
                // The address it got, and the WordPress slug its children build theirs from.
                $taken[(string)$p['slug']] = true;
                $p['slug'] = (string)($meta['wp_slug'] ?? $p['slug']);
            }
            if ($p['kind'] === 'page') {
                $byWpId[(int)$p['wp_id']] = $p;
            }
        }
        unset($p);
        $job = $this->find($id);
        $options = (array)($job['options'] ?? []);
        $otherHosts = (array)($options['other_hosts'] ?? []);
        $worked = 0;
        foreach ($pages as $p) {
            if ($p['prepared']) {
                continue;
            }
            // At least one item per round, so every round moves on.
            if ($until !== null && $worked > 0 && microtime(true) >= $until) {
                $options['other_hosts'] = $otherHosts;
                $db->update('imports', ['options' => (string)json_encode($options)], ['id' => $id]);
                return false;
            }
            $slug = $p['kind'] === 'post'
                ? self::BLOG_PREFIX . '/' . self::part((string)$p['slug'], (string)$p['title'], (int)$p['wp_id'])
                : self::pagePath($p, $byWpId);
            $original = $slug;
            $slug = $this->freeSlug($slug, $taken, (int)$p['wp_id']);
            $taken[$slug] = true;
            $row = $db->fetch('SELECT content, meta FROM {import_items} WHERE id = ?', [(int)$p['id']]) ?? [];
            $meta = (array)json_decode((string)$row['meta'], true);
            // Read through the API without a password: the page as visitors get it, already HTML.
            $html = !empty($meta['rendered'])
                ? (strlen((string)$row['content']) <= PageValidator::MAX_FIELD ? trim((string)$row['content']) : null)
                : WpContent::toHtml((string)$row['content'], $reusable);
            if ($html === null) {
                // Too big once reusable blocks are put in, or content the parser cannot handle: the page arrives empty.
                $meta['too_big'] = true;
                $html = '';
            }
            $keys = [];
            foreach (WpContent::uploadUrls($html, $host) as $key) {
                $keys[$this->mediaFor($id, $key, $media)] = true;
            }
            foreach (WpContent::otherUploadHosts($html, $host) as $other => $n) {
                if (!isset($otherHosts[$other]) && count($otherHosts) >= self::MAX_HOSTS) {
                    continue;
                }
                $otherHosts[$other] = ($otherHosts[$other] ?? 0) + $n;
                foreach (WpContent::uploadUrls($html, $other, false) as $key) {
                    $keys[$this->mediaFor($id, $key, $media, $other)] = true;
                }
            }
            $meta['files'] = array_slice(array_keys($keys), 0, 500);
            $meta['shortcodes'] = WpContent::shortcodes($html);
            $meta['scripts'] = preg_match('#<(script|iframe)\b#i', $html) === 1;
            $meta['renamed'] = $slug !== $original;
            $meta['prepared'] = true;
            $meta['wp_slug'] = (string)$p['slug'];
            $db->update('import_items', ['slug' => $slug, 'content' => $html, 'meta' => (string)json_encode($meta, JSON_INVALID_UTF8_SUBSTITUTE)], ['id' => (int)$p['id']]);
            $worked++;
        }
        arsort($otherHosts);
        $options['other_hosts'] = $otherHosts;
        $db->update('imports', ['options' => (string)json_encode($options), 'status' => 'ready', 'phase' => null], ['id' => $id]);
        return true;
    }

    /** A WordPress id as stored (INT): anything out of range or not a number becomes 0. */
    private static function wpId(mixed $value): int
    {
        $s = is_scalar($value) ? trim((string)$value) : '';
        return ctype_digit($s) && strlen($s) <= 10 && (int)$s <= 2147483647 ? (int)$s : 0;
    }

    /**
     * An address no other page (existing, or imported in this run) uses: "-2", "-3"… appended, the base shortened
     * so the result stays a valid slug of at most 191 characters.
     * @param array<string,bool> $taken
     */
    private function freeSlug(string $wanted, array $taken, int $wpId): string
    {
        $wanted = PageRepository::isValidSlug($wanted) ? $wanted : 'wp-' . trim($wanted, '-/');
        $free = fn(string $s): bool => PageRepository::isValidSlug($s) && !isset($taken[$s]) && !$this->app->pages()->slugExists($s);
        if (strlen($wanted) <= 191 && $free($wanted)) {
            return $wanted;
        }
        for ($n = 2; $n <= 50; $n++) {
            $suffix = '-' . $n;
            $candidate = rtrim(substr($wanted, 0, 191 - strlen($suffix)), '-/') . $suffix;
            if ($free($candidate)) {
                return $candidate;
            }
        }
        return 'wp-' . $wpId . '-' . bin2hex(random_bytes(4));
    }

    /**
     * The download row for a file the content uses: the attachment it is (a size variant counts as its original),
     * or a new row for a file found only in the content.
     * @param array<string,int> $media normalized address => import_items id (updated with new rows)
     */
    private function mediaFor(int $id, string $key, array &$media, ?string $otherHost = null): int
    {
        foreach (WpContent::originalCandidates($key) as $candidate) {
            if (isset($media[$candidate])) {
                return $media[$candidate];
            }
        }
        if (count($media) >= self::MAX_MEDIA * 2) {
            return 0;
        }
        $rowId = $this->app->db()->insert('import_items', [
            'import_id' => $id, 'kind' => 'media', 'wp_id' => 0, 'parent_wp_id' => 0, 'wp_status' => null,
            'title' => mb_substr(basename((string)parse_url($key, PHP_URL_PATH)), 0, 255), 'slug' => null, 'link' => $key,
            'date_gmt' => null, 'content' => null, 'meta' => $otherHost !== null ? (string)json_encode(['host' => $otherHost]) : null,
            'selected' => 0, 'done' => 0, 'result_id' => null, 'note' => null,
        ]);
        $media[$key] = $rowId;
        return $rowId;
    }

    /** A file address on the old site, normalized like WpContent::uploadUrls (https, no query): null if elsewhere. */
    private static function mediaKey(string $url, string $host): ?string
    {
        $p = parse_url($url);
        $bare = static fn(string $h): string => strtolower((string)preg_replace('/^www\./i', '', $h));
        if (!is_array($p) || !isset($p['host'], $p['path']) || $bare($p['host']) !== $bare($host)) {
            return null;
        }
        return 'https://' . $bare($host) . '/' . ltrim(rawurldecode($p['path']), '/');
    }

    /**
     * @param array<string,mixed> $page
     * @param array<int, array<string,mixed>> $byWpId
     */
    private static function pagePath(array $page, array $byWpId): string
    {
        $parts = [self::part((string)$page['slug'], (string)$page['title'], (int)$page['wp_id'])];
        $seen = [(int)$page['wp_id'] => true];
        $parent = (int)$page['parent_wp_id'];
        // At most five levels, and never round a loop of parents.
        for ($depth = 1; $parent > 0 && isset($byWpId[$parent]) && !isset($seen[$parent]) && $depth < 5; $depth++) {
            $seen[$parent] = true;
            array_unshift($parts, self::part((string)$byWpId[$parent]['slug'], (string)$byWpId[$parent]['title'], $parent));
            $parent = (int)$byWpId[$parent]['parent_wp_id'];
        }
        return implode('/', $parts);
    }

    /** One address segment from a WordPress post_name (percent-encoded for accents), or from the title. */
    private static function part(string $postName, string $title, int $wpId): string
    {
        $s = str_replace('/', '-', PageRepository::normalizeSlug(rawurldecode($postName)));
        if ($s === '') {
            $s = str_replace('/', '-', PageRepository::normalizeSlug(self::ascii($title)));
        }
        return $s !== '' ? mb_substr($s, 0, 80) : 'pagina-' . $wpId;
    }

    private static function ascii(string $text): string
    {
        $t = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) : false;
        return is_string($t) ? $t : $text;
    }

    // ---- 2. choosing ----------------------------------------------------------------------------------------

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->app->db()->fetch('SELECT * FROM {imports} WHERE id = ?', [$id]);
        if ($row === null) {
            return null;
        }
        $row['options'] = (array)json_decode((string)$row['options'], true);
        $row['report'] = (array)json_decode((string)$row['report'], true);
        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 20): array
    {
        return $this->app->db()->fetchAll('SELECT id, original_name, site_title, base_url, status, phase, created_at, updated_at FROM {imports} ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)));
    }

    /** @return list<array<string,mixed>> pages and posts, in file order, with their meta decoded */
    public function contentItems(int $id): array
    {
        $rows = $this->app->db()->fetchAll("SELECT id, kind, wp_id, wp_status, title, slug, link, date_gmt, meta, selected, done, result_id, note FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post') ORDER BY kind, id", [$id]);
        foreach ($rows as &$r) {
            $r['meta'] = (array)json_decode((string)$r['meta'], true);
        }
        return $rows;
    }

    /**
     * What the migration report shows: plugins (from the API, or guessed from the files the pages load), code of
     * snippet plugins and of the pages, Redirection's rules, what the public pages show, and the notes of the reading.
     * @return array{rest: bool, auth: bool, wp_user: ?string, plugins: list<array<string,mixed>>, plugins_from_api: bool,
     *   snippets: list<array<string,mixed>>, rules: list<array<string,mixed>>, analysis: array<string,mixed>, notes: list<string>,
     *   other_hosts: array<string,int>, home_id: ?int}
     */
    public function migration(int $id): array
    {
        $db = $this->app->db();
        $job = $this->find($id) ?? ['options' => []];
        $options = (array)$job['options'];
        $rows = static fn(string $kind): array => array_map(static function (array $r): array {
            $r['meta'] = (array)json_decode((string)$r['meta'], true);
            return $r;
        }, $db->fetchAll('SELECT id, wp_id, wp_status, title, slug, link, content, meta, selected, done, result_id, note FROM {import_items} WHERE import_id = ? AND kind = ? ORDER BY id', [$id, $kind]));
        $analysis = (array)json_decode((string)$db->value("SELECT content FROM {import_items} WHERE import_id = ? AND kind = 'report'", [$id]), true) + MigrationReport::emptyAnalysis();
        $plugins = [];
        foreach ($rows('plugin') as $p) {
            [$what, $aktora, $path] = MigrationReport::plugin((string)$p['slug']);
            $plugins[] = ['name' => (string)$p['title'], 'folder' => (string)$p['slug'], 'status' => (string)$p['wp_status'], 'version' => (string)($p['meta']['version'] ?? ''), 'what' => $what, 'aktora' => $aktora, 'path' => $path];
        }
        $fromApi = $plugins !== [];
        if (!$fromApi) {
            foreach ((array)$analysis['plugins_seen'] as $folder) {
                [$what, $aktora, $path] = MigrationReport::plugin((string)$folder);
                $plugins[] = ['name' => (string)$folder, 'folder' => (string)$folder, 'status' => 'seen', 'version' => '', 'what' => $what, 'aktora' => $aktora, 'path' => $path];
            }
        }
        // Active plugins first, then the ones with something to do in Aktora.
        usort($plugins, static fn(array $a, array $b): int => [$a['status'] === 'inactive', $a['name']] <=> [$b['status'] === 'inactive', $b['name']]);
        $home = $db->value('SELECT id FROM {pages} WHERE slug = ?', [$this->app->settings()->get('home_slug', 'home')]);
        return [
            'rest' => ($options['source'] ?? '') === 'rest', 'auth' => (bool)($options['auth'] ?? false), 'wp_user' => is_string($options['wp_user'] ?? null) ? $options['wp_user'] : null,
            'plugins' => $plugins, 'plugins_from_api' => $fromApi, 'snippets' => $rows('snippet'), 'rules' => $rows('redirect'), 'analysis' => $analysis,
            'notes' => array_values(array_map('strval', (array)($options['notes'] ?? []))), 'other_hosts' => (array)($options['other_hosts'] ?? []),
            'home_id' => $home !== null && $home !== false ? (int)$home : null,
        ];
    }

    /** @return array{media: int, media_done: int, media_failed: int, content: int, content_done: int} */
    public function progress(int $id): array
    {
        $db = $this->app->db();
        $count = static fn(string $where) => (int)$db->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND selected = 1 AND $where", [$id]);
        return [
            'media' => $count("kind = 'media'"),
            'media_done' => $count("kind = 'media' AND done = 1"),
            'media_failed' => $count("kind = 'media' AND done = 1 AND result_id IS NULL"),
            'content' => $count("kind IN ('page', 'post')"),
            'content_done' => $count("kind IN ('page', 'post') AND done = 1"),
        ];
    }

    /**
     * @param list<int> $selected the pages and posts to bring over
     * @param array{download: bool, redirects: bool, blog_page: bool, hosts?: list<string>, snippets?: list<int>, rules?: list<int>} $choices
     *        hosts: other domains files may come from; snippets: code to turn into fragments; rules: Redirection rules
     */
    public function start(int $id, array $selected, array $choices, ?int $userId): bool
    {
        $job = $this->find($id);
        if ($job === null || $job['status'] !== 'ready') {
            return false;
        }
        $db = $this->app->db();
        $db->transaction(function () use ($db, $id, $selected, $choices, $job, $userId): void {
            $db->run("UPDATE {import_items} SET selected = 0 WHERE import_id = ? AND kind IN ('page', 'post', 'media', 'snippet', 'redirect')", [$id]);
            $ids = static fn(array $list): array => array_values(array_unique(array_filter(array_map('intval', $list), static fn(int $v): bool => $v > 0)));
            $pick = static function (string $kinds, array $chosen) use ($db, $id): void {
                foreach (array_chunk($chosen, 500) as $chunk) {
                    $db->run("UPDATE {import_items} SET selected = 1 WHERE import_id = ? AND kind IN ($kinds) AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')', array_merge([$id], $chunk));
                }
            };
            $pick("'page', 'post'", $ids($selected));
            // Only code that can work in a fragment (JS, CSS, HTML read whole), and only importable rules.
            foreach ($ids($choices['snippets'] ?? []) as $sid) {
                $row = $db->fetch("SELECT meta FROM {import_items} WHERE import_id = ? AND kind = 'snippet' AND id = ?", [$id, $sid]);
                if ($row !== null && (json_decode((string)$row['meta'], true)['importable'] ?? false) === true) {
                    $db->update('import_items', ['selected' => 1], ['id' => $sid]);
                }
            }
            foreach ($ids($choices['rules'] ?? []) as $rid) {
                $row = $db->fetch("SELECT meta FROM {import_items} WHERE import_id = ? AND kind = 'redirect' AND id = ?", [$id, $rid]);
                $meta = $row !== null ? (array)json_decode((string)$row['meta'], true) : [];
                if ($row !== null && array_key_exists('reason', $meta) && $meta['reason'] === null) {
                    $db->update('import_items', ['selected' => 1], ['id' => $rid]);
                }
            }
            $mediaCount = 0;
            if ($choices['download']) {
                // Only the files the chosen pages use: their content and their featured image.
                $needed = [];
                $thumbs = [];
                foreach ($db->fetchAll("SELECT meta FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post') AND selected = 1", [$id]) as $r) {
                    $meta = (array)json_decode((string)$r['meta'], true);
                    foreach ((array)($meta['files'] ?? []) as $f) {
                        $needed[(int)$f] = true;
                    }
                    if ((int)($meta['thumb'] ?? 0) > 0) {
                        $thumbs[(int)$meta['thumb']] = true;
                    }
                }
                unset($needed[0]);
                foreach (array_chunk(array_keys($needed), 500) as $chunk) {
                    $db->run("UPDATE {import_items} SET selected = 1 WHERE import_id = ? AND kind = 'media' AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')', array_merge([$id], $chunk));
                }
                foreach (array_chunk(array_keys($thumbs), 500) as $chunk) {
                    $db->run("UPDATE {import_items} SET selected = 1 WHERE import_id = ? AND kind = 'media' AND wp_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')', array_merge([$id], $chunk));
                }
                // Files on another domain only from the domains the user allowed.
                $hosts = array_values(array_intersect(array_map('strval', $choices['hosts'] ?? []), array_keys((array)($job['options']['other_hosts'] ?? []))));
                foreach ($db->fetchAll("SELECT id, meta FROM {import_items} WHERE import_id = ? AND kind = 'media' AND selected = 1 AND meta IS NOT NULL", [$id]) as $m) {
                    $host = (string)(json_decode((string)$m['meta'], true)['host'] ?? '');
                    if ($host !== '' && !in_array($host, $hosts, true)) {
                        $db->update('import_items', ['selected' => 0], ['id' => (int)$m['id']]);
                    }
                }
                $mediaCount = (int)$db->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = 'media' AND selected = 1", [$id]);
                if ($mediaCount > self::MAX_MEDIA) {
                    $over = $db->fetchAll("SELECT id FROM {import_items} WHERE import_id = ? AND kind = 'media' AND selected = 1 ORDER BY id DESC LIMIT " . ($mediaCount - self::MAX_MEDIA), [$id]);
                    foreach ($over as $o) {
                        $db->update('import_items', ['selected' => 0, 'note' => PanelText::t('oltre il limite di {n} file', ['n' => self::MAX_MEDIA])], ['id' => (int)$o['id']]);
                    }
                }
            }
            $options = ['download' => $choices['download'], 'redirects' => $choices['redirects'], 'blog_page' => $choices['blog_page'], 'user_id' => $userId,
                'redirect_cursor' => 0, 'hosts' => $hosts ?? []] + $job['options'];
            $db->update('imports', [
                'status' => 'running', 'phase' => $choices['download'] && $mediaCount > 0 ? 'media' : 'pages',
                'options' => (string)json_encode($options), 'report' => (string)json_encode(self::emptyReport()), 'updated_at' => $db->now(),
            ], ['id' => $id]);
        });
        return true;
    }

    /** @return array<string,mixed> */
    private static function emptyReport(): array
    {
        return [
            'pages' => 0, 'posts' => 0, 'media' => 0, 'media_failed' => 0, 'bytes_original' => 0, 'bytes_stored' => 0,
            'redirects' => 0, 'redirects_failed' => 0, 'blog_page' => null, 'snippets' => 0, 'rules' => 0, 'rules_failed' => 0, 'errors' => [],
        ];
    }

    /** Also while running: a step still in progress finds the import gone and stops. */
    public function delete(int $id): void
    {
        $db = $this->app->db();
        $db->run('DELETE FROM {import_items} WHERE import_id = ?', [$id]);
        $db->run('DELETE FROM {imports} WHERE id = ?', [$id]);
        @unlink($this->app->storageDir() . '/cache/import-' . $id . '.lock');
    }

    /** Finished or abandoned imports older than $days lose their item copies (the report stays). */
    public function prune(int $days = 30): int
    {
        $db = $this->app->db();
        $old = array_map('intval', array_column($db->fetchAll('SELECT id FROM {imports} WHERE updated_at < ?', [gmdate('Y-m-d H:i:s', time() - $days * 86400)]), 'id'));
        $n = 0;
        foreach ($old as $id) {
            $n += $db->run('DELETE FROM {import_items} WHERE import_id = ?', [$id])->rowCount();
        }
        return $n;
    }

    // ---- 3. running -----------------------------------------------------------------------------------------

    /**
     * Works for a few seconds, then reports. One step at a time per import (a second concurrent call returns
     * at once with busy = true). An import read from the site's API first reads (status reading), with the
     * application password when one was given.
     * @return array{status: string, phase: ?string, busy: bool, progress: array<string,int>, detail: string}
     */
    public function step(int $id, ?string $auth = null): array
    {
        $dir = $this->app->storageDir() . '/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $lock = @fopen($dir . '/import-' . $id . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            $job = $this->find($id);
            return ['status' => (string)($job['status'] ?? 'missing'), 'phase' => $job['phase'] ?? null, 'busy' => true, 'progress' => $this->progress($id), 'detail' => $this->detail($id, $job)];
        }
        try {
            @set_time_limit(self::STEP_SECONDS + 60);
            $until = microtime(true) + (float)self::STEP_SECONDS;
            $job = $this->find($id);
            while ($job !== null && $job['status'] === 'reading' && microtime(true) < $until) {
                $this->readStep($id, $job, $auth, $until);
                $job = $this->find($id);
            }
            while ($job !== null && $job['status'] === 'running' && microtime(true) < $until) {
                $report = $job['report'] + self::emptyReport();
                $options = $job['options'];
                $phase = (string)$job['phase'];
                try {
                    $next = match ($phase) {
                        'media' => $this->stepMedia($id, $job, $report, $until),
                        'pages' => $this->stepPage($id, $job, $report),
                        'code' => $this->stepCode($id, $job, $report),
                        'redirects' => $this->stepRedirect($id, $job, $report, $options),
                        default => $this->finish($id, $job, $report),
                    };
                } catch (\Throwable $e) {
                    // One element that fails must not hold the whole import: it is set aside with a note.
                    $this->app->logger()->error('WordPress import ' . $id . ', ' . $phase . ': ' . $e->getMessage());
                    $next = $this->skipFailing($id, $phase, $report);
                }
                $this->app->db()->update('imports', [
                    'phase' => $next, 'status' => $next === null ? 'done' : 'running',
                    'report' => (string)json_encode($report, JSON_INVALID_UTF8_SUBSTITUTE), 'options' => (string)json_encode($options),
                    'updated_at' => $this->app->db()->now(),
                ], ['id' => $id]);
                $job = $this->find($id);
            }
            return ['status' => (string)($job['status'] ?? 'missing'), 'phase' => $job['phase'] ?? null, 'busy' => false, 'progress' => $this->progress($id), 'detail' => $this->detail($id, $job)];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * One request of the reading. A network hiccup is tried again (three times); anything else stops the import
     * with the reason, kept for the page.
     * @param array<string,mixed> $job
     */
    private function readStep(int $id, array $job, ?string $auth, float $until): void
    {
        $db = $this->app->db();
        $options = $job['options'];
        try {
            $next = $this->rest()->step($id, $job, $options, $auth, $until);
            $options['retries'] = 0;
            $db->update('imports', ['phase' => $next, 'status' => $next === null ? 'ready' : 'reading', 'options' => (string)json_encode($options), 'updated_at' => $db->now()], ['id' => $id]);
            return;
        } catch (\RuntimeException $e) {
            $tries = is_int($options['retries'] ?? null) ? $options['retries'] : 0;
            if ($e->getCode() === WpRestImport::RETRY && $tries < 3) {
                $options['retries'] = $tries + 1;
                $db->update('imports', ['options' => (string)json_encode($options), 'updated_at' => $db->now()], ['id' => $id]);
                return;
            }
            $message = $e->getMessage();
        } catch (\Throwable $e) {
            $this->app->logger()->error('WordPress import ' . $id . ', reading ' . (string)$job['phase'] . ': ' . $e->getMessage());
            $message = PanelText::t('Lettura del sito interrotta da un errore imprevisto: i dettagli sono nel registro degli errori del server.');
        }
        $db->update('imports', ['status' => 'failed', 'phase' => null, 'report' => (string)json_encode(['errors' => [$message]] + self::emptyReport()), 'updated_at' => $db->now()], ['id' => $id]);
    }

    /**
     * The line under the phase on the progress page.
     * @param array<string,mixed>|null $job
     */
    private function detail(int $id, ?array $job): string
    {
        if ($job === null || $job['status'] !== 'reading') {
            return '';
        }
        $db = $this->app->db();
        $n = static fn(string $kind): int => (int)$db->value('SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = ?', [$id, $kind]);
        $v = ['pages' => $n('page'), 'posts' => $n('post'), 'snippets' => $n('snippet'), 'redirects' => $n('redirect')];
        return match (true) {
            $v['snippets'] > 0 && $v['redirects'] > 0 => PanelText::t('Lette finora: {pages} pagine, {posts} articoli, {snippets} blocchi di codice, {redirects} redirect', $v),
            $v['snippets'] > 0 => PanelText::t('Lette finora: {pages} pagine, {posts} articoli, {snippets} blocchi di codice', $v),
            $v['redirects'] > 0 => PanelText::t('Lette finora: {pages} pagine, {posts} articoli, {redirects} redirect', $v),
            default => PanelText::t('Lette finora: {pages} pagine, {posts} articoli', $v),
        };
    }

    /**
     * After an unexpected error: the element being worked on is marked done with a note, so the next step moves
     * on. Returns the phase to continue with.
     * @param array<string,mixed> $report
     */
    private function skipFailing(int $id, string $phase, array &$report): ?string
    {
        $db = $this->app->db();
        if ($phase === 'media' || $phase === 'pages') {
            $kinds = $phase === 'media' ? "kind = 'media'" : "kind IN ('page', 'post')";
            $item = $db->fetch("SELECT id, title FROM {import_items} WHERE import_id = ? AND $kinds AND selected = 1 AND done = 0 ORDER BY " . ($phase === 'media' ? 'id' : 'kind, id') . ' LIMIT 1', [$id]);
            if ($item !== null) {
                $db->update('import_items', ['done' => 1, 'result_id' => null, 'note' => PanelText::t('errore imprevisto (dettagli nel registro del server)')], ['id' => (int)$item['id']]);
                if ($phase === 'media') {
                    $report['media_failed']++;
                } elseif (count($report['errors']) < 50) {
                    $report['errors'][] = PanelText::t('Pagina "{title}" non creata: errore imprevisto (dettagli nel registro del server).', ['title' => mb_substr((string)$item['title'], 0, 100)]);
                }
            }
            return $phase;
        }
        if ($phase === 'code') {
            $item = $db->fetch("SELECT id, title FROM {import_items} WHERE import_id = ? AND kind = 'snippet' AND selected = 1 AND done = 0 ORDER BY id LIMIT 1", [$id]);
            if ($item !== null) {
                $db->update('import_items', ['done' => 1, 'note' => PanelText::t('errore imprevisto (dettagli nel registro del server)')], ['id' => (int)$item['id']]);
            }
            return 'code';
        }
        if ($phase === 'redirects') {
            // The rule being worked on is the one after the cursor: mark it, so the next round moves on.
            $item = $db->fetch("SELECT id FROM {import_items} WHERE import_id = ? AND kind = 'redirect' AND selected = 1 AND done = 0 ORDER BY id LIMIT 1", [$id]);
            if ($item !== null && $this->pageRedirectsDone($id, (array)($this->find($id)['options'] ?? []))) {
                $db->update('import_items', ['done' => 1, 'note' => PanelText::t('errore imprevisto (dettagli nel registro del server)')], ['id' => (int)$item['id']]);
            }
            return 'redirects';
        }
        $report['errors'][] = PanelText::t('Conclusione non completata: errore imprevisto (dettagli nel registro del server).');
        return null;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $report
     */
    private function stepMedia(int $id, array $job, array &$report, float $until): string
    {
        $item = $this->app->db()->fetch("SELECT * FROM {import_items} WHERE import_id = ? AND kind = 'media' AND selected = 1 AND done = 0 ORDER BY id LIMIT 1", [$id]);
        if ($item === null) {
            return 'pages';
        }
        $host = (string)parse_url((string)$job['base_url'], PHP_URL_HOST);
        // A file on another domain: start() kept it only if the user allowed that domain.
        $other = (string)(json_decode((string)$item['meta'], true)['host'] ?? '');
        if ($other !== '' && in_array($other, (array)($job['options']['hosts'] ?? []), true)) {
            $host = $other;
        }
        $url = self::httpsUrl((string)$item['link']);
        $fetcher = ($this->fetcherFor())($host, $this->maxBytes());
        [$bytes, $error] = $fetcher->fetch($url, $until);
        $mediaId = null;
        if ($bytes !== null) {
            $name = (string)$item['title'] !== '' ? (string)$item['title'] : 'file';
            $stored = $this->app->media()->storeBytes($bytes, $name, isset($job['options']['user_id']) ? (int)$job['options']['user_id'] : null);
            if (isset($stored['id'])) {
                $mediaId = $stored['id'];
                $m = $this->app->mediaRepo()->find($mediaId);
                $report['media']++;
                $report['bytes_original'] += strlen($bytes);
                $report['bytes_stored'] += (int)($m['size'] ?? 0);
            } else {
                $error = $stored['error'];
            }
        }
        if ($mediaId === null) {
            $report['media_failed']++;
        }
        $this->app->db()->update('import_items', ['done' => 1, 'result_id' => $mediaId, 'note' => $error !== null ? mb_substr($error, 0, 255) : null], ['id' => (int)$item['id']]);
        return 'media';
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $report
     */
    private function stepPage(int $id, array $job, array &$report): string
    {
        $db = $this->app->db();
        $item = $db->fetch("SELECT * FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post') AND selected = 1 AND done = 0 ORDER BY kind, id LIMIT 1", [$id]);
        if ($item === null) {
            return 'code';
        }
        $meta = (array)json_decode((string)$item['meta'], true);
        $host = (string)parse_url((string)$job['base_url'], PHP_URL_HOST);
        $html = (string)$item['content'];
        $files = [];
        $resolved = $this->fileCache[$id] ??= $this->downloadedFiles($id);
        $urls = WpContent::uploadUrls($html, $host);
        foreach ((array)($job['options']['hosts'] ?? []) as $other) {
            $urls += WpContent::uploadUrls($html, (string)$other, false);
        }
        foreach ($urls as $raw => $key) {
            foreach (WpContent::originalCandidates($key) as $candidate) {
                if (isset($resolved[$candidate])) {
                    $files[$raw] = $resolved[$candidate];
                    break;
                }
            }
        }
        $links = $this->linkCache[$id] ??= $this->linkMap($id, (string)$job['base_url']);
        $html = WpContent::rewrite($html, $files, function (string $href) use ($links, $host): ?string {
            return self::newLink($href, $host, $links);
        });
        if ($html === null || strlen($html) > PageValidator::MAX_FIELD) {
            $html = '';
            $report['errors'][] = PanelText::t('Pagina "{title}": contenuto troppo grande o non leggibile, creata vuota.', ['title' => mb_substr((string)$item['title'], 0, 100)]);
        }
        // Someone may have created a page at this address since the summary.
        $slug = $this->freeSlug((string)$item['slug'], [], (int)$item['wp_id']);
        $lang = (string)($job['options']['language'] ?? 'it');
        $lang = PageRepository::isValidLang($lang) ? $lang : (PageRepository::isValidLang(substr($lang, 0, 2)) ? substr($lang, 0, 2) : 'it');
        $thumb = (int)($meta['thumb'] ?? 0);
        $ogImage = $thumb > 0 ? $db->value("SELECT result_id FROM {import_items} WHERE import_id = ? AND kind = 'media' AND wp_id = ? AND result_id IS NOT NULL", [$id, $thumb]) : null;
        $ogImage = $ogImage !== null && $ogImage !== false && \Aktora\Seo\Seo::isShareableImage($this->app, (int)$ogImage) ? (int)$ogImage : null;
        $seoTitle = (string)($meta['seo_title'] ?? '');
        $desc = (string)($meta['desc'] ?? '') !== '' ? (string)$meta['desc'] : (string)($meta['excerpt'] ?? '');
        $isPost = $item['kind'] === 'post';
        $pageId = $this->app->pages()->create([
            'title' => (string)$item['title'] !== '' ? (string)$item['title'] : PanelText::t('Senza titolo'),
            'slug' => $slug, 'status' => 'draft', 'lang' => $lang, 'translation_group' => null,
            'head' => '', 'html' => $html, 'css' => '', 'js' => '',
            // Yoast/Rank Math titles with %%variables%% only make sense inside WordPress.
            'meta_title' => str_contains($seoTitle, '%%') ? '' : $seoTitle,
            'meta_description' => mb_substr($desc, 0, 300),
            'og_title' => '', 'og_description' => '', 'og_image_id' => $ogImage, 'og_type' => $isPost ? 'article' : 'website', 'jsonld' => null,
            'no_index' => 0,
            // The original publication date: kept when the page is published (PageRepository only fills it when empty).
            'published_at' => $item['date_gmt'] !== null ? (string)$item['date_gmt'] : null,
        ], isset($job['options']['user_id']) ? (int)$job['options']['user_id'] : null);
        $db->update('import_items', ['done' => 1, 'result_id' => $pageId, 'slug' => $slug], ['id' => (int)$item['id']]);
        if ($slug !== (string)$item['slug']) {
            unset($this->linkCache[$id]); // another page took the address meanwhile: links to this one must follow
        }
        $report[$isPost ? 'posts' : 'pages']++;
        return 'pages';
    }

    /** @return array<string,string> normalized old file address => new media address */
    private function downloadedFiles(int $id): array
    {
        $out = [];
        $host = '';
        foreach ($this->app->db()->fetchAll("SELECT i.link, m.id, m.original_name FROM {import_items} i JOIN {media} m ON m.id = i.result_id WHERE i.import_id = ? AND i.kind = 'media'", [$id]) as $r) {
            $p = parse_url((string)$r['link']);
            if (!is_array($p) || !isset($p['host'], $p['path'])) {
                continue;
            }
            $host = strtolower((string)preg_replace('/^www\./i', '', $p['host']));
            $out['https://' . $host . '/' . ltrim(rawurldecode($p['path']), '/')] = $this->app->url('/media/' . (int)$r['id'] . '/' . MediaService::publicFilename((string)$r['original_name']));
        }
        return $out;
    }

    /**
     * Old addresses of the imported pages => their new path: by permalink path, and by WordPress id (?p=, ?page_id=).
     * @return array{paths: array<string,string>, ids: array<int,string>}
     */
    private function linkMap(int $id, string $base): array
    {
        $paths = [];
        $ids = [];
        $basePath = rtrim((string)parse_url($base, PHP_URL_PATH), '/');
        foreach ($this->app->db()->fetchAll("SELECT wp_id, slug, link FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post') AND selected = 1", [$id]) as $r) {
            $new = $this->app->url('/' . (string)$r['slug']);
            $ids[(int)$r['wp_id']] = $new;
            $path = self::linkPath((string)$r['link'], $basePath);
            if ($path !== null) {
                $paths[$path] = $new;
            }
        }
        return ['paths' => $paths, 'ids' => $ids];
    }

    /** A permalink's path relative to the WordPress site, lowercase, without trailing slash ("" for the home). */
    private static function linkPath(string $url, string $basePath): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path)) {
            return null;
        }
        $path = rawurldecode($path);
        if ($basePath !== '' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }
        return mb_strtolower(trim($path, '/'));
    }

    /** @param array{paths: array<string,string>, ids: array<int,string>} $links */
    private static function newLink(string $href, string $host, array $links): ?string
    {
        $p = parse_url($href);
        if (!is_array($p) || $href === '' || str_starts_with($href, '#')) {
            return null;
        }
        if (isset($p['host'])) {
            $bare = static fn(string $h): string => strtolower((string)preg_replace('/^www\./i', '', $h));
            if ($bare($p['host']) !== $bare($host)) {
                return null;
            }
        } elseif (isset($p['scheme']) || !str_starts_with($href, '/')) {
            return null;
        }
        parse_str($p['query'] ?? '', $q);
        foreach (['p', 'page_id'] as $param) {
            if (isset($q[$param]) && is_string($q[$param]) && ctype_digit($q[$param]) && isset($links['ids'][(int)$q[$param]])) {
                return $links['ids'][(int)$q[$param]] . (isset($p['fragment']) ? '#' . $p['fragment'] : '');
            }
        }
        $path = mb_strtolower(trim(rawurldecode($p['path'] ?? ''), '/'));
        if ($path !== '' && isset($links['paths'][$path])) {
            return $links['paths'][$path] . (isset($p['fragment']) ? '#' . $p['fragment'] : '');
        }
        return null;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $report
     * @param array<string,mixed> $options
     */
    private function stepRedirect(int $id, array $job, array &$report, array &$options): string
    {
        $db = $this->app->db();
        $item = ($options['redirects'] ?? false) ? $db->fetch("SELECT * FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post') AND done = 1 AND result_id IS NOT NULL AND id > ? ORDER BY id LIMIT 1", [$id, (int)($options['redirect_cursor'] ?? 0)]) : null;
        if ($item === null) {
            $options['redirect_cursor'] = PHP_INT_MAX;
            return $this->stepRule($id, $job, $report, $options);
        }
        $options['redirect_cursor'] = (int)$item['id'];
        $basePath = rtrim((string)parse_url((string)$job['base_url'], PHP_URL_PATH), '/');
        $sources = [];
        $old = self::linkPath((string)$item['link'], $basePath);
        if ($old !== null && $old !== '' && $old !== (string)$item['slug']) {
            $sources[] = '/' . $old;
        }
        $sources[] = '/?' . ($item['kind'] === 'post' ? 'p' : 'page_id') . '=' . (int)$item['wp_id'];
        $userId = isset($options['user_id']) ? (int)$options['user_id'] : null;
        foreach ($sources as $source) {
            [$rid, $errors] = $this->app->redirects()->save([
                'source' => $source, 'match_type' => 'exact', 'target_type' => 'page', 'target_page_id' => (string)(int)$item['result_id'], 'code' => '301',
                'note' => 'WordPress: ' . mb_substr((string)$item['title'], 0, 200),
            ], null, $userId, 'import');
            if ($rid !== null) {
                $report['redirects']++;
            } else {
                $report['redirects_failed']++;
                if (count($report['errors']) < 50) {
                    $report['errors'][] = PanelText::t('Redirect da {source}: {errors}', ['source' => $source, 'errors' => implode(' ', $errors)]);
                }
            }
        }
        return 'redirects';
    }

    /** @param array<string,mixed> $options */
    private function pageRedirectsDone(int $id, array $options): bool
    {
        return (int)($options['redirect_cursor'] ?? 0) === PHP_INT_MAX || !($options['redirects'] ?? false);
    }

    /**
     * One redirect of the Redirection plugin, as the user ticked it: a link to an imported page follows the page
     * to its new address, other paths stay paths, other sites must be https.
     * @param array<string,mixed> $job
     * @param array<string,mixed> $report
     * @param array<string,mixed> $options
     */
    private function stepRule(int $id, array $job, array &$report, array &$options): string
    {
        $db = $this->app->db();
        $item = $db->fetch("SELECT * FROM {import_items} WHERE import_id = ? AND kind = 'redirect' AND selected = 1 AND done = 0 ORDER BY id LIMIT 1", [$id]);
        if ($item === null) {
            return 'finish';
        }
        $meta = (array)json_decode((string)$item['meta'], true);
        $code = (int)($meta['code'] ?? 301);
        // An imported rule never changes what is already here: not the home, not an address other redirects lead to
        // (saving it would send them on to wherever the old site said, even another site).
        [$normalized] = \Aktora\Redirects\Redirects::normalizeSource((string)$item['link'], 'exact');
        $refusal = match (true) {
            $normalized === null => null,
            explode('?', $normalized, 2)[0] === '/' => PanelText::t('la home non si reindirizza da un\'importazione'),
            (int)$db->value("SELECT COUNT(*) FROM {redirects} WHERE target_type = 'path' AND (target = ? OR target = ?)", [$normalized, rtrim($normalized, '/') . '/']) > 0
                => PanelText::t('altri redirect già presenti portano a questo indirizzo: importarlo li cambierebbe'),
            default => null,
        };
        if ($refusal !== null) {
            $report['rules_failed']++;
            $db->update('import_items', ['done' => 1, 'result_id' => null, 'note' => $refusal], ['id' => (int)$item['id']]);
            return 'redirects';
        }
        $in = ['source' => (string)$item['link'], 'match_type' => 'exact', 'code' => (string)($code === 410 ? 410 : (in_array($code, [302, 303, 307], true) ? 302 : 301)),
            'note' => 'WordPress (Redirection)' . ((string)$item['title'] !== '' ? ': ' . mb_substr((string)$item['title'], 0, 180) : '')];
        if ($code !== 410) {
            $host = (string)parse_url((string)$job['base_url'], PHP_URL_HOST);
            $target = (string)$item['content'];
            $links = $this->linkCache[$id] ??= $this->linkMap($id, (string)$job['base_url']);
            $new = self::newLink($target, $host, $links);
            $p = parse_url($target);
            $bare = static fn(string $h): string => strtolower((string)preg_replace('/^www\./i', '', $h));
            if ($new !== null) {
                $path = (string)parse_url($new, PHP_URL_PATH);
                $in += ['target_type' => 'path', 'target' => $path !== '' ? $path : '/'];
            } elseif (is_array($p) && isset($p['host']) && $bare($p['host']) !== $bare($host)) {
                $in += ['target_type' => 'url', 'target' => (string)preg_replace('#^http://#i', 'https://', $target)];
            } else {
                // A path on the old site (or its full address): the same path here, the page may come later.
                $path = is_array($p) ? ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '') : '/';
                $in += ['target_type' => 'path', 'target' => $path];
            }
        }
        [$rid, $errors] = $this->app->redirects()->save($in, null, isset($options['user_id']) ? (int)$options['user_id'] : null, 'import');
        if ($rid !== null) {
            $report['rules']++;
        } else {
            $report['rules_failed']++;
        }
        $db->update('import_items', ['done' => 1, 'result_id' => $rid, 'note' => $rid === null ? mb_substr(implode(' ', $errors), 0, 255) : null], ['id' => (int)$item['id']]);
        return 'redirects';
    }

    /**
     * Code from the old site the user ticked becomes a fragment: never inserted in any page (placement none) and
     * under a key no page calls yet, so nothing goes online until someone adds it on purpose.
     * @param array<string,mixed> $job
     * @param array<string,mixed> $report
     */
    private function stepCode(int $id, array $job, array &$report): string
    {
        $db = $this->app->db();
        $item = $db->fetch("SELECT * FROM {import_items} WHERE import_id = ? AND kind = 'snippet' AND selected = 1 AND done = 0 ORDER BY id LIMIT 1", [$id]);
        if ($item === null) {
            $rules = (int)$db->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = 'redirect' AND selected = 1", [$id]);
            return ($job['options']['redirects'] ?? false) || $rules > 0 ? 'redirects' : 'finish';
        }
        $meta = (array)json_decode((string)$item['meta'], true);
        $type = (string)($meta['type'] ?? '');
        $code = str_replace("\r\n", "\n", (string)$item['content']);
        $name = mb_substr('WordPress: ' . ((string)$item['title'] !== '' ? (string)$item['title'] : PanelText::t('codice')), 0, 100);
        $key = $this->freeSnippetKey('wp-' . \Aktora\Snippets\SnippetRepository::normalizeKey((string)$item['title']));
        $in = ['name' => $name, 'key' => $key, 'html' => $type === 'html' ? $code : '', 'css' => $type === 'css' ? $code : '', 'js' => $type === 'js' ? $code : '', 'placement' => 'none', 'position' => 'top', 'placement_lang' => ''];
        [$data, $errors] = $this->app->snippetValidator()->validate($in, null);
        $snippetId = null;
        if ($errors === [] && in_array($type, ['html', 'css', 'js'], true)) {
            $snippetId = $this->app->snippets()->create($data, isset($job['options']['user_id']) ? (int)$job['options']['user_id'] : null);
            $report['snippets']++;
        } elseif (count($report['errors']) < 50) {
            $report['errors'][] = PanelText::t('Frammento "{name}" non creato: {errors}', ['name' => mb_substr($name, 0, 100), 'errors' => implode(' ', $errors ?: [PanelText::t('tipo di codice non importabile.')])]);
        }
        $db->update('import_items', ['done' => 1, 'result_id' => $snippetId, 'slug' => $snippetId !== null ? $key : $item['slug']], ['id' => (int)$item['id']]);
        return 'code';
    }

    /** A fragment key that no fragment has and no page (online or not) calls: creating it changes no page. */
    private function freeSnippetKey(string $wanted): string
    {
        $wanted = substr(rtrim($wanted, '-'), 0, 50);
        $wanted = \Aktora\Snippets\SnippetRepository::isValidKey($wanted) && $wanted !== 'wp' ? $wanted : 'wp-codice';
        $snippets = $this->app->snippets();
        // Read the markers the way the renderer does (spaces allowed: <!-- snippet: key -->), in every page, every
        // revision and proposal, every fragment: the text is only a quick filter, the regular expression decides.
        $called = function (string $key) use ($snippets): bool {
            if ($snippets->referencingPublishedPages($key) !== []) {
                return true;
            }
            $marker = '/<!--\s*snippet\s*:\s*' . preg_quote($key, '/') . '\s*-->/i';
            $like = '%' . $key . '%';
            $rows = array_merge(
                $this->app->db()->fetchAll('SELECT html, head FROM {pages} WHERE html LIKE ? OR head LIKE ?', [$like, $like]),
                $this->app->db()->fetchAll('SELECT html, head FROM {page_revisions} WHERE html LIKE ? OR head LIKE ?', [$like, $like]),
                $this->app->db()->fetchAll('SELECT html, NULL AS head FROM {snippets} WHERE html LIKE ?', [$like]),
            );
            foreach ($rows as $r) {
                if (preg_match($marker, (string)($r['html'] ?? '') . "\n" . (string)($r['head'] ?? '')) === 1) {
                    return true;
                }
            }
            return false;
        };
        for ($n = 1; $n <= 50; $n++) {
            $key = $n === 1 ? $wanted : $wanted . '-' . $n;
            if (!$snippets->keyExists($key) && !$called($key)) {
                return $key;
            }
        }
        return 'wp-' . bin2hex(random_bytes(5));
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $report
     */
    private function finish(int $id, array $job, array &$report): null
    {
        $posts = (int)$this->app->db()->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = 'post' AND result_id IS NOT NULL", [$id]);
        if (($job['options']['blog_page'] ?? false) && $posts > 0 && $report['blog_page'] === null) {
            if ($this->app->pages()->slugExists(self::BLOG_PREFIX)) {
                $report['errors'][] = PanelText::t('Pagina blog non creata: esiste già una pagina con slug "{slug}". Aggiungi il tag <!--elenco:{slug}--> dove vuoi l\'elenco degli articoli.', ['slug' => self::BLOG_PREFIX]);
                $report['blog_page'] = 0;
            } else {
                $lang = (string)($job['options']['language'] ?? 'it');
                $report['blog_page'] = $this->app->pages()->create([
                    'title' => 'Blog', 'slug' => self::BLOG_PREFIX, 'status' => 'draft',
                    'lang' => PageRepository::isValidLang($lang) ? $lang : 'it', 'translation_group' => null, 'head' => '', 'js' => '',
                    'html' => "<main class=\"blog\">\n  <h1>Blog</h1>\n  <!--elenco:" . self::BLOG_PREFIX . " 20-->\n</main>",
                    'css' => self::BLOG_CSS, 'meta_title' => '', 'meta_description' => '', 'og_title' => '', 'og_description' => '',
                    'og_image_id' => null, 'og_type' => 'website', 'jsonld' => null, 'no_index' => 0,
                ], isset($job['options']['user_id']) ? (int)$job['options']['user_id'] : null);
            }
        }
        $this->app->pageCache()->clear();
        $this->app->audit()->record(isset($job['options']['user_id']) ? (int)$job['options']['user_id'] : null, 'import.wordpress', 'import', (string)$id, 'system', 'aktora', [
            'pages' => $report['pages'], 'posts' => $report['posts'], 'media' => $report['media'], 'redirects' => $report['redirects'],
        ]);
        return null;
    }

    public const BLOG_CSS = <<<'CSS'
.blog{max-width:860px;margin:0 auto;padding:2rem 1rem}
.aktora-list{list-style:none;margin:0;padding:0;display:grid;gap:2rem}
.aktora-list__item{display:grid;gap:.4rem}
.aktora-list__image{display:block;width:100%;height:auto;aspect-ratio:1.91/1;object-fit:cover;border-radius:8px}
.aktora-list__title{font-size:1.35rem;font-weight:700}
.aktora-list__link{color:inherit;text-decoration:none}
.aktora-list__link:hover .aktora-list__title{text-decoration:underline}
.aktora-list__date{color:#666;font-size:.9rem}
.aktora-list__desc{margin:0}
CSS;

    private function maxBytes(): int
    {
        return (int)($this->app->config()['media']['max_upload_bytes'] ?? 20 * 1024 * 1024);
    }

    private static function httpsUrl(string $url): string
    {
        return (string)preg_replace('#^http://#i', 'https://', $url);
    }

    private static function line(string $text): string
    {
        return trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
    }
}
