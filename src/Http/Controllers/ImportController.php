<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

/**
 * "Importa da WordPress": upload the export, choose what to bring over, watch it run in steps, read the report.
 */
final class ImportController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        return $this->render('admin/import/index', [
            'imports' => $this->app->wpImport()->recent(),
            'maxMb' => intdiv(\Aktora\Import\WordPressImport::MAX_FILE_BYTES, 1048576),
            'uploadMb' => self::uploadLimitMb(),
        ]);
    }

    /** @param array<string,string> $params */
    public function upload(Request $request, array $params): Response
    {
        $file = $request->files['wxr'] ?? null;
        $error = is_array($file) ? (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        $tmp = is_array($file) ? (string)($file['tmp_name'] ?? '') : '';
        if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp) || (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp))) {
            $this->flash('error', match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => PanelText::t('File troppo grande per il server (al massimo {n} MB): esporta da WordPress solo una parte dei contenuti alla volta.', ['n' => self::uploadLimitMb()]),
                UPLOAD_ERR_NO_FILE => PanelText::t('Scegli il file da importare.'),
                default => PanelText::t('Caricamento non riuscito.'),
            });
            return $this->redirect('/admin/import');
        }
        $name = (string)($file['name'] ?? 'export.xml');
        [$id, $err] = $this->app->wpImport()->createFromFile($tmp, $name, $this->currentUserId());
        if ($id === null) {
            $this->flash('error', (string)$err);
            return $this->redirect('/admin/import');
        }
        $this->audit($request, 'import.uploaded', 'import', (string)$id, ['file' => mb_substr($name, 0, 100)]);
        return $this->redirect('/admin/import/' . $id);
    }

    /**
     * "Collega il sito": finds the WordPress API and starts reading. The application password stays only in this
     * session, encrypted, until the reading is over.
     * @param array<string,string> $params
     */
    public function connect(Request $request, array $params): Response
    {
        $address = $request->postString('site');
        $user = $request->postString('wp_user');
        $password = $request->postString('wp_password');
        [$id, $err] = $this->app->wpImport()->rest()->create($address, $user, $password, $this->currentUserId());
        if ($id === null) {
            $this->flash('error', (string)$err);
            return $this->redirect('/admin/import');
        }
        if ($user !== '' && $password !== '') {
            // Tied to this import: its site and the moment it was created (an id reused later never gets it).
            $job = $this->app->wpImport()->find($id) ?? [];
            $this->app->session()->set(self::authKey($id), [
                'secret' => $this->app->crypto()->encrypt(trim($user) . ':' . trim($password)),
                'bind' => self::binding($job),
            ]);
        }
        $this->audit($request, 'import.connected', 'import', (string)$id, ['site' => mb_substr((string)($this->app->wpImport()->find($id)['base_url'] ?? ''), 0, 200), 'password' => $user !== '']);
        return $this->redirect('/admin/import/' . $id);
    }

    private static function authKey(int $id): string
    {
        return 'wp_import_auth_' . $id;
    }

    /** @param array<string,mixed> $job */
    private static function binding(array $job): string
    {
        return hash('sha256', (string)($job['id'] ?? '') . '|' . (string)($job['options']['api_root'] ?? '') . '|' . (string)($job['created_at'] ?? ''));
    }

    /**
     * The application password of this import, only if this session wrote it for this very import.
     * @param array<string,mixed> $job
     */
    private function auth(array $job): ?string
    {
        $stored = $this->app->session()->get(self::authKey((int)$job['id']));
        if (!is_array($stored) || !is_string($stored['secret'] ?? null) || !hash_equals(self::binding($job), (string)($stored['bind'] ?? ''))) {
            return null;
        }
        try {
            return $this->app->crypto()->decrypt($stored['secret']);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        $import = $this->app->wpImport();
        $job = $import->find((int)$params['id']);
        if ($job === null) {
            return $this->app->errorResponse(404, PanelText::t('Importazione non trovata.'));
        }
        $failed = $job['status'] === 'ready' ? [] : $this->app->db()->fetchAll(
            "SELECT title, link, note FROM {import_items} WHERE import_id = ? AND kind = 'media' AND selected = 1 AND done = 1 AND result_id IS NULL ORDER BY id LIMIT 200",
            [(int)$job['id']]
        );
        return $this->render('admin/import/show', [
            'job' => $job,
            'items' => $import->contentItems((int)$job['id']),
            'progress' => $import->progress((int)$job['id']),
            'failedMedia' => $failed,
            'migration' => $import->migration((int)$job['id']),
        ]);
    }

    /** @param array<string,string> $params */
    public function start(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $selected = $request->post['items'] ?? [];
        $selected = is_array($selected) ? array_values(array_filter($selected, 'is_string')) : [];
        if ($selected === []) {
            $this->flash('error', PanelText::t('Scegli almeno una pagina o un articolo da importare.'));
            return $this->redirect('/admin/import/' . $id);
        }
        $list = static function (mixed $v): array {
            return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
        };
        $ok = $this->app->wpImport()->start($id, array_map('intval', $selected), [
            'download' => $request->postString('download') === '1',
            'redirects' => $request->postString('redirects') === '1',
            'blog_page' => $request->postString('blog_page') === '1',
            'hosts' => $list($request->post['hosts'] ?? []),
            'snippets' => array_map('intval', $list($request->post['snippets'] ?? [])),
            'rules' => array_map('intval', $list($request->post['rules'] ?? [])),
        ], $this->currentUserId());
        if (!$ok) {
            $this->flash('error', PanelText::t('Questa importazione è già stata avviata.'));
        } else {
            $this->audit($request, 'import.started', 'import', (string)$id, ['items' => count($selected)]);
        }
        return $this->redirect('/admin/import/' . $id);
    }

    /**
     * One step of work. Called in a loop by the page (fetch, JSON); without JavaScript the "Continua" button
     * posts here and comes back to the page.
     * @param array<string,string> $params
     */
    public function step(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $job = $this->app->wpImport()->find($id);
        if ($job === null) {
            $this->app->session()->remove(self::authKey($id)); // deleted from another tab or by another admin
            return Response::json(['status' => 'missing'], 404);
        }
        $result = $this->app->wpImport()->step($id, $this->auth($job));
        if ($result['status'] !== 'reading') {
            // Reading over (or failed): the password is not needed any more.
            $this->app->session()->remove(self::authKey($id));
        }
        if ($request->header('x-aktora-step') === '1') {
            return Response::json($result);
        }
        return $this->redirect('/admin/import/' . $id);
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $this->app->wpImport()->delete($id);
        $this->app->session()->remove(self::authKey($id));
        $this->audit($request, 'import.deleted', 'import', (string)$id);
        $this->flash('success', PanelText::t('Importazione eliminata dall\'elenco. Le pagine e i file già creati restano.'));
        return $this->redirect('/admin/import');
    }

    /**
     * The migration report as a PDF, to keep or to hand over (the list of what has to be redone by hand).
     * @param array<string,string> $params
     */
    public function report(Request $request, array $params): Response
    {
        $import = $this->app->wpImport();
        $job = $import->find((int)$params['id']);
        if ($job === null || !in_array($job['status'], ['ready', 'running', 'done'], true)) {
            return $this->app->errorResponse(404, PanelText::t('Rapporto non disponibile.'));
        }
        $pdf = (new \Aktora\Import\MigrationPdf($this->app))->render($job, $import->migration((int)$job['id']));
        $this->audit($request, 'import.report', 'import', (string)$job['id']);
        $name = PanelText::t('rapporto-migrazione-{host}', ['host' => preg_replace('/[^a-z0-9.-]+/', '-', strtolower((string)parse_url((string)$job['base_url'], PHP_URL_HOST))) ?: 'wordpress']) . '.pdf';
        return (new Response($pdf))
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    private static function uploadLimitMb(): int
    {
        $toBytes = static function (string $v): int {
            $v = trim($v);
            $n = (int)$v;
            return match (strtolower(substr($v, -1))) {
                'g' => $n * 1024 ** 3,
                'm' => $n * 1024 ** 2,
                'k' => $n * 1024,
                default => $n,
            };
        };
        $limits = array_filter([$toBytes((string)ini_get('upload_max_filesize')), $toBytes((string)ini_get('post_max_size'))], static fn(int $b): bool => $b > 0);
        $min = $limits === [] ? \Aktora\Import\WordPressImport::MAX_FILE_BYTES : min($limits);
        return max(1, intdiv(min($min, \Aktora\Import\WordPressImport::MAX_FILE_BYTES), 1048576));
    }
}
