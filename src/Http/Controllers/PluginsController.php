<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Wp\Permissions;
use Aktora\Wp\PluginManager;
use Aktora\Wp\WpExit;
use Aktora\I18n\PanelText;

final class PluginsController extends BaseController
{
    private const PLUGIN_PAGE_CSP = "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'";

    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $plugins = [];
        foreach ($this->app->plugins()->discover() as $p) {
            $scan = $p['status'] !== null && $p['status']['scan'] !== null ? json_decode((string)$p['status']['scan'], true) : null;
            $enabled = (int)($p['status']['enabled'] ?? 0) === 1;
            $state = $p['status'] !== null ? PluginManager::permissionState($p['status']) : null;
            if ($state !== null && $enabled && !$state['changed'] && !$this->app->plugins()->scanIsCurrent($p['slug'])) {
                $state['changed'] = true; // files replaced (e.g. via FTP) but not executed yet
                $state['attention'] = true;
            }
            $plugins[] = $p + ['scanResult' => is_array($scan) ? $scan : null, 'enabled' => $enabled, 'perm' => $state, 'data' => $this->app->plugins()->data($p['slug'])];
        }
        $pages = [];
        $errors = [];
        $routes = [];
        if ($this->app->plugins()->anyEnabled()) {
            $rt = $this->app->wp('admin');
            if ($rt !== null) {
                foreach ($rt->menu->pages() as $slug => $page) {
                    $pages[] = ['slug' => $slug, 'title' => $page['menu'] ?: $page['title'], 'plugin' => $page['plugin']];
                }
                $errors = $rt->loadErrors;
                $routes = $this->routesByPlugin($rt->rewrites);
            }
        }
        return $this->render('admin/plugins/index', [
            'plugins' => $plugins,
            'pluginPages' => $pages,
            'loadErrors' => $errors,
            'pluginsDir' => $this->app->plugins()->pluginsDir(),
            'zipAvailable' => class_exists(\ZipArchive::class),
            'permissionCatalog' => Permissions::catalog(),
            'pluginRoutes' => $routes,
            'legacyTables' => self::legacyTables($this->app->settings()->get('sandbox_legacy_tables')),
        ]);
    }

    /** @return list<string> */
    private static function legacyTables(string $json): array
    {
        $list = json_decode($json, true);
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /**
     * The notice about wp_* tables left to the WordPress sharing the database, once read.
     * @param array<string,string> $params
     */
    public function dismissLegacyTables(Request $request, array $params): Response
    {
        $this->app->settings()->set('sandbox_legacy_tables', '');
        return $this->redirect('/admin/plugins');
    }

    /** @param array<string,string> $params */
    public function upload(Request $request, array $params): Response
    {
        $file = $request->files['file'] ?? null;
        if (!is_array($file) || (int)($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            $this->flash('error', PanelText::t('Nessun file zip ricevuto.'));
            return $this->redirect('/admin/plugins');
        }
        $tmp = (string)$file['tmp_name'];
        if (!is_file($tmp) || (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp)) || strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) !== 'zip') {
            $this->flash('error', PanelText::t('Carica un file .zip.'));
            return $this->redirect('/admin/plugins');
        }
        $result = $this->app->plugins()->installZip($tmp);
        if (isset($result['error'])) {
            $this->flash('error', $result['error']);
            return $this->redirect('/admin/plugins');
        }
        $scan = $this->app->plugins()->scan($result['slug']);
        $this->audit($request, 'plugin.install', 'plugin', $result['slug'], ['blocked' => count($scan['blocked']), 'warnings' => count($scan['warnings'])]);
        $this->flash('success', PanelText::t('Plugin installato e scansionato: controlla il risultato prima di attivarlo.'));
        return $this->redirect('/admin/plugins');
    }

    /** @param array<string,string> $params */
    public function scan(Request $request, array $params): Response
    {
        try {
            $scan = $this->app->plugins()->scan($params['slug']);
        } catch (\Throwable $e) {
            $this->flash('error', PanelText::t('Scansione fallita: {error}', ['error' => $e->getMessage()]));
            return $this->redirect('/admin/plugins');
        }
        $this->audit($request, 'plugin.scan', 'plugin', $params['slug'], ['blocked' => count($scan['blocked']), 'warnings' => count($scan['warnings'])]);
        $this->flash($scan['blocked'] ? 'error' : 'success', $scan['blocked']
            ? PanelText::t('Il plugin usa funzioni non consentite: non può essere attivato.')
            : PanelText::t('{n} avvisi da rivedere; nessuna funzione bloccata.', ['n' => count($scan['warnings'])]));
        return $this->redirect('/admin/plugins');
    }

    /**
     * Approves every permission the plugin asks for (with the chosen network hosts) and activates it; on an active
     * plugin it approves the new permissions.
     * @param array<string,string> $params
     */
    public function enable(Request $request, array $params): Response
    {
        $slug = $params['slug'];
        $hosts = null;
        if ($request->postString('hosts_form') === '1') {
            $hosts = array_values(array_filter(array_map('strval', array_filter((array)($request->post['hosts'] ?? []), 'is_string'))));
            $invalid = [];
            foreach (preg_split('/[\s,]+/', $request->postString('hosts_extra')) ?: [] as $extra) {
                if ($extra === '') {
                    continue;
                }
                if (Permissions::cleanHost($extra) === null) {
                    $invalid[] = $extra;
                } else {
                    $hosts[] = $extra;
                }
            }
            if ($invalid !== []) {
                $this->flash('error', PanelText::t('Domini non validi: {list}. Scrivi solo il nome, per esempio api.esempio.it o *.esempio.it.', ['list' => implode(', ', array_slice($invalid, 0, 5))]));
                return $this->redirect('/admin/plugins');
            }
            if (count($hosts) > Permissions::MAX_HOSTS) {
                $this->flash('error', PanelText::t('Puoi approvare al massimo {n} domini.', ['n' => Permissions::MAX_HOSTS]));
                return $this->redirect('/admin/plugins');
            }
        }
        $wasEnabled = (int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', [$slug]) === 1;
        $errors = $this->app->plugins()->enable($slug, $request->postString('acknowledge') === '1', $hosts, $request->postString('grant_attempted') === '1');
        if ($errors) {
            $this->flash('error', implode(' ', $errors));
            return $this->redirect('/admin/plugins');
        }
        $granted = $this->app->plugins()->granted($slug) ?? ['permissions' => [], 'hosts' => []];
        $this->audit($request, $wasEnabled ? 'plugin.permissions' : 'plugin.enable', 'plugin', $slug, ['permissions' => $granted['permissions'], 'hosts' => $granted['hosts']]);
        if (!$wasEnabled) {
            $this->runLifecycle('activate', $slug);
        }
        $this->app->pageCache()->clear();
        $this->flash('success', $wasEnabled ? PanelText::t('Permessi approvati.') : PanelText::t('Permessi approvati e plugin attivato.'));
        return $this->redirect('/admin/plugins');
    }

    /**
     * Deactivates the plugin and withdraws its permissions.
     * @param array<string,string> $params
     */
    public function revoke(Request $request, array $params): Response
    {
        if ((int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', [$params['slug']]) === 1) {
            $this->runLifecycle('deactivate', $params['slug']);
        }
        $this->app->plugins()->revoke($params['slug']);
        $this->app->pageCache()->clear();
        $this->audit($request, 'plugin.revoke', 'plugin', $params['slug']);
        $this->flash('success', PanelText::t('Permessi revocati e plugin disattivato.'));
        return $this->redirect('/admin/plugins');
    }

    /** @param array<string,string> $params */
    public function disable(Request $request, array $params): Response
    {
        $this->runLifecycle('deactivate', $params['slug']);
        $this->app->plugins()->disable($params['slug']);
        $this->app->pageCache()->clear();
        $this->audit($request, 'plugin.disable', 'plugin', $params['slug']);
        $this->flash('success', PanelText::t('Plugin disattivato.'));
        return $this->redirect('/admin/plugins');
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params): Response
    {
        $withData = $request->postString('with_data') === '1';
        $data = $this->app->plugins()->data($params['slug']);
        $this->app->plugins()->remove($params['slug'], $withData);
        $this->app->pageCache()->clear();
        $this->audit($request, 'plugin.delete', 'plugin', $params['slug'], $withData ? ['options' => $data['options'], 'tables' => $data['tables']] : ['data' => 'kept']);
        $this->flash('success', $withData ? PanelText::t('Plugin eliminato insieme ai suoi dati.') : PanelText::t('Plugin eliminato. I suoi dati restano nel database.'));
        return $this->redirect('/admin/plugins');
    }

    /** @param array<string,string> $params */
    public function page(Request $request, array $params): Response
    {
        $rt = $this->app->wp('admin');
        if ($rt === null) {
            return $this->notFound();
        }
        try {
            $html = $rt->renderAdminPage($params['page']);
        } catch (WpExit $e) {
            return $this->withPluginCsp($e->response ?? Response::text(''));
        }
        if ($html === null) {
            return $this->notFound();
        }
        $page = $rt->menu->page($params['page']);
        $response = $this->render('admin/plugins/page', [
            'pluginHtml' => $html,
            'pageTitle' => (string)($page['title'] ?? $params['page']),
            'pluginSlug' => (string)($page['plugin'] ?? ''),
            // The plugin's script runs on this page: the layout's forms (sign out) carry the plugin token.
            'csrf' => $this->app->csrf()->pluginToken(),
        ]);
        return $this->withPluginCsp($response);
    }

    /**
     * Settings API target (admin_url('options.php')).
     * @param array<string,string> $params
     */
    public function saveOptions(Request $request, array $params): Response
    {
        $rt = $this->app->wp('admin');
        if ($rt === null) {
            return $this->notFound();
        }
        $group = $request->postString('option_page');
        if (!$this->app->auth()->can('manage_settings')) {
            return $this->app->errorResponse(403, PanelText::t('Non hai i permessi per salvare queste impostazioni.'));
        }
        $errors = $rt->saveSettings($group, $request->post);
        $this->audit($request, 'plugin.settings', 'plugin', $group, ['errors' => count($errors)]);
        $back = $request->header('referer');
        $target = is_string($back) && str_contains($back, '/admin/plugins/page/') ? $back : $this->app->url('/admin/plugins');
        $target = preg_replace('/([?&])settings-updated=[^&]*&?/', '$1', $target) ?? $target;
        $target = rtrim($target, '?&') . (str_contains($target, '?') ? '&' : '?') . 'settings-updated=' . ($errors ? 'false' : 'true');
        if ($errors) {
            $this->flash('error', implode(' ', $errors));
        }
        return Response::redirect($target);
    }

    /**
     * admin-post.php emulation.
     * @param array<string,string> $params
     */
    public function adminPost(Request $request, array $params): Response
    {
        $rt = $this->app->wp('admin');
        if ($rt === null) {
            return $this->notFound();
        }
        $action = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$request->input('action', '')) ?? '';
        $response = $rt->adminPost($action, true);
        return $response === null ? $this->notFound() : $this->withPluginCsp($response);
    }

    /**
     * admin-ajax.php emulation.
     * @param array<string,string> $params
     */
    public function ajax(Request $request, array $params): Response
    {
        if (!$this->sameSite($request)) {
            return Response::json(['success' => false, 'data' => 'origin'], 403);
        }
        $this->app->session();
        $rt = $this->app->wp('ajax');
        if ($rt === null) {
            return Response::text('0', 400);
        }
        $action = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$request->input('action', '')) ?? '';
        if ($action === '') {
            return Response::text('0', 400);
        }
        // The handlers for signed-in users (wp_ajax_*) run only with the panel's token (POST, or ?_token= from
        // wp_nonce_url on a panel page): otherwise any page's script could call them as the visiting administrator.
        // Without it the request is a visitor's (wp_ajax_nopriv_*).
        $loggedIn = $this->app->auth()->user() !== null;
        $given = $request->query['_token'] ?? null;
        $privileged = $loggedIn && ($request->isMethodSafe()
            ? is_string($given) && (hash_equals($this->app->csrf()->token(), $given) || hash_equals($this->app->csrf()->pluginToken(), $given))
            : $this->app->csrf()->validate($request, true));
        $response = $privileged ? ($rt->ajax($action, true) ?? $rt->ajax($action, false)) : $rt->ajax($action, false);
        return $response === null ? Response::text('0', 400) : $response;
    }

    /**
     * Serves plugin static files (css/js/images); PHP is never served.
     * @param array<string,string> $params
     */
    public function asset(Request $request, array $params): Response
    {
        $asset = $this->app->plugins()->asset($params['slug'], $params['path']);
        if ($asset === null) {
            return $this->notFound();
        }
        $etag = '"' . substr((string)hash_file('sha256', $asset['path']), 0, 32) . '"';
        if ($request->header('if-none-match') === $etag) {
            return (new Response('', 304))->withHeader('ETag', $etag);
        }
        return Response::file($asset['path'], $asset['mime'])
            ->withHeader('Content-Length', (string)filesize($asset['path']))
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'public, max-age=86400')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            // Ignored when the file is used as a sub-resource; neutralises SVG/HTML opened directly on our origin.
            ->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
    }

    /**
     * The addresses each plugin answers (add_rewrite_rule), readable, with the Aktora pages that take precedence.
     * @param list<array{regex:string, query:string, plugin:?string}> $rewrites
     * @return array<string, list<array{address:string, taken:list<string>, link:bool}>>
     */
    private function routesByPlugin(array $rewrites): array
    {
        $slugs = array_map(fn($p) => (string)$p['slug'], $this->app->db()->fetchAll("SELECT slug FROM {pages} WHERE status = 'published'"));
        $reserved = array_merge(PublicController::RESERVED_PREFIXES, ['sitemap.xml', 'robots.txt', 'llms.txt']);
        $out = [];
        foreach ($rewrites as $rule) {
            if ($rule['plugin'] === null) {
                continue;
            }
            // "^converto/?$" → "/converto/", "^item/([0-9]+)/?$" → "/item/…/"
            $readable = (string)preg_replace(['/^\^/', '/\$$/', '/\/\?$/', '/\([^)]*\)[?*+]?/', '/\\\\(.)/'], ['', '', '', '…', '$1'], $rule['regex']);
            $address = '/' . trim($readable, '/') . (str_ends_with($rule['regex'], '/?$') ? '/' : '');
            $taken = [];
            foreach (array_merge($slugs, $reserved) as $slug) {
                if (@preg_match('#^' . $rule['regex'] . '#', $slug) === 1) {
                    $taken[] = '/' . $slug;
                }
            }
            if (PublicController::reservedForAktora($address) && !in_array('/' . strtok(trim($address, '/'), '/'), $taken, true)) {
                $taken[] = '/' . strtok(trim($address, '/'), '/');
            }
            // A link only to an address of this site ("/\\evil.example" is another site for the browser).
            $out[$rule['plugin']][] = ['address' => $address, 'taken' => array_slice($taken, 0, 5), 'link' => \Aktora\Core\App::publicReturnPath($address) !== null];
        }
        return $out;
    }

    private function runLifecycle(string $event, string $slug): void
    {
        $rt = $this->app->wp('admin');
        if ($rt === null) {
            return;
        }
        $header = $this->app->plugins()->header($slug);
        if ($header !== null) {
            $rt->action('aktora_' . $event . '_' . $slug . '/' . $header['file']);
        }
    }

    private function withPluginCsp(Response $r): Response
    {
        // A panel window the plugin's script opens lands in another browsing-context group (the panel's is
        // "same-origin"): the script cannot read it, nor the panel's token in it.
        return $r->withHeader('Content-Security-Policy', self::PLUGIN_PAGE_CSP)
            ->withHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');
    }

    private function sameSite(Request $request): bool
    {
        $source = $request->header('origin') ?? $request->header('referer');
        if ($source === null || $source === 'null') {
            return $request->isMethodSafe();
        }
        $host = parse_url($source, PHP_URL_HOST);
        $expected = strtolower(explode(':', $request->header('host') ?? $request->host)[0]);
        return is_string($host) && strtolower($host) === $expected;
    }
}
