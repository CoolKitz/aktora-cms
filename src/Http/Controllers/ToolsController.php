<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Http\LivePreview;
use Aktora\I18n\PanelText;
use Aktora\Tools\Tools;

/** "Strumenti": an overview of every tool with its switch, and a page of its own for each tool's settings. */
final class ToolsController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $catalog = new \Aktora\Tools\Catalog($this->app);
        return $this->render('admin/tools', [
            'groups' => $catalog->groups(),
            'maintenanceActive' => $this->app->tools()->maintenanceActive(),
        ]);
    }

    /**
     * "Ricostruisci l'indice" of the site search: every page indexed again, as much as fits in this request; the rest
     * follows by itself at the next searches.
     * @param array<string,string> $params
     */
    public function searchReindex(Request $request, array $params): Response
    {
        $index = $this->app->searchIndex();
        if ($index->engine() === null) {
            $this->flash('error', PanelText::t('Questo database non ha la ricerca a testo completo: la ricerca usa il motore di riserva, che non ha un indice da ricostruire.'));
            return $this->redirect('/admin/tools/search');
        }
        $index->clear();
        $left = $index->sync(20.0);
        $status = $index->status();
        $this->audit($request, 'tool.search_reindex', 'tool', 'search', ['pages' => $status['indexed'], 'left' => $left]);
        $this->flash('success', match (true) {
            $left === 0 && $status['indexed'] === 1 => PanelText::t('Indice ricostruito: 1 pagina.'),
            $left === 0 => PanelText::t('Indice ricostruito: {n} pagine.', ['n' => $status['indexed']]),
            default => PanelText::t('Indicizzate {n} pagine; le altre {left} si aggiungono da sole alle prossime ricerche.', ['n' => $status['indexed'], 'left' => $left]),
        });
        return $this->redirect('/admin/tools/search');
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        if (!isset(Tools::LIST[$params['key']])) {
            return $this->notFound();
        }
        return $this->view($params['key']);
    }

    /**
     * The switch on the overview: on or off with the settings already saved. A tool that has nothing to show yet
     * (no number, no text, no key) is switched on all the same, and the user lands on its page to finish it.
     * @param array<string,string> $params
     */
    public function toggle(Request $request, array $params): Response
    {
        $key = $params['key'];
        if (!isset(Tools::LIST[$key])) {
            return $this->notFound();
        }
        $tools = $this->app->tools();
        $enabled = $request->postString('enabled') === '1';
        $was = $tools->enabled($key);
        if ($enabled === $was) {
            return $this->redirect('/admin/tools#' . $key);
        }
        if ($key === 'protected' && !$enabled && ($error = $this->protectedOffError()) !== '') {
            $this->flash('error', $error);
            return $this->redirect('/admin/tools/protected');
        }
        $tools->save($key, $enabled, $tools->config($key));
        $this->afterSave($request, $key, $enabled, $was);
        [$state, $tone] = (new \Aktora\Tools\Catalog($this->app))->status($key);
        if ($enabled && $tone === 'warn' && $key !== 'maintenance') {
            $this->flash('warn', PanelText::t('{state}: completa le impostazioni qui sotto.', ['state' => $state]));
            return $this->redirect('/admin/tools/' . $key);
        }
        return $this->redirect('/admin/tools#' . $key);
    }

    /**
     * The live preview on a tool's page: a page of the site with the tool as the form now says, saved or not.
     * Sandboxed (scripts run in an opaque origin, away from the panel) and frameable only by the panel itself.
     * @param array<string,string> $params
     */
    public function preview(Request $request, array $params): Response
    {
        $key = $params['key'];
        if (!in_array($key, Tools::PREVIEWABLE, true)) {
            return $this->notFound();
        }
        [$config] = $this->app->tools()->normalize($key, $request->post);
        $pageId = (int)$request->postString('preview_page', '0');
        $page = $pageId > 0 ? $this->app->pages()->find($pageId) : null;
        $page ??= $this->app->pages()->findBySlug($this->app->settings()->get('home_slug', 'home'));
        $page ??= ['id' => 0, 'title' => PanelText::t('Anteprima'), 'html' => '<main><h1>' . htmlspecialchars(PanelText::t('Anteprima'), ENT_QUOTES, 'UTF-8') . '</h1><p>' . htmlspecialchars(PanelText::t('Il sito non ha ancora una pagina iniziale.'), ENT_QUOTES, 'UTF-8') . '</p></main>', 'css' => '', 'js' => '', 'head' => '', 'lang' => PanelText::lang()];
        $page['tools_body_end'] = $this->app->tools()->preview($key, $config) . LivePreview::GUARD;
        return Response::html($this->app->composer()->render($page))
            ->withHeader('Content-Security-Policy', "sandbox allow-scripts; frame-ancestors 'self'")
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** @param array<string,string> $params */
    public function save(Request $request, array $params): Response
    {
        $key = $params['key'];
        if (!isset(Tools::LIST[$key])) {
            return $this->notFound();
        }
        $tools = $this->app->tools();
        if (self::inputTruncated($request)) {
            return $this->view($key, [self::truncated()], null, 422);
        }
        $enabled = $request->postString('enabled') === '1';
        [$config, $errors] = $tools->normalize($key, $request->post);
        if ($key === 'protected' && !$enabled && ($error = $this->protectedOffError()) !== '') {
            $errors[] = $error;
        }
        // Google reviews: the API key is kept apart, encrypted, and never shown again (empty field = unchanged).
        $apiKey = $key === 'reviews' ? trim($request->postString('api_key')) : '';
        if ($apiKey !== '' && !\Aktora\Tools\Reviews::validApiKey($apiKey)) {
            $errors[] = PanelText::t('La chiave API non sembra valida: copiala da Google Cloud → API e servizi → Credenziali.');
        }
        if ($errors !== []) {
            return $this->view($key, $errors, ['enabled' => $enabled, 'config' => $config], 422);
        }
        $was = $tools->enabled($key);
        if ($key === 'reviews') {
            if ($request->postString('api_key_remove') === '1') {
                $this->app->reviews()->setApiKey('');
            } elseif ($apiKey !== '') {
                $this->app->reviews()->setApiKey($apiKey);
            }
        }
        $tools->save($key, $enabled, $config);
        $this->afterSave($request, $key, $enabled, $was);
        return $this->redirect('/admin/tools/' . $key);
    }

    /** Switching the tool off must not quietly open pages that were meant to stay closed. */
    private function protectedOffError(): string
    {
        $protected = $this->app->pageAccess()->protectedSlugs();
        return $protected === [] ? '' : PanelText::t('Prima togli la password da queste pagine (nell\'editor di ciascuna): {pages}. Spegnere lo strumento le renderebbe visibili a tutti.', ['pages' => '/' . implode(', /', $protected)]);
    }

    /** What follows any change of a tool, from its page or from the overview's switch. */
    private function afterSave(Request $request, string $key, bool $enabled, bool $was): void
    {
        $tools = $this->app->tools();
        if ($key === 'languages') {
            $this->forgetRemovedLanguages();
        }
        $this->audit($request, 'tools.saved', 'tool', $key, ['enabled' => $enabled]);
        $name = \Aktora\Tools\Catalog::name($key);
        $this->flash('success', match (true) {
            $enabled && !$was => PanelText::t('"{name}" acceso.', ['name' => $name]),
            !$enabled && $was => PanelText::t('"{name}" spento: non lascia più nulla sul sito.', ['name' => $name]),
            default => PanelText::t('Impostazioni di "{name}" salvate.', ['name' => $name]),
        });
        if ($key === 'maintenance' && $enabled) {
            $this->flash('warn', $tools->maintenanceActive()
                ? PanelText::t('Il sito è in manutenzione: i visitatori vedono la pagina di manutenzione, tu (entrato nel pannello) vedi il sito normale.')
                : PanelText::t('La data di fine della manutenzione è già passata: il sito è visibile a tutti.'));
        }
        if ($key === 'reviews' && $enabled && $tools->ready('reviews') && $this->app->reviews()->data($this->app->languages()->main()) === null) {
            $error = $this->app->reviews()->refresh();
            $this->flash($error === '' ? 'success' : 'warn', $error === '' ? PanelText::t('Recensioni scaricate da Google.') : $error);
        }
    }

    private static function truncated(): string
    {
        return PanelText::t('Il server ha ricevuto solo una parte del modulo (limite max_input_vars di PHP): non è stato salvato nulla. Riprova o chiedi di alzare il limite.');
    }

    /** PHP drops the fields beyond max_input_vars without a word: saving what is left would lose data quietly. */
    private static function inputTruncated(Request $request): bool
    {
        $max = (int)ini_get('max_input_vars');
        return $max > 0 && count($request->post, COUNT_RECURSIVE) >= $max;
    }

    /** After the languages changed: the copies of Google reviews of languages no longer on the site go. */
    private function forgetRemovedLanguages(): void
    {
        $keep = array_map(static fn(string $l): string => 'reviews_cache_' . $l, $this->app->languages()->all());
        $k = $this->app->db()->quoteIdent('key');
        foreach ($this->app->db()->fetchAll("SELECT $k AS name FROM {settings} WHERE $k LIKE 'reviews%'") as $r) {
            $name = (string)$r['name'];
            if (str_starts_with($name, 'reviews_cache_') && !in_array($name, $keep, true) && $this->app->settings()->get($name, '') !== '') {
                $this->app->settings()->set($name, '');
            }
        }
    }

    /**
     * "Testi per il visitatore" of one language.
     * @param array<string,string> $params
     */
    public function saveTexts(Request $request, array $params): Response
    {
        if (!$this->app->tools()->enabled('languages')) {
            return $this->notFound();
        }
        if (self::inputTruncated($request)) {
            return $this->view('languages', [self::truncated()], null, 422);
        }
        $lang = $params['lang'];
        $rows = $request->post['texts'] ?? [];
        $errors = $this->app->languages()->saveTexts($lang, is_array($rows) ? $rows : []);
        if ($errors !== []) {
            return $this->view('languages', $errors, null, 422);
        }
        $this->audit($request, 'tools.texts_saved', 'tool', 'languages', ['lang' => $lang]);
        $this->flash('success', PanelText::t('Testi salvati.'));
        return $this->redirect('/admin/tools/languages#texts-' . $lang);
    }

    /**
     * "Cerca l'attività": the places Google finds for a name, to choose the place_id.
     * @param array<string,string> $params
     */
    public function reviewsSearch(Request $request, array $params): Response
    {
        $limiter = $this->app->limiter();
        $who = (string)($this->app->auth()->user()['id'] ?? '');
        if ($limiter->retryAfter('reviews-search', $who, 20, 3600, 3600) > 0) {
            return $this->view('reviews', [PanelText::t('Troppe ricerche in un\'ora: riprova più tardi.')], null, 429);
        }
        $limiter->hit('reviews-search', $who, 3600);
        [$found, $error] = $this->app->reviews()->searchPlaces($request->postString('query'), $this->app->reviews()->apiKey());
        return $this->view('reviews', $error !== '' ? [$error] : [], null, 200, ['query' => $request->postString('query'), 'found' => $found]);
    }

    /** @param array<string,string> $params */
    public function reviewsRefresh(Request $request, array $params): Response
    {
        // Each update is a paid call to Google: at most one every few minutes, whoever presses the button.
        $limiter = $this->app->limiter();
        $wait = $limiter->retryAfter('reviews-refresh', 'site', 1, 300, 300);
        if ($wait > 0) {
            $this->flash('warn', PanelText::t('Le recensioni sono state aggiornate da poco: riprova tra {n} minuti.', ['n' => max(1, (int)ceil($wait / 60))]));
            return $this->redirect('/admin/tools/reviews');
        }
        $limiter->hit('reviews-refresh', 'site', 300);
        $error = $this->app->reviews()->refresh();
        $this->audit($request, 'reviews.refreshed', 'tool', 'reviews', ['ok' => $error === '']);
        $this->flash($error === '' ? 'success' : 'warn', $error === '' ? PanelText::t('Recensioni aggiornate da Google.') : $error);
        return $this->redirect('/admin/tools/reviews');
    }

    /**
     * A tool's own page.
     * @param list<string> $errors
     * @param array{enabled: bool, config: array<string,mixed>}|null $posted what was sent, when it had errors
     * @param array{query?: string, found?: list<array{id:string, name:string, address:string}>} $placeSearch
     */
    private function view(string $key, array $errors = [], ?array $posted = null, int $status = 200, array $placeSearch = []): Response
    {
        $tools = $this->app->tools();
        [$name, $description, $group] = Tools::LIST[$key];
        $on = $tools->enabled($key);
        [$statusText, $tone] = $on ? (new \Aktora\Tools\Catalog($this->app))->status($key) : [PanelText::t('Spento'), 'off'];
        return $this->render('admin/tool', [
            'key' => $key,
            'name' => $name,
            'description' => $description,
            'group' => $group,
            'icon' => \Aktora\Tools\Catalog::ICONS[$key] ?? '',
            'statusText' => $statusText,
            'statusTone' => $tone,
            's' => $posted ?? ['enabled' => $on, 'config' => $tools->config($key)],
            'errors' => $errors,
            'pages' => $this->app->pages()->all(),
            'homeSlug' => $this->app->settings()->get('home_slug', 'home'),
            'maintenanceActive' => $tools->maintenanceActive(),
            'protectedSlugs' => $this->app->pageAccess()->protectedSlugs(),
            'searchPageClash' => $this->app->pages()->findBySlug('cerca') !== null,
            'searchEngine' => $key === 'search' ? $this->app->searchIndex()->engine() : null,
            'searchStatus' => $key === 'search' ? $this->app->searchIndex()->status() : null,
            'reviewsKeySet' => $this->app->reviews()->apiKey() !== '',
            'reviewsCache' => $this->app->reviews()->cached(),
            'reviewsData' => $this->app->reviews()->data($this->app->languages()->main()),
            'placeSearch' => $placeSearch,
            'linkState' => $this->app->linkChecker()->state(),
            'languageTexts' => $this->app->languages()->texts(),
            // The site's own texts in its main language, as examples in the fields that stand in for them: what
            // visitors read when the field stays empty, whatever language the panel speaks.
            'siteText' => fn(string $textKey, array $vars = []): string => $this->app->text()->t($textKey, $vars, $this->app->languages()->main()),
            // What an empty colour field stands for, so the swatch shows the colour visitors will actually see.
            'primary' => $this->app->siteStyle()->current()['colors']['primario'] ?: '#1d1d1f',
        ], $status);
    }
}
