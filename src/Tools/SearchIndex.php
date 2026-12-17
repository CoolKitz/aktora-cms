<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;

/**
 * The site search's index in the database (search_index, with FTS5 on SQLite or FULLTEXT on MySQL/MariaDB): one row
 * per page that may be found, with no limit on the size of the site. Kept in step lazily: before a search, after any
 * change to the site (the page cache is cleared by every change, and with it the "in step" mark), rows are built
 * for the pages whose signature changed and removed for the pages that may no longer be found. That catches every
 * way a page changes (panel, AI, schedule, import, restore) without hooking each one.
 */
final class SearchIndex
{
    /** Raised when what goes into a row changes: every page is indexed again. */
    private const VERSION = '2';
    private const SYNCED_KEY = 'search-synced.txt';
    /** Written when a sync starts: a change to the site meanwhile clears it with the rest of the cache. */
    private const STARTED_KEY = 'search-sync-started.txt';
    /** Text kept per page: far more than the older engine (60,000), which had to hold every page in memory. */
    private const TEXT_MAX = 200_000;
    private const PAGE_HTML_MAX = 1_000_000;
    /** InnoDB's built-in stopwords and its shortest word (3): FULLTEXT cannot find them, LIKE does. */
    private const MYSQL_STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in',
        'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];
    private const MYSQL_MIN = 3;

    private ?bool $available = null;

    public function __construct(private App $app)
    {
    }

    /** fts5 or fulltext, or null when this database cannot search text (SQLite built without FTS5). */
    public function engine(): ?string
    {
        if ($this->available === null) {
            $db = $this->app->db();
            $this->available = $db->driver() === 'mysql'
                ? (int)$db->value("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = '{search_index}' AND index_name = 'ft_search_all'") > 0
                : (int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE name = '{search_fts}'") > 0;
        }
        return $this->available ? ($this->app->db()->driver() === 'mysql' ? 'fulltext' : 'fts5') : null;
    }

    /**
     * Brings the index in step with the pages, within the time given: removals first (always all of them, they are
     * cheap), then the pages to (re)build. Returns how many pages are still waiting (0 = in step).
     */
    public function sync(float $seconds): int
    {
        if ($this->engine() === null) {
            return 0;
        }
        $cache = $this->app->pageCache();
        if ($cache->get(self::SYNCED_KEY) !== null) {
            return 0;
        }
        // One request at a time does the work: the others (visitors searching right after a change) are told the
        // index is not ready, and the older engine answers them meanwhile.
        $dir = $this->app->storageDir() . '/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $lock = @fopen($dir . '/search-sync.lock', 'c');
        if ($lock === false) {
            // Never in step without the lock: the older engine answers every search. Said in the log, once a day.
            $this->warnOnce('search-lock', 'Ricerca: impossibile aprire ' . $dir . '/search-sync.lock, l\'indice non viene usato.');
            return 1;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return 1;
        }
        try {
            return $this->syncLocked($seconds, $cache);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function syncLocked(float $seconds, \Aktora\Pages\PageCache $cache): int
    {
        if ($cache->get(self::SYNCED_KEY) !== null) {
            return 0; // done by the request that held the lock
        }
        $until = microtime(true) + $seconds;
        // A page saved while this runs (unpublished, set noindex…) clears the page cache, and this mark with it: then
        // the work is not marked done, and the next search looks again.
        $nonce = bin2hex(random_bytes(8));
        $cache->put(self::STARTED_KEY, $nonce);
        $db = $this->app->db();
        $wanted = [];
        foreach ($this->candidates() as $r) {
            $wanted[(int)$r['id']] = $r;
        }
        $have = [];
        foreach ($db->fetchAll('SELECT page_id, signature FROM {search_index}') as $r) {
            $have[(int)$r['page_id']] = (string)$r['signature'];
        }
        foreach (array_keys(array_diff_key($have, $wanted)) as $gone) {
            $db->run('DELETE FROM {search_index} WHERE page_id = ?', [$gone]);
        }
        $todo = [];
        foreach ($wanted as $id => $r) {
            if (($have[$id] ?? null) !== self::signature($r)) {
                $todo[] = $id;
            }
        }
        $left = count($todo);
        foreach ($todo as $id) {
            if (microtime(true) >= $until) {
                return $left;
            }
            $this->write($wanted[$id]);
            $left--;
        }
        if ($cache->get(self::STARTED_KEY) === $nonce) {
            $cache->put(self::SYNCED_KEY, '1');
            if ($cache->get(self::SYNCED_KEY) === null) {
                $this->warnOnce('search-mark', 'Ricerca: la cache delle pagine non si può scrivere, ogni ricerca ricontrolla tutte le pagine.');
            }
        }
        $cache->forget(self::STARTED_KEY);
        return 0;
    }

    /** A warning in the log at most once a day per kind (a problem that repeats at every search). */
    private function warnOnce(string $kind, string $message): void
    {
        $file = $this->app->storageDir() . '/cache/warned-' . $kind . '.txt';
        if (is_file($file) && (int)@filemtime($file) > time() - 86400) {
            return;
        }
        @touch($file);
        $this->app->logger()->warning($message);
    }

    /** Starts over (after a restore, or from the button of the tool): the next sync builds every row again. */
    public function clear(): void
    {
        if ($this->engine() !== null || in_array($this->app->db()->table('search_index'), $this->app->db()->allTables(), true)) {
            $this->app->db()->run('DELETE FROM {search_index}');
        }
        if ($this->engine() === 'fts5') {
            // The FTS5 table rebuilt from search_index (now empty): whatever happened before, the two agree again.
            $this->app->db()->exec("INSERT INTO {search_fts}({search_fts}) VALUES ('rebuild')");
        }
        $this->app->pageCache()->forget(self::SYNCED_KEY);
    }

    /** @return array{indexed: int, pages: int} for the tool page */
    public function status(): array
    {
        return [
            'indexed' => $this->engine() !== null ? (int)$this->app->db()->value('SELECT COUNT(*) FROM {search_index}') : 0,
            'pages' => count($this->candidates()),
        ];
    }

    /**
     * Pages containing every word, best first (null when the index cannot answer: no engine, or not in step yet).
     * Ranked on ids only, then the text of the results on this page is read.
     * @param list<string> $words as typed (Search::words): the database folds case and accents its own way, on both sides
     * @param list<int> $hidden pages never shown (protected or excluded right now)
     * @return array{total: int, rows: list<array{page_id:int, slug:string, title:string, description:string, body:string}>}|null
     */
    public function query(array $words, ?string $lang, array $hidden, int $limit, int $offset): ?array
    {
        $engine = $this->engine();
        if ($engine === null || $words === [] || $this->sync(2.0) > 0) {
            return null;
        }
        // Checked on the pages themselves at every search: a page taken offline a moment ago is never shown, even
        // by an index not yet in step.
        $where = ["p.status = 'published'", 'p.no_index = 0', "p.slug <> '404'", "(p.access_hash IS NULL OR p.access_hash = '')"];
        $params = [];
        if ($lang !== null) {
            $where[] = "(s.lang = ? OR s.lang = '')";
            $params[] = $lang;
        }
        if ($hidden !== []) {
            $where[] = 's.page_id NOT IN (' . implode(',', array_map('intval', $hidden)) . ')';
        }
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $db = $this->app->db();
        if ($engine === 'fts5') {
            // Every word, each as a prefix ("serviz" finds "servizi"); bm25 is lower for better matches.
            $match = implode(' AND ', array_map(static fn(string $w): string => '"' . str_replace('"', '', $w) . '"*', $words));
            $from = 'FROM {search_fts} JOIN {search_index} s ON s.page_id = {search_fts}.rowid JOIN {pages} p ON p.id = s.page_id WHERE {search_fts} MATCH ? AND ' . implode(' AND ', $where);
            $all = array_merge([$match], $params);
            $total = (int)$db->value("SELECT COUNT(*) $from", $all);
            $ids = array_map('intval', array_column($db->fetchAll("SELECT s.page_id $from ORDER BY bm25({search_fts}, 10.0, 4.0, 1.0), s.title LIMIT $limit OFFSET $offset", $all), 'page_id'));
        } else {
            // FULLTEXT sees words of 3 letters or more that are not stopwords; a word with an apostrophe counts as its
            // parts ("dell'acqua" = dell + acqua). The rest is required with LIKE (case and accents follow the
            // collation): over the whole text only when a FULLTEXT word has already narrowed the pages, otherwise
            // over title and description, so a short word never makes the database read every page.
            $full = [];
            $short = [];
            foreach ($words as $w) {
                foreach (preg_split("/['’‘`]+/u", $w, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                    $low = mb_strtolower($part);
                    if (mb_strlen($part) >= self::MYSQL_MIN && !in_array($low, self::MYSQL_STOPWORDS, true) && preg_match('/^[\p{L}\p{N}]+$/u', $part) === 1) {
                        $full[] = '+' . $part . '*';
                    } elseif (mb_strlen($part) >= 2) {
                        $short[] = $part;
                    }
                }
            }
            if ($full === [] && $short === []) {
                return ['total' => 0, 'rows' => []];
            }
            foreach ($short as $part) {
                $like = '%' . addcslashes($part, '%_\\') . '%';
                if ($full !== []) {
                    $where[] = '(s.title LIKE ? OR s.description LIKE ? OR s.body LIKE ?)';
                    array_push($params, $like, $like, $like);
                } else {
                    $where[] = '(s.title LIKE ? OR s.description LIKE ?)';
                    array_push($params, $like, $like);
                }
            }
            $score = '0';
            $scoreParams = [];
            if ($full !== []) {
                $expr = implode(' ', $full);
                array_unshift($where, 'MATCH(s.title, s.description, s.body) AGAINST(? IN BOOLEAN MODE)');
                array_unshift($params, $expr);
                $score = 'MATCH(s.title) AGAINST(? IN BOOLEAN MODE) * 3 + MATCH(s.title, s.description, s.body) AGAINST(? IN BOOLEAN MODE)';
                $scoreParams = [$expr, $expr];
            }
            $from = 'FROM {search_index} s JOIN {pages} p ON p.id = s.page_id WHERE ' . implode(' AND ', $where);
            $total = (int)$db->value("SELECT COUNT(*) $from", $params);
            $ids = array_map('intval', array_column($db->fetchAll("SELECT s.page_id, $score AS score $from ORDER BY score DESC, s.title LIMIT $limit OFFSET $offset", array_merge($scoreParams, $params)), 'page_id'));
        }
        if ($ids === []) {
            return ['total' => $total, 'rows' => []];
        }
        $byId = [];
        foreach ($db->fetchAll('SELECT s.page_id, p.slug, s.title, s.description, s.body FROM {search_index} s JOIN {pages} p ON p.id = s.page_id WHERE s.page_id IN (' . implode(',', $ids) . ')') as $r) {
            $byId[(int)$r['page_id']] = [
                'page_id' => (int)$r['page_id'], 'slug' => (string)$r['slug'], 'title' => (string)$r['title'],
                'description' => (string)($r['description'] ?? ''), 'body' => (string)($r['body'] ?? ''),
            ];
        }
        return ['total' => $total, 'rows' => array_values(array_filter(array_map(static fn(int $id): ?array => $byId[$id] ?? null, $ids)))];
    }

    /**
     * The pages that may be found: published, not noindex, not protected, not the 404 page, not excluded in the tool.
     * @return list<array<string,mixed>>
     */
    private function candidates(): array
    {
        $excluded = $this->app->tools()->config('search')['excluded'] ?? [];
        $excluded = is_array($excluded) ? array_map('intval', $excluded) : [];
        $rows = $this->app->db()->fetchAll(
            'SELECT id, slug, lang, title, meta_title, meta_description, updated_at, LENGTH(html) AS html_length, '
            . ($this->app->db()->driver() === 'mysql' ? 'MD5(html)' : 'aktora_md5(html)') . " AS html_hash FROM {pages}
             WHERE status = 'published' AND no_index = 0 AND (access_hash IS NULL OR access_hash = '') AND slug <> '404'"
        );
        return array_values(array_filter($rows, static fn(array $r): bool => !in_array((int)$r['id'], $excluded, true)));
    }

    /**
     * What a row is built from, in one value: when it changes, the row is built again.
     * @param array<string,mixed> $r
     */
    private static function signature(array $r): string
    {
        // The hash of the HTML, not its length: two saves in the same second with a text of the same length (a price,
        // a phone number) are told apart.
        return hash('sha256', implode("\x1F", [self::VERSION, $r['slug'], $r['lang'], $r['title'], $r['meta_title'], $r['meta_description'], $r['updated_at'], $r['html_length'], $r['html_hash'] ?? '']));
    }

    /** @param array<string,mixed> $r */
    private function write(array $r): void
    {
        $db = $this->app->db();
        $text = '';
        if ((int)$r['html_length'] <= self::PAGE_HTML_MAX) {
            $html = (string)$db->value('SELECT html FROM {pages} WHERE id = ?', [(int)$r['id']]);
            $text = mb_substr(Search::plainText($html), 0, self::TEXT_MAX);
        }
        $line = static fn(mixed $v): string => trim((string)preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', (string)$v));
        $title = $line($r['title']) !== '' ? $line($r['title']) : ($line($r['meta_title']) !== '' ? $line($r['meta_title']) : (string)$r['slug']);
        $row = [
            'lang' => \Aktora\I18n\SiteText::base((string)$r['lang']), 'title' => mb_substr($title, 0, 500),
            'description' => $line($r['meta_description'] ?? ''), 'body' => $text, 'signature' => self::signature($r),
        ];
        $db->transaction(function () use ($db, $r, $row): void {
            $db->run('DELETE FROM {search_index} WHERE page_id = ?', [(int)$r['id']]);
            $db->insert('search_index', ['page_id' => (int)$r['id']] + $row);
        });
    }
}
