<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

abstract class BaseController
{
    public function __construct(protected App $app)
    {
    }

    /** @param array<string,mixed> $data */
    protected function render(string $template, array $data = [], int $status = 200): Response
    {
        $installed = $this->app->isInstalled();
        $request = $this->app->request();
        $restore = $installed && $request !== null && $this->app->auth()->user() !== null ? $this->app->takePendingForm($request) : null;
        if ($restore !== null && $restore['auto']) {
            $this->flash('success', PanelText::t('Password confermata: completo l\'operazione che avevi avviato…'));
        } elseif ($restore !== null) {
            $this->flash('warn', $restore['files']
                ? PanelText::t('Abbiamo rimesso nel modulo i dati che avevi scritto: controllali e premi di nuovo il pulsante per salvare. I file scelti vanno selezionati di nuovo.')
                : PanelText::t('Abbiamo rimesso nel modulo i dati che avevi scritto: controllali e premi di nuovo il pulsante per salvare.'));
        }
        $base = [
            'nonce' => $this->app->nonce(),
            'csrf' => $installed ? $this->app->csrf()->token() : '',
            'user' => $installed ? $this->app->auth()->user() : null,
            'flashes' => $installed ? $this->app->session()->pullFlashes() : [],
            'url' => fn(string $p = '/') => $this->app->url($p),
            'siteName' => $installed ? $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME) : \Aktora\Core\Brand::NAME,
            'can' => fn(string $cap) => $installed && $this->app->auth()->can($cap),
            'version' => App::VERSION,
            // ?v= of the panel's files: not the version, which the sign-in page would show to anyone.
            'assetVersion' => $this->app->assetVersion(),
            // Dates are stored in UTC and shown in the site's time zone: $time->format($row['created_at']).
            'time' => $this->app->time(),
            'restoreForm' => $restore,
            // Tools whose own panel page appears in the menu (Statistiche).
            // "Multilingua": the site's languages (code => name), for the per-language placement of fragments and forms.
            'siteLanguages' => $installed ? $this->app->languages()->names() : [],
            // A newer version, for those who can install it: dashboard notice and dot in the menu.
            'updateNotice' => $installed && $this->app->auth()->can('manage_settings') ? $this->app->autoUpdater()->notice(time()) : null,
            // "hub": the menu entry of the modalità Hub, shown the same way while it is on.
            'toolsOn' => $installed ? array_merge(array_values(array_filter(['stats', 'links'], fn(string $t): bool => $this->app->tools()->enabled($t))), $this->app->hub()->enabled() ? ['hub'] : []) : [],
            // Whether "Accedi con Google" and its relatives can be offered (login, profile, confirmation, invitation).
            // Look of the panel: the user's choice or the site default (\Aktora\Core\PanelTheme).
            // The site's language of the panel (Impostazioni), for those who did not choose one.
            'panelLang' => $installed ? $this->app->settings()->get('panel_lang', \Aktora\I18n\PanelText::DEFAULT) : \Aktora\I18n\PanelText::lang(),
            'panel' => $installed ? \Aktora\Core\PanelTheme::resolve($this->app->settings(), $this->app->auth()->user()) : ['theme' => \Aktora\Core\PanelTheme::DEFAULT_THEME, 'appearance' => 'auto'],
            // A role that requires a passkey, without one, where none can be made: said at the top of every page.
            'passkeyWarning' => $installed ? $this->passkeyWarning() : null,
            // The site answers on another domain than its address: administrators are offered the guided move.
            'domainNotice' => $installed && $request !== null && $this->app->auth()->can('manage_settings') && $template !== 'admin/domain' ? $this->app->domainChange()->mismatch($request) : null,
            'google' => $installed && in_array($template, ['admin/login', 'admin/profile', 'admin/reauth', 'admin/invite', 'admin/users/edit'], true) && $this->app->googleLogin()->configured(),
        ];
        return Response::html($this->app->view()->render($template, array_merge($base, $data)), $status);
    }

    private function passkeyWarning(): ?string
    {
        $user = $this->app->auth()->user();
        $request = $this->app->request();
        if ($user === null || $request === null || !$this->app->auth()->requiresPasskey((string)$user['role']) || $this->app->passkeys()->count((int)$user['id']) > 0) {
            return null;
        }
        if ($this->app->passkeyGrace()) {
            return PanelText::t('Il sito ha cambiato dominio: le passkey valgono solo sul vecchio. Aggiungine una per questo indirizzo (Profilo → Passkey) entro il {date}.', [
                'date' => $this->app->time()->format(gmdate('Y-m-d H:i:s', $this->app->domainChange()->graceUntil())),
            ]);
        }
        $why = $this->app->passkeys()->unavailable($request);
        return $why === null ? null : PanelText::t('Il tuo ruolo richiede una passkey, ma da qui non si può creare. {why} Se l\'indirizzo pubblico del sito è sbagliato, correggilo in Impostazioni.', ['why' => $why]);
    }

    /**
     * Moves on to $path with a navigation the browser counts as same-site. Links opened from a webmail (Gmail,
     * Outlook) arrive cross-site, and an HTTP redirect keeps that label for the whole chain: the SameSite=Strict
     * session cookie set by this response would not come along to $path, which would find an empty session.
     * A meta refresh starts a new navigation from this page, so the cookie travels.
     */
    protected function sameSiteHop(string $path): Response
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $to = $this->app->url($path);
        $wait = $e(PanelText::t('Un momento…'));
        return Response::html('<!DOCTYPE html><html lang="' . $e(PanelText::lang()) . '"><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            . '<meta http-equiv="refresh" content="0;url=' . $e($to) . '"><title>' . $wait . '</title></head>'
            . '<body style="font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:90vh;color:#333">'
            . '<p>' . $wait . ' <a href="' . $e($to) . '">' . $e(PanelText::t('Continua')) . '</a></p></body></html>')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    protected function redirect(string $path): Response
    {
        return Response::redirect($this->app->url($path));
    }

    protected function flash(string $type, string $message): void
    {
        $this->app->session()->flash($type, $message);
    }

    protected function currentUserId(): ?int
    {
        $u = $this->app->auth()->user();
        return $u === null ? null : (int)$u['id'];
    }

    /**
     * The Turnstile check of a panel page failed: why goes to the log and the activity log, and the message says it.
     */
    protected function turnstileRefused(Request $request, string $where, string $login = ''): string
    {
        $t = $this->app->turnstile();
        $this->app->logger()->warning('Turnstile refused', ['where' => $where, 'reason' => $t->lastError()]);
        $this->app->audit()->record(null, $where === 'login' ? 'login.turnstile_failed' : 'turnstile.failed', $login !== '' ? 'user' : null, $login !== '' ? mb_substr($login, 0, 100) : null, $request->ip, $request->userAgent(), ['where' => $where, 'reason' => $t->lastError()]);
        return $t->refusalMessage();
    }

    /** @param array<string,mixed> $details */
    protected function audit(Request $request, string $action, ?string $targetType = null, ?string $targetId = null, array $details = []): void
    {
        $this->app->audit()->record($this->currentUserId(), $action, $targetType, $targetId, $request->ip, $request->userAgent(), $details);
    }

    /**
     * A preview as a panel page: the page itself in an isolated frame (sandbox, so a link followed inside stays
     * isolated too), with the width of a computer, tablet or phone and a light, dark or automatic colour scheme.
     * ?vista=computer|tablet|telefono and ?tema=auto|chiaro|scuro choose them (an assistant asks for them by link).
     */
    protected function previewFrame(Request $request, string $title, string $framePath, string $backPath): Response
    {
        $view = $request->queryString('vista');
        $theme = $request->queryString('tema');
        return $this->render('admin/preview_frame', [
            'previewTitle' => $title,
            'frameUrl' => $this->app->url($framePath),
            'backUrl' => $this->app->url($backPath),
            'device' => in_array($view, ['computer', 'tablet', 'telefono'], true) ? $view : 'computer',
            'scheme' => in_array($theme, ['auto', 'chiaro', 'scuro'], true) ? $theme : 'auto',
        ]);
    }

    protected function notFound(): Response
    {
        return $this->app->errorResponse(404, PanelText::t('Pagina non trovata.'));
    }
}
