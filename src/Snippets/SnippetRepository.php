<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Snippets;

use Aktora\Core\Database;
use Aktora\Pages\Markers;

/**
 * Reusable HTML/CSS/JS fragments, included in a page's html with `<!--snippet:key-->` and resolved by
 * PageRenderer at render time. Same create/update/revision/pending-proposal shape as PageRepository.
 */
final class SnippetRepository
{
    public const MAX_PENDING = 20;
    public const PLACEMENTS = ['none', 'all', 'pages'];
    public const POSITIONS = ['top', 'bottom'];

    /** @var null|\Closure(string): string the language a page's fragments follow (Languages::forPage) */
    private ?\Closure $langOf = null;

    public function __construct(private Database $db)
    {
    }

    /** @param \Closure(string): string $langOf */
    public function setLanguageResolver(\Closure $langOf): void
    {
        $this->langOf = $langOf;
    }

    private function pageLang(string $lang): string
    {
        return $this->langOf !== null ? ($this->langOf)($lang) : $lang;
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM {snippets} WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByKey(string $key): ?array
    {
        return $this->db->fetch('SELECT * FROM {snippets} WHERE snippet_key = ?', [$key]);
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->db->fetchAll(
            'SELECT s.id, s.name, s.snippet_key, s.placement, s.position, s.updated_at,
                    (SELECT COUNT(*) FROM {snippet_revisions} r WHERE r.snippet_id = s.id AND r.pending = 1) AS pending
             FROM {snippets} s ORDER BY s.name ASC'
        );
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM {snippets}');
    }

    /**
     * Only the snippets a given html actually references, keyed for the renderer. Reading the whole table on
     * every render would fetch large, unrelated fragments for nothing; this also keeps a page's render cost
     * bounded by what it actually includes, not by how much content the site has accumulated.
     * @return array<string, array{html:string, css:string, js:string}>
     */
    public function indexedByKeysReferencedIn(string $html): array
    {
        $keys = Markers::keys(Markers::SNIPPET, $html, Markers::MAX_SNIPPETS);
        if ($keys === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $out = [];
        foreach ($this->db->fetchAll("SELECT snippet_key, html, css, js FROM {snippets} WHERE snippet_key IN ($placeholders)", $keys) as $r) {
            $out[(string)$r['snippet_key']] = [
                'html' => (string)($r['html'] ?? ''),
                'css' => (string)($r['css'] ?? ''),
                'js' => (string)($r['js'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * What the fragments called by $html are now, in one short value: a proposal is reviewed with them as they are,
     * and applied only if they have not changed since (the page that applies it carries this value). '' when the
     * html calls none.
     */
    public function fingerprintFor(string $html): string
    {
        $snippets = $this->indexedByKeysReferencedIn($html);
        if ($snippets === []) {
            return '';
        }
        ksort($snippets);
        // The exact bytes, each part with its length: two different contents never give the same value.
        $data = '';
        foreach ($snippets as $key => $s) {
            foreach ([(string)$key, $s['html'], $s['css'], $s['js']] as $part) {
                $data .= strlen($part) . ':' . $part . ';';
            }
        }
        return hash('sha256', $data);
    }

    /**
     * Published pages whose html currently references this key, computed the same way the renderer resolves
     * the marker. Used both to show "used by" in the UI and to decide whether an edit is safe to apply directly.
     * @return list<array{id:int, slug:string, title:string}>
     */
    public function referencingPublishedPages(string $key): array
    {
        $marker = '/<!--\s*snippet\s*:\s*' . preg_quote($key, '/') . '\s*-->/i';
        // Automatic insertion counts as use: a fragment shown on the whole site is "used" by every page even
        // though none of them writes the marker (this decides whether an MCP edit must become a proposal).
        $snippet = $this->db->fetch('SELECT id, placement, placement_lang FROM {snippets} WHERE snippet_key = ?', [$key]);
        $placement = $snippet !== null ? (string)$snippet['placement'] : 'none';
        $listed = $snippet !== null && $placement !== 'none' ? $this->pageIds((int)$snippet['id']) : [];
        $hits = [];
        // Drafts scheduled to go online count too: they will show the snippet without anyone approving it again.
        // The page chosen for maintenance counts too, even as a draft: every visitor may see it (0.44.1).
        foreach ($this->db->fetchAll("SELECT id, slug, title, html, lang FROM {pages} WHERE status = 'published' OR publish_at IS NOT NULL OR id = ? ORDER BY title", [$this->maintenancePageId()]) as $p) {
            $auto = match ($placement) {
                'all' => !in_array((int)$p['id'], $listed, true) && self::langMatches((string)($snippet['placement_lang'] ?? ''), $this->pageLang((string)$p['lang'])),
                'pages' => in_array((int)$p['id'], $listed, true),
                default => false,
            };
            if ($auto || preg_match($marker, (string)($p['html'] ?? '')) === 1) {
                $hits[] = ['id' => (int)$p['id'], 'slug' => (string)$p['slug'], 'title' => (string)$p['title']];
            }
        }
        // "In tutto il sito" also reaches the search page (/cerca, in every language of the site) when the search is
        // on: such a fragment is online even when no page of its language exists yet.
        if ($placement === 'all' && $hits === [] && $this->searchIsOn()) {
            $hits[] = ['id' => 0, 'slug' => 'cerca', 'title' => \Aktora\I18n\PanelText::t('Ricerca nel sito (/cerca)')];
        }
        // A proposal scheduled to be applied that calls the snippet: it was approved with the snippet as it is now
        // and nobody will look again when the time comes, so changing the snippet directly would put unreviewed
        // content online. A proposal still waiting does not count (0.44.0): whoever applies it sees the snippet as
        // it is then, and the apply form refuses if the snippet changed after the page was opened (fingerprintFor).
        $seen = array_column($hits, 'id');
        $proposals = $this->db->fetchAll('SELECT r.html, p.id, p.slug, p.title FROM {page_revisions} r JOIN {pages} p ON p.id = r.page_id WHERE r.pending = 1 AND r.apply_at IS NOT NULL ORDER BY p.title');
        foreach ($proposals as $p) {
            if (!in_array((int)$p['id'], $seen, true) && preg_match($marker, (string)($p['html'] ?? '')) === 1) {
                $hits[] = ['id' => (int)$p['id'], 'slug' => (string)$p['slug'], 'title' => (string)$p['title']];
                $seen[] = (int)$p['id'];
            }
        }
        return $hits;
    }

    /** The page "Modalità manutenzione" shows to visitors (0 = none), chosen even if the tool is off now. */
    public function maintenancePageId(): int
    {
        $raw = json_decode((string)$this->db->value('SELECT value FROM {settings} WHERE ' . $this->db->quoteIdent('key') . ' = ?', ['tools']), true);
        $id = is_array($raw) ? ($raw['config']['maintenance']['page_id'] ?? 0) : 0;
        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int)$id : 0;
    }

    private function searchIsOn(): bool
    {
        $raw = json_decode((string)$this->db->value('SELECT value FROM {settings} WHERE ' . $this->db->quoteIdent('key') . ' = ?', ['tools']), true);
        return is_array($raw) && ($raw['enabled']['search'] ?? false) === true;
    }

    /** Whether a page in $pageLang gets something limited to $only ('' = every language; "en-GB" counts as "en"). */
    public static function langMatches(string $only, string $pageLang): bool
    {
        return $only === '' || $only === \Aktora\I18n\SiteText::base($pageLang);
    }

    /** @return list<int> pages listed for a snippet: where it goes ('pages') or where it doesn't ('all') */
    public function pageIds(int $snippetId): array
    {
        return array_map('intval', array_column($this->db->fetchAll('SELECT page_id FROM {snippet_pages} WHERE snippet_id = ? ORDER BY page_id', [$snippetId]), 'page_id'));
    }

    /** @param list<int> $pageIds */
    public function setPageIds(int $snippetId, array $pageIds): void
    {
        $this->db->transaction(function (Database $db) use ($snippetId, $pageIds): void {
            $db->delete('snippet_pages', ['snippet_id' => $snippetId]);
            foreach (array_unique($pageIds) as $pid) {
                $db->insert('snippet_pages', ['snippet_id' => $snippetId, 'page_id' => $pid]);
            }
        });
    }

    /**
     * Snippets inserted automatically into a page, in creation order.
     * @return array{top: list<string>, bottom: list<string>} keys
     */
    public function automaticFor(int $pageId, string $lang = ''): array
    {
        $out = ['top' => [], 'bottom' => []];
        $rows = $this->db->fetchAll("SELECT id, snippet_key, placement, position, placement_lang FROM {snippets} WHERE placement <> 'none' ORDER BY id");
        if ($rows === []) {
            return $out;
        }
        $listed = $pageId > 0
            ? array_map('intval', array_column($this->db->fetchAll('SELECT snippet_id FROM {snippet_pages} WHERE page_id = ?', [$pageId]), 'snippet_id'))
            : [];
        foreach ($rows as $r) {
            $isListed = in_array((int)$r['id'], $listed, true);
            if ($r['placement'] === 'all' ? !$isListed && self::langMatches((string)$r['placement_lang'], $this->pageLang($lang)) : $isListed) {
                $out[$r['position'] === 'bottom' ? 'bottom' : 'top'][] = (string)$r['snippet_key'];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $data */
    public function create(array $data, ?int $userId, ?string $source = null): int
    {
        $now = $this->db->now();
        $data['author_id'] = $userId;
        $data['created_at'] = $now;
        $data['updated_at'] = $now;
        return $this->db->transaction(function (Database $db) use ($data, $userId, $now, $source): int {
            $id = $db->insert('snippets', $data);
            $this->saveRevision($id, $data, $userId, $now, $source);
            return $id;
        });
    }

    /** @param array<string,mixed> $data */
    public function update(int $id, array $data, ?int $userId, ?string $source = null): void
    {
        $now = $this->db->now();
        $data['updated_at'] = $now;
        $this->db->transaction(function (Database $db) use ($id, $data, $userId, $now, $source): void {
            $db->update('snippets', $data, ['id' => $id]);
            $this->saveRevision($id, $data, $userId, $now, $source);
            $this->pruneRevisions($id, 50);
        });
    }

    public function delete(int $id): void
    {
        $this->db->transaction(function (Database $db) use ($id): void {
            $db->delete('snippet_revisions', ['snippet_id' => $id]);
            $db->delete('snippet_pages', ['snippet_id' => $id]);
            $db->delete('snippets', ['id' => $id]);
        });
    }

    /** @return list<array<string,mixed>> */
    public function revisions(int $snippetId, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return $this->db->fetchAll(
            'SELECT r.id, r.name, r.created_at, r.pending, r.source, r.user_id, u.username FROM {snippet_revisions} r
             LEFT JOIN {users} u ON u.id = r.user_id WHERE r.snippet_id = ? ORDER BY r.id DESC LIMIT ' . $limit,
            [$snippetId]
        );
    }

    /** @return array<string,mixed>|null */
    public function revision(int $snippetId, int $revisionId): ?array
    {
        return $this->db->fetch('SELECT * FROM {snippet_revisions} WHERE id = ? AND snippet_id = ?', [$revisionId, $snippetId]);
    }

    /**
     * Stores a proposed change without touching the snippet: it has no effect until applied.
     * @param array<string,mixed> $fields name/html/css/js
     */
    public function propose(int $snippetId, array $fields, ?int $userId, string $source): int
    {
        return $this->saveRevision($snippetId, $fields, $userId, $this->db->now(), $source, true);
    }

    public function countPending(int $snippetId): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM {snippet_revisions} WHERE snippet_id = ? AND pending = 1', [$snippetId]);
    }

    public function applyRevision(int $snippetId, int $revisionId, ?int $userId): bool
    {
        $rev = $this->revision($snippetId, $revisionId);
        if ($rev === null) {
            return false;
        }
        $this->update($snippetId, ['name' => $rev['name'], 'html' => $rev['html'], 'css' => $rev['css'], 'js' => $rev['js']], $userId, $rev['source'] !== null ? (string)$rev['source'] : null);
        if ((int)$rev['pending'] === 1) {
            $this->discardPending($snippetId, $revisionId);
        }
        return true;
    }

    public function discardPending(int $snippetId, int $revisionId): bool
    {
        return $this->db->delete('snippet_revisions', ['id' => $revisionId, 'snippet_id' => $snippetId, 'pending' => 1]) > 0;
    }

    public function keyExists(string $key, ?int $exceptId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM {snippets} WHERE snippet_key = ?';
        $params = [$key];
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        return (int)$this->db->value($sql, $params) > 0;
    }

    public static function isValidKey(string $key): bool
    {
        return $key !== '' && strlen($key) <= 60 && preg_match('#^[a-z0-9]+(?:-[a-z0-9]+)*$#', $key) === 1;
    }

    public static function normalizeKey(string $input): string
    {
        $s = mb_strtolower(trim($input));
        $s = str_replace(['à', 'è', 'é', 'ì', 'ò', 'ù'], ['a', 'e', 'e', 'i', 'o', 'u'], $s);
        $s = preg_replace('#[^a-z0-9\-]+#', '-', $s) ?? '';
        $s = preg_replace('#-+#', '-', $s) ?? '';
        return trim($s, '-');
    }

    /** @param array<string,mixed> $data */
    private function saveRevision(int $snippetId, array $data, ?int $userId, string $now, ?string $source = null, bool $pending = false): int
    {
        return $this->db->insert('snippet_revisions', [
            'snippet_id' => $snippetId,
            'name' => (string)($data['name'] ?? ''),
            'html' => $data['html'] ?? null,
            'css' => $data['css'] ?? null,
            'js' => $data['js'] ?? null,
            'user_id' => $userId,
            'created_at' => $now,
            'pending' => $pending ? 1 : 0,
            'source' => $source,
        ]);
    }

    private function pruneRevisions(int $snippetId, int $keep): void
    {
        $ids = array_column($this->db->fetchAll('SELECT id FROM {snippet_revisions} WHERE snippet_id = ? AND pending = 0 ORDER BY id DESC', [$snippetId]), 'id');
        foreach (array_slice($ids, $keep) as $rid) {
            $this->db->delete('snippet_revisions', ['id' => (int)$rid]);
        }
    }
}
