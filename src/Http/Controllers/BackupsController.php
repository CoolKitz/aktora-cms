<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Backup\BackupException;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

final class BackupsController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $s = $this->app->settings();
        return $this->render('admin/backups', [
            'backups' => $this->app->backups()->list(),
            'auto' => $s->get('backup_auto', '0') === '1',
            'keep' => (int)$s->get('backup_keep', '7'),
            'last' => (int)$s->get('backup_last', '0'),
            'maxUpload' => ini_get('upload_max_filesize') ?: '?',
        ]);
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params): Response
    {
        $password = $request->postString('password');
        $portable = $request->postString('portable') === '1';
        if ($portable) {
            if (mb_strlen($password) < 12) {
                $this->flash('error', PanelText::t('Per un backup scaricabile scegli una password di almeno 12 caratteri.'));
                return $this->redirect('/admin/backups');
            }
            if ($password !== $request->postString('password_confirm')) {
                $this->flash('error', PanelText::t('Le password non coincidono.'));
                return $this->redirect('/admin/backups');
            }
        }
        try {
            $path = $this->app->backups()->create($portable ? $password : null, $portable ? 'download' : 'manuale');
        } catch (\Throwable $e) {
            $this->app->logger()->error('Backup failed: ' . $e->getMessage());
            $this->flash('error', $e instanceof BackupException ? $e->getMessage() : PanelText::t('Backup non riuscito (dettagli nel log).'));
            return $this->redirect('/admin/backups');
        }
        $this->audit($request, 'backup.create', 'backup', basename($path), ['portable' => $portable]);
        $this->flash('success', $portable
            ? PanelText::t('Backup scaricabile creato: scaricalo e conserva la password, senza di essa non si può ripristinare.')
            : PanelText::t('Backup creato sul server.'));
        return $this->redirect('/admin/backups');
    }

    /** @param array<string,string> $params */
    public function download(Request $request, array $params): Response
    {
        $path = $this->app->backups()->path($params['name']);
        if ($path === null) {
            return $this->notFound();
        }
        $this->audit($request, 'backup.download', 'backup', $params['name']);
        return Response::file($path, 'application/octet-stream')
            ->withHeader('Content-Length', (string)filesize($path))
            ->withHeader('Content-Disposition', 'attachment; filename="' . $params['name'] . '"');
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params): Response
    {
        if ($this->app->backups()->delete($params['name'])) {
            $this->audit($request, 'backup.delete', 'backup', $params['name']);
            $this->flash('success', PanelText::t('Backup eliminato.'));
        }
        return $this->redirect('/admin/backups');
    }

    /** @param array<string,string> $params */
    public function upload(Request $request, array $params): Response
    {
        $file = $request->files['file'] ?? null;
        if (!is_array($file) || (int)($file['error'] ?? 1) !== UPLOAD_ERR_OK) {
            $this->flash('error', PanelText::t('Caricamento fallito: per file grandi copia il backup via FTP in storage/backups/.'));
            return $this->redirect('/admin/backups');
        }
        $tmp = (string)$file['tmp_name'];
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp)) {
            return $this->redirect('/admin/backups');
        }
        try {
            $name = $this->app->backups()->import($tmp, (string)$file['name']);
        } catch (BackupException $e) {
            $this->flash('error', $e->getMessage());
            return $this->redirect('/admin/backups');
        }
        $this->audit($request, 'backup.upload', 'backup', $name);
        $this->flash('success', PanelText::t('Backup caricato: ora puoi ripristinarlo.'));
        return $this->redirect('/admin/backups');
    }

    /** @param array<string,string> $params */
    public function restore(Request $request, array $params): Response
    {
        if (!PanelText::typed($request->postString('confirm'), 'RIPRISTINA')) {
            $this->flash('error', PanelText::t('Per confermare il ripristino scrivi {word}.', ['word' => PanelText::t('RIPRISTINA')]));
            return $this->redirect('/admin/backups');
        }
        $name = $params['name'];
        $password = $request->postString('password');
        $userId = $this->currentUserId();
        try {
            $summary = $this->app->backups()->restore($name, $password !== '' ? $password : null);
        } catch (BackupException $e) {
            $this->flash('error', PanelText::t('Ripristino non eseguito: {error}', ['error' => $e->getMessage()]));
            return $this->redirect('/admin/backups');
        } catch (\Throwable $e) {
            $this->app->logger()->error('Restore failed: ' . $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
            $this->flash('error', PanelText::t('Ripristino non eseguito (dettagli nel log). Il sito non è stato modificato.'));
            return $this->redirect('/admin/backups');
        }
        // Users were replaced by the backup's: everybody (including us) must log in again.
        $this->app->audit()->record($userId, 'backup.restore', 'backup', $name, $request->ip, $request->userAgent(), $summary);
        $this->app->session()->destroy();
        return $this->redirect('/admin/login');
    }

    /** @param array<string,string> $params */
    public function settings(Request $request, array $params): Response
    {
        $s = $this->app->settings();
        $s->set('backup_auto', $request->postString('backup_auto') === '1' ? '1' : '0');
        $s->set('backup_keep', (string)max(1, min(60, (int)$request->postString('backup_keep', '7'))));
        $this->audit($request, 'backup.settings', null, null, ['auto' => $s->get('backup_auto'), 'keep' => $s->get('backup_keep')]);
        $this->flash('success', PanelText::t('Impostazioni backup salvate.'));
        return $this->redirect('/admin/backups');
    }
}
