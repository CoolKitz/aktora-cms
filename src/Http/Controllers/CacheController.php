<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Pages\PageCache;
use Aktora\I18n\PanelText;

final class CacheController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $homeSlug = $this->app->settings()->get('home_slug', 'home');
        $cache = $this->app->pageCache();
        $pages = array_map(static function (array $p) use ($cache, $homeSlug): array {
            $key = PageCache::keyFor((string)$p['slug'], $homeSlug);
            $p['cached'] = $cache->has($key);
            return $p;
        }, array_values(array_filter($this->app->pages()->all(), static fn(array $p): bool => $p['status'] === 'published')));
        return $this->render('admin/cache', [
            'stats' => $cache->stats(),
            'pages' => $pages,
            'homeSlug' => $homeSlug,
            'values' => $this->values(),
        ]);
    }

    /** @param array<string,string> $params */
    public function save(Request $request, array $params): Response
    {
        $enabled = $request->postString('page_cache_enabled') === '1' ? '1' : '0';
        $ttl = max(0, min(10080, (int)$request->postString('page_cache_ttl_minutes', '0'))); // at most a week
        $browser = max(0, min(86400, (int)$request->postString('page_cache_browser_seconds', '0'))); // at most a day
        $s = $this->app->settings();
        $s->set('page_cache_enabled', $enabled);
        $s->set('page_cache_ttl_minutes', (string)$ttl);
        $s->set('page_cache_browser_seconds', (string)$browser);
        $this->audit($request, 'cache.settings', null, null, ['enabled' => $enabled, 'ttl' => $ttl, 'browser' => $browser]);
        $this->flash('success', PanelText::t('Impostazioni della cache salvate.'));
        return $this->redirect('/admin/cache');
    }

    /** @param array<string,string> $params */
    public function clear(Request $request, array $params): Response
    {
        $this->app->pageCache()->clear();
        $this->audit($request, 'cache.clear', null, null);
        $this->flash('success', PanelText::t('Cache svuotata.'));
        return $this->redirect('/admin/cache');
    }

    /** @param array<string,string> $params */
    public function forgetPage(Request $request, array $params): Response
    {
        $page = $this->app->pages()->find((int)$params['id']);
        if ($page === null) {
            return $this->notFound();
        }
        $key = PageCache::keyFor((string)$page['slug'], $this->app->settings()->get('home_slug', 'home'));
        $this->app->pageCache()->forget($key);
        $this->audit($request, 'cache.forget_page', 'page', (string)$page['id'], ['slug' => $page['slug']]);
        $this->flash('success', PanelText::t('Pagina tolta dalla cache: alla prossima visita viene generata di nuovo.'));
        return $this->redirect('/admin/cache');
    }

    /** @return array<string,string> */
    private function values(): array
    {
        $s = $this->app->settings();
        return [
            'page_cache_enabled' => $s->get('page_cache_enabled', '1'),
            'page_cache_ttl_minutes' => $s->get('page_cache_ttl_minutes', '0'),
            'page_cache_browser_seconds' => $s->get('page_cache_browser_seconds', '0'),
        ];
    }
}
