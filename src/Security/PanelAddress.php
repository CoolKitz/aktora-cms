<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

use Aktora\Core\App;
use Aktora\Core\Request;

/**
 * "Indirizzo del pannello": the panel on an address of its own (e.g. https://gestione.esempio.it), so the code of
 * the public pages, which runs on the site's address, can never reach the panel or its session (another origin).
 * The new address is checked before it is used: it must reach this very installation (a one-time link opened there),
 * so a wrong address never locks anyone out. config.php "panel_url_disabled" => true brings the panel back to /admin.
 */
final class PanelAddress
{
    public const SETTING = 'panel_url';
    public const PENDING = 'panel_url_pending';
    public const CHECK_PATH = '/aktora/panel-check/';
    private const PENDING_SECONDS = 1800;

    /** What runs on the panel's address: the panel itself and the sign-ins that open a panel session. */
    private const PANEL_PREFIXES = ['/admin', '/install', '/oauth/authorize', '/oauth/google/'];
    /** What works on both addresses: files the panel shows, plugin pages' requests, machine endpoints, the check. */
    private const SHARED_PREFIXES = ['/media/', '/plugins/', '/wp-ajax', '/assets/', '/mcp', '/oauth/', '/.well-known/', '/aktora/'];

    public function __construct(private App $app)
    {
    }

    /** The panel's own address ("https://host[:port]"), or '' when the panel is on the site's address. */
    public function url(): string
    {
        if (!empty($this->app->config()['panel_url_disabled'])) {
            return '';
        }
        return self::normalize($this->app->settings()->get(self::SETTING, '')) ?? '';
    }

    public function active(): bool
    {
        return $this->url() !== '';
    }

    public function host(): string
    {
        $url = $this->url();
        return $url === '' ? '' : self::hostOf($url);
    }

    /** Base of absolute links to the panel (emails, MCP): its own address, otherwise the site's. */
    public function base(): string
    {
        return $this->active() ? $this->url() : rtrim($this->app->settings()->get('site_url', ''), '/');
    }

    /** An absolute link to a panel page, or '' when no address is known. */
    public function link(string $path): string
    {
        $base = $this->base();
        return $base === '' ? '' : $base . $path;
    }

    public static function isPanelPath(string $path): bool
    {
        foreach (self::PANEL_PREFIXES as $p) {
            if ($path === rtrim($p, '/') || str_starts_with($path, rtrim($p, '/') . '/') || ($p === '/admin' && str_starts_with($path, '/admin?'))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Panel addresses whose HTML plugins write (their pages, admin-post answers): their script runs there with the
     * administrator's session, so they get a token of their own and count as the panel only for plugin actions.
     */
    public static function isPluginPage(string $path): bool
    {
        return str_starts_with($path, '/admin/plugins/page/') || $path === '/admin/plugins/post' || str_starts_with($path, '/admin/plugins/post?');
    }

    /** What a plugin page may send to: the plugins' own actions, and signing out. */
    public static function isPluginAction(string $path): bool
    {
        return self::isPluginPage($path) || $path === '/admin/plugins/options' || $path === '/admin/logout';
    }

    public static function isSharedPath(string $path): bool
    {
        foreach (self::SHARED_PREFIXES as $p) {
            $base = rtrim($p, '/');
            // "/mcp" and "/mcp/…", never "/mcp-strumenti" (a page, with its JavaScript, on the panel's address)
            if ($path === $base || str_starts_with($path, $base . '/')) {
                return true;
            }
        }
        return false;
    }

    /** Whether a request arrived on the panel's own address. */
    public function onPanelHost(Request $request): bool
    {
        return $this->active() && self::requestHost($request) === $this->host();
    }

    /**
     * "https://gestione.esempio.it" from what an administrator typed: https only (http only for a local address),
     * a host name and optional port, no path, query, user or fragment.
     */
    public static function normalize(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 300 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return null;
        }
        $p = parse_url($url);
        if (
            !is_array($p) || !isset($p['scheme'], $p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])
            || (isset($p['path']) && $p['path'] !== '/' && $p['path'] !== '')
        ) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        $host = rtrim(strtolower($p['host']), '.');
        $local = in_array($host, ['localhost', '127.0.0.1'], true) || str_ends_with($host, '.localhost');
        if (
            ($scheme !== 'https' && !($scheme === 'http' && $local))
            || preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) !== 1
        ) {
            return null;
        }
        return $scheme . '://' . $host . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    /**
     * First step: remembers the address and a one-time code for 30 minutes; returns the link to open on the new
     * address, or an error message.
     * @return array{link?:string, error?:string}
     */
    public function prepare(string $input, int $userId): array
    {
        $url = self::normalize($input);
        if ($url === null) {
            return ['error' => \Aktora\I18n\PanelText::t('Scrivi un indirizzo completo in https, solo il nome: per esempio https://gestione.tuosito.it')];
        }
        $siteHost = self::hostOf(rtrim($this->app->settings()->get('site_url', ''), '/'));
        if ($siteHost === '') {
            return ['error' => \Aktora\I18n\PanelText::t('Prima imposta l\'indirizzo pubblico del sito (Impostazioni → Sito).')];
        }
        if (self::hostOf($url) === $siteHost) {
            return ['error' => \Aktora\I18n\PanelText::t('Il pannello deve avere un indirizzo diverso da quello del sito (per esempio un sottodominio).')];
        }
        $token = bin2hex(random_bytes(24));
        $this->app->settings()->set(self::PENDING, (string)json_encode([
            'url' => $url, 'hash' => hash('sha256', $token), 'user' => $userId, 'expires' => time() + self::PENDING_SECONDS,
        ]));
        return ['link' => $url . self::CHECK_PATH . $token];
    }

    /**
     * The address waiting for confirmation, when the link was opened on that address with the right code.
     * @return array{url:string, user:int}|null
     */
    public function pendingFor(Request $request, string $token): ?array
    {
        $p = json_decode($this->app->settings()->get(self::PENDING, ''), true);
        if (!is_array($p) || !is_string($p['url'] ?? null) || !is_string($p['hash'] ?? null) || (int)($p['expires'] ?? 0) < time()) {
            return null;
        }
        if (preg_match('/^[0-9a-f]{48}$/', $token) !== 1 || !hash_equals($p['hash'], hash('sha256', $token))) {
            return null;
        }
        if (self::requestHost($request) !== self::hostOf($p['url'])) {
            return null; // the link must be opened on the new address: that is the proof it reaches this site
        }
        return ['url' => $p['url'], 'user' => (int)($p['user'] ?? 0)];
    }

    public function activate(string $url): void
    {
        $this->app->settings()->set(self::SETTING, $url);
        $this->app->settings()->set(self::PENDING, '');
    }

    public function disable(): void
    {
        $this->app->settings()->set(self::SETTING, '');
        $this->app->settings()->set(self::PENDING, '');
    }

    public static function hostOf(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? rtrim(strtolower($host), '.') : '';
    }

    public static function requestHost(Request $request): string
    {
        return rtrim(strtolower(explode(':', $request->header('host') ?? $request->host)[0]), '.');
    }
}
