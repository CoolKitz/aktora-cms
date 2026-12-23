<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Seo\Crawlers;

/**
 * "Statistiche senza cookie": page views, visits and their length, sources, devices. Nothing is stored in the
 * visitor's browser and no IP or user agent is kept. Visits of the same person within one day are linked by a
 * keyed hash of IP and browser; the key changes every day and the old one is thrown away, so nobody (not even
 * the site's owner) can follow a visitor from one day to the next. Single visits are deleted after VISIT_DAYS
 * days; daily totals are kept as long as the tool's setting says.
 *
 * Counting happens in the browser (a small script posts to /aktora/v): cached pages are counted too, and most
 * bots, which run no JavaScript, are not.
 */
final class Stats
{
    public const ENDPOINT = '/aktora/v';
    public const VISIT_DAYS = 7;
    /** A new visit starts after 30 minutes without pages. */
    private const VISIT_GAP = 1800;
    /** Visible time counted for one page view, at most. */
    public const MAX_SECONDS = 1800;
    /** Distinct values per day for each dimension (sources, campaigns…): the rest is counted as "(altri)". */
    private const DIM_VALUES_PER_DAY = 300;
    /** Views from one address in RATE_WINDOW seconds before a pause. */
    private const RATE_VIEWS = 60;
    private const RATE_WINDOW = 300;
    public const RETENTION = [3 => '3 mesi', 6 => '6 mesi', 13 => '13 mesi', 25 => '25 mesi', 0 => 'per sempre'];
    public const DIMS = ['ref' => 'Provenienza', 'utm_source' => 'utm_source', 'utm_medium' => 'utm_medium', 'utm_campaign' => 'Campagna (utm_campaign)', 'device' => 'Dispositivo', 'browser' => 'Browser', 'search' => 'Parole cercate', 'search_none' => 'Ricerche senza risultati'];
    /** The search page (/cerca) in the statistics: it is no page of the database. */
    public const SEARCH_PAGE = 0;
    public const DEVICES = ['desktop' => 'Computer', 'mobile' => 'Telefono', 'tablet' => 'Tablet'];
    public const DIRECT = '(diretto)';
    public const OTHERS = '(altri)';

    public function __construct(private App $app)
    {
    }

    /** Today in the site's time zone (Y-m-d). */
    public function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone($this->app->time()->zoneName())))->format('Y-m-d');
    }

    /** The site's calendar day $n days before today (Y-m-d). */
    public function daysAgo(int $n): string
    {
        return (new \DateTimeImmutable($this->today()))->modify('-' . max(0, $n) . ' days')->format('Y-m-d');
    }

    // ---- counting ------------------------------------------------------------------------------------------------

    /**
     * One event from the browser: {"e":"v","p":page id,"k":view key,"r":referrer,"q":query string} when a page is
     * shown, {"e":"d","k":view key,"s":seconds} with the visible time so far. Anything odd is ignored silently.
     * @param array<mixed> $in
     */
    public function record(Request $request, array $in): void
    {
        $key = is_string($in['k'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $in['k']) === 1 ? $in['k'] : null;
        if ($key === null) {
            return;
        }
        if (($in['e'] ?? '') === 'd') {
            $seconds = is_int($in['s'] ?? null) ? $in['s'] : (is_string($in['s'] ?? null) && ctype_digit($in['s']) ? (int)$in['s'] : -1);
            if ($seconds > 0) {
                $this->duration($key, min(self::MAX_SECONDS, $seconds));
            }
            return;
        }
        if (($in['e'] ?? '') !== 'v' || !is_int($in['p'] ?? null) || $in['p'] < 0) {
            return;
        }
        $ua = $request->userAgent();
        if (self::isBot($ua) || $this->app->visitorSignedIn($request)) {
            return;
        }
        $limiter = $this->app->limiter();
        if ($limiter->retryAfter('stats', $request->ip, self::RATE_VIEWS, self::RATE_WINDOW, self::RATE_WINDOW) > 0) {
            return;
        }
        $limiter->hit('stats', $request->ip, self::RATE_WINDOW);
        $db = $this->app->db();
        $pageId = $in['p'];
        $page = $pageId === self::SEARCH_PAGE
            ? ($this->app->tools()->enabled('search') ? ['id' => 0] : null)
            : $db->fetch("SELECT id, access_hash, access_version FROM {pages} WHERE id = ? AND status = 'published'", [$pageId]);
        // A protected page counts only for a browser that holds its access cookie (sent along with the beacon):
        // nobody else can add visits to it.
        if (
            $page === null || !$this->app->pageAccess()->granted($page, $request)
            || $db->value('SELECT id FROM {stats_views} WHERE view_key = ?', [$key]) !== null
        ) {
            return;
        }
        $day = $this->today();
        $now = $db->now();
        $visitor = substr(hash_hmac('sha256', $request->ip . '|' . $ua, $this->salt($day)), 0, 32);
        $visit = $db->fetch('SELECT id FROM {stats_visits} WHERE visitor = ? AND day = ? AND last_at >= ? ORDER BY id DESC LIMIT 1', [$visitor, $day, gmdate('Y-m-d H:i:s', time() - self::VISIT_GAP)]);
        if ($visit === null) {
            $newVisitor = $db->value('SELECT id FROM {stats_visits} WHERE visitor = ? AND day = ? LIMIT 1', [$visitor, $day]) === null;
            $source = $this->source(is_string($in['r'] ?? null) ? $in['r'] : '', $request);
            $utm = self::utm(is_string($in['q'] ?? null) ? $in['q'] : '');
            $device = self::device($ua);
            $browser = self::browser($ua);
            $visitId = $db->insert('stats_visits', [
                'day' => $day, 'visitor' => $visitor, 'started_at' => $now, 'last_at' => $now, 'views' => 1, 'seconds' => 0,
                'source' => $source, 'campaign' => $utm['utm_campaign'] ?? ($utm['utm_source'] ?? null), 'device' => $device, 'browser' => $browser,
            ]);
            foreach (['ref' => $source, 'device' => $device, 'browser' => $browser] + $utm as $dim => $value) {
                $this->dim($day, $dim, $value);
            }
            $this->bump('stats_days', ['day' => $day], ['visits' => 1, 'visitors' => $newVisitor ? 1 : 0]);
        } else {
            $visitId = (int)$visit['id'];
            $db->run('UPDATE {stats_visits} SET last_at = ?, views = views + 1 WHERE id = ?', [$now, $visitId]);
        }
        $seenPage = $db->value(
            'SELECT v.id FROM {stats_views} v JOIN {stats_visits} s ON s.id = v.visit_id WHERE s.visitor = ? AND s.day = ? AND v.page_id = ? LIMIT 1',
            [$visitor, $day, $pageId]
        ) !== null;
        try {
            $db->insert('stats_views', ['visit_id' => $visitId, 'page_id' => $pageId, 'view_key' => $key, 'day' => $day, 'at' => $now, 'seconds' => null]);
        } catch (\Throwable) {
            return; // the same key twice at the same moment
        }
        $this->bump('stats_pages', ['day' => $day, 'page_id' => $pageId], ['views' => 1, 'visitors' => $seenPage ? 0 : 1]);
        $this->bump('stats_days', ['day' => $day], ['views' => 1]);
        if ($pageId === self::SEARCH_PAGE) {
            $this->searched($day, is_string($in['q'] ?? null) ? $in['q'] : '');
        }
    }

    /**
     * What was searched on /cerca, as daily totals only (never tied to a visit): the words as the search reads
     * them, and separately those that found nothing. Only the first page of results; nothing that looks like an
     * email address or a phone number.
     */
    private function searched(string $day, string $query): void
    {
        parse_str(ltrim(mb_substr($query, 0, 1000), '?'), $params);
        $q = $params['q'] ?? null;
        $page = $params['pagina'] ?? '1';
        if (!is_string($q) || (is_string($page) && $page !== '' && $page !== '1') || str_contains($q, '@') || preg_match('/(?:\d[ .\-]?){9,}/', $q) === 1) {
            return;
        }
        $terms = Search::terms($q);
        if ($terms === []) {
            return;
        }
        $value = mb_substr(implode(' ', $terms), 0, 100);
        $this->dim($day, 'search', $value);
        if ($this->app->search()->search($q, 1)['total'] === 0) {
            $this->dim($day, 'search_none', $value);
        }
    }

    /** Visible time of a view, as reported again and again by the browser: only increases are counted. */
    private function duration(string $key, int $seconds): void
    {
        $db = $this->app->db();
        $view = $db->fetch('SELECT id, visit_id, page_id, day, at, seconds FROM {stats_views} WHERE view_key = ?', [$key]);
        if ($view === null || strtotime((string)$view['at'] . ' UTC') < time() - 86400) {
            return;
        }
        $old = $view['seconds'] === null ? null : (int)$view['seconds'];
        if ($old !== null && $seconds <= $old) {
            return;
        }
        $changed = $old === null
            ? $db->run('UPDATE {stats_views} SET seconds = ? WHERE id = ? AND seconds IS NULL', [$seconds, (int)$view['id']])->rowCount()
            : $db->run('UPDATE {stats_views} SET seconds = ? WHERE id = ? AND seconds = ?', [$seconds, (int)$view['id'], $old])->rowCount();
        if ($changed !== 1) {
            return;
        }
        $delta = $seconds - (int)$old;
        $this->bump('stats_pages', ['day' => (string)$view['day'], 'page_id' => (int)$view['page_id']], ['seconds' => $delta, 'timed' => $old === null ? 1 : 0]);
        $this->bump('stats_days', ['day' => (string)$view['day']], ['seconds' => $delta]);
        $db->run('UPDATE {stats_visits} SET seconds = seconds + ? WHERE id = ?', [$delta, (int)$view['visit_id']]);
    }

    /**
     * Adds to counters of a row, creating it on first use.
     * @param 'stats_days'|'stats_pages'|'stats_dims' $table
     * @param array<string,string|int> $where
     * @param array<string,int> $add
     */
    private function bump(string $table, array $where, array $add): void
    {
        $db = $this->app->db();
        $set = implode(', ', array_map(static fn(string $c): string => $c . ' = ' . $c . ' + ?', array_keys($add)));
        $cond = implode(' AND ', array_map(static fn(string $c): string => $c . ' = ?', array_keys($where)));
        $params = array_merge(array_values($add), array_values($where));
        for ($try = 0; $try < 2; $try++) {
            if ($db->run("UPDATE {$db->table($table)} SET $set WHERE $cond", $params)->rowCount() > 0) {
                return;
            }
            try {
                $db->insert($table, $where + $add);
                return;
            } catch (\Throwable) {
                // Inserted meanwhile by another request: add to it.
            }
        }
    }

    private function dim(string $day, string $dim, string $value): void
    {
        $db = $this->app->db();
        if (
            $db->value('SELECT id FROM {stats_dims} WHERE day = ? AND dim = ? AND value = ?', [$day, $dim, $value]) === null
            && (int)$db->value('SELECT COUNT(*) FROM {stats_dims} WHERE day = ? AND dim = ?', [$day, $dim]) >= self::DIM_VALUES_PER_DAY
        ) {
            $value = self::OTHERS;
        }
        $this->bump('stats_dims', ['day' => $day, 'dim' => $dim, 'value' => $value], ['visits' => 1]);
    }

    /**
     * Today's key for the visitor hash. A new day gets a new random key and the old one is gone; the first
     * request of the day also tidies up (yesterday's visits lose their link to the visitor).
     */
    private function salt(string $day): string
    {
        $db = $this->app->db();
        $k = $db->quoteIdent('key');
        $stored = $db->value("SELECT value FROM {settings} WHERE $k = ?", ['stats_salt']);
        if (is_string($stored) && preg_match('/^(\d{4}-\d{2}-\d{2}):([a-f0-9]{64})$/D', $stored, $m) === 1 && $m[1] === $day) {
            return $m[2];
        }
        $fresh = $day . ':' . bin2hex(random_bytes(32));
        $won = $stored === null
            ? (static function () use ($db, $k, $fresh): bool {
                try {
                    $db->run("INSERT INTO {settings} ($k, value) VALUES (?, ?)", ['stats_salt', $fresh]);
                    return true;
                } catch (\Throwable) {
                    return false;
                }
            })()
            : $db->run("UPDATE {settings} SET value = ? WHERE $k = ? AND value = ?", [$fresh, 'stats_salt', (string)$stored])->rowCount() === 1;
        if ($won) {
            $this->forgetVisitors($day);
        }
        // Whoever won the race, everyone uses the key now stored.
        $now = (string)$db->value("SELECT value FROM {settings} WHERE $k = ?", ['stats_salt']);
        return preg_match('/^\d{4}-\d{2}-\d{2}:([a-f0-9]{64})$/D', $now, $m) === 1 ? $m[1] : hash('sha256', $fresh);
    }

    private function forgetVisitors(string $today): void
    {
        $this->app->db()->run('UPDATE {stats_visits} SET visitor = NULL WHERE day < ? AND visitor IS NOT NULL', [$today]);
    }

    /** Known crawlers, and anything that says it is a bot, a headless browser or a link preview. */
    public static function isBot(string $ua): bool
    {
        return $ua === '' || Crawlers::identify($ua) !== null
            || preg_match('/bot\b|bot\/|crawl|spider|slurp|headless|lighthouse|pagespeed|preview|facebookexternalhit|whatsapp|telegram|curl|wget|python|httpclient|okhttp|java\//i', $ua) === 1;
    }

    public static function device(string $ua): string
    {
        if (preg_match('/iPad|Tablet|PlayBook|Silk|Android(?!.*Mobile)/i', $ua) === 1) {
            return 'tablet';
        }
        return preg_match('/Mobi|iPhone|iPod|Android|Windows Phone/i', $ua) === 1 ? 'mobile' : 'desktop';
    }

    public static function browser(string $ua): string
    {
        return match (true) {
            preg_match('/Edg(e|A|iOS)?\//', $ua) === 1 => 'Edge',
            preg_match('/OPR\/|Opera/', $ua) === 1 => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            preg_match('/Firefox\/|FxiOS/', $ua) === 1 => 'Firefox',
            preg_match('/Chrome\/|CriOS/', $ua) === 1 => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Altro',
        };
    }

    /** Where the visit came from: the referring site's domain without "www.", or "(diretto)" (this site included). */
    private function source(string $referrer, Request $request): string
    {
        $host = strtolower((string)parse_url(mb_substr($referrer, 0, 1000), PHP_URL_HOST));
        if ($host === '' || preg_match('/^[a-z0-9.\-]{1,100}$/D', $host) !== 1) {
            return self::DIRECT;
        }
        $own = [strtolower(explode(':', $request->header('host') ?? $request->host)[0])];
        $site = parse_url($this->app->settings()->get('site_url', ''), PHP_URL_HOST);
        if (is_string($site)) {
            $own[] = strtolower($site);
        }
        $strip = static fn(string $h): string => str_starts_with($h, 'www.') ? substr($h, 4) : $h;
        $host = $strip($host);
        foreach ($own as $o) {
            if ($o !== '' && $strip($o) === $host) {
                return self::DIRECT;
            }
        }
        return $host;
    }

    /**
     * utm_source, utm_medium and utm_campaign from the page's query string, cleaned (letters, digits, . _ - + and
     * spaces; lower case; at most 60 characters).
     * @return array<string,string>
     */
    public static function utm(string $query): array
    {
        parse_str(ltrim(mb_substr($query, 0, 1000), '?'), $params);
        $out = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $k) {
            $v = $params[$k] ?? null;
            if (!is_string($v)) {
                continue;
            }
            $v = mb_substr(trim((string)preg_replace('/[^\p{L}\p{N}._\-+ ]+/u', '', mb_strtolower($v))), 0, 60);
            if ($v !== '') {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /** The script that counts a page: the page id is the only thing it knows. */
    public function script(int $pageId): string
    {
        $url = (string)json_encode($this->app->url(self::ENDPOINT), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return '<script>(function(u,p){' . self::SCRIPT . '})(' . $url . ',' . $pageId . ');</script>';
    }

    /**
     * Sends the view, then the visible time whenever the page is hidden or left (only time with the page in
     * front counts). The view key is random and lives only in this page's memory. The view itself waits for
     * "load" plus idle time, so it never competes with the page's own requests for the critical path.
     */
    private const SCRIPT = 'if(navigator.webdriver||!window.JSON)return;'
        . 'function run(){var a=new Uint8Array(16),k="";try{crypto.getRandomValues(a)}catch(e){return}'
        . 'for(var i=0;i<16;i++)k+=(a[i]<16?"0":"")+a[i].toString(16);'
        . 'function send(d,b){var s=JSON.stringify(d);try{if(b&&navigator.sendBeacon&&navigator.sendBeacon(u,new Blob([s],{type:"text/plain"})))return;'
        . 'fetch(u,{method:"POST",body:s,keepalive:true,credentials:"same-origin",headers:{"Content-Type":"text/plain"}})}catch(e){}}'
        . 'send({e:"v",p:p,k:k,r:document.referrer||"",q:location.search.slice(0,500)});'
        . 'var on=document.visibilityState==="visible"?Date.now():0,ms=0,last=0;'
        . 'function flush(){if(on){ms+=Date.now()-on;on=0}var s=Math.round(ms/1000);if(s>last){last=s;send({e:"d",k:k,s:s},true)}}'
        . 'document.addEventListener("visibilitychange",function(){if(document.visibilityState==="hidden")flush();else on=Date.now()});'
        . 'addEventListener("pagehide",flush)}'
        . 'function idle(){"requestIdleCallback"in window?requestIdleCallback(run,{timeout:2000}):setTimeout(run)}'
        . 'document.readyState==="complete"?idle():addEventListener("load",idle);';

    // ---- reading -------------------------------------------------------------------------------------------------

    /**
     * Everything the "Statistiche" page shows for the last $days days (today included).
     * @return array<string,mixed>
     */
    public function report(int $days): array
    {
        $days = max(1, min(800, $days));
        return $this->reportRange($this->daysAgo($days - 1), $this->today());
    }

    /**
     * The same for any span of days (Y-m-d, site time zone, both included), e.g. last month for the monthly email.
     * @return array<string,mixed>
     */
    public function reportRange(string $from, string $to): array
    {
        $db = $this->app->db();
        $series = [];
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        for ($n = 0; $d !== false && $end !== false && $d <= $end && $n < 800; $n++) {
            $series[$d->format('Y-m-d')] = ['views' => 0, 'visits' => 0, 'visitors' => 0, 'seconds' => 0];
            $d = $d->modify('+1 day');
        }
        foreach ($db->fetchAll('SELECT day, views, visits, visitors, seconds FROM {stats_days} WHERE day >= ? AND day <= ?', [$from, $to]) as $r) {
            if (isset($series[(string)$r['day']])) {
                $series[(string)$r['day']] = ['views' => (int)$r['views'], 'visits' => (int)$r['visits'], 'visitors' => (int)$r['visitors'], 'seconds' => (int)$r['seconds']];
            }
        }
        $totals = ['views' => 0, 'visits' => 0, 'visitors' => 0, 'seconds' => 0];
        foreach ($series as $d) {
            foreach ($totals as $k => $_) {
                $totals[$k] += $d[$k];
            }
        }
        $pages = $db->fetchAll(
            'SELECT s.page_id, SUM(s.views) AS views, SUM(s.visitors) AS visitors, SUM(s.seconds) AS seconds, SUM(s.timed) AS timed, p.title, p.slug
             FROM {stats_pages} s LEFT JOIN {pages} p ON p.id = s.page_id WHERE s.day >= ? AND s.day <= ?
             GROUP BY s.page_id, p.title, p.slug ORDER BY views DESC, s.page_id ASC LIMIT 50',
            [$from, $to]
        );
        $dims = [];
        foreach (array_keys(self::DIMS) as $dim) {
            $dims[$dim] = $db->fetchAll(
                'SELECT value, SUM(visits) AS visits FROM {stats_dims} WHERE dim = ? AND day >= ? AND day <= ? GROUP BY value ORDER BY visits DESC, value ASC LIMIT 20',
                [$dim, $from, $to]
            );
        }
        return ['from' => $from, 'to' => $to, 'series' => $series, 'totals' => $totals, 'pages' => $pages, 'dims' => $dims, 'bands' => $this->bands()];
    }

    /** Visits between two days (both included): the period before, for the comparison in the PDF. */
    public function visitsBetween(string $from, string $to): int
    {
        return (int)$this->app->db()->value('SELECT COALESCE(SUM(visits), 0) FROM {stats_days} WHERE day >= ? AND day <= ?', [$from, $to]);
    }

    /**
     * How long the visits of the last VISIT_DAYS days lasted, in bands.
     * @return array<string,int>
     */
    private function bands(): array
    {
        $bands = ['meno di 10 s' => 0, '10–60 s' => 0, '1–3 min' => 0, '3–10 min' => 0, 'oltre 10 min' => 0];
        $rows = $this->app->db()->fetchAll(
            'SELECT CASE WHEN seconds < 10 THEN 0 WHEN seconds < 60 THEN 1 WHEN seconds < 180 THEN 2 WHEN seconds < 600 THEN 3 ELSE 4 END AS band, COUNT(*) AS n
             FROM {stats_visits} WHERE day >= ? GROUP BY band',
            [$this->daysAgo(self::VISIT_DAYS - 1)]
        );
        $keys = array_keys($bands);
        foreach ($rows as $r) {
            $bands[$keys[(int)$r['band']] ?? $keys[0]] += (int)$r['n'];
        }
        return $bands;
    }

    /**
     * Single visits of the last VISIT_DAYS days, newest first, each with its pages in order.
     * @return array{total:int, visits: list<array<string,mixed>>}
     */
    public function visits(int $page, int $perPage = 50): array
    {
        $db = $this->app->db();
        $since = $this->daysAgo(self::VISIT_DAYS - 1);
        $total = (int)$db->value('SELECT COUNT(*) FROM {stats_visits} WHERE day >= ?', [$since]);
        $rows = $db->fetchAll(
            'SELECT id, day, started_at, last_at, views, seconds, source, campaign, device, browser FROM {stats_visits} WHERE day >= ? ORDER BY id DESC LIMIT '
                . max(1, min(200, $perPage)) . ' OFFSET ' . max(0, ($page - 1) * $perPage),
            [$since]
        );
        $ids = array_map(static fn(array $r): int => (int)$r['id'], $rows);
        $views = [];
        if ($ids !== []) {
            foreach (
                $db->fetchAll(
                    'SELECT v.visit_id, v.page_id, v.at, v.seconds, p.title, p.slug FROM {stats_views} v LEFT JOIN {pages} p ON p.id = v.page_id WHERE v.visit_id IN ('
                    . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY v.id ASC',
                    $ids
                ) as $v
            ) {
                $views[(int)$v['visit_id']][] = $v;
            }
        }
        foreach ($rows as &$r) {
            $r['pages'] = $views[(int)$r['id']] ?? [];
        }
        unset($r);
        return ['total' => $total, 'visits' => $rows];
    }

    // ---- housekeeping --------------------------------------------------------------------------------------------

    public function retentionMonths(): int
    {
        $m = (int)($this->app->tools()->config('stats')['retention'] ?? 13);
        return array_key_exists($m, self::RETENTION) ? $m : 13;
    }

    /** Single visits after VISIT_DAYS days, totals after the chosen months (daily, with the other housekeeping). */
    public function prune(): void
    {
        $db = $this->app->db();
        $today = $this->today();
        $this->forgetVisitors($today);
        $cut = $this->daysAgo(self::VISIT_DAYS - 1);
        $db->run('DELETE FROM {stats_views} WHERE day < ?', [$cut]);
        $db->run('DELETE FROM {stats_visits} WHERE day < ?', [$cut]);
        $months = $this->retentionMonths();
        if ($months > 0) {
            $limit = (new \DateTimeImmutable($today))->modify('-' . $months . ' months')->format('Y-m-d');
            foreach (['stats_days', 'stats_pages', 'stats_dims'] as $table) {
                $db->run("DELETE FROM {$db->table($table)} WHERE day < ?", [$limit]);
            }
        }
    }

    /** "Azzera le statistiche". */
    public function clear(): void
    {
        foreach (['stats_views', 'stats_visits', 'stats_dims', 'stats_pages', 'stats_days'] as $table) {
            $this->app->db()->run("DELETE FROM {{$table}}");
        }
    }
}
