<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;
use Aktora\I18n\PanelText;
use Aktora\Notify\Email;
use Aktora\Pages\PageRepository;
use Aktora\Users\Roles;

/**
 * "Link rotti": collects the links of the published pages and fragments, then checks them a few at a time (shared
 * hosting cuts long requests): links to this site against the database (pages, media, redirects, anchors), links to
 * other sites with LinkProbe. A run starts from the panel ("Controlla ora", the browser asks for the steps) or by
 * itself once a week (steps after admin requests, or `bin/aktora links:check`); a weekly run emails the
 * administrators only about links that broke since they were last told.
 */
final class LinkChecker
{
    public const EVERY_DAYS = 7;
    /** Links with a broken result: an unfinished run older than this starts over. */
    private const STALE_RUN = 6 * 3600;
    private const SKIP_SCHEMES = '/^(mailto|tel|sms|javascript|data|blob|about|file|ftp|whatsapp|skype|geo):/i';
    private const ATTRIBUTES = ['a' => 'href', 'img' => 'src', 'iframe' => 'src', 'source' => 'src', 'video' => 'src', 'audio' => 'src', 'embed' => 'src'];
    /** Pages and fragments larger than this are not read (their links are not checked). */
    private const HTML_MAX = 2_000_000;
    private const LINKS_MAX = 5000;

    private ?LinkProbe $probe;

    public function __construct(private App $app, ?LinkProbe $probe = null)
    {
        $this->probe = $probe;
    }

    /** @return array{running: bool, trigger: string, started_at: ?string, finished_at: ?string, total: int, done: int, truncated: bool} */
    public function state(): array
    {
        $raw = json_decode($this->app->settings()->get('link_check', ''), true);
        $raw = is_array($raw) ? $raw : [];
        return [
            'running' => ($raw['running'] ?? false) === true,
            'trigger' => is_string($raw['trigger'] ?? null) ? $raw['trigger'] : 'manual',
            'started_at' => is_string($raw['started_at'] ?? null) ? $raw['started_at'] : null,
            'finished_at' => is_string($raw['finished_at'] ?? null) ? $raw['finished_at'] : null,
            'total' => (int)($raw['total'] ?? 0),
            'done' => (int)($raw['done'] ?? 0),
            'truncated' => ($raw['truncated'] ?? false) === true,
        ];
    }

    /** @param array<string,mixed> $state */
    private function saveState(array $state): void
    {
        $this->app->settings()->set('link_check', (string)json_encode($state));
    }

    // ---- collecting ------------------------------------------------------------------------------------------

    /** Starts a run: every link of the published site, each to be checked once (the results of the last run stay visible until then). */
    public function start(string $trigger): void
    {
        $db = $this->app->db();
        $found = [];
        $add = function (string $html, string $type, int $id, string $ownSlug) use (&$found): void {
            foreach ($this->linksIn($html, $ownSlug) as $url) {
                if (count($found) >= self::LINKS_MAX && !isset($found[$url])) {
                    return;
                }
                $found[$url][$type . ':' . $id] = [$type, $id];
            }
        };
        foreach ($db->fetchAll("SELECT id, slug, LENGTH(html) AS len FROM {pages} WHERE status = 'published' ORDER BY id") as $p) {
            if ((int)$p['len'] <= self::HTML_MAX) {
                $add((string)$db->value('SELECT html FROM {pages} WHERE id = ?', [(int)$p['id']]), 'page', (int)$p['id'], (string)$p['slug']);
            }
        }
        // Only fragments the published site shows (automatically or with their tag): a link in a fragment nobody
        // uses is no broken link of the site, and checking it would just send requests for nothing.
        foreach ($db->fetchAll('SELECT id, snippet_key, html FROM {snippets} ORDER BY id') as $s) {
            if (strlen((string)$s['html']) <= self::HTML_MAX && $this->app->snippets()->referencingPublishedPages((string)$s['snippet_key']) !== []) {
                $add((string)$s['html'], 'snippet', (int)$s['id'], '');
            }
        }
        $db->transaction(function () use ($db, $found): void {
            $db->run('DELETE FROM {link_sources}');
            $keep = [];
            foreach ($found as $url => $sources) {
                $url = (string)$url;
                $hash = hash('sha256', $url);
                $row = $db->fetch('SELECT id FROM {link_checks} WHERE url_hash = ?', [$hash]);
                if ($row === null) {
                    $id = $db->insert('link_checks', ['url_hash' => $hash, 'url' => $url, 'external' => self::isExternalKey($url) ? 1 : 0, 'state' => 'pending']);
                } else {
                    $id = (int)$row['id'];
                    $db->run("UPDATE {link_checks} SET state = 'pending' WHERE id = ?", [$id]);
                }
                $keep[$id] = true;
                foreach ($sources as [$type, $sid]) {
                    $db->insert('link_sources', ['link_id' => $id, 'source_type' => $type, 'source_id' => $sid]);
                }
            }
            // Links no longer anywhere on the site are forgotten (with their "ignored" mark).
            foreach (array_column($db->fetchAll('SELECT id FROM {link_checks}'), 'id') as $id) {
                if (!isset($keep[(int)$id])) {
                    $db->run('DELETE FROM {link_checks} WHERE id = ?', [(int)$id]);
                }
            }
        });
        $this->saveState([
            'running' => true, 'trigger' => $trigger === 'auto' ? 'auto' : 'manual', 'started_at' => $db->now(), 'finished_at' => $this->state()['finished_at'],
            'total' => count($found), 'done' => 0, 'truncated' => count($found) >= self::LINKS_MAX,
        ]);
    }

    /**
     * The links of one page or fragment, as keys: "/path#anchor" for this site, the full address for other sites.
     * @return list<string>
     */
    public function linksIn(string $html, string $ownSlug): array
    {
        if (trim($html) === '' || !mb_check_encoding($html, 'UTF-8')) {
            return [];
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
            return [];
        }
        $out = [];
        foreach (self::ATTRIBUTES as $tag => $attr) {
            foreach ($doc->getElementsByTagName($tag) as $el) {
                $key = $this->normalize(trim($el->getAttribute($attr)), $ownSlug);
                if ($key !== null) {
                    $out[$key] = true;
                }
            }
        }
        return array_keys($out);
    }

    /** A link as stored, or null when there is nothing to check (mail, phone, scripts, empty anchors, the panel). */
    private function normalize(string $href, string $ownSlug): ?string
    {
        $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (
            $href === '' || $href === '#' || strlen($href) > 2000 || preg_match(self::SKIP_SCHEMES, $href) === 1 || preg_match('/[\x00-\x1F\x7F]/', $href) === 1
            || str_contains($href, '{{') || str_contains($href, '<?')
        ) {
            return null;
        }
        if (str_starts_with($href, '#')) {
            // An anchor of the page itself: checked against that page (fragments are on many pages: skipped).
            return $ownSlug !== '' && $href !== '#top' ? '/' . ($ownSlug === $this->homeSlug() ? '' : $ownSlug) . $href : null;
        }
        if (str_starts_with($href, '//')) {
            $href = 'https:' . $href;
        }
        if (preg_match('#^https?://#i', $href) === 1) {
            $p = parse_url($href);
            if (!is_array($p) || !isset($p['host'])) {
                return $href;
            }
            if (!$this->isOwnHost(strtolower($p['host']))) {
                return (string)preg_replace('/#.*$/', '', $href);
            }
            $href = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '') . (isset($p['fragment']) ? '#' . $p['fragment'] : '');
        } elseif (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $href) === 1) {
            return null;
        } elseif (!str_starts_with($href, '/')) {
            // Relative to the page's own address.
            $base = $ownSlug !== '' && $ownSlug !== $this->homeSlug() ? '/' . (str_contains($ownSlug, '/') ? substr($ownSlug, 0, (int)strrpos($ownSlug, '/') + 1) : '') : '/';
            $href = $base . $href;
        }
        $base = rtrim($this->app->url('/'), '/');
        if ($base !== '' && str_starts_with($href, $base . '/')) {
            $href = substr($href, strlen($base));
        }
        if (str_starts_with($href, '/admin') || str_starts_with($href, '/oauth') || str_starts_with($href, '/mcp')) {
            return null;
        }
        return $href;
    }

    private function homeSlug(): string
    {
        return $this->app->settings()->get('home_slug', 'home');
    }

    private function isOwnHost(string $host): bool
    {
        $strip = static fn(string $h): string => str_starts_with($h, 'www.') ? substr($h, 4) : $h;
        $own = [];
        $site = parse_url($this->app->settings()->get('site_url', ''), PHP_URL_HOST);
        if (is_string($site)) {
            $own[] = $strip(strtolower($site));
        }
        $req = $this->app->request();
        if ($req !== null) {
            $own[] = $strip(strtolower(explode(':', $req->header('host') ?? $req->host)[0]));
        }
        return in_array($strip($host), $own, true);
    }

    private static function isExternalKey(string $key): bool
    {
        return preg_match('#^https?://#i', $key) === 1;
    }

    // ---- checking --------------------------------------------------------------------------------------------

    /**
     * Checks pending links for at most $seconds (one request to another site can take ~20 s at worst, so a step may
     * run a little longer). Finishes the run when nothing is left.
     * @return array{running: bool, total: int, done: int, busy: bool}
     */
    public function step(float $seconds = 8.0): array
    {
        $state = $this->state();
        if (!$state['running']) {
            return ['running' => false, 'total' => $state['total'], 'done' => $state['done'], 'busy' => false];
        }
        $dir = $this->app->storageDir() . '/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $lock = @fopen($dir . '/linkcheck.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['running' => true, 'total' => $state['total'], 'done' => $state['done'], 'busy' => true];
        }
        try {
            $db = $this->app->db();
            $until = microtime(true) + $seconds;
            // Links to this site first (no waiting), then the others.
            $rows = $db->fetchAll("SELECT id, url, external, state, broken_since FROM {link_checks} WHERE state = 'pending' ORDER BY external ASC, id ASC LIMIT 500");
            foreach ($rows as $r) {
                if ((int)$r['external'] === 1 && microtime(true) >= $until) {
                    break;
                }
                $result = (int)$r['external'] === 1 ? $this->probe()->check((string)$r['url']) : $this->checkInternal((string)$r['url']);
                $now = $db->now();
                $broken = $result['state'] === 'broken';
                // Still broken: keeps "already told". Newly broken, or fixed: to be told again next time it breaks.
                // notified comes before broken_since: MySQL evaluates SET left to right on the new values.
                $db->run(
                    'UPDATE {link_checks} SET notified = CASE WHEN ? = 1 AND broken_since IS NOT NULL THEN notified ELSE 0 END, state = ?, detail = ?, checked_at = ?, broken_since = ? WHERE id = ?',
                    [$broken ? 1 : 0, $result['state'], mb_substr($result['detail'], 0, 191), $now, $broken ? ($r['broken_since'] ?? $now) : null, (int)$r['id']]
                );
            }
            $left = (int)$db->value("SELECT COUNT(*) FROM {link_checks} WHERE state = 'pending'");
            $state['done'] = max(0, $state['total'] - $left);
            if ($left === 0) {
                $state['running'] = false;
                $state['finished_at'] = $db->now();
                $this->saveState($state);
                $this->finished($state['trigger']);
            } else {
                $this->saveState($state);
            }
            return ['running' => $left > 0, 'total' => $state['total'], 'done' => $state['done'], 'busy' => false];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function probe(): LinkProbe
    {
        return $this->probe ??= new LinkProbe();
    }

    /**
     * A link to this site, answered from the database as the site would answer it.
     * @return array{state: 'ok'|'broken'|'warning', detail: string}
     */
    public function checkInternal(string $key): array
    {
        $fragment = '';
        if (($hashPos = strpos($key, '#')) !== false) {
            $fragment = rawurldecode(substr($key, $hashPos + 1));
            $key = substr($key, 0, $hashPos);
        }
        $query = [];
        if (($qPos = strpos($key, '?')) !== false) {
            parse_str(substr($key, $qPos + 1), $query);
            $key = substr($key, 0, $qPos);
        }
        $path = rawurldecode($key === '' ? '/' : $key);
        $pages = $this->app->pages();
        $page = null;
        if ($path === '/') {
            $page = $pages->findPublishedBySlug($this->homeSlug());
        } elseif (preg_match('#^/media/(\d+)/[^/]+$#', $path, $m) === 1) {
            $media = $this->app->mediaRepo()->find((int)$m[1]);
            $file = $media !== null ? $this->app->media()->absolutePath((string)$media['filename']) : null;
            if ($media === null || $file === null || !is_file($file)) {
                return ['state' => 'broken', 'detail' => 'file non trovato nei Media'];
            }
            return $media['visibility'] === 'public' ? ['state' => 'ok', 'detail' => 'file'] : ['state' => 'broken', 'detail' => 'file privato: i visitatori non lo vedono'];
        } elseif (in_array($path, ['/sitemap.xml', '/robots.txt'], true)) {
            return ['state' => 'ok', 'detail' => 'file del sito'];
        } elseif ($path === '/cerca' && $this->app->tools()->enabled('search')) {
            return ['state' => 'ok', 'detail' => 'ricerca'];
        } elseif (in_array($path, ['/llms.txt', '/llms-full.txt'], true)) {
            return $this->app->llms()->available() ? ['state' => 'ok', 'detail' => 'file del sito'] : ['state' => 'broken', 'detail' => 'llms.txt non è pubblicato'];
        } elseif (str_starts_with($path, '/assets/') || str_starts_with($path, '/plugins/')) {
            $file = realpath($this->app->rootDir() . '/public' . $path);
            $root = realpath($this->app->rootDir() . '/public');
            return $file !== false && $root !== false && str_starts_with($file, $root . DIRECTORY_SEPARATOR) && is_file($file) ? ['state' => 'ok', 'detail' => 'file'] : ['state' => 'broken', 'detail' => 'file non trovato'];
        } else {
            $slug = trim($path, '/');
            if (str_ends_with($slug, '/feed.xml')) {
                $section = substr($slug, 0, -9);
                return PageRepository::isValidSlug($section) && $pages->findPublishedBySlug($section) !== null ? ['state' => 'ok', 'detail' => 'feed'] : ['state' => 'broken', 'detail' => 'feed non trovato'];
            }
            $page = PageRepository::isValidSlug($slug) ? $pages->findPublishedBySlug($slug) : null;
        }
        if ($page === null) {
            $rule = $this->app->redirects()->match($path, $query);
            if ($rule !== null) {
                return $rule['target_type'] === 'gone'
                    ? ['state' => 'broken', 'detail' => 'indirizzo eliminato (410)']
                    : ($this->app->redirects()->location($rule, $path, $query) !== null
                        ? ['state' => 'warning', 'detail' => 'reindirizzato: meglio puntare al nuovo indirizzo']
                        : ['state' => 'broken', 'detail' => 'reindirizzato a una pagina che non è online']);
            }
            $draft = $path !== '/' ? $pages->findBySlug(trim($path, '/')) : null;
            return ['state' => 'broken', 'detail' => $draft !== null ? 'pagina non pubblicata' : 'pagina non trovata (404)'];
        }
        if ($fragment !== '' && !self::hasAnchor((string)$page['html'], $fragment)) {
            // Anchors can also come from fragments or scripts (the table of contents makes them): not certain.
            return ['state' => 'warning', 'detail' => 'ancora "#' . mb_substr($fragment, 0, 60) . '" non trovata nella pagina'];
        }
        return ['state' => 'ok', 'detail' => 'pagina'];
    }

    private static function hasAnchor(string $html, string $fragment): bool
    {
        $q = preg_quote(htmlspecialchars($fragment, ENT_QUOTES, 'UTF-8'), '/');
        return preg_match('/\s(id|name)\s*=\s*(["\']?)' . $q . '\2(\s|>|\/)/i', $html) === 1;
    }

    // ---- after a run -----------------------------------------------------------------------------------------

    /** A weekly run tells the administrators about links broken since the last email; a manual one counts as seen. */
    private function finished(string $trigger): void
    {
        $db = $this->app->db();
        if ($trigger !== 'auto') {
            $db->run("UPDATE {link_checks} SET notified = 1 WHERE state = 'broken'");
            return;
        }
        $new = $db->fetchAll("SELECT id, url, detail FROM {link_checks} WHERE state = 'broken' AND ignored = 0 AND notified = 0 ORDER BY id LIMIT 200");
        if ($new === []) {
            return;
        }
        $db->run("UPDATE {link_checks} SET notified = 1 WHERE state = 'broken'");
        if (($this->app->tools()->config('links')['email'] ?? true) !== true) {
            return;
        }
        // One email per language, each in the language of its administrators.
        $to = [];
        $total = 0;
        foreach ($this->app->users()->all() as $u) {
            if ($u['status'] === 'active' && Roles::can((string)$u['role'], 'manage_settings')) {
                $to[App::panelLanguageOf($u, $this->app->settings())][] = mb_strtolower((string)$u['email']);
                $total++;
            }
        }
        if ($to === []) {
            return;
        }
        $clean = static fn(string $v): string => trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v));
        $site = $clean($this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME));
        $found = [];
        foreach (array_slice($new, 0, 20) as $l) {
            $where = array_map(static fn(array $s): string => $s['title'], $this->sourcesOf((int)$l['id']));
            $found[] = [$clean(mb_substr((string)$l['url'], 0, 300)), (string)$l['detail'], $where !== [] ? $clean(implode(', ', array_slice($where, 0, 3))) : ''];
        }
        $n = count($new);
        $batches = [];
        foreach ($to as $lang => $addresses) {
            $batches[] = PanelText::inLanguage($lang, function () use ($found, $n, $site, $clean, $addresses): array {
                $items = [];
                foreach ($found as [$url, $detail, $where]) {
                    $items[] = $url . ' — ' . $clean(self::detailLabel($detail)) . ($where !== '' ? ' ' . PanelText::t('(in: {pages})', ['pages' => $where]) : '');
                }
                if ($n > 20) {
                    $items[] = PanelText::t('… e altri {count}.', ['count' => $n - 20]);
                }
                $title = $n === 1 ? PanelText::t('1 link rotto nuovo') : PanelText::t('{count} link rotti nuovi', ['count' => $n]);
                $body = (new Email(PanelText::t('Controllo link rotti'), $title))
                    ->status('warn', PanelText::t('Da correggere'))
                    ->para($n === 1
                        ? PanelText::t('Il controllo settimanale dei link di {site} ha trovato un link rotto nuovo.', ['site' => $site])
                        : PanelText::t('Il controllo settimanale dei link di {site} ha trovato {count} link rotti nuovi.', ['site' => $site, 'count' => $n]))
                    ->items($items)
                    ->button(PanelText::t('Apri i link rotti'), $this->app->panelLink('/admin/links'))
                    ->note(PanelText::t('Per i link già segnalati non arriveranno altre email.'))
                    ->footer(PanelText::t('Il controllo si spegne in Strumenti → Controllo link rotti.'));
                return [$addresses, '[' . $site . '] ' . ($n === 1 ? PanelText::t('1 link rotto nuovo') : PanelText::t('{count} link rotti nuovi', ['count' => $n])), $body];
            });
        }
        $this->app->defer(function () use ($batches, $total): void {
            $mailer = $this->app->mailer()->withTimeout(10);
            $sent = 0;
            foreach ($batches as [$addresses, $subject, $body]) {
                foreach ($addresses as $address) {
                    if ($mailer->send([$address], $subject, $body)) {
                        $sent++;
                    }
                }
            }
            $this->app->audit()->record(null, 'notify.broken_links', null, null, 'system', 'aktora', ['sent' => $sent, 'failed' => $total - $sent]);
        });
    }

    /**
     * What is wrong with a link, in the panel's language. The checks store their finding in Italian (also read by
     * the email of new broken links); the panel translates it here, numbers and anchors included.
     */
    public static function detailLabel(string $detail): string
    {
        if (preg_match('/^(pagina non trovata|il sito non permette la verifica|errore del sito) \((\d{3})\)$/D', $detail, $m) === 1) {
            return match ($m[1]) {
                'pagina non trovata' => PanelText::t('pagina non trovata ({status})', ['status' => $m[2]]),
                'il sito non permette la verifica' => PanelText::t('il sito non permette la verifica ({status})', ['status' => $m[2]]),
                default => PanelText::t('errore del sito ({status})', ['status' => $m[2]]),
            };
        }
        if (preg_match('/^risposta (\d+)$/D', $detail, $m) === 1) {
            return PanelText::t('risposta {status}', ['status' => $m[1]]);
        }
        if (preg_match('/^ancora "#(.*)" non trovata nella pagina$/Ds', $detail, $m) === 1) {
            return PanelText::t('ancora "#{anchor}" non trovata nella pagina', ['anchor' => $m[1]]);
        }
        return match ($detail) {
            'indirizzo non controllabile' => PanelText::t('indirizzo non controllabile'),
            'porta o credenziali nell\'indirizzo: non controllato' => PanelText::t('porta o credenziali nell\'indirizzo: non controllato'),
            'dominio inesistente' => PanelText::t('dominio inesistente'),
            'indirizzo interno o riservato: non controllato' => PanelText::t('indirizzo interno o riservato: non controllato'),
            'dominio con caratteri speciali: non controllato' => PanelText::t('dominio con caratteri speciali: non controllato'),
            'reindirizzamento circolare' => PanelText::t('reindirizzamento circolare'),
            'troppi reindirizzamenti' => PanelText::t('troppi reindirizzamenti'),
            'estensione cURL non disponibile sul server' => PanelText::t('estensione cURL non disponibile sul server'),
            'indirizzo non valido' => PanelText::t('indirizzo non valido'),
            'richiesta non avviata' => PanelText::t('richiesta non avviata'),
            'il sito non risponde (tempo scaduto)' => PanelText::t('il sito non risponde (tempo scaduto)'),
            'connessione rifiutata' => PanelText::t('connessione rifiutata'),
            'certificato HTTPS non valido' => PanelText::t('certificato HTTPS non valido'),
            'il sito non risponde' => PanelText::t('il sito non risponde'),
            'file non trovato nei Media' => PanelText::t('file non trovato nei Media'),
            'file privato: i visitatori non lo vedono' => PanelText::t('file privato: i visitatori non lo vedono'),
            'file non trovato' => PanelText::t('file non trovato'),
            'llms.txt non è pubblicato' => PanelText::t('llms.txt non è pubblicato'),
            'feed non trovato' => PanelText::t('feed non trovato'),
            'indirizzo eliminato (410)' => PanelText::t('indirizzo eliminato (410)'),
            'reindirizzato: meglio puntare al nuovo indirizzo' => PanelText::t('reindirizzato: meglio puntare al nuovo indirizzo'),
            'reindirizzato a una pagina che non è online' => PanelText::t('reindirizzato a una pagina che non è online'),
            'pagina non pubblicata' => PanelText::t('pagina non pubblicata'),
            'file del sito' => PanelText::t('file del sito'),
            'ricerca' => PanelText::t('ricerca'),
            'pagina' => PanelText::t('pagina'),
            default => $detail,
        };
    }

    /**
     * Where a link is: title and panel address of each page or fragment.
     * @return list<array{title:string, edit:string, type:string}>
     */
    public function sourcesOf(int $linkId): array
    {
        $out = [];
        foreach (
            $this->app->db()->fetchAll(
                "SELECT s.source_type, s.source_id, p.title AS page_title, n.name AS snippet_name FROM {link_sources} s
             LEFT JOIN {pages} p ON s.source_type = 'page' AND p.id = s.source_id
             LEFT JOIN {snippets} n ON s.source_type = 'snippet' AND n.id = s.source_id
             WHERE s.link_id = ? ORDER BY s.id",
                [$linkId]
            ) as $s
        ) {
            $page = $s['source_type'] === 'page';
            $out[] = [
                'title' => (string)($page ? ($s['page_title'] ?? '#' . $s['source_id']) : PanelText::t('Frammento "{name}"', ['name' => (string)($s['snippet_name'] ?? '#' . $s['source_id'])])),
                'edit' => ($page ? '/admin/pages/' : '/admin/snippets/') . (int)$s['source_id'] . '/edit',
                'type' => $page ? 'page' : 'snippet',
            ];
        }
        return $out;
    }

    /**
     * The results by state, broken first.
     * @return array<string, list<array<string,mixed>>>
     */
    public function results(): array
    {
        $out = ['broken' => [], 'warning' => [], 'ignored' => []];
        foreach ($this->app->db()->fetchAll("SELECT id, url, external, state, detail, checked_at, broken_since, ignored FROM {link_checks} WHERE state IN ('broken', 'warning') ORDER BY external ASC, url ASC") as $r) {
            $r['sources'] = $this->sourcesOf((int)$r['id']);
            $out[(int)$r['ignored'] === 1 ? 'ignored' : (string)$r['state']][] = $r;
        }
        return $out;
    }

    /** @return array{ok:int, broken:int, warning:int, pending:int, ignored:int} */
    public function counts(): array
    {
        $c = ['ok' => 0, 'broken' => 0, 'warning' => 0, 'pending' => 0, 'ignored' => 0];
        foreach ($this->app->db()->fetchAll('SELECT state, ignored, COUNT(*) AS n FROM {link_checks} GROUP BY state, ignored') as $r) {
            if ((int)$r['ignored'] === 1 && in_array($r['state'], ['broken', 'warning'], true)) {
                $c['ignored'] += (int)$r['n'];
            } elseif (isset($c[(string)$r['state']])) {
                $c[(string)$r['state']] += (int)$r['n'];
            }
        }
        return $c;
    }

    public function setIgnored(int $id, bool $ignored): bool
    {
        return $this->app->db()->run('UPDATE {link_checks} SET ignored = ? WHERE id = ?', [$ignored ? 1 : 0, $id])->rowCount() > 0;
    }

    /**
     * The weekly run, a step at a time, after admin requests: starts when due, continues while running (an
     * unfinished run stuck for hours starts over).
     */
    public function tickIfDue(): void
    {
        if (!$this->app->tools()->enabled('links')) {
            return;
        }
        $state = $this->state();
        $started = $state['started_at'] !== null ? strtotime($state['started_at'] . ' UTC') : false;
        if ($state['running'] && $started !== false && $started > time() - self::STALE_RUN) {
            $this->step(8.0);
            return;
        }
        $finished = $state['finished_at'] !== null ? strtotime($state['finished_at'] . ' UTC') : false;
        if ($state['running'] || $finished === false || $finished < time() - self::EVERY_DAYS * 86400) {
            $this->start('auto');
            $this->step(8.0);
        }
    }

    /**
     * Runs a whole check at once (command line).
     * @return array{ok:int, broken:int, warning:int, pending:int, ignored:int}
     */
    public function runAll(string $trigger = 'manual'): array
    {
        $this->start($trigger);
        do {
            $r = $this->step(30.0);
        } while ($r['running'] && !$r['busy']);
        return $this->counts();
    }
}
