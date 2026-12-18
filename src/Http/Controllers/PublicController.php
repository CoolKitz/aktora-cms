<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Pages\PageRepository;
use Aktora\Seo\Seo;

final class PublicController extends BaseController
{
    /** @param array<string,string> $params */
    public function home(Request $request, array $params): Response
    {
        // Old addresses like "/?p=123" (WordPress) live on the home path: only rules with those parameters apply.
        if ($request->query !== []) {
            $rule = $this->app->redirects()->match('/', $request->query);
            if ($rule !== null && str_contains((string)$rule['source'], '?')) {
                $response = $this->redirectFor($rule, $request);
                if ($response !== null) {
                    return $response;
                }
            }
        }
        return $this->serve($this->app->settings()->get('home_slug', 'home'), '');
    }

    /** @param array<string,string> $params */
    public function page(Request $request, array $params): Response
    {
        $slug = $params['slug'];
        if (!PageRepository::isValidSlug($slug)) {
            return $this->missing($request);
        }
        return $this->serve($slug, $slug);
    }

    private function serve(string $slug, string $cacheKey): Response
    {
        // Maintenance comes before the cache: visitors get the maintenance page, signed-in users the real site.
        $request = $this->app->request();
        $tools = $this->app->tools();
        // Google reviews are updated once a day after a visit's response (never while the visitor waits): also
        // when the page itself comes from the cache.
        $this->app->reviews()->refreshIfDue();
        // The monthly statistics email, sent after the response of the first visit of the month.
        try {
            $this->app->statsExport()->monthlyMailIfDue();
        } catch (\Throwable $e) {
            $this->app->logger()->error('Monthly statistics email: ' . $e->getMessage());
        }
        if ($tools->maintenanceActive() && ($request === null || !$this->app->visitorSignedIn($request))) {
            return $this->maintenance();
        }
        $settings = $this->app->settings();
        $cacheEnabled = $settings->get('page_cache_enabled', '1') === '1';
        $cache = $this->app->pageCache();
        $browserSeconds = max(0, (int)$settings->get('page_cache_browser_seconds', '0'));
        // A protected page is never answered from the cache (not even a copy saved just before it was protected).
        $protectedSlug = in_array($slug, $this->app->pageAccess()->protectedSlugs(), true);
        if ($cacheEnabled && !$protectedSlug) {
            $cached = $cache->get($cacheKey, (int)$settings->get('page_cache_ttl_minutes', '0'));
            if ($cached !== null) {
                return self::withBrowserCache(Response::html($cached)->withHeader('X-Aktora-Cache', 'hit'), $browserSeconds, false);
            }
        }
        $page = $this->app->pages()->findPublishedBySlug($slug);
        if ($page === null) {
            $request = $this->app->request();
            return $request !== null ? $this->missing($request) : $this->publicNotFound();
        }
        // Everything Aktora writes for the visitor on this page (tools, forms, lists) in the page's language.
        $this->app->text()->setLang($this->app->languages()->forPage((string)($page['lang'] ?? '')));
        $protected = \Aktora\Tools\PageAccess::isProtected($page);
        if ($protected && ($request === null || (!$this->app->pageAccess()->granted($page, $request) && !$this->app->visitorSignedIn($request)))) {
            return $this->passwordForm($slug);
        }
        $noCache = $protected || (int)($page['no_cache'] ?? 0) === 1;
        if ($protected) {
            // Readable only with the password: search engines must not show it, whatever the page says.
            $page['no_index'] = 1;
        }
        $page = $this->app->composer()->withTracking($this->app->composer()->withAutomatic($page));
        $page['tools_body_end'] = $tools->forPage((int)$page['id']);
        $cacheable = $cacheEnabled && !$noCache;
        if ($this->app->plugins()->anyEnabled()) {
            $rt = $this->app->wp('public');
            if ($rt !== null) {
                $original = (string)$page['html'];
                $out = $rt->renderPublic($original, $page);
                // Plugin output may differ per request: pages that plugins touched are not cached.
                $cacheable = $cacheable && $out['html'] === $original && $out['head'] === '' && $out['footer'] === '';
                $page['html'] = $out['html'];
                $page['head'] = trim((string)($page['head'] ?? '') . "\n" . $out['head']);
                $page['footer_html'] = $out['footer'];
            }
        }
        $alternates = array_map(
            fn($t) => ['lang' => $t['lang'], 'url' => $this->absoluteUrl($t['slug'])],
            $this->app->pages()->translations(isset($page['translation_group']) ? (string)$page['translation_group'] : null)
        );
        // Without a configured site address, absolute URLs (canonical, og:url, hreflang) come from the Host header,
        // which the client chooses: such a page must not be cached and served to everyone.
        if ($this->app->settings()->get('site_url', '') === '') {
            $cacheable = false;
        }
        $isHome = $slug === $this->app->settings()->get('home_slug', 'home');
        $seo = $this->app->seo()->tags($page, $this->absoluteUrl($slug), $this->absoluteUrl('', false), $isHome);
        // A page that lists a section (<!--elenco:blog-->) and is that section's own page announces its feed.
        if ($this->app->settings()->get('site_url', '') !== '' && in_array($slug, \Aktora\Pages\PageList::prefixesIn((string)($page['html'] ?? '')), true)) {
            $seo[] = ['key' => '', 'html' => '<link rel="alternate" type="application/rss+xml" title="' . htmlspecialchars((string)$page['title'], ENT_QUOTES, 'UTF-8') . '" href="' . $this->absoluteUrl($slug . '/feed.xml', false) . '">'];
        }
        $html = $this->app->renderer()->render($page, $this->app->settings()->get('site_name', ''), $alternates, $this->app->composer()->fragmentsFor((string)($page['html'] ?? '')), $seo);
        $html = $tools->enhance($html, $page);
        if ($cacheable) {
            $cache->put($cacheKey, $html);
        }
        $response = Response::html($html)->withHeader('X-Aktora-Cache', $cacheable ? 'miss' : 'bypass');
        if ($protected) {
            return $response->withHeader('Cache-Control', 'private, no-store')->withHeader('X-Robots-Tag', 'noindex')->withHeader('X-Frame-Options', 'DENY');
        }
        return self::withBrowserCache($response, $browserSeconds, $noCache);
    }

    // ---- protected pages -------------------------------------------------------------------------------------

    /** The password form in place of a protected page (403: nothing of the page is sent). */
    private function passwordForm(string $slug, string $error = '', int $status = 403): Response
    {
        // Never inside a frame, not even one of this site: nobody can dress the form up as something else.
        return Response::html($this->app->pageAccess()->form($this->pagePath($slug), $error), $status)
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('X-Frame-Options', 'DENY');
    }

    private function pagePath(string $slug): string
    {
        return $this->app->url($slug === $this->app->settings()->get('home_slug', 'home') ? '/' : '/' . $slug);
    }

    /** @param array<string,string> $params */
    public function unlockHome(Request $request, array $params): Response
    {
        return $this->unlockSlug($request, $this->app->settings()->get('home_slug', 'home'));
    }

    /** @param array<string,string> $params */
    public function unlock(Request $request, array $params): Response
    {
        if (!PageRepository::isValidSlug($params['slug'])) {
            return $this->app->errorResponse(405, \Aktora\I18n\PanelText::t('Metodo non consentito.'));
        }
        return $this->unlockSlug($request, $params['slug']);
    }

    /** The password sent from the form of a protected page: on success a cookie for that page, then the page. */
    private function unlockSlug(Request $request, string $slug): Response
    {
        if ($this->app->tools()->maintenanceActive() && !$this->app->visitorSignedIn($request)) {
            return $this->maintenance();
        }
        $page = $this->app->pages()->findPublishedBySlug($slug);
        if ($page === null || !\Aktora\Tools\PageAccess::isProtected($page)) {
            return $page === null ? $this->app->errorResponse(405, \Aktora\I18n\PanelText::t('Metodo non consentito.')) : Response::redirect($this->pagePath($slug));
        }
        $this->app->text()->setLang($this->app->languages()->forPage((string)($page['lang'] ?? '')));
        $t = $this->app->text();
        // Visitors have no session for a CSRF token; a browser that says where the form came from must say "here".
        $origin = $request->header('origin');
        if ($origin !== null && $origin !== 'null') {
            $host = parse_url($origin, PHP_URL_HOST);
            $port = parse_url($origin, PHP_URL_PORT);
            $from = is_string($host) ? strtolower($host . (is_int($port) ? ':' . $port : '')) : '';
            if ($from !== strtolower($request->header('host') ?? $request->host)) {
                return $this->passwordForm($slug, $t->t('protected.invalid'));
            }
        }
        $access = $this->app->pageAccess();
        $wait = $access->retryAfter($page, $request);
        if ($wait > 0) {
            return $this->passwordForm($slug, $t->t('protected.wait', ['n' => max(1, (int)ceil($wait / 60))]), 429)
                ->withHeader('Retry-After', (string)$wait);
        }
        $cookie = $access->attempt($page, $request->postString('aktora_page_password'), $request);
        if ($cookie === null) {
            return $this->passwordForm($slug, $t->t('protected.wrong'));
        }
        return Response::redirect($this->pagePath($slug))->withHeader('Set-Cookie', $cookie)->withHeader('Cache-Control', 'no-store');
    }

    // ---- site search ---------------------------------------------------------------------------------------------

    /** Searches allowed from one address per minute (the quick results ask at every pause in typing). */
    private const SEARCH_PER_MINUTE = 60;

    /** @param array<string,string> $params */
    public function searchJson(Request $request, array $params): Response
    {
        $tools = $this->app->tools();
        if (!$tools->enabled('search') || ($tools->maintenanceActive() && !$this->app->visitorSignedIn($request))) {
            return $this->publicNotFound();
        }
        if (!$this->searchAllowed($request)) {
            return Response::json(['error' => $this->app->text()->t('search.too_many', [], $this->searchLang($request))], 429)->withHeader('Retry-After', '60');
        }
        $found = $this->app->search()->search($request->queryString('q'), (int)$tools->config('search')['quick_max'], 0, $this->searchLang($request));
        $results = array_map(fn(array $r): array => ['title' => $r['title'], 'url' => $this->pagePath($r['slug']), 'snippet' => $r['snippet']], $found['results']);
        return Response::json(['total' => $found['total'], 'results' => $results])
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** @param array<string,string> $params */
    public function search(Request $request, array $params): Response
    {
        $tools = $this->app->tools();
        if (!$tools->enabled('search')) {
            return $this->page($request, ['slug' => 'cerca']);
        }
        if ($tools->maintenanceActive() && !$this->app->visitorSignedIn($request)) {
            return $this->maintenance();
        }
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lang = $this->searchLang($request);
        $text = $this->app->text();
        $text->setLang($lang ?? $this->app->languages()->main());
        $query = mb_substr(trim($request->queryString('q')), 0, \Aktora\Tools\Search::QUERY_MAX);
        $query = mb_check_encoding($query, 'UTF-8') ? $query : '';
        $page = max(1, min(1000, (int)$request->queryString('pagina', '1')));
        $status = 200;
        $body = '';
        if ($query !== '') {
            if (!$this->searchAllowed($request)) {
                $status = 429;
                $body = '<p class="asp-count">' . $e($text->t('search.too_many')) . '</p>';
            } else {
                $per = \Aktora\Tools\Search::PER_PAGE;
                $found = $this->app->search()->search($query, $per, ($page - 1) * $per, $lang);
                $total = $found['total'];
                $body = '<p class="asp-count">' . $e($text->t($total === 0 ? 'search.count_0' : ($total === 1 ? 'search.count_1' : 'search.count_n'), ['n' => $total, 'q' => $query])) . '</p>';
                if ($found['results'] !== []) {
                    $body .= '<ol class="asp-list" start="' . (($page - 1) * $per + 1) . '">';
                    foreach ($found['results'] as $r) {
                        $href = $this->pagePath($r['slug']);
                        $body .= '<li><a class="asp-title" href="' . $e($href) . '">' . $e($r['title']) . '</a>'
                            . ($r['highlighted'] !== '' ? '<p class="asp-snippet">' . self::searchSnippet($r['highlighted']) . '</p>' : '')
                            . '<span class="asp-url">' . $e($href) . '</span></li>';
                    }
                    $body .= '</ol>';
                }
                $pages = (int)ceil($total / $per);
                if ($pages > 1) {
                    $link = fn(int $n, string $label, string $rel): string => '<a href="' . $e($this->app->url('/cerca') . '?' . http_build_query(['q' => $query, 'pagina' => $n] + ($lang !== null ? ['lingua' => $lang] : []), '', '&', PHP_QUERY_RFC3986)) . '" rel="' . $rel . '">' . $label . '</a>';
                    $body .= '<nav class="asp-pages" aria-label="' . $e($text->t('search.pages')) . '">'
                        . ($page > 1 ? $link($page - 1, $e($text->t('search.prev')), 'prev') : '<span></span>')
                        . '<span>' . $e($text->t('search.page_of', ['n' => min($page, $pages), 'm' => $pages])) . '</span>'
                        . ($page < $pages ? $link($page + 1, $e($text->t('search.next')), 'next') : '<span></span>') . '</nav>';
                }
            }
        }
        $html = '<main class="aktora-search-page"><h1>' . $e($text->t('search.title')) . '</h1>' . $tools->searchForm($query) . $body . '</main>';
        $css = '.aktora-search-page{max-width:48rem;margin:2rem auto;padding:0 1rem;font-family:var(--font-testo,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif);line-height:1.5}.aktora-search-page .asp-count{opacity:.8}'
            . '.aktora-search-page .asp-list{padding-left:1.4rem}.aktora-search-page .asp-list li{margin:0 0 1.4rem}'
            . '.aktora-search-page .asp-title{font-size:1.15rem;font-weight:600}.aktora-search-page .asp-snippet{margin:.3rem 0 .2rem;line-height:1.5}'
            . '.aktora-search-page mark{background:rgba(255,214,0,.45);color:inherit;padding:0 .1em;border-radius:2px}'
            . '.aktora-search-page .asp-url{font-size:.85rem;opacity:.65;word-break:break-all}'
            . '.aktora-search-page .asp-pages{display:flex;justify-content:space-between;align-items:center;gap:1rem;margin:2rem 0}';
        $settings = $this->app->settings();
        $virtual = [
            'id' => 0, 'slug' => 'cerca', 'lang' => $text->lang(), 'html' => $html, 'css' => $css, 'js' => '', 'head' => '',
            'title' => $query !== '' ? $text->t('search.page_title', ['q' => $query]) : $text->t('search.title'), 'meta_title' => '', 'meta_description' => '', 'no_index' => 1,
        ];
        $virtual = $this->app->composer()->withTracking($this->app->composer()->withAutomatic($virtual));
        $virtual['tools_body_end'] = $tools->forPage(0, true);
        $out = $this->app->renderer()->render($virtual, $settings->get('site_name', ''), [], $this->app->composer()->fragmentsFor((string)$virtual['html']), $this->app->seo()->tags($virtual, $this->absoluteUrl('cerca'), $this->absoluteUrl('', false), false));
        return Response::html($tools->enhance($out, $virtual), $status)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** The language a search is limited to ("lingua", one of the site's languages), or null for all of them. */
    private function searchLang(Request $request): ?string
    {
        $languages = $this->app->languages();
        if (!$languages->enabled()) {
            return null;
        }
        $lang = $request->queryString('lingua');
        return in_array($lang, $languages->all(), true) ? $lang : $languages->main();
    }

    private function searchAllowed(Request $request): bool
    {
        $limiter = $this->app->limiter();
        if ($limiter->retryAfter('search', $request->ip, self::SEARCH_PER_MINUTE, 60, 60) > 0) {
            return false;
        }
        $limiter->hit('search', $request->ip, 60);
        return true;
    }

    /**
     * An excerpt from Search: built from escaped text pieces and <mark> tags only.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function searchSnippet(string $html): string
    {
        return $html;
    }

    /**
     * "Torniamo presto": 503 with Retry-After (search engines keep the site as it is), never cached. The chosen page
     * is shown if it exists, otherwise the title and message from the tool's settings.
     */
    private function maintenance(): Response
    {
        $tools = $this->app->tools();
        $c = $tools->config('maintenance');
        $page = (int)$c['page_id'] > 0 ? $this->app->pages()->find((int)$c['page_id']) : null;
        if ($page !== null) {
            $html = $this->app->composer()->render($page);
        } else {
            $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $site = $this->app->settings()->get('site_name', '');
            $text = $this->app->text();
            $lang = $this->app->languages()->main();
            $text->setLang($lang);
            $title = (string)$c['title'] !== '' ? (string)$c['title'] : $text->t('maintenance.title');
            $message = (string)$c['message'] !== '' ? (string)$c['message'] : $text->t('maintenance.message');
            $html = '<!DOCTYPE html><html lang="' . $e($lang) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
                . '<title>' . $e($title . ($site !== '' ? ' – ' . $site : '')) . '</title><style>' . $this->app->siteStyle()->css() . "\n"
                . 'body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:var(--font-testo,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif);background:var(--colore-sfondo,#f6f6f8);color:var(--colore-testo,#1d1d1f);text-align:center;padding:1.5rem;box-sizing:border-box}'
                . 'main{max-width:34rem}h1{font-size:2rem;margin:0 0 1rem;color:var(--colore-primario,inherit)}p{font-size:1.1rem;line-height:1.6;margin:0;white-space:pre-line}.am-site{font-weight:600;margin-bottom:1.5rem}</style></head>'
                . '<body><main id="aktora-maintenance">' . ($site !== '' ? '<p class="am-site">' . $e($site) . '</p>' : '') . '<h1 class="am-title">' . $e($title) . '</h1><p class="am-message">' . $e($message) . '</p></main></body></html>';
        }
        return Response::html($html, 503)
            ->withHeader('Retry-After', (string)$tools->retryAfter())
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** The browser/CDN cache header: never for a page marked "don't cache", otherwise the configured duration. */
    private static function withBrowserCache(Response $response, int $browserSeconds, bool $noCache): Response
    {
        if ($noCache) {
            return $response->withHeader('Cache-Control', 'no-store');
        }
        return $browserSeconds > 0 ? $response->withHeader('Cache-Control', 'public, max-age=' . $browserSeconds) : $response;
    }

    /** @param array<string,string> $params */
    public function sitemap(Request $request, array $params): Response
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $pages = $this->app->pages()->published();
        $groups = [];
        foreach ($pages as $p) {
            if (!empty($p['translation_group'])) {
                $groups[(string)$p['translation_group']][] = $p;
            }
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
        foreach ($pages as $p) {
            if ($p['slug'] === '404' || (int)($p['no_sitemap'] ?? 0) === 1 || \Aktora\Tools\PageAccess::isProtected($p)) {
                continue;
            }
            $xml .= "  <url>\n    <loc>" . $e($this->absoluteUrl((string)$p['slug'])) . "</loc>\n";
            $lastmod = strtotime((string)$p['updated_at'] . ' UTC');
            if ($lastmod !== false) {
                $xml .= '    <lastmod>' . gmdate('Y-m-d', $lastmod) . "</lastmod>\n";
            }
            $changefreq = (string)($p['sitemap_changefreq'] ?? '');
            if (in_array($changefreq, Seo::SITEMAP_CHANGEFREQ, true)) {
                $xml .= '    <changefreq>' . $changefreq . "</changefreq>\n";
            }
            $priority = (string)($p['sitemap_priority'] ?? '');
            if (preg_match('/^(0(\.\d)?|1(\.0)?)$/', $priority) === 1) {
                $xml .= '    <priority>' . $priority . "</priority>\n";
            }
            $imageId = isset($p['og_image_id']) ? (int)$p['og_image_id'] : null;
            $image = $imageId !== null ? $this->app->seo()->image($imageId, $this->absoluteUrl('', false)) : null;
            if ($image !== null) {
                $xml .= "    <image:image>\n      <image:loc>" . $e($image['url']) . "</image:loc>\n    </image:image>\n";
            }
            $siblings = $groups[(string)($p['translation_group'] ?? '')] ?? [];
            if (count($siblings) > 1) {
                foreach ($siblings as $s) {
                    $xml .= '    <xhtml:link rel="alternate" hreflang="' . $e((string)$s['lang']) . '" href="' . $e($this->absoluteUrl((string)$s['slug'])) . "\"/>\n";
                }
            }
            $xml .= "  </url>\n";
        }
        $xml .= "</urlset>\n";
        return (new Response($xml))->withHeader('Content-Type', 'application/xml; charset=utf-8')->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /** @param array<string,string> $params */
    public function icon(Request $request, array $params): Response
    {
        $name = basename($request->path);
        $png = $this->app->siteIcon()->png($name);
        if ($png === null) {
            return $this->app->errorResponse(404, \Aktora\I18n\PanelText::t('Pagina non trovata.'));
        }
        // The addresses in the pages carry a version (?v=…): those can be kept long. /favicon.ico has none.
        return (new Response($png))
            ->withHeader('Content-Type', 'image/png')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', $name === 'favicon.ico' ? 'public, max-age=86400' : 'public, max-age=31536000, immutable');
    }

    /** @param array<string,string> $params */
    public function robots(Request $request, array $params): Response
    {
        $txt = $this->app->crawlers()->robotsTxt($this->absoluteUrl('sitemap.xml', false));
        return Response::text(self::plainText($txt))->withHeader('Cache-Control', 'public, max-age=3600');
    }

    /**
     * RSS for a section: only where a published page has the section's address and lists it with <!--elenco:…-->,
     * and only with a configured site address (feed readers keep absolute links).
     * @param array<string,string> $params
     */
    public function feed(Request $request, array $params): Response
    {
        $prefix = \Aktora\Pages\PageList::prefix($params['prefix']);
        $siteUrl = rtrim($this->app->settings()->get('site_url', ''), '/');
        $section = PageRepository::isValidSlug($prefix) ? $this->app->pages()->findPublishedBySlug($prefix) : null;
        if ($siteUrl === '' || $section === null || \Aktora\Tools\PageAccess::isProtected($section) || !in_array($prefix, \Aktora\Pages\PageList::prefixesIn((string)$section['html']), true)) {
            return $this->missing($request);
        }
        $xml = $this->app->pageList()->feed($section, $this->absoluteUrl('', false), $this->app->settings()->get('site_name', ''));
        return (new Response(self::plainText($xml)))->withHeader('Content-Type', 'application/rss+xml; charset=utf-8')->withHeader('Cache-Control', 'public, max-age=900');
    }

    /** @param array<string,string> $params */
    public function llms(Request $request, array $params): Response
    {
        return $this->llmsFile(false);
    }

    /** @param array<string,string> $params */
    public function llmsFull(Request $request, array $params): Response
    {
        return $this->llmsFile(true);
    }

    /**
     * Kept in the page cache whatever its switch says: llms-full.txt reads every page and is the kind of file bots
     * fetch repeatedly. Any change to pages, fragments, forms or these settings clears it.
     */
    private function llmsFile(bool $full): Response
    {
        $llms = $this->app->llms();
        if (!$llms->available()) {
            return $this->publicNotFound();
        }
        $key = $full ? 'llms-full.txt' : 'llms.txt';
        $cache = $this->app->pageCache();
        $ttl = (int)$this->app->settings()->get('page_cache_ttl_minutes', '0');
        $body = $cache->get($key, $ttl);
        if ($body === null) {
            // One rebuild at a time: requests arriving meanwhile wait and then read what it wrote.
            $dir = $this->app->storageDir() . '/cache';
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            $lock = @fopen($dir . '/llms.lock', 'c');
            if ($lock !== false) {
                flock($lock, LOCK_EX);
            }
            try {
                $body = $cache->get($key, $ttl);
                if ($body === null) {
                    $body = $full ? $llms->full() : $llms->index();
                    $cache->put($key, $body);
                }
            } finally {
                if ($lock !== false) {
                    flock($lock, LOCK_UN);
                    fclose($lock);
                }
            }
        }
        return Response::text(self::plainText($body))
            ->withHeader('Cache-Control', 'public, max-age=3600')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * Served as text/plain with "nosniff" (SecurityHeaders::applyCommon): browsers never parse it as HTML.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function plainText(string $text): string
    {
        return $text;
    }

    /**
     * IndexNow's key-verification file: 404 for anything but today's actual key (feature off, or an old key from
     * before it was last re-enabled), so nothing here gives away whether IndexNow is in use.
     * @param array<string,string> $params
     */
    public function indexNowKeyFile(Request $request, array $params): Response
    {
        $key = $this->app->indexNow()->keyFile($params['key']);
        if ($key === null) {
            return $this->publicNotFound();
        }
        return Response::text($key);
    }

    /** Absolute URL of a page; uses the configured site URL (recommended) or the current host. */
    private function absoluteUrl(string $slug, bool $isPage = true): string
    {
        $base = rtrim($this->app->settings()->get('site_url', ''), '/');
        if ($base === '') {
            $req = $this->app->request();
            $host = $req !== null ? ($req->header('host') ?? $req->host) : 'localhost';
            $host = preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host) === 1 ? $host : 'localhost';
            $base = ($req !== null && $req->secure ? 'https' : 'http') . '://' . $host . rtrim($this->app->url('/'), '/');
        }
        if ($isPage && $slug === $this->app->settings()->get('home_slug', 'home')) {
            return self::safeUrl($base . '/');
        }
        return self::safeUrl($base . '/' . $slug);
    }

    /**
     * Site URLs are validated when saved; re-check here so nothing else can flow into robots.txt or link tags.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function safeUrl(string $url): string
    {
        return preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~\-/]*)?$#', $url) === 1 ? $url : '/';
    }

    /** Nothing published here: a redirect if a rule covers the address, otherwise a 404 that gets counted. */
    private function missing(Request $request): Response
    {
        $rule = $this->app->redirects()->match($request->path, $request->query);
        if ($rule !== null) {
            $response = $this->redirectFor($rule, $request);
            if ($response !== null) {
                return $response;
            }
        }
        $plugin = $this->pluginRoute($request);
        if ($plugin !== null) {
            return $plugin;
        }
        $this->app->notFoundLog()->record($request);
        return $this->publicNotFound();
    }

    /** Relaxed policy of plugin pages (as in the panel), plus the WebAssembly and workers apps like Converto use. */
    private const PLUGIN_ROUTE_CSP = "default-src 'self'; script-src 'self' 'unsafe-inline' 'wasm-unsafe-eval' blob:; worker-src 'self' blob:; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self' data: blob:; media-src 'self' data: blob:; frame-ancestors 'self'; form-action 'self'; base-uri 'none'; object-src 'none'";

    /**
     * A page a plugin serves on an address Aktora does not use (add_rewrite_rule): only where Aktora would answer
     * "page not found", only for plugins with the "routes" permission, never cached nor indexed.
     */
    /** Addresses that belong to Aktora whatever a plugin registers (panel, sign-in, plugin files, APIs). */
    public const RESERVED_PREFIXES = ['admin', 'install', 'oauth', 'plugins', 'media', 'aktora', 'mcp', 'assets', 'wp-ajax', 'cerca', '.well-known'];

    public static function reservedForAktora(string $path): bool
    {
        $first = strtolower(explode('/', trim($path, '/'), 2)[0]);
        foreach (self::RESERVED_PREFIXES as $prefix) {
            if ($first === $prefix || str_starts_with($first, $prefix . '.') || str_starts_with($first, $prefix . '?')) {
                return true;
            }
        }
        return false;
    }

    private function pluginRoute(Request $request): ?Response
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true) || !$this->app->plugins()->anyEnabled() || self::reservedForAktora($request->path)) {
            return null;
        }
        $rt = $this->app->wp('public');
        $response = $rt?->route($request->path);
        if ($response === null) {
            return null;
        }
        if ($this->app->tools()->maintenanceActive() && !$this->app->visitorSignedIn($request)) {
            return $this->maintenance();
        }
        $response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader(\Aktora\Core\App::PLUGIN_PAGE_HEADER, '1');
        $handWritten = $this->app->settings()->get('public_csp', (string)($this->app->config()['security']['public_csp'] ?? '')) !== '';
        $mode = $this->app->publicCsp()->mode();
        if ($handWritten || $mode === 'enforce') {
            $response->withHeader('Content-Security-Policy', self::PLUGIN_ROUTE_CSP);
        } elseif ($mode === 'report') {
            $response->withHeader('Content-Security-Policy-Report-Only', self::PLUGIN_ROUTE_CSP);
        }
        return $response;
    }

    /**
     * @param array<string,mixed> $rule
     * @return Response|null null when the destination page no longer exists or is offline
     */
    private function redirectFor(array $rule, Request $request): ?Response
    {
        if ($rule['target_type'] === 'gone') {
            $this->app->redirects()->hit((int)$rule['id']);
            $gone = $this->publicNotFound();
            return Response::html($gone->body(), 410);
        }
        $location = $this->app->redirects()->location($rule, $request->path, $request->query);
        if ($location === null) {
            return null;
        }
        // Rules are checked for loops when saved, but pages can go offline later (a scheduled withdrawal): never
        // send a browser round in circles.
        $loop = $this->app->redirects()->trace($request->path, $request->query);
        if ($loop !== null) {
            $this->app->logger()->warning('Redirect loop not followed', ['path' => mb_substr($request->path, 0, 191), 'rule' => (int)$rule['id']]);
            return null;
        }
        $this->app->redirects()->hit((int)$rule['id']);
        $code = (int)$rule['code'] === 302 ? 302 : 301;
        // Browsers keep a 301 forever unless told otherwise: an hour, so a corrected rule takes effect.
        return Response::redirect($location, $code)->withHeader('Cache-Control', $code === 301 ? 'public, max-age=3600' : 'no-store');
    }

    private function publicNotFound(): Response
    {
        $page = $this->app->pages()->findPublishedBySlug('404');
        if ($page !== null) {
            return Response::html($this->app->composer()->render($page), 404);
        }
        $lang = $this->app->languages()->main();
        $text = htmlspecialchars($this->app->text()->t('not_found', [], $lang), ENT_QUOTES, 'UTF-8');
        return Response::html('<!DOCTYPE html><html lang="' . htmlspecialchars($lang, ENT_QUOTES, 'UTF-8') . '"><head><meta charset="utf-8"><title>404</title><style>body{font-family:system-ui;display:grid;place-items:center;min-height:100vh;margin:0;color:#333}</style></head><body><div><h1>404</h1><p>' . $text . '</p></div></body></html>', 404);
    }
}
