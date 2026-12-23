<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;

/**
 * "Sicurezza del sito": the Content-Security-Policy of the public pages, built by Aktora.
 *
 * Pages are cached, so per-request nonces cannot work: every inline <script> of the page that is sent is allowed by
 * its SHA-256 hash instead (also the codes the consent banner brings back to life, which wait as JSON text). So a
 * whole <script> that ended up in a page by mistake would be allowed too (known limit, said in the panel). What the
 * policy stops: inline event handlers (onclick=, onerror=…) and javascript: links, scripts, connections and frames
 * from sites that are not on the list, eval(), plugins/objects, <base> pointing elsewhere, forms posting to sites
 * not on the list and framing by other sites. Styles, images and fonts stay open (https:): pages written by hand or
 * by an AI use them everywhere and they cannot run code.
 */
final class PublicCsp
{
    public const MODES = ['off' => 'Spenta', 'report' => 'Solo segnalazione', 'enforce' => 'Attiva'];
    public const REPORT_PATH = '/aktora/csp';
    /** Lists of sites added by hand: what each one opens. */
    public const KINDS = ['script' => 'script', 'connect' => 'connessioni', 'frame' => 'riquadri', 'form' => 'moduli'];
    public const EXTRA_MAX = 20;
    private const REPORT_ROWS_MAX = 500;
    /** Reports kept per address (an IPv6 /64 counts as one) every 5 minutes, counted one by one. */
    private const REPORTS_PER_ADDRESS = 100;
    /** Above this many inline scripts the hashes would make the header too long for many servers (~8 KB). */
    public const HASHES_MAX = 100;

    /** The name of a mode in the language of the panel (MODES keeps the Italian for the keys). */
    public static function modeLabel(string $mode): string
    {
        return match ($mode) {
            'off' => \Aktora\I18n\PanelText::t('Spenta'),
            'report' => \Aktora\I18n\PanelText::t('Solo segnalazione'),
            'enforce' => \Aktora\I18n\PanelText::t('Attiva'),
            default => $mode,
        };
    }

    /** What a list of sites opens, in the language of the panel. */
    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            'script' => \Aktora\I18n\PanelText::t('script'),
            'connect' => \Aktora\I18n\PanelText::t('connessioni'),
            'frame' => \Aktora\I18n\PanelText::t('riquadri'),
            'form' => \Aktora\I18n\PanelText::t('moduli'),
            default => $kind,
        };
    }
    /** Length past which a header is refused by nginx/Apache with FastCGI in their default setup. */
    public const HEADER_WARN = 6000;

    /** Players and maps that "Video e mappe con consenso" loads after the click, by provider. */
    private const EMBED_HOSTS = [
        'youtube' => ['https://www.youtube-nocookie.com', 'https://www.youtube.com'],
        'vimeo' => ['https://player.vimeo.com'],
        'maps' => ['https://www.google.com', 'https://maps.google.com'],
    ];
    private const TURNSTILE = 'https://challenges.cloudflare.com';

    /** Directive of a browser report → the list "Ammetti" adds the site to (no others: frame-ancestors, img…). */
    private const REPORT_KIND = [
        'script-src' => 'script', 'script-src-elem' => 'script', 'connect-src' => 'connect',
        'frame-src' => 'frame', 'child-src' => 'frame', 'form-action' => 'form',
    ];

    /**
     * Sites where anyone can publish their own files: allowing one of them allows everybody's code. They can be
     * added, but only on purpose (confirmed in the panel).
     */
    private const OPEN_HOSTS = [
        'cdn.jsdelivr.net', 'fastly.jsdelivr.net', 'unpkg.com', 'esm.sh', 'cdn.skypack.dev', 'raw.githubusercontent.com',
        'gist.githubusercontent.com', 'cdn.statically.io', 'rawcdn.githack.com', 'raw.githack.com', 'storage.googleapis.com',
        'cdn.rawgit.com', 'jsfiddle.net', 'codepen.io', 'pastebin.com',
    ];
    /** Shared domains where every name below belongs to whoever registers it: open, and never allowed as "*.". */
    private const OPEN_SUFFIXES = [
        'github.io', 'gitlab.io', 'herokuapp.com', 'vercel.app', 'netlify.app', 'pages.dev', 'workers.dev', 'web.app',
        'firebaseapp.com', 'glitch.me', 'repl.co', 'replit.app', 'onrender.com', 'fly.dev', 'appspot.com',
        'azurewebsites.net', 'cloudfront.net', 's3.amazonaws.com', 'blob.core.windows.net', 'blogspot.com',
        'wordpress.com', 'wixsite.com', 'ngrok.io', 'ngrok-free.app', 'surge.sh', 'neocities.org', 'codesandbox.io',
    ];
    /** Second-level public suffixes ("*.co.uk" would mean every company in the UK). */
    private const PUBLIC_2LD = ['co', 'com', 'net', 'org', 'gov', 'edu', 'ac', 'or', 'ne', 'go', 'gob', 'nic', 'mil', 'ltd', 'plc', 'sch', 'nhs', 'gv', 'priv', 'info', 'biz'];

    public function __construct(private App $app)
    {
    }

    /**
     * For site_info (MCP): how pages must be written while the policy is on.
     * @return array{csp: string, note: string}
     */
    public function forAssistant(): array
    {
        if ($this->manual() !== '') {
            return ['csp' => 'manuale', 'note' => \Aktora\I18n\PanelText::t('Il sito ha una Content-Security-Policy scritta a mano: controlla in "Impostazioni" del pannello cosa ammette prima di usare script o siti esterni.')];
        }
        $mode = $this->mode();
        if ($mode === 'off') {
            return ['csp' => 'spenta', 'note' => \Aktora\I18n\PanelText::t('Nessuna Content-Security-Policy: gli script si possono scrivere come si vuole.')];
        }
        $extra = $this->extra();
        $sites = array_slice(array_merge($extra['script'], $extra['frame']), 0, 10);
        // 'csp' is a fixed value (the guide shows it in the site's language); the note is for the assistant to read.
        return ['csp' => $mode === 'enforce' ? 'attiva' : 'solo segnalazione',
            'note' => $sites !== []
                ? \Aktora\I18n\PanelText::t('Il sito usa una Content-Security-Policy: niente attributi onclick=/onload=/onerror= né link javascript: (metti il codice nel campo js con addEventListener), niente eval(); script e iframe esterni solo dai siti ammessi in "Sicurezza del sito" ({sites}); immagini, stili e font da qualsiasi sito https vanno bene.', ['sites' => implode(', ', $sites)])
                : \Aktora\I18n\PanelText::t('Il sito usa una Content-Security-Policy: niente attributi onclick=/onload=/onerror= né link javascript: (metti il codice nel campo js con addEventListener), niente eval(); script e iframe esterni solo dai siti ammessi in "Sicurezza del sito"; immagini, stili e font da qualsiasi sito https vanno bene.')];
    }

    public function mode(): string
    {
        $m = $this->app->settings()->get('csp_mode', 'off');
        return isset(self::MODES[$m]) ? $m : 'off';
    }

    /** A policy written by hand (Impostazioni or config.php): when set, it is the one sent. */
    public function manual(): string
    {
        return $this->app->settings()->get('public_csp', (string)($this->app->config()['security']['public_csp'] ?? ''));
    }

    /**
     * Sites added by hand, by what they may do.
     * @return array{script: list<string>, connect: list<string>, frame: list<string>, form: list<string>}
     */
    public function extra(): array
    {
        $raw = json_decode($this->app->settings()->get('csp_extra', ''), true);
        $out = ['script' => [], 'connect' => [], 'frame' => [], 'form' => []];
        foreach (array_keys($out) as $kind) {
            foreach (is_array($raw[$kind] ?? null) ? $raw[$kind] : [] as $v) {
                $o = is_string($v) ? self::origin($v) : null;
                if ($o !== null && !in_array($o, $out[$kind], true) && count($out[$kind]) < self::EXTRA_MAX) {
                    $out[$kind][] = $o;
                }
            }
        }
        return $out;
    }

    /**
     * One site as the policy writes it: https only, a public host name (optionally "*." in front, but not on a
     * shared or public suffix) and a port, nothing else. A full address (also "//host/…") is cut down to its
     * origin. Null for anything else.
     * @psalm-taint-escape header
     * @psalm-taint-escape html
     */
    public static function origin(string $v): ?string
    {
        $v = strtolower(trim($v));
        if ($v === '' || strlen($v) > 2048) {
            return null;
        }
        if (str_starts_with($v, '//')) {
            $v = 'https:' . $v;
        } elseif (!str_contains($v, '://')) {
            $v = 'https://' . $v;
        }
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        if (preg_match('#^https://((\*\.)?(?:' . $label . '\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59}))(?::(\d{1,5}))?(?:[/?\#].*)?$#D', $v, $m) !== 1) {
            return null;
        }
        $host = $m[1];
        if (strlen($host) > 100) {
            return null;
        }
        $port = isset($m[3]) ? (int)$m[3] : 0;
        if ($port > 65535) {
            return null;
        }
        if (($m[2] ?? '') !== '' && self::isPublicSuffix(substr($host, 2))) {
            return null;
        }
        return 'https://' . $host . ($port > 0 && $port !== 443 ? ':' . $port : '');
    }

    /** "co.uk", "com.br", "github.io"…: a wildcard below them would cover anyone's site. */
    private static function isPublicSuffix(string $host): bool
    {
        if (in_array($host, self::OPEN_SUFFIXES, true)) {
            return true;
        }
        $parts = explode('.', $host);
        return count($parts) === 2 && in_array($parts[0], self::PUBLIC_2LD, true) && strlen($parts[1]) === 2;
    }

    /** Whether anyone can publish files on this site (so allowing it allows everybody's scripts). */
    public static function isOpenHost(string $origin): bool
    {
        $host = (string)parse_url(str_replace('://*.', '://', $origin), PHP_URL_HOST);
        if (in_array($host, self::OPEN_HOSTS, true)) {
            return true;
        }
        foreach (self::OPEN_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A list typed in the panel (one per line, or separated by spaces/commas) → origins, and the lines refused.
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function parseList(string $text): array
    {
        $ok = [];
        $bad = [];
        foreach (preg_split('/[\s,]+/', $text) ?: [] as $item) {
            if ($item === '') {
                continue;
            }
            $o = self::origin($item);
            if ($o === null) {
                $bad[] = mb_substr($item, 0, 80);
            } elseif (!in_array($o, $ok, true)) {
                $ok[] = $o;
            }
        }
        return [$ok, $bad];
    }

    /** @param array{script: list<string>, connect: list<string>, frame: list<string>, form: list<string>} $extra */
    public function saveExtra(array $extra): void
    {
        $out = [];
        foreach (array_keys(self::KINDS) as $kind) {
            $out[$kind] = array_slice($extra[$kind], 0, self::EXTRA_MAX);
        }
        $this->app->settings()->set('csp_extra', (string)json_encode($out, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Every directive with its sources, before the hashes of the page are added to script-src.
     * @return array<string, list<string>>
     */
    public function sources(bool $secure): array
    {
        $script = ["'self'"];
        $connect = ["'self'"];
        $frame = ["'self'"];
        $form = ["'self'"];
        $add = static function (array &$list, array $more): void {
            foreach ($more as $s) {
                if (!in_array($s, $list, true)) {
                    $list[] = $s;
                }
            }
        };
        $tracking = $this->app->tracking()->cspSources();
        $add($script, $tracking['script-src'] ?? []);
        $add($connect, $tracking['connect-src'] ?? []);
        $add($frame, $tracking['frame-src'] ?? []);
        $tools = $this->app->tools();
        if ($tools->enabled('embeds')) {
            $c = $tools->config('embeds');
            foreach (self::EMBED_HOSTS as $provider => $hosts) {
                if (!empty($c[$provider])) {
                    $add($frame, $hosts);
                }
            }
        }
        if ($this->app->settings()->get('turnstile_site_key', '') !== '') {
            $add($script, [self::TURNSTILE]);
            $add($frame, [self::TURNSTILE]);
        }
        // A form of Aktora with its "thank you" page on another site: the redirect after sending must be allowed.
        $add($form, $this->formTargets());
        $extra = $this->extra();
        $add($script, $extra['script']);
        $add($connect, $extra['script']);
        $add($connect, $extra['connect']);
        $add($frame, $extra['frame']);
        $add($form, $extra['form']);
        $out = [
            'default-src' => ["'self'"],
            'script-src' => $script,
            'style-src' => ["'self'", "'unsafe-inline'", 'https:'],
            'img-src' => ["'self'", 'data:', 'blob:', 'https:'],
            'font-src' => ["'self'", 'data:', 'https:'],
            'media-src' => ["'self'", 'blob:', 'https:'],
            'connect-src' => $connect,
            'frame-src' => $frame,
            'worker-src' => ["'self'", 'blob:'],
            'manifest-src' => ["'self'"],
            'object-src' => ["'none'"],
            'base-uri' => ["'self'"],
            'form-action' => $form,
            'frame-ancestors' => ["'self'"],
        ];
        if ($secure) {
            $out['upgrade-insecure-requests'] = [];
        }
        // report-uri only: with report-to present Chrome switches to the Reporting API, which delivers late or (in
        // tests) not at all, and Firefox and Safari only know report-uri.
        $out['report-uri'] = [$this->reportEndpoint() ?? $this->app->url(self::REPORT_PATH)];
        return $out;
    }

    /** @return list<string> https origins of the "thank you" pages of the active forms */
    private function formTargets(): array
    {
        $out = [];
        foreach ($this->app->db()->fetchAll("SELECT success_url FROM {forms} WHERE active = 1 AND success_url LIKE 'https://%'") as $r) {
            $o = self::origin((string)$r['success_url']);
            if ($o !== null && !in_array($o, $out, true) && count($out) < self::EXTRA_MAX) {
                $out[] = $o;
            }
        }
        return $out;
    }

    /**
     * The full address reports go to (report-uri), from the site address (never from the Host header of the
     * request); null when the site address is not set or not usable.
     * @psalm-taint-escape header
     */
    private function reportEndpoint(): ?string
    {
        $site = rtrim($this->app->settings()->get('site_url', ''), '/');
        if (preg_match('#^https?://[a-z0-9.-]+(?::\d{1,5})?(?:/[a-z0-9._~/-]*)?$#iD', $site) !== 1) {
            return null;
        }
        return $site . self::REPORT_PATH;
    }

    /**
     * The SHA-256 of every inline script of a page, as the browser computes it, plus those of the scripts inside
     * the codes the consent banner of Aktora brings back after consent. The document is walked like a browser
     * tokenizes it (ScriptScan): linear, so no size can make it fail.
     * @return list<string> 'sha256-…' sources
     */
    public static function hashes(string $html): array
    {
        $out = [];
        self::collect($html, $out, true);
        return array_keys($out);
    }

    /** @param array<string,true> $out */
    private static function collect(string $html, array &$out, bool $outer): void
    {
        foreach (ScriptScan::walk($html) as $t) {
            if ($t['type'] !== 'script') {
                continue;
            }
            $attrs = ScriptScan::attributeValues($t['attrs']);
            if (array_key_exists('src', $attrs)) {
                continue;
            }
            if ($outer && array_key_exists('data-aktora-consent', $attrs)) {
                $code = json_decode($t['content'], true);
                if (is_string($code)) {
                    self::collect($code, $out, false);
                }
                continue;
            }
            if (trim($t['content']) === '') {
                continue;
            }
            $out["'sha256-" . base64_encode(hash('sha256', $t['content'], true)) . "'"] = true;
        }
    }

    /**
     * The policy for one page. A page with more inline scripts than fit in a header allows inline scripts as a
     * whole ('unsafe-inline', which also lets onclick= run): it keeps working, with less protection, and the panel
     * says which pages are in that case.
     * @psalm-taint-escape header
     */
    public function header(string $html, bool $secure, bool $enforce): string
    {
        $sources = $this->sources($secure);
        if (!$enforce) {
            // Report-Only ignores upgrade-insecure-requests (it has no "monitor" meaning) and Chrome logs a
            // console warning for it: leave it out until the policy is actually enforced.
            unset($sources['upgrade-insecure-requests']);
        }
        $hashes = self::hashes($html);
        if (count($hashes) > self::HASHES_MAX) {
            $this->app->logger()->warning('Public CSP: ' . count($hashes) . ' inline scripts, too many for hashes: \'unsafe-inline\' used for this page.');
            $sources['script-src'][] = "'unsafe-inline'";
        } else {
            $sources['script-src'] = array_merge($sources['script-src'], $hashes);
        }
        return self::join($sources);
    }

    /** @param array<string, list<string>> $sources */
    public static function join(array $sources): string
    {
        $parts = [];
        foreach ($sources as $directive => $list) {
            $parts[] = trim($directive . ' ' . implode(' ', $list));
        }
        return implode('; ', $parts);
    }

    /** Puts the policy on a public HTML response (nothing when off, on other content, or when one is already set). */
    public function apply(Response $response, Request $request): void
    {
        $mode = $this->mode();
        if (
            $mode === 'off' || !str_starts_with((string)$response->header('Content-Type'), 'text/html')
            || $response->header('Content-Security-Policy') !== null || $response->header('Content-Security-Policy-Report-Only') !== null
        ) {
            return;
        }
        $name = $mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';
        $response->withHeader($name, $this->header($response->body(), $request->secure, $mode === 'enforce'));
    }

    // ---- reports from the browsers ----------------------------------------------------------------------------------

    /**
     * A violation report (report-uri: {"csp-report": {…}}, Reporting API: [{"type": "csp-violation", "body": {…}}]).
     * Only what is needed to fix the policy is kept: directive, blocked origin or keyword, page path. Anyone can
     * send one, so they are limited per address (each report counts) and the oldest go when the list is full.
     */
    public function record(Request $request, string $body): void
    {
        $in = json_decode($body, true, 6);
        if (!is_array($in)) {
            return;
        }
        $reports = [];
        if (isset($in['csp-report']) && is_array($in['csp-report'])) {
            $r = $in['csp-report'];
            $reports[] = [$r['effective-directive'] ?? $r['violated-directive'] ?? '', $r['blocked-uri'] ?? '', $r['document-uri'] ?? ''];
        } elseif (array_is_list($in)) {
            foreach (array_slice($in, 0, 20) as $r) {
                if (is_array($r) && ($r['type'] ?? '') === 'csp-violation' && is_array($r['body'] ?? null)) {
                    $b = $r['body'];
                    $reports[] = [$b['effectiveDirective'] ?? '', $b['blockedURL'] ?? '', $b['documentURL'] ?? ''];
                }
            }
        }
        $limiter = $this->app->limiter();
        $who = self::addressKey($request->ip);
        foreach ($reports as [$directive, $blocked, $document]) {
            if ($limiter->retryAfter('csp-report', $who, self::REPORTS_PER_ADDRESS, 300, 300) > 0) {
                return;
            }
            $limiter->hit('csp-report', $who, 300);
            $row = self::normalizeReport($directive, $blocked, $document, $this->siteHost());
            if ($row !== null) {
                $this->store($row[0], $row[1], $row[2]);
            }
        }
    }

    /** An IPv6 address counts as its /64 (one connection usually owns the whole block). */
    private static function addressKey(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return $ip;
        }
        return bin2hex(substr($bin, 0, 8)) . '::/64';
    }

    private function siteHost(): string
    {
        return strtolower((string)parse_url($this->app->settings()->get('site_url', ''), PHP_URL_HOST));
    }

    /**
     * @return array{0: string, 1: string, 2: string}|null directive, blocked, path; null for reports about other sites
     */
    public static function normalizeReport(mixed $directive, mixed $blocked, mixed $document, string $siteHost): ?array
    {
        $directive = strtolower(trim(explode(' ', is_string($directive) ? trim($directive) : '')[0]));
        if (preg_match('/^[a-z-]{3,40}$/D', $directive) !== 1) {
            return null;
        }
        $document = is_string($document) ? $document : '';
        if (strpbrk($document, '@\\') !== false) {
            return null;
        }
        $docHost = strtolower((string)parse_url($document, PHP_URL_HOST));
        // The site may be visited with or without "www." whatever its address in the settings says.
        $bare = static fn(string $h): string => str_starts_with($h, 'www.') ? substr($h, 4) : $h;
        if ($siteHost !== '' && $bare($docHost) !== $bare($siteHost)) {
            return null;
        }
        $path = (string)parse_url($document, PHP_URL_PATH);
        $path = preg_match('#^/[\x21-\x7E]{0,190}$#D', $path) === 1 ? $path : '/';
        $blocked = is_string($blocked) ? strtolower(trim($blocked)) : '';
        if (preg_match('#^(https?|wss?)://#', $blocked) === 1) {
            $host = (string)parse_url($blocked, PHP_URL_HOST);
            $port = parse_url($blocked, PHP_URL_PORT);
            $scheme = (string)parse_url($blocked, PHP_URL_SCHEME);
            $blocked = preg_match('/^[a-z0-9.-]{1,170}$/D', $host) === 1 ? $scheme . '://' . $host . (is_int($port) ? ':' . $port : '') : 'altro';
        } elseif (preg_match('/^[a-z-]{1,30}$/D', $blocked) !== 1) {
            $blocked = $blocked === '' ? 'inline' : 'altro';
        }
        return [$directive, $blocked, $path];
    }

    private function store(string $directive, string $blocked, string $path): void
    {
        $db = $this->app->db();
        $now = $db->now();
        $updated = $db->run('UPDATE {csp_reports} SET hits = hits + 1, last_seen = ? WHERE directive = ? AND blocked = ? AND path = ?', [$now, $directive, $blocked, $path])->rowCount();
        if ($updated > 0) {
            return;
        }
        if ((int)$db->value('SELECT COUNT(*) FROM {csp_reports}') >= self::REPORT_ROWS_MAX) {
            // Full: the row not seen for the longest time makes room (a flood cannot freeze out real reports).
            $oldest = $db->value('SELECT id FROM {csp_reports} ORDER BY last_seen ASC, id ASC LIMIT 1');
            if ($oldest !== null) {
                $db->run('DELETE FROM {csp_reports} WHERE id = ?', [(int)$oldest]);
            }
        }
        try {
            $db->insert('csp_reports', ['directive' => $directive, 'blocked' => $blocked, 'path' => $path, 'hits' => 1, 'first_seen' => $now, 'last_seen' => $now]);
        } catch (\PDOException) {
            // Two reports of the same kind at once: the other one has just created the row.
        }
    }

    /** @return list<array<string,mixed>> */
    public function reports(): array
    {
        return $this->app->db()->fetchAll('SELECT * FROM {csp_reports} ORDER BY last_seen DESC, hits DESC LIMIT ' . self::REPORT_ROWS_MAX);
    }

    /** The list "Ammetti" would add the blocked site of a report to; null when it does not make sense. */
    public static function reportKind(string $directive): ?string
    {
        return self::REPORT_KIND[$directive] ?? null;
    }

    public function clearReports(): void
    {
        $this->app->db()->run('DELETE FROM {csp_reports}');
    }

    /**
     * Sites that the pages and fragments load scripts or frames from, or send forms to, and that the policy does not
     * allow yet: shown in the panel to be added with one click (never added by themselves).
     * @return array{script: list<string>, frame: list<string>, form: list<string>}
     */
    public function suggestions(): array
    {
        $sources = $this->sources(true);
        $directives = ['script' => 'script-src', 'frame' => 'frame-src', 'form' => 'form-action'];
        $found = ['script' => [], 'frame' => [], 'form' => []];
        $db = $this->app->db();
        $rows = array_merge(
            $db->fetchAll("SELECT html, head FROM {pages} WHERE status = 'published'"),
            $db->fetchAll('SELECT html, NULL AS head FROM {snippets}'),
        );
        foreach ($rows as $r) {
            foreach (ScriptScan::walk((string)($r['html'] ?? '') . (string)($r['head'] ?? '')) as $t) {
                $attr = match ($t['name']) {
                    'script' => ['script', 'src'],
                    'iframe' => ['frame', 'src'],
                    'form' => ['form', 'action'],
                    default => null,
                };
                if ($t['type'] !== 'tag' || $attr === null) {
                    continue;
                }
                [$kind, $name] = $attr;
                $value = ScriptScan::attributeValues($t['attrs'])[$name] ?? '';
                if (!str_starts_with($value, 'https://') && !str_starts_with($value, '//')) {
                    continue;
                }
                $o = self::origin($value);
                if ($o !== null && !self::allows($sources[$directives[$kind]], $o) && !in_array($o, $found[$kind], true) && count($found[$kind]) < 50) {
                    $found[$kind][] = $o;
                }
            }
        }
        return $found;
    }

    /**
     * Inline event handlers (onclick=, onerror=…) and javascript: addresses in a piece of HTML: the policy stops
     * them, so they stop working once it is active (the code belongs in the page's JS field).
     */
    public static function countInlineHandlers(string $html): int
    {
        if (stripos($html, 'on') === false && stripos($html, 'javascript') === false && stripos($html, '&#') === false) {
            return 0;
        }
        $n = 0;
        foreach (ScriptScan::walk($html) as $t) {
            if ($t['type'] !== 'tag' || $t['attrs'] === '') {
                continue;
            }
            foreach (ScriptScan::attributeValues($t['attrs']) as $name => $value) {
                $name = (string)$name; // an attribute named "1" is an int key
                if (preg_match('/^on[a-z]{3,30}$/D', $name) === 1) {
                    $n++;
                } elseif (
                    in_array($name, ['href', 'src', 'action', 'formaction', 'xlink:href', 'data'], true)
                    && str_starts_with(strtolower((string)preg_replace('/[\x00-\x20]+/', '', $value)), 'javascript:')
                ) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /**
     * Published pages and fragments that use them.
     * @return list<array{kind: string, id: int, title: string, count: int}>
     */
    public function inlineHandlers(): array
    {
        $out = [];
        $db = $this->app->db();
        foreach ($db->fetchAll("SELECT id, title, html, head FROM {pages} WHERE status = 'published' ORDER BY slug") as $r) {
            $n = self::countInlineHandlers((string)$r['html'] . (string)$r['head']);
            if ($n > 0) {
                $out[] = ['kind' => 'page', 'id' => (int)$r['id'], 'title' => (string)$r['title'], 'count' => $n];
            }
        }
        foreach ($db->fetchAll('SELECT id, name, html FROM {snippets} ORDER BY name') as $r) {
            $n = self::countInlineHandlers((string)$r['html']);
            if ($n > 0) {
                $out[] = ['kind' => 'snippet', 'id' => (int)$r['id'], 'title' => (string)$r['name'], 'count' => $n];
            }
        }
        return $out;
    }

    /** @param list<string> $list */
    public static function allows(array $list, string $origin): bool
    {
        foreach ($list as $s) {
            if ($s === $origin) {
                return true;
            }
            if (str_starts_with($s, 'https://*.') && str_ends_with($origin, substr($s, 9)) && $origin !== 'https://' . substr($s, 10)) {
                return true;
            }
        }
        return false;
    }
}
