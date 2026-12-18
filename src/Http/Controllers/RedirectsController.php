<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Redirects\Redirects;

final class RedirectsController extends BaseController
{
    private const IMPORT_MAX_BYTES = 1024 * 1024;

    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $tab = $request->queryString('tab') === '404' ? '404' : 'redirects';
        $search = mb_substr(trim($request->queryString('q')), 0, 100);
        return $this->render('admin/redirects/index', [
            'tab' => $tab,
            'search' => $search,
            'redirects' => $tab === 'redirects' ? $this->app->redirects()->all($search) : [],
            'notFound' => $tab === '404' ? $this->app->notFoundLog()->all() : [],
            'counts' => ['redirects' => $this->app->redirects()->count(), 'notFound' => $this->app->notFoundLog()->count()],
            'homeSlug' => $this->app->settings()->get('home_slug', 'home'),
        ]);
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params): Response
    {
        $source = mb_substr($request->queryString('source'), 0, Redirects::MAX_SOURCE);
        return $this->form(['id' => 0, 'source' => $source, 'match_type' => 'exact', 'target_type' => 'page', 'target_page_id' => null, 'target' => '', 'code' => 301, 'append_rest' => 0, 'note' => '', 'from_404' => $source !== '' ? '1' : '']);
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params): Response
    {
        if (!$this->app->auth()->can('publish_pages')) {
            return $this->app->errorResponse(403, PanelText::t('Non puoi cambiare il sito pubblicato.'));
        }
        $in = $this->input($request);
        if ($in === null) {
            return $this->form($request->post + ['id' => 0], [PanelText::t('Per un indirizzo esterno spunta la conferma: i visitatori lasceranno il sito.')], 422);
        }
        [$id, $errors, $notices] = $this->app->redirects()->save($in, null, $this->currentUserId(), $request->postString('from_404') === '1' ? 'not_found' : 'manual');
        if ($id === null) {
            return $this->form($request->post + ['id' => 0], $errors, 422);
        }
        $this->afterSave($request, $id, 'redirect.create', $notices);
        return $this->redirect('/admin/redirects');
    }

    /** @param array<string,string> $params */
    public function edit(Request $request, array $params): Response
    {
        $rule = $this->app->redirects()->find((int)$params['id']);
        return $rule === null ? $this->notFound() : $this->form($rule);
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        if ($this->app->redirects()->find($id) === null) {
            return $this->notFound();
        }
        if (!$this->app->auth()->can('publish_pages')) {
            return $this->app->errorResponse(403, PanelText::t('Non puoi cambiare il sito pubblicato.'));
        }
        $in = $this->input($request);
        if ($in === null) {
            return $this->form($request->post + ['id' => $id], [PanelText::t('Per un indirizzo esterno spunta la conferma: i visitatori lasceranno il sito.')], 422);
        }
        [$saved, $errors, $notices] = $this->app->redirects()->save($in, $id, $this->currentUserId(), 'manual');
        if ($saved === null) {
            return $this->form($request->post + ['id' => $id], $errors, 422);
        }
        $this->afterSave($request, $id, 'redirect.update', $notices);
        return $this->redirect('/admin/redirects');
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $rule = $this->app->redirects()->find($id);
        if ($rule === null) {
            return $this->notFound();
        }
        if (!$this->app->auth()->can('publish_pages')) {
            return $this->app->errorResponse(403, PanelText::t('Non puoi cambiare il sito pubblicato.'));
        }
        $this->app->redirects()->delete($id);
        $this->audit($request, 'redirect.delete', 'redirect', (string)$id, ['source' => $rule['source']]);
        $this->flash('success', PanelText::t('Redirect da {source} eliminato.', ['source' => (string)$rule['source']]));
        $page = (int)$request->postString('return_page', '0');
        return $this->redirect($page > 0 ? '/admin/pages/' . $page . '/edit' : '/admin/redirects');
    }

    /** @param array<string,string> $params */
    public function export(Request $request, array $params): Response
    {
        $this->audit($request, 'redirect.export', null, null);
        return (new Response($this->app->redirects()->exportCsv()))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="redirect.csv"');
    }

    /** @param array<string,string> $params */
    public function import(Request $request, array $params): Response
    {
        if (!$this->app->auth()->can('publish_pages')) {
            return $this->app->errorResponse(403, PanelText::t('Non puoi cambiare il sito pubblicato.'));
        }
        $file = $request->files['csv'] ?? null;
        $tmp = is_array($file) ? (string)($file['tmp_name'] ?? '') : '';
        if (!is_array($file) || (int)($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_file($tmp) || (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp))) {
            $this->flash('error', PanelText::t('Scegli un file CSV da importare.'));
            return $this->redirect('/admin/redirects');
        }
        if ((int)filesize($tmp) > self::IMPORT_MAX_BYTES) {
            $this->flash('error', PanelText::t('File troppo grande (al massimo 1 MB).'));
            return $this->redirect('/admin/redirects');
        }
        $csv = (string)file_get_contents($tmp, false, null, 0, self::IMPORT_MAX_BYTES);
        if (!mb_check_encoding($csv, 'UTF-8')) {
            $csv = mb_convert_encoding($csv, 'UTF-8', 'Windows-1252');
        }
        @set_time_limit(120);
        $report = $this->app->redirects()->importCsv($csv, $this->currentUserId(), $request->postString('external_ok') === '1');
        $this->audit($request, 'redirect.import', null, null, ['created' => $report['created'], 'updated' => $report['updated'], 'errors' => count($report['errors'])]);
        $counts = ['created' => $report['created'], 'updated' => $report['updated'], 'skipped' => count($report['errors'])];
        $this->flash($report['errors'] === [] ? 'success' : 'warn', $report['errors'] === []
            ? PanelText::t('Importazione: {created} creati, {updated} aggiornati.', $counts)
            : PanelText::t('Importazione: {created} creati, {updated} aggiornati, {skipped} righe scartate. {errors}', $counts + ['errors' => implode(' ', array_slice($report['errors'], 0, 5))]));
        return $this->redirect('/admin/redirects');
    }

    /** @param array<string,string> $params */
    public function forgetNotFound(Request $request, array $params): Response
    {
        if (!$this->app->auth()->can('publish_pages')) {
            return $this->app->errorResponse(403, PanelText::t('Non puoi cambiare il sito pubblicato.'));
        }
        $this->app->notFoundLog()->delete((int)$params['id']);
        return $this->redirect('/admin/redirects?tab=404');
    }

    /** @param array<string,string> $params */
    public function clearNotFound(Request $request, array $params): Response
    {
        if (!$this->app->auth()->can('publish_pages')) {
            return $this->app->errorResponse(403, PanelText::t('Non puoi cambiare il sito pubblicato.'));
        }
        $this->app->notFoundLog()->clear();
        $this->audit($request, 'not_found.clear', null, null);
        $this->flash('success', PanelText::t('Elenco degli indirizzi non trovati svuotato.'));
        return $this->redirect('/admin/redirects?tab=404');
    }

    /**
     * The rule as typed. Null when an external destination was chosen without the explicit confirmation.
     * @return array<string,string>|null
     */
    private function input(Request $request): ?array
    {
        $type = $request->postString('target_type');
        if ($type === 'url' && $request->postString('external_ok') !== '1') {
            return null;
        }
        return [
            'source' => $request->postString('source'),
            'match_type' => $request->postString('match_type'),
            'target_type' => $type,
            'target_page_id' => $request->postString('target_page_id'),
            'target' => $type === 'url' ? $request->postString('target_url') : $request->postString('target_path'),
            'code' => $request->postString('code', '301'),
            'append_rest' => $request->postString('append_rest'),
            'note' => $request->postString('note'),
        ];
    }

    /** @param list<string> $notices */
    private function afterSave(Request $request, int $id, string $action, array $notices): void
    {
        $rule = $this->app->redirects()->find($id);
        if ($rule !== null) {
            $this->app->notFoundLog()->forget((string)$rule['source']);
        }
        $this->audit($request, $action, 'redirect', (string)$id, ['source' => $rule['source'] ?? null, 'type' => $rule['target_type'] ?? null]);
        $this->flash('success', trim(PanelText::t('Redirect salvato.') . ' ' . implode(' ', $notices)));
    }

    /**
     * @param array<string,mixed> $rule
     * @param list<string> $errors
     */
    private function form(array $rule, array $errors = [], int $status = 200): Response
    {
        return $this->render('admin/redirects/edit', [
            'rule' => $rule,
            'errors' => $errors,
            'pages' => $this->app->pages()->all(),
            'homeSlug' => $this->app->settings()->get('home_slug', 'home'),
        ], $status);
    }
}
