<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

use Aktora\Core\App;
use Aktora\Forms\FormFields;

/**
 * Puts together what a page shows besides its own code: reusable snippets and contact forms, either written in
 * the html as <!--snippet:key--> / <!--form:slug--> or inserted automatically by their placement settings.
 * PageRenderer then resolves every marker in one pass, with a single expansion budget.
 */
final class Composer
{
    public function __construct(private App $app)
    {
    }

    /**
     * Adds the markers of automatically inserted snippets and forms, unless the page already writes them.
     * Order: top snippets (header), top forms, the page, bottom forms, bottom snippets (footer) — so a form
     * placed "at the bottom" sits above the footer. Full documents get them right after <body …> and right
     * before </body>, fragments at their start and end.
     * @param array<string,mixed> $page
     * @return array<string,mixed>
     */
    public function withAutomatic(array $page): array
    {
        $page = $this->withSiteStyle($page);
        $pageId = (int)($page['id'] ?? 0);
        $lang = $this->app->languages()->forPage((string)($page['lang'] ?? ''));
        $snippets = $this->app->snippets()->automaticFor($pageId, $lang);
        $forms = $this->app->forms()->automaticFor($pageId, $lang);
        if ($snippets['top'] === [] && $snippets['bottom'] === [] && $forms['top'] === [] && $forms['bottom'] === []) {
            return $page;
        }
        $html = (string)($page['html'] ?? '');
        $markers = static function (string $kind, array $keys) use ($html): string {
            $out = '';
            foreach ($keys as $key) {
                if (preg_match('/<!--\s*' . $kind . '\s*:\s*' . preg_quote($key, '/') . '\s*-->/i', $html) !== 1) {
                    $out .= '<!--' . $kind . ':' . $key . '-->';
                }
            }
            return $out;
        };
        $top = $markers('snippet', $snippets['top']) . $markers('form', $forms['top']);
        $bottom = $markers('form', $forms['bottom']) . $markers('snippet', $snippets['bottom']);
        if (preg_match('/^\s*(<!doctype|<html)/i', $html) === 1) {
            if ($top !== '') {
                $html = preg_match('/<body\b[^>]*>/i', $html) === 1
                    ? (preg_replace('/<body\b[^>]*>/i', '$0' . $top, $html, 1) ?? $html)
                    : (preg_replace('#</head>#i', '$0' . $top, $html, 1) ?? $html);
            }
            if ($bottom !== '') {
                $html = preg_match('#</body>#i', $html) === 1 ? (preg_replace('#</body>#i', $bottom . '$0', $html, 1) ?? $html) : $html . $bottom;
            }
        } else {
            $html = $top . $html . $bottom;
        }
        $page['html'] = $html;
        return $page;
    }

    /**
     * The site style's CSS and JS for the renderer, unless the page opted out ("Non usare lo stile del sito").
     * @param array<string,mixed> $page
     * @param array<string,mixed>|null $style a style to show instead of the saved one (preview)
     * @return array<string,mixed>
     */
    public function withSiteStyle(array $page, ?array $style = null): array
    {
        if ((int)($page['no_site_style'] ?? 0) === 1) {
            return $page;
        }
        $page['site_css'] = $this->app->siteStyle()->css($style);
        $page['site_js'] = $this->app->siteStyle()->js($style);
        return $page;
    }

    /**
     * Monitoring and pixels for a public page (never for previews: they would count the editors' visits).
     * @param array<string,mixed> $page
     * @return array<string,mixed>
     */
    public function withTracking(array $page): array
    {
        $t = $this->app->tracking()->forPage((int)($page['id'] ?? 0));
        $page['tracking_head'] = $t['head'];
        $page['tracking_body_start'] = $t['body_start'];
        $page['tracking_body_end'] = $t['body_end'];
        return $page;
    }

    /**
     * Everything the markers in $html point to, keyed as PageRenderer looks them up: snippets by key, forms as
     * "form:slug". An inactive form resolves to nothing; an unknown one to an inert placeholder.
     * @return array<string, array{html:string, css:string, js:string}>
     */
    public function fragmentsFor(string $html): array
    {
        // At most Markers::MAX_* different ones of each kind: the others stay inert comments.
        $out = $this->app->snippets()->indexedByKeysReferencedIn($html);
        foreach (Markers::lists($html) as [$prefix, $limit]) {
            $out[PageList::key($prefix, $limit)] ??= ['html' => $this->app->pageList()->render($prefix, PageList::limit($limit)), 'css' => '', 'js' => ''];
        }
        $slugs = Markers::keys(Markers::FORM, $html, Markers::MAX_FORMS);
        if ($slugs === []) {
            return $out;
        }
        $siteKey = $this->app->settings()->get('turnstile_site_key', '');
        foreach ($this->app->forms()->findBySlugs($slugs) as $form) {
            $out['form:' . $form['slug']] = (int)$form['active'] === 1
                ? ['html' => self::formHtml($this->app, $form, $siteKey), 'css' => (string)($form['css'] ?? ''), 'js' => '']
                : ['html' => '<!-- modulo "' . $form['slug'] . '" disattivato -->', 'css' => '', 'js' => ''];
        }
        return $out;
    }

    /**
     * Shorthand for the usual pair: automatic insertions, then render.
     * @param array<string,mixed> $page
     * @param list<array{lang:string, url:string}> $alternates
     */
    public function render(array $page, array $alternates = []): string
    {
        $this->app->text()->setLang($this->app->languages()->forPage((string)($page['lang'] ?? '')));
        $page = $this->withAutomatic($page);
        return $this->app->tools()->enhance($this->app->renderer()->render($page, $this->app->settings()->get('site_name', ''), $alternates, $this->fragmentsFor((string)($page['html'] ?? ''))), $page);
    }

    /** @param array<string,mixed> $form */
    public static function formHtml(App $app, array $form, string $siteKey): string
    {
        [$fields] = FormFields::parse((string)$form['fields']);
        return FormFields::snippet(
            $app->url('/forms/' . $form['slug']),
            $fields,
            (string)($form['honeypot'] ?? 'website'),
            (int)($form['turnstile'] ?? 1) === 1,
            $siteKey,
            (string)$form['slug'],
            (string)($form['submit_label'] ?? '') !== '' ? (string)$form['submit_label'] : $app->text()->t('form.submit'),
        );
    }
}
