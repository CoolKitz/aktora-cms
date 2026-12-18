<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Tracking\Tracking;

/**
 * "Monitoraggio e pixel": analytics and advertising tags with their consent category, the consent manager
 * (iubenda or Aktora's banner), pages left out.
 */
final class TrackingController extends BaseController
{
    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->view($this->app->tracking()->current());
    }

    /** @param array<string,string> $params */
    public function save(Request $request, array $params): Response
    {
        [$tracking, $errors] = Tracking::normalize($request->post);
        if ($errors !== []) {
            return $this->view($tracking, $errors, 422);
        }
        $this->app->tracking()->save($tracking);
        $services = array_keys(array_filter($tracking['services'], static fn(array $s): bool => $s['id'] !== ''));
        $this->audit($request, 'tracking.saved', 'settings', 'tracking', [
            'mode' => Tracking::mode($tracking), 'services' => $services, 'custom' => count($tracking['custom']), 'excluded' => count($tracking['excluded']),
        ]);
        $this->flash('success', PanelText::t('Monitoraggio e pixel salvati: valgono già per tutte le pagine.'));
        return $this->redirect('/admin/tracking');
    }

    /**
     * @param array<string,mixed> $tracking
     * @param list<string> $errors
     */
    private function view(array $tracking, array $errors = [], int $status = 200): Response
    {
        // The same policy App sends to visitors: the panel setting, or the one in config.php.
        $csp = $this->app->settings()->get('public_csp', (string)($this->app->config()['security']['public_csp'] ?? ''));
        return $this->render('admin/tracking', [
            'tracking' => $tracking,
            'errors' => $errors,
            'pages' => $this->app->pages()->all(),
            'cspGaps' => $this->app->tracking()->cspGaps($csp, $tracking),
            'codeEditor' => true,
        ], $status);
    }
}
