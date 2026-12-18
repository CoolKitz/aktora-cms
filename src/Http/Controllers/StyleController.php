<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Style\SiteStyle;

/**
 * "Stile del sito": colours, fonts per text level, base style, global CSS and JS; preview on any page before
 * saving; history of saved versions.
 */
final class StyleController extends BaseController
{
    /** Shown when "Pagina di esempio" is chosen for the preview: every level the style can touch. */
    private static function sample(): string
    {
        $h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<main style="max-width:48rem;margin:3rem auto;padding:0 1.25rem">' . "\n"
            . '  <h1>' . $h(PanelText::t('Titolo H1 della pagina')) . "</h1>\n"
            . '  <p>' . PanelText::html('Un paragrafo di testo normale con un {a}collegamento{/a}, per vedere colori, font e dimensioni scelti.', ['a' => '<a href="#">', '/a' => '</a>']) . "</p>\n"
            . '  <h2>' . $h(PanelText::t('Titolo H2')) . "</h2>\n"
            . '  <p>' . $h(PanelText::t('Secondo paragrafo: lo stile del sito si applica a tutte le pagine, che possono comunque cambiarlo con il loro CSS.')) . "</p>\n"
            . '  <h3>' . $h(PanelText::t('Titolo H3')) . "</h3>\n"
            . '  <h4>' . $h(PanelText::t('Titolo H4')) . "</h4>\n"
            . '  <h5>' . $h(PanelText::t('Titolo H5')) . "</h5>\n"
            . '  <h6>' . $h(PanelText::t('Titolo H6')) . "</h6>\n"
            . '  <p><button type="button">' . $h(PanelText::t('Pulsante')) . "</button></p>\n"
            . "</main>\n";
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->view($this->app->siteStyle()->current());
    }

    /** @param array<string,string> $params */
    public function save(Request $request, array $params): Response
    {
        [$style, $errors] = SiteStyle::normalize($request->post);
        if ($errors !== []) {
            return $this->view($style, $errors, 422);
        }
        $id = $this->app->siteStyle()->save($style, $this->currentUserId());
        $this->audit($request, 'style.saved', 'site_style', (string)$id, ['base' => $style['base'], 'css' => strlen($style['css']), 'js' => strlen($style['js'])]);
        $this->flash('success', PanelText::t('Stile del sito salvato: vale già per tutte le pagine.'));
        return $this->redirect('/admin/style');
    }

    /**
     * A page of the site (or the sample) with the style as it is in the form, not yet saved. Same sandbox as page
     * previews: the global JS runs in an opaque origin, away from the admin.
     * @param array<string,string> $params
     */
    public function preview(Request $request, array $params): Response
    {
        [$style] = SiteStyle::normalize($request->post);
        $pageId = (int)$request->postString('preview_page', '0');
        $page = $pageId > 0 ? $this->app->pages()->find($pageId) : null;
        $page ??= ['id' => 0, 'title' => PanelText::t('Esempio'), 'html' => self::sample(), 'css' => '', 'js' => '', 'head' => '', 'lang' => PanelText::lang()];
        // The saved style is skipped (no_site_style) while snippets and forms are added, then the posted one goes in.
        $page['no_site_style'] = 1;
        $page = $this->app->composer()->withAutomatic($page);
        $page['no_site_style'] = 0;
        $page = $this->app->composer()->withSiteStyle($page, $style);
        $html = $this->app->renderer()->render($page, $this->app->settings()->get('site_name', ''), [], $this->app->composer()->fragmentsFor((string)($page['html'] ?? '')));
        return Response::html($html)
            ->withHeader('Content-Security-Policy', "sandbox allow-scripts allow-forms allow-popups; frame-ancestors 'none'")
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** @param array<string,string> $params */
    public function restore(Request $request, array $params): Response
    {
        $version = $this->app->siteStyle()->version((int)$params['id']);
        if ($version === null) {
            return $this->notFound();
        }
        $id = $this->app->siteStyle()->save($version, $this->currentUserId(), 'Ripristinata la versione ' . (int)$params['id']); // kept in Italian: SiteStyle::noteLabel() translates it
        $this->audit($request, 'style.restored', 'site_style', (string)$id, ['from' => (int)$params['id']]);
        $this->flash('success', PanelText::t('Versione ripristinata: è di nuovo lo stile in uso.'));
        return $this->redirect('/admin/style');
    }

    /**
     * @param array<string,mixed> $style
     * @param list<string> $errors
     */
    private function view(array $style, array $errors = [], int $status = 200): Response
    {
        $siteStyle = $this->app->siteStyle();
        $families = array_keys(SiteStyle::SYSTEM_FONTS);
        foreach ($style['fonts'] as $f) {
            $families[] = $f['family'];
        }
        $byMedia = [];
        foreach ($style['fonts'] as $f) {
            $byMedia[$f['media']] = $f;
        }
        return $this->render('admin/style', [
            'style' => $style,
            'errors' => $errors,
            'fontFiles' => $siteStyle->fontFiles(),
            'fontByMedia' => $byMedia,
            'families' => array_values(array_unique($families)),
            'history' => $siteStyle->history(),
            'pages' => $this->app->pages()->all(),
            'generated' => $siteStyle->css(array_merge($style, ['css' => ''])),
            'codeEditor' => true,
        ], $status);
    }
}
