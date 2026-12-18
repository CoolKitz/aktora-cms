<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Security\PanelAddress;
use Aktora\I18n\PanelText;

/** "Indirizzo del pannello": prepare in Impostazioni, confirm by opening the link on the new address, go back. */
final class PanelAddressController extends BaseController
{
    /** @param array<string,string> $params */
    public function prepare(Request $request, array $params): Response
    {
        $result = $this->app->panelAddress()->prepare($request->postString('panel_url'), $this->currentUserId() ?? 0);
        if (isset($result['error'])) {
            $this->flash('error', $result['error']);
            return $this->redirect('/admin/settings#pannello');
        }
        $this->app->session()->set('panel_check_link', $result['link'] ?? '');
        $this->audit($request, 'panel_url.prepare', 'settings', PanelAddress::SETTING, ['url' => PanelAddress::normalize($request->postString('panel_url'))]);
        return $this->redirect('/admin/settings#pannello');
    }

    /**
     * The link opened on the new address: proof that it reaches this site. Shows a button that switches the panel
     * there (a POST, so a link alone never changes anything).
     * @param array<string,string> $params
     */
    public function check(Request $request, array $params): Response
    {
        $pending = $this->app->panelAddress()->pendingFor($request, $params['token']);
        if ($pending === null) {
            return $this->app->errorResponse(404, PanelText::t('Link non valido o scaduto: preparalo di nuovo in Impostazioni → Indirizzo del pannello, e aprilo sul nuovo indirizzo.'));
        }
        return $this->render('admin/panel_check', ['panelUrl' => $pending['url'], 'token' => $params['token'], 'site' => rtrim($this->app->settings()->get('site_url', ''), '/')]);
    }

    /** @param array<string,string> $params */
    public function confirm(Request $request, array $params): Response
    {
        $pending = $this->app->panelAddress()->pendingFor($request, $params['token']);
        if ($pending === null) {
            return $this->app->errorResponse(404, PanelText::t('Link non valido o scaduto.'));
        }
        $this->app->panelAddress()->activate($pending['url']);
        $this->app->audit()->record($pending['user'] ?: null, 'panel_url.activate', 'settings', PanelAddress::SETTING, $request->ip, $request->userAgent(), ['url' => $pending['url']]);
        return Response::redirect($pending['url'] . '/admin/login?pannello=1');
    }

    /** @param array<string,string> $params */
    public function disable(Request $request, array $params): Response
    {
        $was = $this->app->panelAddress()->url();
        $this->app->panelAddress()->disable();
        $this->audit($request, 'panel_url.disable', 'settings', PanelAddress::SETTING, ['url' => $was]);
        $site = rtrim($this->app->settings()->get('site_url', ''), '/');
        return Response::redirect(($site !== '' ? $site : '') . '/admin/settings');
    }
}
