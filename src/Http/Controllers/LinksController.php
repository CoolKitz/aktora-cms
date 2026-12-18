<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

/** "Link rotti": the results, "Controlla ora" (run by the browser one step at a time), ignoring a link. */
final class LinksController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $checker = $this->app->linkChecker();
        return $this->render('admin/links', [
            'enabled' => $this->app->tools()->enabled('links'),
            'state' => $checker->state(),
            'counts' => $checker->counts(),
            'results' => $checker->results(),
        ]);
    }

    /** @param array<string,string> $params */
    public function start(Request $request, array $params): Response
    {
        if (!$this->app->tools()->enabled('links')) {
            return $this->notFound();
        }
        $checker = $this->app->linkChecker();
        if (!$checker->state()['running'] || $request->postString('restart') === '1') {
            $checker->start('manual');
            $this->audit($request, 'links.check_started', 'tool', 'links');
        }
        return $this->redirect('/admin/links');
    }

    /** @param array<string,string> $params */
    public function step(Request $request, array $params): Response
    {
        if (!$this->app->tools()->enabled('links')) {
            return Response::json(['running' => false], 404);
        }
        $result = $this->app->linkChecker()->step(8.0);
        if ($request->header('x-aktora-step') === '1') {
            return Response::json($result);
        }
        return $this->redirect('/admin/links');
    }

    /** @param array<string,string> $params */
    public function ignore(Request $request, array $params): Response
    {
        $ignored = $request->postString('ignored', '1') === '1';
        if (!$this->app->linkChecker()->setIgnored((int)$params['id'], $ignored)) {
            return $this->notFound();
        }
        $this->audit($request, $ignored ? 'links.ignored' : 'links.unignored', 'link', $params['id']);
        $this->flash('success', $ignored ? PanelText::t('Link ignorato: non verrà più segnalato.') : PanelText::t('Il link torna tra quelli segnalati.'));
        return $this->redirect('/admin/links');
    }
}
