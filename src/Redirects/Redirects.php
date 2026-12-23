<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Redirects;

use Aktora\Core\App;
use Aktora\I18n\PanelText;

/**
 * Redirects from old addresses: exact or by prefix, to a page (by id, so it follows slug changes), an internal
 * path, an external https address, or "gone" (410). Existing pages always win: a rule is only looked up when
 * nothing is published at the requested address.
 *
 * @phpstan-type Rule array<string,mixed>
 */
final class Redirects
{
    public const MAX_SOURCE = 191;
    public const MAX_TARGET = 1000;
    public const ORIGINS = ['manual' => 'a mano', 'slug' => 'cambio di slug', 'delete' => 'pagina eliminata', 'import' => 'importazione', 'not_found' => 'da un 404', 'ai' => 'assistente AI'];

    /** Where a redirect comes from, in the language of the panel (ORIGINS stays the list of the origins). */
    public static function originLabel(string $origin): string
    {
        return match ($origin) {
            'manual' => \Aktora\I18n\PanelText::t('a mano'),
            'slug' => \Aktora\I18n\PanelText::t('cambio di slug'),
            'delete' => \Aktora\I18n\PanelText::t('pagina eliminata'),
            'import' => \Aktora\I18n\PanelText::t('importazione'),
            'not_found' => \Aktora\I18n\PanelText::t('da un 404'),
            'ai' => \Aktora\I18n\PanelText::t('assistente AI'),
            default => $origin,
        };
    }
    public const IMPORT_MAX_ROWS = 2000;
    public const MAX_RULES = 10000;
    /** Addresses that belong to Aktora itself: a rule there would never fire or would hijack the system. */
    private const RESERVED = ['/admin', '/media', '/assets', '/mcp', '/oauth', '/install', '/.well-known', '/forms', '/sitemap.xml', '/robots.txt', '/llms.txt', '/llms-full.txt', '/wp-ajax', '/plugins'];
    /** Campaign and click identifiers: never part of what identifies an old address. */
    private const TRACKING = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'fbclid', 'gclid', 'msclkid', 'mc_cid', 'mc_eid', '_ga', '_gl'];
    private const MAX_HOPS = 10;

    public function __construct(private App $app)
    {
    }

    // ---- addresses ---------------------------------------------------------

    /**
     * The old address as stored and matched: decoded path, lower case, no trailing slash, sorted query without
     * tracking parameters. Full URLs (of any site, e.g. the old one) are reduced to path and query.
     * @return array{0: ?string, 1: ?string} source, error
     */
    public static function normalizeSource(string $input, string $match = 'exact'): array
    {
        $v = trim($input);
        if ($v === '') {
            return [null, PanelText::t('Indica l\'indirizzo di partenza.')];
        }
        if (preg_match('#^https?://#i', $v) === 1) {
            $parts = parse_url($v);
            if ($parts === false || !isset($parts['host'])) {
                return [null, PanelText::t('Indirizzo di partenza non valido.')];
            }
            $v = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        }
        $v = explode('#', $v, 2)[0];
        if (!str_starts_with($v, '/')) {
            $v = '/' . $v;
        }
        [$path, $query] = array_pad(explode('?', $v, 2), 2, '');
        $path = rawurldecode($path);
        if (!mb_check_encoding($path, 'UTF-8') || preg_match('/[\x00-\x20\x7F\\\\]/', $path) === 1) {
            return [null, PanelText::t('L\'indirizzo di partenza contiene caratteri non validi (spazi, barre rovesciate, caratteri di controllo).')];
        }
        if (preg_match('#(^|/)\.{1,2}(/|$)#', $path) === 1) {
            return [null, PanelText::t('L\'indirizzo di partenza non può contenere segmenti "." o "..".')];
        }
        $path = mb_strtolower(preg_replace('#/+#', '/', $path) ?? $path);
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }
        foreach (self::RESERVED as $r) {
            if ($path === $r || str_starts_with($path, $r . '/')) {
                return [null, PanelText::t('L\'indirizzo {path} è riservato ad {brand}.', ['path' => $r, 'brand' => \Aktora\Core\Brand::NAME])];
            }
        }
        // Files Aktora serves itself, whatever the folder: a section's RSS feed and the IndexNow key.
        if (str_ends_with($path, '/feed.xml') || preg_match('#^/[0-9a-f]+\.txt$#', $path) === 1) {
            return [null, PanelText::t('L\'indirizzo {path} è riservato ad {brand}.', ['path' => $path, 'brand' => \Aktora\Core\Brand::NAME])];
        }
        $q = self::normalizeQuery($query);
        if ($match === 'prefix' && $q !== '') {
            return [null, PanelText::t('Una regola "inizia con" vale per un percorso: togli i parametri dopo il "?".')];
        }
        if ($match === 'prefix' && $path === '/') {
            return [null, PanelText::t('Il prefisso "/" coprirebbe tutto il sito.')];
        }
        $source = $path . ($q !== '' ? '?' . $q : '');
        if (strlen($source) > self::MAX_SOURCE) {
            return [null, PanelText::t('L\'indirizzo di partenza è troppo lungo (al massimo {n} caratteri).', ['n' => self::MAX_SOURCE])];
        }
        return [$source, null];
    }

    /** @param string|array<array-key,mixed> $query */
    public static function normalizeQuery(string|array $query): string
    {
        if (is_string($query)) {
            parse_str($query, $query);
        }
        $out = [];
        foreach ($query as $k => $v) {
            $k = (string)$k;
            if ($k === '' || !is_scalar($v) || in_array(strtolower($k), self::TRACKING, true)) {
                continue;
            }
            $out[$k] = (string)$v;
        }
        ksort($out);
        return http_build_query($out, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Checks a destination. Paths are internal ("/…", never "//…"); URLs only https and only when asked for.
     * @return array{0: string, 1: ?int, 2: ?string, 3: ?string} type, page id, target, error
     */
    public function normalizeTarget(string $type, string $target, ?int $pageId): array
    {
        $target = trim($target);
        switch ($type) {
            case 'page':
                if ($pageId === null || $this->app->pages()->find($pageId) === null) {
                    return ['page', null, null, PanelText::t('Scegli la pagina di destinazione.')];
                }
                return ['page', $pageId, null, null];
            case 'path':
                if (preg_match('#^https?://#i', $target) === 1) {
                    return ['path', null, null, PanelText::t('Per un indirizzo completo scegli "Indirizzo esterno".')];
                }
                if (!str_starts_with($target, '/')) {
                    $target = '/' . $target;
                }
                if (str_starts_with($target, '//') || preg_match('/[\x00-\x20\x7F\\\\<>"]/', $target) === 1 || !mb_check_encoding($target, 'UTF-8')) {
                    return ['path', null, null, PanelText::t('Percorso di destinazione non valido.')];
                }
                if (strlen($target) > self::MAX_TARGET) {
                    return ['path', null, null, PanelText::t('Percorso di destinazione troppo lungo.')];
                }
                return ['path', null, $target, null];
            case 'url':
                $parts = parse_url($target);
                if (
                    preg_match('#^https://[^\s<>"\'\\\\]+$#i', $target) !== 1 || filter_var($target, FILTER_VALIDATE_URL) === false || strlen($target) > self::MAX_TARGET
                    || !is_array($parts) || isset($parts['user']) || isset($parts['pass'])
                ) {
                    return ['url', null, null, PanelText::t('Indirizzo esterno non valido: serve un indirizzo completo https://.')];
                }
                return ['url', null, $target, null];
            case 'gone':
                return ['gone', null, null, null];
        }
        return [$type, null, null, PanelText::t('Tipo di destinazione non valido.')];
    }

    // ---- reading -----------------------------------------------------------

    /** @return Rule|null */
    public function find(int $id): ?array
    {
        return $this->app->db()->fetch('SELECT * FROM {redirects} WHERE id = ?', [$id]);
    }

    /** @return list<Rule> with the destination page's slug, title and status */
    public function all(string $search = '', int $limit = 1000): array
    {
        $sql = 'SELECT r.*, p.slug AS page_slug, p.title AS page_title, p.status AS page_status FROM {redirects} r LEFT JOIN {pages} p ON p.id = r.target_page_id';
        $params = [];
        $search = mb_strtolower(trim($search));
        if ($search !== '') {
            $sql .= " WHERE LOWER(r.source) LIKE ? ESCAPE '!' OR LOWER(COALESCE(r.target, '')) LIKE ? ESCAPE '!' OR LOWER(COALESCE(p.slug, '')) LIKE ? ESCAPE '!'";
            $like = '%' . self::likeEscape($search) . '%';
            $params = [$like, $like, $like];
        }
        return $this->app->db()->fetchAll($sql . ' ORDER BY r.source ASC LIMIT ' . max(1, min(self::MAX_RULES, $limit)), $params);
    }

    public function count(): int
    {
        return (int)$this->app->db()->value('SELECT COUNT(*) FROM {redirects}');
    }

    /**
     * The rule for a requested address: exact with its query, then exact path, then the longest prefix.
     * @param array<array-key,mixed> $query
     * @return Rule|null
     */
    public function match(string $path, array $query, ?int $exceptId = null): ?array
    {
        $lower = mb_strtolower($path);
        $q = self::normalizeQuery($query);
        $exact = $q !== '' ? [$lower . '?' . $q, $lower] : [$lower];
        $prefixes = [];
        $p = $lower;
        while ($p !== '' && $p !== '/') {
            $prefixes[] = $p;
            $p = substr($p, 0, (int)strrpos($p, '/'));
        }
        $in = static fn(array $v): string => implode(',', array_fill(0, count($v), '?'));
        $sql = "SELECT * FROM {redirects} WHERE ((match_type = 'exact' AND source IN (" . $in($exact) . '))'
            . ($prefixes !== [] ? " OR (match_type = 'prefix' AND source IN (" . $in($prefixes) . '))' : '') . ')';
        $params = array_merge($exact, $prefixes);
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        $rows = $this->app->db()->fetchAll($sql, $params);
        if ($rows === []) {
            return null;
        }
        usort($rows, static function (array $a, array $b) use ($exact): int {
            $rank = static fn(array $r): int => $r['match_type'] === 'exact' ? (array_search($r['source'], $exact, true) === 0 ? 3000 : 2000) : strlen((string)$r['source']);
            return $rank($b) <=> $rank($a);
        });
        return $rows[0];
    }

    /**
     * Where a rule sends a request: ['page', id], ['path', "/internal?query"], ['url', "https://…"] or ['gone', null];
     * null when the destination page no longer exists or is offline. Prefix rules with append_rest carry the rest
     * of the address; the visitor's parameters go along, except the ones that identified the old address.
     * @param Rule $rule
     * @param array<array-key,mixed> $query
     * @return array{0:string, 1:int|string|null}|null
     */
    public function resolve(array $rule, string $path, array $query): ?array
    {
        $type = (string)$rule['target_type'];
        if ($type === 'gone') {
            return ['gone', null];
        }
        if ($type === 'page') {
            $page = $this->app->pages()->find((int)$rule['target_page_id']);
            if ($page === null || $page['status'] !== 'published') {
                return null;
            }
            $dest = $this->pagePath((string)$page['slug']);
        } else {
            $dest = (string)$rule['target'];
        }
        [$base, $destQuery] = array_pad(explode('?', $dest, 2), 2, '');
        if ($rule['match_type'] === 'prefix' && (int)$rule['append_rest'] === 1 && $type !== 'page') {
            $rest = mb_substr($path, mb_strlen((string)$rule['source']));
            if ($rest !== '' && $rest !== '/') {
                $base = rtrim($base, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($rest, '/'))));
            }
        }
        $sourceQuery = [];
        parse_str(explode('?', (string)$rule['source'], 2)[1] ?? '', $sourceQuery);
        $pass = [];
        foreach ($query as $k => $v) {
            if (is_scalar($v) && !array_key_exists((string)$k, $sourceQuery)) {
                $pass[(string)$k] = (string)$v;
            }
        }
        $qs = trim($destQuery . '&' . http_build_query($pass, '', '&', PHP_QUERY_RFC3986), '&');
        $full = $base . ($qs !== '' ? '?' . $qs : '');
        if ($type === 'page' && $pass === [] && $destQuery === '') {
            return ['page', (int)$rule['target_page_id']];
        }
        return [$type === 'url' ? 'url' : 'path', $full];
    }

    /**
     * The Location for a request (null: 410 or dead destination).
     * @param Rule $rule
     * @param array<array-key,mixed> $query
     */
    public function location(array $rule, string $path, array $query): ?string
    {
        $to = $this->resolve($rule, $path, $query);
        if ($to === null || $to[0] === 'gone') {
            return null;
        }
        if ($to[0] === 'url') {
            return self::safeLocation((string)$to[1]);
        }
        if ($to[0] === 'page') {
            $page = $this->app->pages()->find((int)$to[1]);
            $internal = $page !== null ? $this->pagePath((string)$page['slug']) : '/';
        } else {
            $internal = (string)$to[1];
        }
        $site = rtrim($this->app->settings()->get('site_url', ''), '/');
        return self::safeLocation(($site !== '' ? $site : rtrim($this->app->url('/'), '/')) . $internal);
    }

    public function hit(int $id): void
    {
        $this->app->db()->run('UPDATE {redirects} SET hits = hits + 1, last_hit_at = ? WHERE id = ?', [$this->app->db()->now(), $id]);
    }

    // ---- writing -----------------------------------------------------------

    /**
     * Creates ($id null) or updates a rule after checking it: no rule over a published page, no duplicates, no
     * loops; a destination that is itself redirected is followed to its end, and rules that pointed at this
     * source are pointed past it, so visitors never go through a chain.
     * @param array<string,mixed> $in source, match_type, target_type, target, target_page_id, code, append_rest, note
     * @return array{0: ?int, 1: list<string>, 2: list<string>} id, errors, notices
     */
    public function save(array $in, ?int $id, ?int $userId, string $origin): array
    {
        $str = static fn(string $k): string => is_scalar($in[$k] ?? null) ? (string)$in[$k] : '';
        $match = $str('match_type') === 'prefix' ? 'prefix' : 'exact';
        [$source, $error] = self::normalizeSource($str('source'), $match);
        $errors = $error !== null ? [$error] : [];
        $code = (int)$str('code');
        $type = $code === 410 ? 'gone' : $str('target_type');
        $pageId = ctype_digit($str('target_page_id')) && (int)$str('target_page_id') > 0 ? (int)$str('target_page_id') : null;
        [$type, $pageId, $target, $error] = $this->normalizeTarget($type, $str('target'), $pageId);
        if ($error !== null) {
            $errors[] = $error;
        }
        if ($type !== 'gone' && !in_array($code, [301, 302], true)) {
            $code = 301;
        }
        $appendRest = $match === 'prefix' && in_array($type, ['path', 'url'], true) && in_array($str('append_rest'), ['1', 'true', 'on'], true) ? 1 : 0;
        $notices = [];

        if ($errors === [] && $source !== null) {
            $existing = $this->app->db()->value('SELECT id FROM {redirects} WHERE source = ? AND match_type = ?' . ($id !== null ? ' AND id <> ?' : ''), $id !== null ? [$source, $match, $id] : [$source, $match]);
            if ($existing !== null && $existing !== false) {
                $errors[] = PanelText::t('Esiste già un redirect da {source}.', ['source' => $source]);
            }
            $sourcePath = explode('?', $source, 2)[0];
            if ($match === 'exact' && ($sourcePath !== '/' || !str_contains($source, '?')) && $this->publishedPageAt($sourcePath) !== null) {
                $errors[] = PanelText::t('A {path} c\'è una pagina pubblicata: le pagine hanno la precedenza, il redirect non scatterebbe mai.', ['path' => $sourcePath]);
            }
            if ($id === null && $this->count() >= self::MAX_RULES) {
                $errors[] = PanelText::t('Troppi redirect (al massimo {n}).', ['n' => self::MAX_RULES]);
            }
        }
        if ($errors === [] && $source !== null && $type === 'path' && $target !== null) {
            [$type, $pageId, $target, $code, $chainError, $followed] = $this->followChain($source, $match, $id, $type, $pageId, $target, $code);
            if ($chainError !== null) {
                $errors[] = $chainError;
            } elseif ($followed) {
                $notices[] = PanelText::t('La destinazione era a sua volta reindirizzata: il redirect porta direttamente alla meta finale.');
            }
        }
        if ($errors !== [] || $source === null) {
            return [null, $errors, []];
        }

        $now = $this->app->db()->now();
        $previous = $id !== null ? $this->find($id) : null;
        $row = [
            'source' => $source, 'match_type' => $match, 'target_type' => $type, 'target_page_id' => $pageId, 'target' => $target,
            'code' => $type === 'gone' ? 410 : $code, 'append_rest' => $appendRest, 'note' => mb_substr(trim($str('note')), 0, 255) ?: null,
            'updated_at' => $now,
        ];
        if ($id === null) {
            $id = $this->app->db()->insert('redirects', $row + ['origin' => array_key_exists($origin, self::ORIGINS) ? $origin : 'manual', 'user_id' => $userId, 'created_at' => $now]);
        } else {
            $this->app->db()->update('redirects', $row, ['id' => $id]);
        }
        // With the rule in place, follow every address it can affect like a browser would: its own source (or a
        // sample under a prefix) and the rules whose destination it now intercepts. A loop undoes the save.
        $loop = $this->loopsAfterSave($source, $match);
        if ($loop !== null) {
            if ($previous === null) {
                $this->delete($id);
            } else {
                $restore = $previous;
                unset($restore['id']);
                $this->app->db()->update('redirects', $restore, ['id' => $id]);
            }
            return [null, [$loop], []];
        }
        $repointed = $match === 'exact' && !str_contains($source, '?') ? $this->repointIncoming($source, $id) : 0;
        if ($repointed > 0) {
            $notices[] = $repointed === 1
                ? PanelText::t('Un redirect che portava a {source} ora va direttamente alla nuova destinazione.', ['source' => $source])
                : PanelText::t('{n} redirect che portavano a {source} ora vanno direttamente alla nuova destinazione.', ['n' => $repointed, 'source' => $source]);
        }
        return [$id, [], $notices];
    }

    public function delete(int $id): bool
    {
        return $this->app->db()->delete('redirects', ['id' => $id]) > 0;
    }

    /**
     * A published page changed address: the old one now leads to the page (by id). Returns the rule's id.
     */
    public function forSlugChange(string $oldSlug, string $newSlug, int $pageId, ?int $userId): ?int
    {
        $db = $this->app->db();
        [$old] = self::normalizeSource('/' . $oldSlug);
        [$new] = self::normalizeSource('/' . $newSlug);
        if ($old === null || $old === $new) {
            return null;
        }
        // The page now lives at the new address: an old rule from there would never fire again.
        if ($new !== null) {
            $db->run("DELETE FROM {redirects} WHERE source = ? AND match_type = 'exact'", [$new]);
        }
        $now = $db->now();
        $existing = $db->value("SELECT id FROM {redirects} WHERE source = ? AND match_type = 'exact'", [$old]);
        $row = ['target_type' => 'page', 'target_page_id' => $pageId, 'target' => null, 'code' => 301, 'append_rest' => 0, 'updated_at' => $now];
        if ($existing !== null && $existing !== false) {
            $id = (int)$existing;
            $db->update('redirects', $row + ['origin' => 'slug'], ['id' => $id]);
        } else {
            $id = $db->insert('redirects', $row + ['source' => $old, 'match_type' => 'exact', 'origin' => 'slug', 'note' => null, 'user_id' => $userId, 'created_at' => $now]);
        }
        $this->repointIncoming($old, $id);
        return $id;
    }

    /**
     * A page is being deleted. $choice: 'none' (its address becomes a 404), 'page' ($toPageId), 'gone' (410).
     * Rules that led to the page follow the same choice. Returns the id of the rule created for its address.
     */
    public function forDeletedPage(int $pageId, string $slug, bool $wasPublished, string $choice, ?int $toPageId, ?int $userId): ?int
    {
        $db = $this->app->db();
        $now = $db->now();
        if ($choice === 'page' && ($toPageId === null || $toPageId === $pageId || $this->app->pages()->find($toPageId) === null)) {
            $choice = 'none';
        }
        if ($choice === 'none') {
            return null;
        }
        $target = $choice === 'page' ? ['target_type' => 'page', 'target_page_id' => $toPageId, 'target' => null, 'code' => 301]
            : ['target_type' => 'gone', 'target_page_id' => null, 'target' => null, 'code' => 410];
        $db->update('redirects', $target + ['append_rest' => 0, 'updated_at' => $now], ['target_page_id' => $pageId]);
        [$source] = self::normalizeSource('/' . $slug);
        if (!$wasPublished || $source === null) {
            return null;
        }
        $existing = $db->value("SELECT id FROM {redirects} WHERE source = ? AND match_type = 'exact'", [$source]);
        if ($existing !== null && $existing !== false) {
            $db->update('redirects', $target + ['origin' => 'delete', 'updated_at' => $now], ['id' => (int)$existing]);
            return (int)$existing;
        }
        return $db->insert('redirects', $target + [
            'source' => $source, 'match_type' => 'exact', 'append_rest' => 0, 'origin' => 'delete', 'note' => null,
            'user_id' => $userId, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    // ---- CSV ---------------------------------------------------------------

    public function exportCsv(): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            return '';
        }
        fputcsv($out, ['da', 'a', 'codice', 'corrispondenza', 'aggiungi_resto', 'nota'], ';', '"', '');
        foreach ($this->all('', self::MAX_RULES) as $r) {
            $to = match ((string)$r['target_type']) {
                'page' => $r['page_slug'] !== null ? $this->pagePath((string)$r['page_slug']) : '',
                'gone' => '',
                default => (string)$r['target'],
            };
            fputcsv($out, [(string)$r['source'], $to, (string)$r['code'], $r['match_type'] === 'prefix' ? 'prefisso' : 'esatta', (int)$r['append_rest'] === 1 ? 'si' : 'no', self::csvSafe((string)($r['note'] ?? ''))], ';', '"', '');
        }
        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);
        return "\xEF\xBB\xBF" . $csv;
    }

    /**
     * Imports "da;a;codice;corrispondenza;aggiungi_resto;nota" (header optional, ";" or ","). A destination
     * that is the address of an existing page becomes a link to that page. Existing sources are updated.
     * @return array{created:int, updated:int, errors:list<string>}
     */
    public function importCsv(string $csv, ?int $userId, bool $allowExternal = false): array
    {
        return $this->app->db()->transaction(fn(): array => $this->importRows($csv, $userId, $allowExternal));
    }

    /** @return array{created:int, updated:int, errors:list<string>} */
    private function importRows(string $csv, ?int $userId, bool $allowExternal): array
    {
        $report = ['created' => 0, 'updated' => 0, 'errors' => []];
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $lines = preg_split('/\r\n|\n|\r/', $csv) ?: [];
        $first = (string)($lines[0] ?? '');
        $delimiter = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
        $n = 0;
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cols = str_getcsv($line, $delimiter, '"', '');
            $from = trim((string)($cols[0] ?? ''));
            if ($i === 0 && in_array(mb_strtolower($from), ['da', 'from', 'source', 'origine'], true)) {
                continue;
            }
            if (++$n > self::IMPORT_MAX_ROWS) {
                $report['errors'][] = PanelText::t('Importate solo le prime {n} righe.', ['n' => self::IMPORT_MAX_ROWS]);
                break;
            }
            $to = trim((string)($cols[1] ?? ''));
            $code = (int)trim((string)($cols[2] ?? '301'));
            $match = in_array(mb_strtolower(trim((string)($cols[3] ?? ''))), ['prefisso', 'prefix', 'inizia con'], true) ? 'prefix' : 'exact';
            $in = [
                'source' => $from, 'match_type' => $match, 'code' => (string)($code ?: 301),
                'append_rest' => in_array(mb_strtolower(trim((string)($cols[4] ?? ''))), ['si', 'sì', 'yes', '1', 'true'], true) ? '1' : '0',
                'note' => (string)($cols[5] ?? ''),
            ];
            if ($code === 410 || $to === '') {
                $in['code'] = '410';
                $in['target_type'] = 'gone';
            } elseif (preg_match('#^https?://#i', $to) === 1) {
                if (!$allowExternal) {
                    if (count($report['errors']) < 20) {
                        $report['errors'][] = PanelText::t('Riga {n} ({source}): porta a un altro sito; per importarla spunta la conferma delle destinazioni esterne.', ['n' => $i + 1, 'source' => mb_substr($from, 0, 60)]);
                    }
                    continue;
                }
                $in['target_type'] = 'url';
                $in['target'] = $to;
            } else {
                $page = $this->pageAt($to);
                $in += $page !== null ? ['target_type' => 'page', 'target_page_id' => (string)$page] : ['target_type' => 'path', 'target' => $to];
            }
            [$source] = self::normalizeSource($from, $match);
            $existing = $source !== null ? $this->app->db()->value('SELECT id FROM {redirects} WHERE source = ? AND match_type = ?', [$source, $match]) : null;
            $existingId = $existing !== null && $existing !== false ? (int)$existing : null;
            [$id, $errors] = $this->save($in, $existingId, $userId, 'import');
            if ($id === null) {
                if (count($report['errors']) < 20) {
                    $report['errors'][] = PanelText::t('Riga {n} ({source}): {errors}', ['n' => $i + 1, 'source' => mb_substr($from, 0, 60), 'errors' => implode(' ', $errors)]);
                }
                continue;
            }
            $report[$existingId !== null ? 'updated' : 'created']++;
        }
        return $report;
    }

    // ---- internals ---------------------------------------------------------

    /** Public path of a page ("/" for the home page). */
    public function pagePath(string $slug): string
    {
        return $slug === $this->app->settings()->get('home_slug', 'home') ? '/' : '/' . $slug;
    }

    /**
     * Follows a request through the rules as a browser would (pages win, the home only takes rules with
     * parameters). Null when it ends somewhere; a message when it loops or keeps going.
     * @param array<array-key,mixed> $query
     */
    public function trace(string $path, array $query): ?string
    {
        $seen = [];
        $site = rtrim($this->app->settings()->get('site_url', ''), '/');
        $siteHost = $site !== '' ? strtolower((string)parse_url($site, PHP_URL_HOST)) : '';
        for ($hop = 0; $hop <= self::MAX_HOPS; $hop++) {
            $path = '/' . ltrim(preg_replace('#/+#', '/', $path) ?? $path, '/');
            if (strlen($path) > 1) {
                $path = rtrim($path, '/');
            }
            $key = mb_strtolower($path) . '?' . self::normalizeQuery($query);
            if (isset($seen[$key])) {
                return PanelText::t('Questo redirect formerebbe un ciclo: un indirizzo riporterebbe a sé stesso.');
            }
            $seen[$key] = true;
            if ($path === '/') {
                $rule = $query !== [] ? $this->match('/', $query) : null;
                if ($rule === null || !str_contains((string)$rule['source'], '?')) {
                    return null;
                }
            } else {
                if ($this->publishedPageAt(mb_strtolower($path)) !== null) {
                    return null;
                }
                $rule = $this->match($path, $query);
                if ($rule === null) {
                    return null;
                }
            }
            $to = $this->resolve($rule, $path, $query);
            if ($to === null || $to[0] === 'gone' || $to[0] === 'page') {
                return null;
            }
            $dest = (string)$to[1];
            if ($to[0] === 'url') {
                // An "external" address on this very site is followed too.
                $host = strtolower((string)parse_url($dest, PHP_URL_HOST));
                if ($siteHost === '' || $host !== $siteHost) {
                    return null;
                }
                $dest = (string)(parse_url($dest, PHP_URL_PATH) ?? '/') . (($q = parse_url($dest, PHP_URL_QUERY)) !== null && $q !== false ? '?' . $q : '');
            }
            [$base, $qs] = array_pad(explode('?', $dest, 2), 2, '');
            $path = rawurldecode($base === '' ? '/' : $base);
            parse_str($qs, $query);
        }
        return PanelText::t('Questo redirect creerebbe una catena senza fine (l\'indirizzo continuerebbe a cambiare).');
    }

    /** The addresses a just-saved rule can affect, traced. Null when none loops. */
    private function loopsAfterSave(string $source, string $match): ?string
    {
        [$path, $qs] = array_pad(explode('?', $source, 2), 2, '');
        parse_str($qs, $query);
        $starts = [[$path, $query]];
        if ($match === 'prefix') {
            $starts[] = [$path . '/x', []];
            $starts[] = [$path . '/x/y', []];
        }
        // Rules whose destination falls on (or under) this source now pass through it.
        $like = self::likeEscape($path) . '%';
        foreach ($this->app->db()->fetchAll("SELECT source, target FROM {redirects} WHERE target_type IN ('path', 'url') AND LOWER(target) LIKE ? ESCAPE '!' LIMIT 200", ['%' . $like]) as $r) {
            [$p, $q] = array_pad(explode('?', (string)$r['source'], 2), 2, '');
            parse_str($q, $rq);
            $starts[] = [$p, $rq];
            $starts[] = [$p . '/x', []];
        }
        foreach ($starts as [$p, $q]) {
            $loop = $this->trace($p, $q);
            if ($loop !== null) {
                return $loop;
            }
        }
        return null;
    }

    /**
     * Follows an internal destination through other rules to its end, refusing loops.
     * @return array{0:string, 1:?int, 2:?string, 3:int, 4:?string, 5:bool} type, page id, target, code, error, followed
     */
    private function followChain(string $source, string $match, ?int $id, string $type, ?int $pageId, string $target, int $code): array
    {
        $followed = false;
        for ($hop = 0; $hop <= self::MAX_HOPS; $hop++) {
            if ($hop === self::MAX_HOPS) {
                return [$type, $pageId, $target, $code, PanelText::t('La destinazione passa per troppi redirect: semplifica la catena.'), false];
            }
            [$base, $q] = array_pad(explode('?', $target, 2), 2, '');
            [$norm] = self::normalizeSource($base === '' ? '/' : $base);
            $norm ??= mb_strtolower($base);
            [$withQuery] = self::normalizeSource($target);
            if ($norm === $source || $withQuery === $source || ($match === 'prefix' && str_starts_with($norm . '/', $source . '/'))) {
                return [$type, $pageId, $target, $code, PanelText::t('La destinazione riporta all\'indirizzo di partenza: creerebbe un ciclo.'), false];
            }
            if ($this->publishedPageAt($norm) !== null) {
                break;
            }
            parse_str($q, $query);
            $next = $this->match($base === '' ? '/' : $base, $query, $id);
            $to = $next !== null ? $this->resolve($next, $base === '' ? '/' : $base, $query) : null;
            if ($to === null) {
                break;
            }
            $followed = true;
            if ($to[0] !== 'path') {
                return [$to[0], $to[0] === 'page' ? (int)$to[1] : null, $to[0] === 'url' ? (string)$to[1] : null, $to[0] === 'gone' ? 410 : $code, null, true];
            }
            $target = (string)$to[1];
        }
        return ['path', null, $target, $code, null, $followed];
    }

    /** Rules that led to $source (internal paths) now lead where $source leads, unless that would loop. */
    private function repointIncoming(string $source, int $ruleId): int
    {
        $rule = $this->find($ruleId);
        if ($rule === null) {
            return 0;
        }
        $finalPath = $rule['target_type'] === 'path' ? self::normalizeSource(explode('?', (string)$rule['target'], 2)[0])[0] : null;
        $count = 0;
        $candidates = $this->app->db()->fetchAll(
            "SELECT id, source, code, target FROM {redirects} WHERE target_type = 'path' AND id <> ? AND LOWER(target) LIKE ? ESCAPE '!'",
            [$ruleId, self::likeEscape($source) . '%']
        );
        foreach ($candidates as $r) {
            if (self::normalizeSource(explode('?', (string)$r['target'], 2)[0])[0] !== $source || $r['source'] === $finalPath) {
                continue;
            }
            $this->app->db()->update('redirects', [
                'target_type' => $rule['target_type'], 'target_page_id' => $rule['target_page_id'], 'target' => $rule['target'],
                'code' => $rule['target_type'] === 'gone' ? 410 : (int)$r['code'], 'updated_at' => $this->app->db()->now(),
            ], ['id' => (int)$r['id']]);
            $count++;
        }
        return $count;
    }

    /** Id of the published page served at a normalized path, or null. */
    private function publishedPageAt(string $path): ?int
    {
        $slug = $path === '/' ? $this->app->settings()->get('home_slug', 'home') : ltrim($path, '/');
        $id = $this->app->db()->value("SELECT id FROM {pages} WHERE slug = ? AND status = 'published'", [$slug]);
        return $id !== null && $id !== false ? (int)$id : null;
    }

    /** Id of any page (published or not) at a typed path, for imports. */
    private function pageAt(string $path): ?int
    {
        $path = trim(explode('?', $path, 2)[0]);
        $slug = $path === '/' || $path === '' ? $this->app->settings()->get('home_slug', 'home') : mb_strtolower(trim($path, '/'));
        $id = $this->app->db()->value('SELECT id FROM {pages} WHERE slug = ?', [$slug]);
        return $id !== null && $id !== false ? (int)$id : null;
    }

    /**
     * Percent-encodes whatever a Location header should not carry raw.
     * @psalm-taint-escape header
     */
    private static function safeLocation(string $url): string
    {
        return preg_replace_callback('/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/', static fn(array $m): string => rawurlencode($m[0]), $url) ?? '';
    }

    private static function likeEscape(string $v): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $v);
    }

    private static function csvSafe(string $v): string
    {
        return $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $v : $v;
    }
}
