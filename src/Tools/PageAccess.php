<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;
use Aktora\Core\Request;

/**
 * "Pagine protette": a page with a password of its own, shared with whoever should read it. The right password
 * gives a signed cookie for that page, valid 30 days; changing or removing the password ends every access given.
 * Protected pages are never cached and stay out of the sitemap, feeds, lists, llms.txt and the site search.
 */
final class PageAccess
{
    public const DAYS = 30;
    public const MIN_LENGTH = 8;
    public const MAX_LENGTH = 200;
    /** Wrong passwords from one address for one page, and in total, before a pause. */
    private const PAGE_ATTEMPTS = 8;
    private const SITE_ATTEMPTS = 30;
    private const WINDOW = 900;
    private const LOCKOUT = 900;

    public function __construct(private App $app)
    {
    }

    /** @param array<string,mixed> $page */
    public static function isProtected(array $page): bool
    {
        return is_string($page['access_hash'] ?? null) && $page['access_hash'] !== '';
    }

    /**
     * Slugs of the protected pages, kept in a setting so that the page cache can be skipped for them without a
     * database query (a copy cached a moment before the password was set is never served).
     * @return list<string>
     */
    public function protectedSlugs(): array
    {
        $list = json_decode($this->app->settings()->get('protected_slugs', '[]'), true);
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** Rewrites the list of protected slugs (after a password, an address or a deletion changed). */
    public function refresh(): void
    {
        $slugs = array_map('strval', array_column($this->app->db()->fetchAll("SELECT slug FROM {pages} WHERE access_hash IS NOT NULL AND access_hash <> '' ORDER BY slug"), 'slug'));
        $json = (string)json_encode($slugs, JSON_UNESCAPED_SLASHES);
        if ($json !== $this->app->settings()->get('protected_slugs', '[]')) {
            $this->app->settings()->set('protected_slugs', $json);
        }
    }

    /** Sets (non-empty) or removes (null) a page's password; either way, access already given ends. */
    public function setPassword(int $pageId, ?string $password): void
    {
        $this->app->db()->update('pages', [
            'access_hash' => $password === null ? null : $this->app->hasher()->hash($password),
            'access_version' => $password === null ? null : bin2hex(random_bytes(8)),
        ], ['id' => $pageId]);
        $this->refresh();
        $this->app->pageCache()->clear();
    }

    /** @return list<string> what is wrong with a new page password */
    public static function check(string $password): array
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return [\Aktora\I18n\PanelText::t('La password della pagina deve avere almeno {n} caratteri.', ['n' => self::MIN_LENGTH])];
        }
        if (strlen($password) > self::MAX_LENGTH) {
            return [\Aktora\I18n\PanelText::t('La password della pagina è troppo lunga.')];
        }
        return [];
    }

    /** @param array<string,mixed> $page */
    public static function cookieName(array $page): string
    {
        return 'aktora_pp_' . (int)$page['id'];
    }

    /** @param array<string,mixed> $page */
    public function granted(array $page, Request $request): bool
    {
        if (!self::isProtected($page)) {
            return true;
        }
        $value = $request->cookies[self::cookieName($page)] ?? null;
        if (!is_string($value) || preg_match('/^(\d{1,12})\.([a-f0-9]{64})$/D', $value, $m) !== 1) {
            return false;
        }
        $expires = (int)$m[1];
        return $expires > time() && hash_equals($this->signature($page, $expires), $m[2]);
    }

    /**
     * The per-page counter: the address and the page. An IPv6 address counts as its /64, like every other counter
     * (RateLimiter does that only for a bare address), so rotating addresses inside one block gives no new tries.
     * @param array<string,mixed> $page
     */
    private static function counterKey(Request $request, array $page): string
    {
        $ip = $request->ip;
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16) {
            $ip = bin2hex(substr($bin, 0, 8)) . '::/64';
        }
        return $ip . '|' . (int)$page['id'];
    }

    /**
     * Seconds to wait before another try (0 = may try now), for this address on this page and on the site.
     * @param array<string,mixed> $page
     */
    public function retryAfter(array $page, Request $request): int
    {
        $limiter = $this->app->limiter();
        return max(
            $limiter->retryAfter('page-access', self::counterKey($request, $page), self::PAGE_ATTEMPTS, self::WINDOW, self::LOCKOUT),
            $limiter->retryAfter('page-access-site', $request->ip, self::SITE_ATTEMPTS, self::WINDOW, self::LOCKOUT)
        );
    }

    /**
     * Checks a password; on success returns the Set-Cookie value that grants access, otherwise null (and counts
     * the attempt).
     * @param array<string,mixed> $page
     */
    public function attempt(array $page, string $password, Request $request): ?string
    {
        $hash = (string)($page['access_hash'] ?? '');
        if ($hash === '' || !$this->app->hasher()->verify($password, $hash)) {
            $this->app->limiter()->hit('page-access', self::counterKey($request, $page), self::WINDOW);
            $this->app->limiter()->hit('page-access-site', $request->ip, self::WINDOW);
            return null;
        }
        $this->app->limiter()->clear('page-access', self::counterKey($request, $page));
        $expires = time() + self::DAYS * 86400;
        return self::cookieName($page) . '=' . $expires . '.' . $this->signature($page, $expires)
            . '; Max-Age=' . (self::DAYS * 86400) . '; Path=' . ($request->basePath !== '' ? $request->basePath : '/')
            . '; HttpOnly; SameSite=Lax' . ($request->secure ? '; Secure' : '');
    }

    /** @param array<string,mixed> $page */
    private function signature(array $page, int $expires): string
    {
        $key = hash_hmac('sha256', 'aktora-page-access', (string)($this->app->config()['app_key'] ?? ''), true);
        return hash_hmac('sha256', (int)$page['id'] . '|' . (string)($page['access_version'] ?? '') . '|' . (string)($page['access_hash'] ?? '') . '|' . $expires, $key);
    }

    /**
     * The page asking for the password: the site's colours and fonts, nothing of the protected page itself (not
     * even its title).
     */
    public function form(string $action, string $error = ''): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $site = $this->app->settings()->get('site_name', '');
        $t = $this->app->text();
        return '<!DOCTYPE html><html lang="' . $e($t->lang()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . $e($t->t('protected.title') . ($site !== '' ? ' – ' . $site : '')) . '</title><style>' . $this->app->siteStyle()->css() . "\n"
            . 'body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:var(--font-testo,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif);background:var(--colore-sfondo,#f6f6f8);color:var(--colore-testo,#1d1d1f);padding:1.5rem;box-sizing:border-box}'
            . 'main{width:100%;max-width:24rem}h1{font-size:1.6rem;margin:0 0 .5rem;color:var(--colore-primario,inherit)}p{margin:0 0 1.25rem;line-height:1.5}.ap-site{font-weight:600;margin-bottom:1.5rem}'
            . 'label{display:block;font-weight:600;margin-bottom:.4rem}input{box-sizing:border-box;width:100%;padding:.7rem .8rem;font:inherit;border:1px solid rgba(127,127,127,.5);border-radius:8px;background:#fff;color:#1d1d1f}'
            . 'button{margin-top:1rem;width:100%;padding:.75rem;font:inherit;font-weight:600;border:0;border-radius:8px;background:var(--colore-primario,#1d1d1f);color:#fff;cursor:pointer}'
            . '.ap-error{color:#b42318;font-weight:600}input:focus-visible,button:focus-visible{outline:3px solid #2563eb;outline-offset:2px}</style></head>'
            . '<body><main id="aktora-protected">' . ($site !== '' ? '<p class="ap-site">' . $e($site) . '</p>' : '')
            . '<h1 class="ap-title">' . $e($t->t('protected.title')) . '</h1><p class="ap-text">' . $e($t->t('protected.text')) . '</p>'
            . ($error !== '' ? '<p class="ap-error" role="alert">' . $e($error) . '</p>' : '')
            . '<form method="post" action="' . $e($action) . '"><label for="ap-password">' . $e($t->t('protected.password')) . '</label>'
            . '<input type="password" id="ap-password" name="aktora_page_password" required autocomplete="current-password" maxlength="' . self::MAX_LENGTH . '" autofocus>'
            . '<button type="submit">' . $e($t->t('protected.enter')) . '</button></form></main></body></html>';
    }
}
