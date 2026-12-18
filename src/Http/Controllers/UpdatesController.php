<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Update\UpdateException;
use Aktora\Update\Updater;

/** Impostazioni → Aggiornamenti: version check, the update run step by step, the way back. */
final class UpdatesController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $u = $this->app->updater();
        $check = $u->lastCheck();
        // Look again at most every six hours when the page is opened.
        if ($u->hasKey() && !$u->busy() && ($check === null || time() - $check['checked'] > 21600)) {
            $check = $u->check();
        }
        $newest = $check['newest'] ?? null;
        return $this->render('admin/updates', [
            'version' => App::VERSION,
            'channel' => $u->channel(),
            'hasKey' => $u->hasKey(),
            'reports' => $u->reports(),
            'acceptsCommands' => $u->acceptsCommands(),
            'held' => $u->held(),
            'server' => $u->server(),
            'check' => $check,
            'state' => $u->state(),
            'busy' => $u->busy(),
            'canRollback' => $u->canRollback(),
            'requirements' => $u->requirements($newest['php_min'] ?? null, (int)($newest['size'] ?? 0)),
            'auto' => [
                'enabled' => $this->app->autoUpdater()->enabled(),
                'window' => $this->app->autoUpdater()->window(),
                'notify' => $this->app->autoUpdater()->notifyMode(),
                'email' => $this->app->settings()->get('update_notify_email', ''),
                'next' => (int)$this->app->settings()->get('update_next_tick', '0'),
                'checked' => (int)$this->app->settings()->get('update_next_check', '0') - \Aktora\Update\AutoUpdater::CHECK_EVERY,
                'candidate' => $this->app->autoUpdater()->candidate(time()),
            ],
            'cron' => 'php ' . $this->app->rootDir() . '/bin/aktora cron',
            'cronUrl' => rtrim($this->app->settings()->get('site_url', ''), '/') . $this->app->autoUpdater()->cronPath(),
            'cronLast' => (int)$this->app->settings()->get('update_cron_last', '0'),
        ]);
    }

    /** @param array<string,string> $params */
    public function settings(Request $request, array $params): Response
    {
        $key = trim($request->postString('update_key'));
        if ($key !== '' && preg_match('/^[A-Za-z0-9_-]{20,100}$/', $key) !== 1) {
            $this->flash('error', PanelText::t('La chiave di aggiornamento non è nel formato atteso.'));
            return $this->redirect('/admin/updates');
        }
        $remove = $request->postString('remove_key') === '1';
        $this->app->updater()->saveSettings($remove ? '' : ($key !== '' ? $key : null), $request->postString('update_channel'), $request->postString('update_report') === '1', $request->postString('update_commands') === '1');
        $this->audit($request, 'update.settings', 'aktora', null, ['channel' => $request->postString('update_channel'), 'key' => $remove ? 'removed' : ($key !== '' ? 'changed' : 'kept'), 'report' => $request->postString('update_report') === '1', 'commands' => $request->postString('update_commands') === '1']);
        $this->flash('success', PanelText::t('Impostazioni degli aggiornamenti salvate.'));
        return $this->redirect('/admin/updates');
    }

    /** @param array<string,string> $params */
    public function auto(Request $request, array $params): Response
    {
        $email = trim($request->postString('update_notify_email'));
        $mode = $request->postString('update_notify');
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->flash('error', PanelText::t('L\'indirizzo per gli avvisi non è valido.'));
            return $this->redirect('/admin/updates');
        }
        if ($mode !== 'admins' && $email === '') {
            $this->flash('error', PanelText::t('Scrivi l\'indirizzo a cui mandare gli avvisi.'));
            return $this->redirect('/admin/updates');
        }
        $auto = $request->postString('update_auto') === '1';
        $this->app->autoUpdater()->saveSettings($auto, (int)$request->postString('window_from'), (int)$request->postString('window_to'), $mode, $email);
        $this->audit($request, 'update.auto_settings', 'aktora', null, ['auto' => $auto, 'notify' => $mode]);
        $this->flash('success', PanelText::t('Aggiornamenti automatici e avvisi salvati.'));
        return $this->redirect('/admin/updates');
    }

    /** @param array<string,string> $params */
    public function cronKey(Request $request, array $params): Response
    {
        $this->app->autoUpdater()->rotateCronKey();
        $this->audit($request, 'update.cron_key', 'aktora');
        $this->flash('success', PanelText::t('Indirizzo del cron cambiato: aggiornalo anche nel cron del tuo hosting.'));
        return $this->redirect('/admin/updates');
    }

    /** @param array<string,string> $params */
    public function check(Request $request, array $params): Response
    {
        $result = $this->app->updater()->check();
        if ($result['error'] !== '') {
            $this->flash('error', $result['error']);
        } else {
            $this->flash('success', $result['newest'] !== null ? PanelText::t('È disponibile la versione {version}.', ['version' => $result['newest']['version']]) : PanelText::t('Questo sito ha la versione più recente.'));
        }
        return $this->redirect('/admin/updates');
    }

    /** @param array<string,string> $params */
    public function start(Request $request, array $params): Response
    {
        try {
            $version = $this->app->updater()->start($this->currentUserId(), $request->postString('version'));
            $this->audit($request, 'update.requested', 'aktora', $version);
        } catch (UpdateException $e) {
            $this->flash('error', $e->getMessage());
        }
        return $this->redirect('/admin/updates');
    }

    /**
     * One step. Called in a loop by the page (fetch, JSON); without JavaScript the "Continua" button posts here.
     * @param array<string,string> $params
     */
    public function step(Request $request, array $params): Response
    {
        $result = $this->app->updater()->step();
        if ($request->header('x-aktora-step') === '1') {
            return Response::json($result)->withHeader('Cache-Control', 'no-store');
        }
        if ($result['status'] === 'failed') {
            $this->flash('error', $result['message']);
        }
        return $this->redirect('/admin/updates');
    }

    /** @param array<string,string> $params */
    public function rollback(Request $request, array $params): Response
    {
        if (!PanelText::typed($request->postString('confirm'), 'TORNA INDIETRO')) {
            $this->flash('error', PanelText::t('Per tornare alla versione precedente scrivi {word}.', ['word' => PanelText::t('TORNA INDIETRO')]));
            return $this->redirect('/admin/updates');
        }
        try {
            $rescue = $this->app->updater()->prepareRollback($this->currentUserId());
        } catch (UpdateException $e) {
            $this->flash('error', $e->getMessage());
            return $this->redirect('/admin/updates');
        }
        return $this->render('admin/updates_rescue', ['rescue' => $rescue]);
    }

    /** @param array<string,string> $params */
    public function dismiss(Request $request, array $params): Response
    {
        try {
            $this->app->updater()->dismiss();
        } catch (UpdateException $e) {
            $this->flash('error', $e->getMessage());
        }
        return $this->redirect('/admin/updates');
    }
}
