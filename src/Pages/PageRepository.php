<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

use Aktora\Core\Database;

final class PageRepository
{
    private ?\Closure $snippetPrint = null;

    /** First parts of an address that belong to Aktora (also on the panel's own address: PanelAddress). */
    public const RESERVED_SLUGS = ['admin', 'media', 'install', 'assets', 'index.php', 'mcp', 'aktora', 'oauth', 'plugins', 'wp-ajax', 'cerca'];
    public const MAX_PENDING = 20;
    public const SHARING_FIELDS = ['og_title', 'og_description', 'og_image_id', 'og_type', 'jsonld'];
    /** Content/visibility, revisioned and proposable like the sharing fields (unlike the cache exclusion). */
    public const INDEX_FIELDS = ['no_index'];
    /** Columns a page update may write. */
    private const COLUMNS = [
        'title', 'slug', 'status', 'lang', 'translation_group', 'head', 'html', 'css', 'js', 'meta_title', 'meta_description',
        'og_title', 'og_description', 'og_image_id', 'og_type', 'jsonld', 'no_index', 'published_at', 'updated_at',
    ];

    /** @var null|\Closure(string, string): void */
    private ?\Closure $onSlugChange = null;

    /** Fields a proposal for a published page can change: the rest (slug, language) would move a live URL. */
    public const PROPOSABLE = ['title', 'head', 'html', 'css', 'js', 'meta_title', 'meta_description', 'og_title', 'og_description', 'og_image_id', 'og_type', 'jsonld', 'no_index'];

    public function __construct(private Database $db)
    {
    }

    /** @param \Closure(string $old, string $new): void $listener called after a page's address changed */
    public function onSlugChange(\Closure $listener): void
    {
        $this->onSlugChange = $listener;
    }

    private function slugChanged(?string $old, mixed $new): void
    {
        if ($this->onSlugChange !== null && $old !== null && is_string($new) && $new !== '' && $new !== $old) {
            ($this->onSlugChange)($old, $new);
        }
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM {pages} WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findBySlug(string $slug): ?array
    {
        return $this->db->fetch('SELECT * FROM {pages} WHERE slug = ?', [$slug]);
    }

    /** @return array<string,mixed>|null */
    public function findPublishedBySlug(string $slug): ?array
    {
        return $this->db->fetch("SELECT * FROM {pages} WHERE slug = ? AND status = 'published'", [$slug]);
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->db->fetchAll(
            'SELECT p.id, p.slug, p.title, p.status, p.lang, p.translation_group, p.updated_at, p.published_at, p.publish_at, p.unpublish_at, p.no_cache,
                    (SELECT COUNT(*) FROM {page_revisions} r WHERE r.page_id = p.id AND r.pending = 1) AS pending,
                    (SELECT MIN(r.apply_at) FROM {page_revisions} r WHERE r.page_id = p.id AND r.pending = 1) AS next_apply_at
             FROM {pages} p ORDER BY p.slug ASC'
        );
    }

    /** @return list<array<string,mixed>> published pages, for the sitemap */
    public function published(): array
    {
        return $this->db->fetchAll(
            "SELECT id, slug, lang, translation_group, updated_at, no_sitemap, sitemap_priority, sitemap_changefreq, og_image_id, access_hash
             FROM {pages} WHERE status = 'published' ORDER BY slug ASC"
        );
    }

    /** @return list<array<string,mixed>> published pages with what "Controllo pagine" (Seo\PageCheck) looks at */
    public function publishedForSeoCheck(): array
    {
        return $this->db->fetchAll(
            "SELECT id, slug, title, meta_title, meta_description, html, head, no_index FROM {pages} WHERE status = 'published' ORDER BY slug ASC"
        );
    }

    /**
     * Published pages meant to be found (indexable, in the sitemap), for llms.txt: no HTML (it can be megabytes
     * per page), only its length; llms-full.txt reads it page by page with publishedHtml().
     * @return list<array<string,mixed>>
     */
    public function publishedForLlms(): array
    {
        return $this->db->fetchAll(
            "SELECT slug, lang, title, meta_description, LENGTH(html) AS html_length FROM {pages}
             WHERE status = 'published' AND no_index = 0 AND no_sitemap = 0 AND slug <> '404' AND (access_hash IS NULL OR access_hash = '') ORDER BY slug ASC"
        );
    }

    public function publishedHtml(string $slug): ?string
    {
        $html = $this->db->value("SELECT html FROM {pages} WHERE slug = ? AND status = 'published'", [$slug]);
        return $html === null || $html === false ? null : (string)$html;
    }

    /** @return list<array{slug:string, lang:string}> published members of a translation group */
    public function translations(?string $group): array
    {
        if ($group === null || $group === '') {
            return [];
        }
        return array_map(
            fn($r) => ['slug' => (string)$r['slug'], 'lang' => (string)$r['lang']],
            $this->db->fetchAll("SELECT slug, lang FROM {pages} WHERE translation_group = ? AND status = 'published' ORDER BY lang", [$group])
        );
    }

    /**
     * Page ids posted by a form (e.g. a placement page picker), kept only if those pages exist.
     * @return list<int>
     */
    public function existingIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn($v) => is_string($v) && ctype_digit($v) ? (int)$v : (is_int($v) ? $v : 0), $raw), static fn(int $v) => $v > 0)));
        if ($ids === []) {
            return [];
        }
        $existing = array_map('intval', array_column($this->db->fetchAll('SELECT id FROM {pages} WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids), 'id'));
        return array_values(array_intersect($ids, $existing));
    }

    public static function isValidLang(string $lang): bool
    {
        return preg_match('/^[a-z]{2,3}(-[A-Z]{2}|-[A-Za-z]{4})?$/', $lang) === 1;
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM {pages}');
    }

    public function countPublished(): int
    {
        return (int)$this->db->value("SELECT COUNT(*) FROM {pages} WHERE status = 'published'");
    }

    /** @param array<string,mixed> $data */
    public function create(array $data, ?int $userId, ?string $source = null): int
    {
        $now = $this->db->now();
        $data['author_id'] = $userId;
        $data['created_at'] = $now;
        $data['updated_at'] = $now;
        if (($data['status'] ?? 'draft') === 'published') {
            $data['published_at'] = $now;
        }
        return $this->db->transaction(function (Database $db) use ($data, $userId, $now, $source): int {
            $id = $db->insert('pages', $data);
            $this->saveRevision($id, $data, $userId, $now, $source);
            return $id;
        });
    }

    /** @param array<string,mixed> $data */
    public function update(int $id, array $data, ?int $userId, ?string $source = null): void
    {
        $now = $this->db->now();
        $data['updated_at'] = $now;
        $current = $this->find($id);
        // The first publication date: a page taken offline and published again keeps it, and so does an imported
        // page that arrived with its original date.
        if ($current !== null && ($data['status'] ?? null) === 'published' && $current['status'] !== 'published' && empty($current['published_at'])) {
            $data['published_at'] = $now;
        }
        $this->db->transaction(function (Database $db) use ($id, $data, $userId, $now, $source): void {
            $db->update('pages', $data, ['id' => $id]);
            $this->saveRevision($id, $data, $userId, $now, $source);
            $this->pruneRevisions($id, 50);
        });
        if ($current !== null && array_key_exists('slug', $data)) {
            $this->slugChanged((string)$current['slug'], $data['slug']);
        }
    }

    /** Fields a copy takes from the original ("Duplica pagina"): content, look, SEO, delivery settings. */
    private const COPIED = [
        'lang', 'head', 'html', 'css', 'js', 'meta_title', 'meta_description', 'og_title', 'og_description', 'og_image_id', 'og_type',
        'jsonld', 'no_index', 'no_cache', 'no_site_style', 'no_sitemap', 'sitemap_priority', 'sitemap_changefreq',
    ];

    /**
     * A copy of a page, always a draft, with "(copia)" in the title and a free address ("…-copia", "…-copia-2"):
     * no schedule, no translation link, no automatic snippets or forms tied to it.
     */
    public function duplicate(int $id, ?int $userId, ?string $source = null): ?int
    {
        $page = $this->find($id);
        if ($page === null) {
            return null;
        }
        $data = array_intersect_key($page, array_flip(self::COPIED));
        $data['title'] = mb_substr((string)$page['title'], 0, 240) . ' (copia)';
        $base = substr((string)$page['slug'], 0, 170) . '-copia';
        $slug = $base;
        for ($n = 2; $this->slugExists($slug) && $n < 1000; $n++) {
            $slug = $base . '-' . $n;
        }
        $data['slug'] = $slug;
        $data['status'] = 'draft';
        $data['translation_group'] = null;
        // A copy of a protected page stays protected (same password): publishing it must not open it to all.
        if (is_string($page['access_hash'] ?? null) && $page['access_hash'] !== '') {
            $data['access_hash'] = $page['access_hash'];
            $data['access_version'] = bin2hex(random_bytes(8));
        }
        return $this->create($data, $userId, $source);
    }

    public function delete(int $id): void
    {
        $this->db->transaction(function (Database $db) use ($id): void {
            $db->delete('page_revisions', ['page_id' => $id]);
            $db->delete('snippet_pages', ['page_id' => $id]);
            $db->delete('form_pages', ['page_id' => $id]);
            $db->delete('pages', ['id' => $id]);
        });
    }

    /** @return list<array<string,mixed>> */
    public function revisions(int $pageId, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return $this->db->fetchAll(
            'SELECT r.id, r.title, r.created_at, r.pending, r.source, r.apply_at, r.user_id, u.username FROM {page_revisions} r LEFT JOIN {users} u ON u.id = r.user_id WHERE r.page_id = ? ORDER BY r.id DESC LIMIT ' . $limit,
            [$pageId]
        );
    }

    /** @return array<string,mixed>|null */
    public function revision(int $pageId, int $revisionId): ?array
    {
        return $this->db->fetch('SELECT * FROM {page_revisions} WHERE id = ? AND page_id = ?', [$revisionId, $pageId]);
    }

    /**
     * Stores a proposed change without touching the page: it goes live only when applied.
     * @param array<string,mixed> $fields title/head/html/css/js/meta_title/meta_description
     */
    public function propose(int $pageId, array $fields, ?int $userId, string $source): int
    {
        return $this->saveRevision($pageId, $fields, $userId, $this->db->now(), $source, true);
    }

    public function countPending(int $pageId): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM {page_revisions} WHERE page_id = ? AND pending = 1', [$pageId]);
    }

    /**
     * Applies a revision (pending or historical) to the page, optionally changing its status, and retires the
     * pending proposal: the applied content lives on as the new revision.
     */
    public function applyRevision(int $pageId, int $revisionId, ?int $userId, ?string $status = null): bool
    {
        $rev = $this->revision($pageId, $revisionId);
        if ($rev === null) {
            return false;
        }
        $data = ['title' => $rev['title'], 'head' => $rev['head'], 'html' => $rev['html'], 'css' => $rev['css'], 'js' => $rev['js']];
        foreach (['meta_title', 'meta_description'] as $f) {
            if ($rev[$f] !== null) {
                $data[$f] = $rev[$f];
            }
        }
        // Revisions from before sharing fields existed have no og_type: they leave those fields alone.
        if (($rev['og_type'] ?? null) !== null) {
            foreach (self::SHARING_FIELDS as $f) {
                $data[$f] = $rev[$f];
            }
        }
        // Same idea for no_index: a revision saved before it existed has NULL and leaves the current value alone.
        if (($rev['no_index'] ?? null) !== null) {
            $data['no_index'] = $rev['no_index'];
        }
        if ($status !== null) {
            $data['status'] = $status;
        }
        $this->update($pageId, $data, $userId, $rev['source'] !== null ? (string)$rev['source'] : null);
        if ((int)$rev['pending'] === 1) {
            $this->discardPending($pageId, $revisionId);
        }
        return true;
    }

    /**
     * When a page goes online and/or offline by itself (UTC, null = not scheduled). $userId (and $tokenId when an
     * assistant did it) lend their authority to the scheduled change; it is checked again when it runs.
     */
    public function setSchedule(int $pageId, ?string $publishAt, ?string $unpublishAt, ?int $userId, ?int $tokenId = null): void
    {
        $any = $publishAt !== null || $unpublishAt !== null;
        $this->db->update('pages', [
            'publish_at' => $publishAt,
            'unpublish_at' => $unpublishAt,
            'schedule_user_id' => $any ? $userId : null,
            'schedule_token_id' => $any ? $tokenId : null,
        ], ['id' => $pageId]);
    }

    /** Applies a pending proposal at $applyAt (UTC), or cancels that with null. False if it is not pending. */
    public function scheduleProposal(int $pageId, int $revisionId, ?string $applyAt, ?int $userId, ?int $tokenId = null): bool
    {
        $rev = $this->revision($pageId, $revisionId);
        $page = $this->find($pageId);
        if ($rev === null || $page === null || (int)$rev['pending'] !== 1) {
            return false;
        }
        $on = $applyAt !== null;
        $this->db->update('page_revisions', [
            'apply_at' => $applyAt,
            'apply_user_id' => $on ? $userId : null,
            'apply_token_id' => $on ? $tokenId : null,
            'apply_base' => $on ? $this->applyBase($page, (string)$rev['html']) : null,
        ], ['id' => $revisionId, 'page_id' => $pageId]);
        return true;
    }

    /**
     * What a scheduled proposal was approved against: the page as it was and the fragments the proposal calls.
     * When the time comes and either differs, it is not applied (Scheduler). Proposals that call no fragment keep
     * the plain page fingerprint, so the values stored before 0.44.1 stay valid.
     * @param array<string,mixed> $page
     */
    public function applyBase(array $page, string $proposalHtml): string
    {
        $snippets = $this->snippetPrint !== null ? ($this->snippetPrint)($proposalHtml) : '';
        return $snippets === '' ? self::fingerprint($page) : hash('sha256', self::fingerprint($page) . "\n" . $snippets);
    }

    /** How the fragments called by some html are fingerprinted (set by the App: SnippetRepository::fingerprintFor). */
    public function setSnippetFingerprint(\Closure $print): void
    {
        $this->snippetPrint = $print;
    }

    /**
     * Content fingerprint of a page (not its status or dates), to tell whether it changed.
     * @param array<string,mixed> $page
     */
    public static function fingerprint(array $page): string
    {
        $parts = [];
        foreach (['title', 'head', 'html', 'css', 'js', 'meta_title', 'meta_description'] as $f) {
            $parts[] = (string)($page[$f] ?? '');
        }
        // Only when set, so fingerprints taken before these fields existed stay valid.
        $sharing = array_map(static fn(string $f): string => (string)($page[$f] ?? ''), self::SHARING_FIELDS);
        if (implode('', $sharing) !== '') {
            array_push($parts, ...$sharing);
        }
        // Same idea: only the non-default (noindex) state changes the fingerprint, so pages that never used it
        // keep hashing exactly as before this field existed.
        if ((int)($page['no_index'] ?? 0) === 1) {
            $parts[] = 'noindex';
        }
        return hash('sha256', implode("\0", $parts));
    }

    /**
     * Saves a draft only if it is still an unscheduled draft at the moment of writing, so an assistant cannot slip
     * a direct edit into a page that someone scheduled meanwhile. False if it no longer is.
     * @param array<string,mixed> $data
     */
    public function updateUnscheduledDraft(int $id, array $data, ?int $userId, ?string $source = null): bool
    {
        $now = $this->db->now();
        $data['updated_at'] = $now;
        $old = $this->db->value('SELECT slug FROM {pages} WHERE id = ?', [$id]);
        $saved = $this->db->transaction(function (Database $db) use ($id, $data, $userId, $now, $source): bool {
            // Column names come from a fixed list, never from the input.
            $columns = array_values(array_diff(array_intersect(self::COLUMNS, array_keys($data)), ['status', 'published_at']));
            $set = implode(', ', array_map(static fn(string $c): string => $c . ' = ?', $columns));
            $changed = $db->run(
                "UPDATE {pages} SET $set WHERE id = ? AND status = 'draft' AND publish_at IS NULL",
                array_merge(array_map(static fn(string $c): mixed => $data[$c], $columns), [$id])
            )->rowCount();
            // MySQL reports 0 rows when nothing actually changed: tell that apart from "no longer a plain draft".
            if ($changed === 0 && (int)$db->value("SELECT COUNT(*) FROM {pages} WHERE id = ? AND status = 'draft' AND publish_at IS NULL", [$id]) === 0) {
                return false;
            }
            $this->saveRevision($id, $data, $userId, $now, $source);
            $this->pruneRevisions($id, 50);
            return true;
        });
        if ($saved && is_string($old) && array_key_exists('slug', $data)) {
            $this->slugChanged($old, $data['slug']);
        }
        return $saved;
    }

    public function discardPending(int $pageId, int $revisionId): bool
    {
        return $this->db->delete('page_revisions', ['id' => $revisionId, 'page_id' => $pageId, 'pending' => 1]) > 0;
    }

    public function slugExists(string $slug, ?int $exceptId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM {pages} WHERE slug = ?';
        $params = [$slug];
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        return (int)$this->db->value($sql, $params) > 0;
    }

    public static function isValidSlug(string $slug): bool
    {
        if ($slug === '' || strlen($slug) > 191) {
            return false;
        }
        if (preg_match('#^[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*)*$#', $slug) !== 1) {
            return false;
        }
        $first = explode('/', $slug)[0];
        return !in_array($first, self::RESERVED_SLUGS, true);
    }

    public static function normalizeSlug(string $input): string
    {
        $s = mb_strtolower(trim($input));
        $s = str_replace(['à', 'è', 'é', 'ì', 'ò', 'ù'], ['a', 'e', 'e', 'i', 'o', 'u'], $s);
        $s = preg_replace('#[^a-z0-9/\-]+#', '-', $s) ?? '';
        $s = preg_replace('#-+#', '-', $s) ?? '';
        $s = preg_replace('#/+#', '/', $s) ?? '';
        $s = trim($s, '-/');
        $parts = array_filter(array_map(fn($p) => trim($p, '-'), explode('/', $s)), fn($p) => $p !== '');
        return implode('/', $parts);
    }

    /** @param array<string,mixed> $data */
    private function saveRevision(int $pageId, array $data, ?int $userId, string $now, ?string $source = null, bool $pending = false): int
    {
        return $this->db->insert('page_revisions', [
            'page_id' => $pageId,
            'title' => (string)($data['title'] ?? ''),
            'head' => $data['head'] ?? null,
            'html' => $data['html'] ?? null,
            'css' => $data['css'] ?? null,
            'js' => $data['js'] ?? null,
            'meta_title' => $data['meta_title'] ?? null,
            'meta_description' => $data['meta_description'] ?? null,
            'og_title' => $data['og_title'] ?? null,
            'og_description' => $data['og_description'] ?? null,
            'og_image_id' => $data['og_image_id'] ?? null,
            'og_type' => $data['og_type'] ?? null,
            'jsonld' => $data['jsonld'] ?? null,
            'no_index' => array_key_exists('no_index', $data) ? $data['no_index'] : null,
            'user_id' => $userId,
            'created_at' => $now,
            'pending' => $pending ? 1 : 0,
            'source' => $source,
        ]);
    }

    private function pruneRevisions(int $pageId, int $keep): void
    {
        $ids = array_column($this->db->fetchAll('SELECT id FROM {page_revisions} WHERE page_id = ? AND pending = 0 ORDER BY id DESC', [$pageId]), 'id');
        $toDelete = array_slice($ids, $keep);
        foreach ($toDelete as $rid) {
            $this->db->delete('page_revisions', ['id' => (int)$rid]);
        }
    }
}
