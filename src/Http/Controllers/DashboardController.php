<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

final class DashboardController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $cfg = $this->app->config();
        $configFile = $this->app->rootDir() . '/config/config.php';
        $perms = is_file($configFile) ? (fileperms($configFile) & 0o777) : 0;
        $security = [
            ['label' => 'HTTPS', 'ok' => $request->secure, 'hint' => PanelText::t('Attiva un certificato SSL e forza HTTPS. Senza, il browser non separa le pagine del sito dal pannello: il JavaScript di una pagina può leggere il pannello di chi è collegato.')],
            ['label' => PanelText::t('2FA obbligatoria per gli admin'), 'ok' => in_array('admin', $cfg['security']['require_2fa_roles'] ?? [], true), 'hint' => PanelText::t('Imposta require_2fa_roles in config.')],
            ['label' => PanelText::t('Debug disattivato'), 'ok' => empty($cfg['debug']), 'hint' => PanelText::t('Imposta debug => false in produzione.')],
            ['label' => PanelText::t('config.php non leggibile da altri utenti'), 'ok' => $perms === 0 || ($perms & 0o007) === 0, 'hint' => 'chmod 640 config/config.php'],
            ['label' => PanelText::t('Indirizzo pubblico del sito impostato'), 'ok' => $this->app->settings()->get('site_url', '') !== '', 'hint' => PanelText::t('Impostazioni → Indirizzo pubblico del sito: serve per link canonici, sitemap e condivisione, e senza le pagine non vengono messe in cache.')],
            ['label' => PanelText::t('Recupero password via email attivo'), 'ok' => $this->app->passwordReset()->available(), 'hint' => PanelText::t('Serve l\'invio email via SMTP e l\'indirizzo pubblico del sito (Impostazioni): senza, chi dimentica la password deve chiederla a un amministratore.')],
            ['label' => PanelText::t('Cartella storage protetta'), 'ok' => is_file($this->app->storageDir() . '/.htaccess'), 'hint' => PanelText::t('Assicurati che storage/ non sia servita dal web server.')],
        ];
        return $this->render('admin/dashboard', [
            'counts' => [
                'pages' => $this->app->pages()->count(),
                'published' => $this->app->pages()->countPublished(),
                'media' => $this->app->mediaRepo()->count(),
                'users' => $this->app->users()->count(),
            ],
            'security' => $security,
            'homeProblem' => $this->homeProblem(),
            'maintenance' => $this->app->tools()->maintenanceActive(),
            'pluginAttention' => $this->app->auth()->can('manage_settings') && $this->app->plugins()->anyEnabled() ? $this->app->plugins()->needingAttention() : 0,
            'brokenLinks' => $this->app->tools()->enabled('links') && $this->app->auth()->can('manage_pages') ? $this->app->linkChecker()->counts()['broken'] : 0,
            'recent' => $this->app->auth()->can('view_audit') ? $this->app->audit()->recent(8) : [],
            // Content saved before the stricter check of active content (0.60.1) that it would refuse today: listed
            // for the administrators, never changed by itself.
            'storedCode' => $this->app->auth()->can('manage_settings') ? \Aktora\Pages\StoredCode::find($this->app) : [],
        ]);
    }

    /** Why the site's root would answer 404, or null when the home page is there and online. */
    private function homeProblem(): ?string
    {
        $slug = $this->app->settings()->get('home_slug', 'home');
        $page = $this->app->pages()->findBySlug($slug);
        if ($page === null) {
            return PanelText::t('La pagina iniziale non esiste: in Impostazioni è indicato lo slug "{slug}", ma nessuna pagina lo usa. La radice del sito risponde "pagina non trovata".', ['slug' => $slug]);
        }
        if ($page['status'] !== 'published') {
            return PanelText::t('La pagina iniziale "{title}" non è pubblicata: la radice del sito risponde "pagina non trovata".', ['title' => (string)$page['title']]);
        }
        return null;
    }
}
