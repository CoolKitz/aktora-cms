<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\I18n;

use Aktora\Core\App;

/**
 * "Multilingua": the languages of the site (a main one and the others), the home page of each, and the language
 * switcher. The root "/" always shows the main language's home (the "Pagina iniziale" of the settings): no
 * redirect by browser language, so search engines and visitors always get the same page at the same address.
 */
final class Languages
{
    public const STYLES = ['code' => 'Sigla (IT · EN)', 'name' => 'Nome della lingua (Italiano · English)', 'select' => 'Menu a tendina'];
    /** All the site's own visitor texts together, at most (JSON bytes). */
    public const TEXTS_MAX_BYTES = 300_000;

    public function __construct(private App $app)
    {
    }

    public function enabled(): bool
    {
        return $this->app->tools()->enabled('languages');
    }

    /** The main language: the tool's choice, otherwise the language of the home page. */
    public function main(): string
    {
        if ($this->enabled()) {
            return (string)($this->app->tools()->config('languages')['main'] ?? 'it');
        }
        $home = $this->app->pages()->findBySlug($this->app->settings()->get('home_slug', 'home'));
        return SiteText::base((string)($home['lang'] ?? 'it'));
    }

    /** @return list<string> main language first; only the main one with the tool off */
    public function all(): array
    {
        if (!$this->enabled()) {
            return [$this->main()];
        }
        $others = $this->app->tools()->config('languages')['others'] ?? [];
        return array_values(array_unique(array_merge([$this->main()], is_array($others) ? $others : [])));
    }

    /** @return array<string,string> code => name in its own language; [] with the tool off */
    public function names(): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $custom = $this->app->tools()->config('languages')['names'] ?? [];
        $out = [];
        foreach ($this->all() as $code) {
            $out[$code] = is_array($custom) && is_string($custom[$code] ?? null) && $custom[$code] !== '' ? $custom[$code] : (SiteText::BUILT_IN[$code] ?? strtoupper($code));
        }
        return $out;
    }

    /**
     * The site's own versions of the visitor texts, by language: a setting of their own ("languages_texts"), apart
     * from the tools' settings that every request reads.
     * @return array<string, array<string,string>>
     */
    public function texts(): array
    {
        $raw = json_decode($this->app->settings()->get('languages_texts', ''), true);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $lang => $rows) {
            if (is_string($lang) && is_array($rows)) {
                foreach ($rows as $k => $v) {
                    if (is_string($k) && is_string($v)) {
                        $out[$lang][$k] = $v;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Saves one language's texts (the others stay as they are). Returns the errors, empty when saved.
     * @param array<mixed> $rows key => text, as posted
     * @return list<string>
     */
    public function saveTexts(string $lang, array $rows): array
    {
        if (!in_array($lang, $this->all(), true)) {
            return [PanelText::t('Questa lingua non è tra quelle del sito.')];
        }
        $clean = [];
        foreach ($rows as $key => $text) {
            if (is_string($key) && isset(SiteText::TEXTS[$key]) && is_string($text) && mb_check_encoding($text, 'UTF-8')) {
                $text = mb_substr(trim((string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $text)), 0, 600);
                if ($text !== '') {
                    $clean[$key] = $text;
                }
            }
        }
        $all = $this->texts();
        // Languages no longer on the site lose their texts here.
        $all = array_intersect_key($all, array_flip($this->all()));
        if ($clean === []) {
            unset($all[$lang]);
        } else {
            $all[$lang] = $clean;
        }
        $json = (string)json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($json) > self::TEXTS_MAX_BYTES) {
            return [PanelText::t('I testi del sito superano {n} KB in tutto: accorciane qualcuno.', ['n' => intdiv(self::TEXTS_MAX_BYTES, 1000)])];
        }
        $this->app->settings()->set('languages_texts', $json);
        $this->app->text()->reset();
        $this->app->pageCache()->clear();
        return [];
    }

    /**
     * Whether a page can be a language's home: published, not protected, in that language.
     * @param array<string,mixed>|null $page
     */
    public static function canBeHome(?array $page, string $lang): bool
    {
        return $page !== null && $page['status'] === 'published' && !\Aktora\Tools\PageAccess::isProtected($page)
            && SiteText::base((string)$page['lang']) === $lang;
    }

    /** The language a page's texts use: its own when it is one of the site's languages, otherwise the main one. */
    public function forPage(string $pageLang): string
    {
        $base = SiteText::base($pageLang);
        return $this->enabled() && !in_array($base, $this->all(), true) ? $this->main() : $base;
    }

    /**
     * The published home page of a language: the settings' home for the main one, the tool's choice for the others.
     * @return array<string,mixed>|null
     */
    public function home(string $lang): ?array
    {
        $pages = $this->app->pages();
        if ($lang === $this->main()) {
            return $pages->findPublishedBySlug($this->app->settings()->get('home_slug', 'home'));
        }
        $id = (int)(($this->app->tools()->config('languages')['homes'] ?? [])[$lang] ?? 0);
        $page = $id > 0 ? $pages->find($id) : null;
        return self::canBeHome($page, $lang) ? $page : null;
    }

    private function path(string $slug): string
    {
        return $this->app->url($slug === $this->app->settings()->get('home_slug', 'home') ? '/' : '/' . $slug);
    }

    /**
     * The switcher for a page: each language links to the page's translation, or to that language's home when the
     * page has none (a language without either is left out).
     * @param array<string,mixed> $page
     */
    public function switcher(array $page, int $n): string
    {
        $names = $this->names();
        if (count($names) < 2) {
            return '';
        }
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $current = SiteText::base((string)($page['lang'] ?? $this->main()));
        $translations = [];
        foreach ($this->app->pages()->translations(isset($page['translation_group']) ? (string)$page['translation_group'] : null) as $t) {
            $translations[SiteText::base($t['lang'])] ??= $t['slug'];
        }
        $items = [];
        foreach ($names as $code => $name) {
            if ($code === $current) {
                $items[] = [$code, $name, $this->path((string)($page['slug'] ?? '')), true];
                continue;
            }
            $slug = $translations[$code] ?? null;
            if ($slug === null) {
                $home = $this->home($code);
                $slug = $home !== null ? (string)$home['slug'] : null;
            }
            if ($slug !== null) {
                $items[] = [$code, $name, $this->path($slug), false];
            }
        }
        if (count($items) < 2) {
            return '';
        }
        $style = (string)($this->app->tools()->config('languages')['style'] ?? 'code');
        $label = $this->app->text()->t('lang.label');
        if ($style === 'select') {
            $id = 'aktora-lang-' . $n;
            $out = '<div class="aktora-lang aktora-lang--select"><label class="al-label" for="' . $id . '">' . $e($label) . '</label><select id="' . $id . '" data-aktora-lang>';
            foreach ($items as [$code, $name, $href, $isCurrent]) {
                $out .= '<option value="' . $e($href) . '" lang="' . $e($code) . '"' . ($isCurrent ? ' selected' : '') . '>' . $e($name) . '</option>';
            }
            return $out . '</select></div>';
        }
        $out = '<nav class="aktora-lang aktora-lang--' . ($style === 'name' ? 'name' : 'code') . '" aria-label="' . $e($label) . '"><ul>';
        foreach ($items as [$code, $name, $href, $isCurrent]) {
            $text = $style === 'name' ? $name : strtoupper($code);
            $out .= '<li><a href="' . $e($href) . '" hreflang="' . $e($code) . '" lang="' . $e($code) . '"' . ($style === 'name' ? '' : ' title="' . $e($name) . '"')
                . ($isCurrent ? ' aria-current="true"' : '') . '>' . $e($text) . '</a></li>';
        }
        return $out . '</ul></nav>';
    }

    public const CSS = '.aktora-lang ul{display:flex;flex-wrap:wrap;gap:.15rem .6rem;margin:0;padding:0;list-style:none;align-items:center}'
        . '.aktora-lang--code li+li::before{content:"·";margin-right:.6rem;opacity:.5}'
        . '.aktora-lang a{color:inherit;text-decoration:none;opacity:.7}.aktora-lang a:hover{opacity:1;text-decoration:underline}'
        . '.aktora-lang a[aria-current]{opacity:1;font-weight:700}'
        . '.aktora-lang .al-label{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}'
        . '.aktora-lang select{font:inherit;padding:.3rem .5rem;border-radius:6px}'
        . '.aktora-lang a:focus-visible,.aktora-lang select:focus-visible{outline:3px solid #2563eb;outline-offset:2px}';

    /** The drop-down goes to the chosen language's page. */
    public const JS = '(function(){document.querySelectorAll("select[data-aktora-lang]").forEach(function(s){s.addEventListener("change",function(){if(s.value)location.href=s.value})})})();';
}
