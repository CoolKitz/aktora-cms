<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

use Aktora\I18n\PanelText;
use Aktora\Security\PanelAddress;

/**
 * Moving the site to another domain: what depends on the address is found first (preview), then changed in one
 * go (apply). Absolute links to the old address in the content become links to the new one (pages and fragments
 * keep a revision), connections bound to the old address are revoked, the separate panel address is switched off
 * when it lived on the old domain, and administrators get 7 days to add a passkey for the new domain.
 * What only the owner can do elsewhere (Google, Turnstile, DNS, the old hosting) comes back as a list.
 */
final class DomainChange
{
    public const GRACE_SETTING = 'passkey_grace_until';
    public const GRACE_DAYS = 7;

    public function __construct(private App $app)
    {
    }

    /** scheme://host[:port][/base] of a well-formed site address, else null. */
    public static function normalize(string $url): ?string
    {
        $url = rtrim(trim($url), '/');
        if (preg_match('#^(https?)://([A-Za-z0-9](?:[A-Za-z0-9\-]{0,62}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]{0,62}[A-Za-z0-9])?)*)(:\d{1,5})?(/[A-Za-z0-9._~\-/]*)?$#i', $url, $m) !== 1) {
            return null;
        }
        return strtolower($m[1]) . '://' . strtolower($m[2]) . ($m[3] ?? '') . rtrim($m[4] ?? '', '/');
    }

    /** The address this request reached, as a site address. */
    public static function requestBase(Request $request): ?string
    {
        $host = $request->header('host') ?? $request->host;
        return self::normalize(($request->secure ? 'https' : 'http') . '://' . $host . rtrim($request->basePath, '/'));
    }

    /**
     * The site answers on a domain that is neither its address nor the panel's own address: the move to propose.
     * @return array{from:string, to:string}|null
     */
    public function mismatch(Request $request): ?array
    {
        $from = self::normalize($this->app->settings()->get('site_url', ''));
        $to = self::requestBase($request);
        if ($from === null || $to === null) {
            return null;
        }
        $host = PanelAddress::requestHost($request);
        $panel = $this->app->panelAddress();
        if ($host === PanelAddress::hostOf($from) || ($panel->active() && $host === $panel->host())) {
            return null;
        }
        // localhost and IP addresses are how a site is tried out, not where it moves.
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        return ['from' => $from, 'to' => $to];
    }

    /**
     * Every way the old address can be written in content: https://, http:// and //, with the host exactly (a
     * longer host such as old.example.org.evil never matches, nor does a subdomain of it).
     */
    private static function pattern(string $from): string
    {
        $p = parse_url($from);
        $host = preg_quote($p['host'] ?? '', '#');
        $port = isset($p['port']) ? preg_quote(':' . $p['port'], '#') : '';
        // Also as written inside JSON (structured data): https:\/\/old.example
        return '#(?:https?:)?(//|\\\\/\\\\/)' . $host . $port . '(?=[/"\'\s)<>?\#\\\\]|$)#i';
    }

    private static function origin(string $url): string
    {
        $p = parse_url($url);
        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    private static function rewrite(string $text, string $from, string $to): string
    {
        $origin = self::origin($to);
        return (string)preg_replace_callback(self::pattern($from), static fn(array $m): string => $m[1] === '//' ? $origin : str_replace('/', '\\/', $origin), $text);
    }

    private static function mentions(?string $text, string $from): bool
    {
        return $text !== null && $text !== '' && preg_match(self::pattern($from), $text) === 1;
    }

    /** Page and fragment fields that can hold links. */
    private const PAGE_FIELDS = ['html', 'css', 'js', 'head', 'og_title', 'og_description', 'meta_description', 'jsonld'];
    private const SNIPPET_FIELDS = ['html', 'css', 'js'];
    /** Settings never rewritten: handled on their own, or secrets. */
    private const SKIP_SETTINGS = ['site_url', PanelAddress::SETTING, PanelAddress::PENDING, self::GRACE_SETTING];

    /**
     * What the move would change, without changing anything.
     * @return array<string,mixed>
     */
    public function preview(string $from, string $to): array
    {
        $db = $this->app->db();
        $pages = [];
        foreach ($db->fetchAll('SELECT id, title, ' . implode(', ', self::PAGE_FIELDS) . ' FROM {pages} ORDER BY title') as $p) {
            foreach (self::PAGE_FIELDS as $f) {
                if (self::mentions(is_string($p[$f]) ? $p[$f] : null, $from)) {
                    $pages[] = ['id' => (int)$p['id'], 'title' => (string)$p['title']];
                    break;
                }
            }
        }
        $snippets = [];
        foreach ($db->fetchAll('SELECT id, name, html, css, js FROM {snippets} ORDER BY name') as $s) {
            foreach (self::SNIPPET_FIELDS as $f) {
                if (self::mentions(is_string($s[$f]) ? $s[$f] : null, $from)) {
                    $snippets[] = ['id' => (int)$s['id'], 'name' => (string)$s['name']];
                    break;
                }
            }
        }
        $style = self::mentions((string)json_encode($this->app->siteStyle()->current(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $from);
        $other = 0;
        foreach ($db->fetchAll('SELECT css, success_url FROM {forms}') as $f) {
            $other += (int)(self::mentions(is_string($f['css']) ? $f['css'] : null, $from) || self::mentions(is_string($f['success_url']) ? $f['success_url'] : null, $from));
        }
        foreach ($db->fetchAll("SELECT target FROM {redirects} WHERE target_type = 'external'") as $r) {
            $other += (int)self::mentions(is_string($r['target']) ? $r['target'] : null, $from);
        }
        $k = $db->quoteIdent('key');
        foreach ($db->fetchAll("SELECT $k AS k, value FROM {settings}") as $s) {
            if (!in_array((string)$s['k'], self::SKIP_SETTINGS, true) && self::mentions(is_string($s['value']) ? $s['value'] : null, $from)) {
                $other++;
            }
        }
        $fromHost = PanelAddress::hostOf($from);
        $panel = $this->app->panelAddress();
        return [
            'from' => $from,
            'to' => $to,
            'pages' => $pages,
            'snippets' => $snippets,
            'style' => $style,
            'other' => $other,
            'passkeys' => (int)$db->value('SELECT COUNT(*) FROM {passkeys} WHERE rp_id = ? OR rp_id IS NULL', [$fromHost]),
            'grants' => (int)$db->value('SELECT COUNT(*) FROM {oauth_grants} WHERE revoked_at IS NULL'),
            'tokens' => count($this->boundTokens($from)),
            'panel' => $panel->active() && self::sameDomain($panel->host(), $fromHost) ? $panel->url() : null,
            'google' => $this->app->googleLogin()->configured(),
            'turnstile' => $this->app->settings()->get('turnstile_site_key', '') !== '',
            'indexnow' => $this->app->indexNow()->available(),
        ];
    }

    /** The host or a subdomain of it (gestione.example.it lives on example.it). */
    private static function sameDomain(string $host, string $domain): bool
    {
        return $domain !== '' && ($host === $domain || str_ends_with($host, '.' . $domain));
    }

    /** @return list<int> personal tokens tied to the old address (OAuth ones go with their connection) */
    private function boundTokens(string $from): array
    {
        $out = [];
        foreach ($this->app->db()->fetchAll('SELECT id, resource FROM {api_tokens} WHERE revoked_at IS NULL AND grant_id IS NULL AND resource IS NOT NULL') as $t) {
            if (PanelAddress::hostOf((string)$t['resource']) === PanelAddress::hostOf($from)) {
                $out[] = (int)$t['id'];
            }
        }
        return $out;
    }

    /**
     * Moves the site from $from to $to. Returns the preview of what was changed plus what is left to do by hand.
     * @return array<string,mixed>
     */
    public function apply(string $from, string $to, int $userId): array
    {
        $done = $this->preview($from, $to);
        $db = $this->app->db();
        foreach ($done['pages'] as $p) {
            $row = $db->fetch('SELECT ' . implode(', ', self::PAGE_FIELDS) . ' FROM {pages} WHERE id = ?', [$p['id']]);
            if ($row === null) {
                continue;
            }
            $data = [];
            foreach (self::PAGE_FIELDS as $f) {
                if (is_string($row[$f]) && self::mentions($row[$f], $from)) {
                    $data[$f] = self::rewrite($row[$f], $from, $to);
                }
            }
            $this->app->pages()->update($p['id'], $data, $userId, 'domain');
        }
        foreach ($done['snippets'] as $s) {
            $row = $db->fetch('SELECT html, css, js FROM {snippets} WHERE id = ?', [$s['id']]);
            if ($row === null) {
                continue;
            }
            $data = [];
            foreach (self::SNIPPET_FIELDS as $f) {
                if (is_string($row[$f]) && self::mentions($row[$f], $from)) {
                    $data[$f] = self::rewrite($row[$f], $from, $to);
                }
            }
            $this->app->snippets()->update($s['id'], $data, $userId, 'domain');
        }
        if ($done['style']) {
            $style = $this->app->siteStyle()->current();
            array_walk_recursive($style, static function (mixed &$v) use ($from, $to): void {
                if (is_string($v)) {
                    $v = self::rewrite($v, $from, $to);
                }
            });
            $this->app->siteStyle()->save($style, $userId, 'Cambio di dominio');
        }
        foreach ($db->fetchAll('SELECT id, css, success_url FROM {forms}') as $f) {
            $data = [];
            foreach (['css', 'success_url'] as $c) {
                if (is_string($f[$c]) && self::mentions($f[$c], $from)) {
                    $data[$c] = self::rewrite($f[$c], $from, $to);
                }
            }
            if ($data !== []) {
                $db->update('forms', $data, ['id' => (int)$f['id']]);
            }
        }
        foreach ($db->fetchAll("SELECT id, target FROM {redirects} WHERE target_type = 'external'") as $r) {
            if (is_string($r['target']) && self::mentions($r['target'], $from)) {
                $db->update('redirects', ['target' => self::rewrite($r['target'], $from, $to)], ['id' => (int)$r['id']]);
            }
        }
        $settings = $this->app->settings();
        $k = $db->quoteIdent('key');
        foreach ($db->fetchAll("SELECT $k AS k, value FROM {settings}") as $s) {
            $key = (string)$s['k'];
            if (!in_array($key, self::SKIP_SETTINGS, true) && is_string($s['value']) && self::mentions($s['value'], $from)) {
                $settings->set($key, self::rewrite($s['value'], $from, $to));
            }
        }
        // Connections made for the old address: they would never reach this one.
        $this->app->oauth()->revokeAll();
        foreach ($this->boundTokens($from) as $id) {
            $this->app->tokens()->revoke($id);
        }
        if ($done['panel'] !== null) {
            $this->app->panelAddress()->disable();
        }
        if ($done['passkeys'] > 0) {
            $settings->set(self::GRACE_SETTING, (string)(time() + self::GRACE_DAYS * 86400));
        }
        $settings->set('site_url', $to);
        if ($done['indexnow']) {
            $this->app->indexNow()->rotate();
        }
        $this->app->pageCache()->clear();
        $request = $this->app->request();
        $this->app->audit()->record($userId, 'domain.change', 'site', null, $request !== null ? $request->ip : '', $request !== null ? $request->userAgent() : '', [
            'from' => $from, 'to' => $to, 'pages' => count($done['pages']), 'snippets' => count($done['snippets']),
            'grants' => $done['grants'], 'tokens' => $done['tokens'], 'panel' => $done['panel'] !== null,
        ]);
        $done['todo'] = $this->todo($done);
        $done['htaccess'] = self::htaccess($to);
        return $done;
    }

    /**
     * What is left to do outside Aktora.
     * @param array<string,mixed> $done
     * @return list<string>
     */
    private function todo(array $done): array
    {
        $to = (string)$done['to'];
        $out = [];
        if ($done['passkeys'] > 0) {
            $out[] = PanelText::t('Aggiungi una passkey per il nuovo indirizzo (Profilo → Passkey): quelle vecchie valgono solo sul vecchio dominio. Per {n} giorni gli amministratori entrano anche con password e verifica in due passaggi.', ['n' => self::GRACE_DAYS]);
        }
        if ($done['grants'] > 0 || $done['tokens'] > 0) {
            $out[] = PanelText::t('Ricollega gli assistenti AI: le connessioni e i token del vecchio indirizzo sono stati revocati. Il nuovo indirizzo MCP è {url}.', ['url' => $to . '/mcp']);
        }
        if ($done['google']) {
            $out[] = PanelText::t('Nella console Google aggiungi l\'indirizzo di ritorno {url} (quello vecchio puoi toglierlo).', ['url' => $this->app->googleLogin()->redirectUri()]);
        }
        if ($done['turnstile']) {
            $out[] = PanelText::t('Nel pannello di Cloudflare Turnstile aggiungi il dominio {host} al widget dei moduli.', ['host' => PanelAddress::hostOf($to)]);
        }
        if ($done['panel'] !== null) {
            $out[] = PanelText::t('L\'indirizzo separato del pannello ({url}) è stato spento perché stava sul vecchio dominio: riattivalo da Impostazioni con un sottodominio del nuovo.', ['url' => (string)$done['panel']]);
        }
        $out[] = PanelText::t('Sul vecchio hosting metti il file .htaccess qui sotto: ogni pagina del vecchio indirizzo porterà alla stessa pagina del nuovo, così link e risultati di Google non si perdono.');
        $out[] = PanelText::t('In Google Search Console aggiungi il nuovo dominio e usa «Cambio di indirizzo».');
        return $out;
    }

    /** For the old hosting: every address goes, with its path, to the same address on the new domain (301). */
    public static function htaccess(string $to): string
    {
        return ("# " . \Aktora\Core\Brand::NAME . ": il sito si è spostato su ") . $to . "\n"
            . "<IfModule mod_rewrite.c>\n"
            . "    RewriteEngine On\n"
            . "    RewriteRule ^(.*)$ " . rtrim($to, '/') . "/$1 [R=301,L,NE]\n"
            . "</IfModule>\n"
            . "<IfModule !mod_rewrite.c>\n"
            . "    Redirect 301 / " . rtrim($to, '/') . "/\n"
            . "</IfModule>\n";
    }

    /** Administrators may use the panel without a passkey for the new domain until this moment (0: no grace). */
    public function graceUntil(): int
    {
        return (int)$this->app->settings()->get(self::GRACE_SETTING, '0');
    }
}
