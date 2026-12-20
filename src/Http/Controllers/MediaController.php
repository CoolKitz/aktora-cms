<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Media\MediaFolders;
use Aktora\Media\MediaRepository;
use Aktora\Media\MediaService;
use Aktora\Media\MediaVariants;

final class MediaController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $type = $request->queryString('tipo');
        $type = array_key_exists($type, MediaRepository::TYPES) ? $type : '';
        $sort = $request->queryString('ordine', 'recent');
        $sort = array_key_exists($sort, MediaRepository::SORTS) ? $sort : 'recent';
        $repo = $this->app->mediaRepo();
        $settings = $this->app->settings();
        $folders = $this->app->mediaFolders();
        $tree = $folders->tree();
        $folder = self::folderParam($request->queryString('cartella'), $tree);
        $usage = $this->app->mediaUsage()->map();
        $unusedOnly = $request->queryString('uso') === 'no';
        $items = $repo->browse($type, $sort, $folder);
        if ($unusedOnly) {
            $items = array_values(array_filter($items, static fn(array $m): bool => !isset($usage[(int)$m['id']])));
        }
        // The real limit: the one in config, or PHP's own when lower (a larger file never reaches Aktora).
        $configMax = (int)($this->app->config()['media']['max_upload_bytes'] ?? 20971520);
        $server = MediaService::serverUploadLimit();
        return $this->render('admin/media/index', [
            'items' => $items,
            'usage' => $usage,
            'unusedOnly' => $unusedOnly,
            'tree' => $tree,
            'paths' => array_column($tree, 'path', 'id'),
            'folder' => $folder,
            'current' => $folder !== null && $folder > 0 ? (array_column($tree, null, 'id')[$folder] ?? null) : null,
            'unfiled' => $repo->countUnfiled(),
            'folderFiles' => $folder !== null && $folder > 0 ? $folders->fileCount($folder) : 0,
            'savings' => $repo->savings(),
            'type' => $type,
            'sort' => $sort,
            'allowed' => array_values(array_diff(MediaService::allowedExtensions(), ['jpeg', 'heif'])),
            'maxBytes' => min($configMax, $server !== null ? $server['bytes'] : PHP_INT_MAX),
            'configMax' => $configMax,
            'serverLimit' => $server,
            'publicName' => fn(string $n) => MediaService::publicFilename($n),
            'heicServer' => MediaService::heicSupported(),
            // Copied links are complete addresses: the public site address when set, otherwise the page's own.
            'siteUrl' => rtrim($settings->get('site_url', ''), '/'),
            'maxDimension' => max(0, (int)$settings->get('media_max_dimension', (string)MediaService::DEFAULT_MAX_DIMENSION)),
        ]);
    }

    /** @param array<string,string> $params */
    public function upload(Request $request, array $params): Response
    {
        $file = $request->files['file'] ?? null;
        if (!is_array($file)) {
            if ($request->wantsJson()) {
                return Response::json(['ok' => false, 'error' => PanelText::t('Nessun file ricevuto: forse è più grande del limite del server.')], 422);
            }
            $this->flash('error', PanelText::t('Nessun file ricevuto.'));
            return $this->redirect('/admin/media');
        }
        $visibility = $request->postString('visibility') === 'private' ? 'private' : 'public';
        // Set by the page when the browser converted (HEIC) or reduced (too heavy for the server) a photo before
        // sending it: the size it had, for the "before / after" figures. Only for photos, and only when larger than
        // what is stored (MediaService).
        $before = $request->postString('converted_from_bytes');
        $fromName = $request->postString('converted_from_name');
        $originalSize = ctype_digit($before) && strlen($before) <= 12 && preg_match('/\.(heic|heif|jpe?g|png|webp)$/i', $fromName) === 1 ? (int)$before : null;
        $result = $this->app->media()->store($file, $this->currentUserId(), $visibility, $originalSize);
        // Into the folder open on the page (a folder that is gone: none).
        $folder = (int)$request->postString('folder_id', '0');
        if (!isset($result['error']) && $folder > 0) {
            $this->app->mediaFolders()->move([(int)$result['id']], $folder);
        }
        if (isset($result['error'])) {
            $this->audit($request, 'media.upload_rejected', null, null, ['reason' => $result['error'], 'name' => (string)($file['name'] ?? '')]);
            if ($request->wantsJson()) {
                return Response::json(['ok' => false, 'error' => $result['error']], 422);
            }
            $this->flash('error', $result['error']);
        } else {
            $this->audit($request, 'media.upload', 'media', (string)$result['id'], ['name' => (string)($file['name'] ?? '')]);
            $m = $this->app->mediaRepo()->find($result['id']) ?? [];
            $saving = self::savingText((int)($m['original_size'] ?? 0), (int)($m['size'] ?? 0));
            // The page sends one file per request (several chosen or dropped): it shows each outcome itself.
            if ($request->wantsJson()) {
                return Response::json(['ok' => true, 'id' => (int)$result['id'], 'message' => PanelText::t('Caricato: {saving}.', ['saving' => $saving])]);
            }
            $this->flash('success', PanelText::t('File caricato: {saving}.', ['saving' => $saving]));
        }
        return $this->redirect(self::back(self::from($request)));
    }

    /**
     * The folder asked by the page: null = all files, 0 = not in a folder, or an existing folder id.
     * @param list<array<string,mixed>> $tree
     */
    private static function folderParam(string $value, array $tree): ?int
    {
        if ($value === '0') {
            return 0;
        }
        $id = ctype_digit($value) && strlen($value) <= 10 ? (int)$value : 0;
        return $id > 0 && in_array($id, array_map('intval', array_column($tree, 'id')), true) ? $id : null;
    }

    /** The folder the page had open when a form was sent ("from"), to go back to it. */
    private static function from(Request $request): ?int
    {
        $from = $request->postString('from');
        return $from !== '' && ctype_digit($from) && strlen($from) <= 10 ? (int)$from : null;
    }

    /** The media page, with a folder open (null: all files). */
    private static function back(?int $folder): string
    {
        return '/admin/media' . ($folder !== null && $folder >= 0 ? '?cartella=' . $folder : '');
    }

    /** @param array<string,string> $params */
    public function folderCreate(Request $request, array $params): Response
    {
        $parent = (int)$request->postString('parent_id', '0');
        $r = $this->app->mediaFolders()->create($request->postString('name'), $parent > 0 ? $parent : null);
        if (isset($r['error'])) {
            $this->flash('error', $r['error']);
            return $this->redirect(self::back($parent > 0 ? $parent : null));
        }
        $this->audit($request, 'media.folder_create', 'media_folder', (string)$r['id'], ['parent' => $parent]);
        $this->flash('success', PanelText::t('Cartella creata.'));
        return $this->redirect(self::back((int)$r['id']));
    }

    /** @param array<string,string> $params */
    public function folderRename(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $error = $this->app->mediaFolders()->rename($id, $request->postString('name'));
        if ($error !== null) {
            $this->flash('error', $error);
        } else {
            $this->audit($request, 'media.folder_rename', 'media_folder', (string)$id);
            $this->flash('success', PanelText::t('Cartella rinominata.'));
        }
        return $this->redirect(self::back($id));
    }

    /**
     * Deletes a folder (and those under it). "files" = 1, after the confirmation in the page, deletes the files
     * inside too; otherwise they go back to "Senza cartella".
     * @param array<string,string> $params
     */
    public function folderDelete(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $folders = $this->app->mediaFolders();
        $f = $folders->find($id);
        if ($f === null) {
            return $this->redirect('/admin/media');
        }
        $withFiles = $request->postString('files') === '1';
        if ($withFiles && ($refused = $this->refuseUsed($folders->fileIdsIn($id))) !== null) {
            return $refused;
        }
        $n = $folders->delete($id, $withFiles);
        $this->audit($request, $withFiles ? 'media.folder_delete_files' : 'media.folder_delete', 'media_folder', (string)$id, ['name' => $f['name'], 'files' => $n]);
        if ($withFiles && $n > 0) {
            // Pages may name the deleted files: cached copies must not keep pointing at them.
            $this->app->pageCache()->clear();
        }
        $this->flash('success', match (true) {
            $n === 0 => PanelText::t('Cartella eliminata.'),
            $withFiles && $n === 1 => PanelText::t('Cartella eliminata con il file che conteneva.'),
            $withFiles => PanelText::t('Cartella eliminata con i {n} file che conteneva.', ['n' => $n]),
            $n === 1 => PanelText::t('Cartella eliminata: il file è tornato in "Senza cartella".'),
            default => PanelText::t('Cartella eliminata: i {n} file sono tornati in "Senza cartella".', ['n' => $n]),
        });
        return $this->redirect(self::back($f['parent_id']));
    }

    /**
     * Moves the chosen files ("ids[]", from the checkboxes or a drag) into a folder ("folder_id", 0 = none).
     * @param array<string,string> $params
     */
    public function move(Request $request, array $params): Response
    {
        $raw = $request->post['ids'] ?? [];
        $ids = is_array($raw) ? array_map(static fn(mixed $v): int => is_string($v) && ctype_digit($v) && strlen($v) <= 10 ? (int)$v : 0, array_values($raw)) : [];
        $folder = (int)$request->postString('folder_id', '0');
        $back = self::from($request);
        if ($folder > 0 && $this->app->mediaFolders()->find($folder) === null) {
            $this->flash('error', PanelText::t('Questa cartella non esiste più.'));
            return $this->redirect(self::back($back));
        }
        $n = $this->app->mediaFolders()->move($ids, $folder > 0 ? $folder : null);
        if ($n === 0) {
            $this->flash('error', PanelText::t('Scegli almeno un file da spostare.'));
        } else {
            $this->audit($request, 'media.move', 'media_folder', (string)$folder, ['files' => $n]);
            $this->flash('success', match (true) {
                $folder > 0 && $n === 1 => PanelText::t('File spostato.'),
                $folder > 0 => PanelText::t('{n} file spostati.', ['n' => $n]),
                $n === 1 => PanelText::t('File spostato in "Senza cartella".'),
                default => PanelText::t('{n} file spostati in "Senza cartella".', ['n' => $n]),
            });
        }
        return $this->redirect(self::back($back));
    }

    /**
     * "Elimina i selezionati" in the "Non usati" view: deletes only the chosen files that are still unused now
     * (a file put in a page meanwhile is kept).
     * @param array<string,string> $params
     */
    public function destroyUnused(Request $request, array $params): Response
    {
        $raw = $request->post['ids'] ?? [];
        $ids = is_array($raw) ? array_values(array_unique(array_filter(array_map(static fn(mixed $v): int => is_string($v) && ctype_digit($v) && strlen($v) <= 10 ? (int)$v : 0, $raw)))) : [];
        $ids = array_slice($ids, 0, MediaFolders::MAX_MOVE);
        $usage = $this->app->mediaUsage()->map();
        $deleted = 0;
        $kept = 0;
        foreach ($ids as $id) {
            if (isset($usage[$id])) {
                $kept++;
                continue;
            }
            if ($this->app->media()->delete($id)) {
                $deleted++;
            }
        }
        if ($deleted > 0) {
            $this->audit($request, 'media.delete_unused', 'media', null, ['files' => $deleted]);
            $this->app->pageCache()->clear();
        }
        $this->flash($deleted > 0 ? 'success' : 'error', match (true) {
            $deleted === 0 && $kept === 0 => PanelText::t('Scegli almeno un file da eliminare.'),
            $deleted === 0 => PanelText::t('Nessun file eliminato: quelli scelti sono usati nel sito.'),
            $kept === 0 => $deleted === 1 ? PanelText::t('1 file eliminato.') : PanelText::t('{n} file eliminati.', ['n' => $deleted]),
            $kept === 1 => $deleted === 1 ? PanelText::t('1 file eliminato; 1 tenuto perché usato nel sito.') : PanelText::t('{n} file eliminati; 1 tenuto perché usato nel sito.', ['n' => $deleted]),
            default => $deleted === 1
                ? PanelText::t('1 file eliminato; {kept} tenuti perché usati nel sito.', ['kept' => $kept])
                : PanelText::t('{n} file eliminati; {kept} tenuti perché usati nel sito.', ['n' => $deleted, 'kept' => $kept]),
        });
        return $this->redirect(self::back(self::from($request)) . (self::from($request) !== null ? '&' : '?') . 'uso=no');
    }

    /**
     * "Elimina i selezionati", from any view. Files that the site uses are deleted only after a second step that
     * lists where each one appears and asks to type ELIMINA: their pages would show a missing image.
     * @param array<string,string> $params
     */
    public function destroySelected(Request $request, array $params): Response
    {
        $raw = $request->post['ids'] ?? [];
        $ids = is_array($raw) ? array_values(array_unique(array_filter(array_map(static fn(mixed $v): int => is_string($v) && ctype_digit($v) && strlen($v) <= 10 ? (int)$v : 0, $raw)))) : [];
        $ids = array_slice($ids, 0, MediaFolders::MAX_MOVE);
        $repo = $this->app->mediaRepo();
        $files = array_values(array_filter(array_map(static fn(int $id): ?array => $repo->find($id), $ids)));
        if ($files === []) {
            $this->flash('error', PanelText::t('Scegli almeno un file da eliminare.'));
            return $this->redirect(self::back(self::from($request)));
        }
        if (($refused = $this->refuseUsed(array_map(static fn(array $m): int => (int)$m['id'], $files))) !== null) {
            return $refused;
        }
        $usage = $this->app->mediaUsage()->map();
        $used = array_values(array_filter($files, static fn(array $m): bool => isset($usage[(int)$m['id']])));
        if ($used !== [] && !PanelText::typed($request->postString('confirm'), 'ELIMINA')) {
            return $this->render('admin/media/delete_confirm', [
                'files' => $files,
                'used' => $used,
                'usage' => $usage,
                'from' => (string)(self::from($request) ?? ''),
                'wrong' => $request->postString('confirm') !== '',
            ]);
        }
        $deleted = 0;
        foreach ($files as $m) {
            if ($this->app->media()->delete((int)$m['id'])) {
                $deleted++;
            }
        }
        if ($deleted > 0) {
            $this->audit($request, 'media.delete_selected', 'media', null, ['files' => $deleted, 'used' => count($used)]);
            $this->app->pageCache()->clear();
        }
        $this->flash($deleted > 0 ? 'success' : 'error', $deleted === 0 ? PanelText::t('Nessun file eliminato.') : ($deleted === 1 ? PanelText::t('1 file eliminato.') : PanelText::t('{n} file eliminati.', ['n' => $deleted])));
        return $this->redirect(self::back(self::from($request)));
    }

    /**
     * "Sostituisci": a new file in place of this one, same address everywhere it is used.
     * @param array<string,string> $params
     */
    public function replace(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $file = $request->files['file'] ?? null;
        if (!is_array($file)) {
            $this->flash('error', PanelText::t('Nessun file ricevuto.'));
            return $this->redirect(self::back(self::from($request)));
        }
        if (($refused = $this->refuseUsed([$id])) !== null) {
            return $refused;
        }
        $result = $this->app->media()->replace($id, $file, $this->currentUserId());
        if (isset($result['error'])) {
            $this->audit($request, 'media.replace_rejected', 'media', (string)$id, ['reason' => $result['error']]);
            $this->flash('error', $result['error']);
        } else {
            $this->audit($request, 'media.replace', 'media', (string)$id, ['name' => (string)($file['name'] ?? '')]);
            $this->app->pageCache()->clear();
            $this->flash('success', PanelText::t('File sostituito: l\'indirizzo è lo stesso, quindi il nuovo compare ovunque era usato il vecchio. La versione precedente resta, con "Ripristina la precedente".'));
        }
        return $this->redirect(self::back(self::from($request)));
    }

    /** @param array<string,string> $params */
    public function restorePrevious(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        if (($refused = $this->refuseUsed([$id])) !== null) {
            return $refused;
        }
        if ($this->app->media()->restorePrevious($id)) {
            $this->audit($request, 'media.restore_previous', 'media', (string)$id);
            $this->app->pageCache()->clear();
            $this->flash('success', PanelText::t('Rimessa la versione precedente (quella appena tolta resta, per tornare indietro di nuovo).'));
        } else {
            $this->flash('error', PanelText::t('Non c\'è una versione precedente da rimettere.'));
        }
        return $this->redirect(self::back(self::from($request)));
    }

    /**
     * Someone who cannot publish (an author) does not delete, replace, restore or hide a file the site uses: the
     * pages online would change without approval. Null when allowed.
     * @param list<int> $ids
     */
    private function refuseUsed(array $ids): ?Response
    {
        if ($this->app->auth()->can('publish_pages') || $ids === []) {
            return null;
        }
        $usage = $this->app->mediaUsage()->map();
        foreach ($ids as $id) {
            if (isset($usage[$id])) {
                return $this->app->errorResponse(403, PanelText::t('Un file usato nel sito lo eliminano, sostituiscono o rendono privato solo le persone che possono pubblicare: cambierebbe pagine già online.'));
            }
        }
        return null;
    }

    /** "4,8 MB → 612 KB (−87%)", or why nothing changed. */
    public static function savingText(int $original, int $stored): string
    {
        if ($original <= 0) {
            return self::bytes($stored);
        }
        if ($original === $stored) {
            return PanelText::t('{size}, salvato così com\'è', ['size' => self::bytes($stored)]);
        }
        $pct = (int)round(($stored - $original) * 100 / $original);
        return self::bytes($original) . ' → ' . self::bytes($stored) . ' (' . ($pct <= 0 ? '−' . abs($pct) : '+' . $pct) . '%)';
    }

    /** "4,8 MB", "612 KB" (never below 1 KB, never in GB): its own steps, PanelText::bytes() writes "B" and "GB". */
    public static function bytes(int $b): string
    {
        if ($b >= 1048576) {
            return PanelText::number($b / 1048576, 1) . ' MB';
        }
        return PanelText::number(max(1, (int)round($b / 1024))) . ' KB';
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $m = $this->app->mediaRepo()->find($id);
        if ($m === null) {
            return $this->notFound();
        }
        if (($refused = $this->refuseUsed([$id])) !== null) {
            return $refused;
        }
        // A file the site uses: the same page as "Elimina i selezionati", with where it is used and ELIMINA.
        $usage = $this->app->mediaUsage()->map();
        if (isset($usage[$id]) && !PanelText::typed($request->postString('confirm'), 'ELIMINA')) {
            return $this->render('admin/media/delete_confirm', [
                'files' => [$m], 'used' => [$m], 'usage' => $usage,
                'from' => (string)(self::from($request) ?? ''), 'wrong' => false,
            ]);
        }
        if ($this->app->media()->delete($id)) {
            $this->audit($request, 'media.delete', 'media', (string)$id);
            // Pages may name it (sharing image, logo): cached copies must not keep pointing at it.
            $this->app->pageCache()->clear();
            $this->flash('success', PanelText::t('File eliminato.'));
        }
        return $this->redirect(self::back(self::from($request)));
    }

    /** @param array<string,string> $params */
    public function visibility(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $m = $this->app->mediaRepo()->find($id);
        if ($m === null) {
            return $this->notFound();
        }
        if (($refused = $this->refuseUsed([$id])) !== null) {
            return $refused;
        }
        // Making a private file public puts it on the site's address for anyone: that is publishing.
        if ($m['visibility'] !== 'public' && !$this->app->auth()->can('publish_pages')) {
            return $this->app->errorResponse(403, PanelText::t('Un file privato lo rendono pubblico solo le persone che possono pubblicare.'));
        }
        $new = $m['visibility'] === 'public' ? 'private' : 'public';
        $this->app->mediaRepo()->setVisibility($id, $new);
        $this->audit($request, 'media.visibility', 'media', (string)$id, ['visibility' => $new]);
        $this->app->pageCache()->clear();
        return $this->redirect(self::back(self::from($request)));
    }

    /** @param array<string,string> $params */
    public function serve(Request $request, array $params): Response
    {
        $m = $this->app->mediaRepo()->find((int)$params['id']);
        if ($m === null) {
            return $this->notFound();
        }
        if ($m['visibility'] !== 'public') {
            // A private file is for people in the panel: not to a page's script reading it with the visiting
            // administrator's session, and only at its own address (no guessing ids with any name).
            if (\Aktora\Core\App::scriptRequest($request) || $params['name'] !== \Aktora\Media\MediaService::publicFilename((string)$m['original_name'])) {
                return $this->notFound();
            }
            $this->app->session();
            if (!$this->app->auth()->can('manage_media')) {
                return $this->notFound();
            }
        }
        $path = $this->app->media()->absolutePath((string)$m['filename']);
        if ($path === null || !is_file($path)) {
            return $this->notFound();
        }
        $mime = (string)$m['mime'];
        $name = MediaService::publicFilename((string)$m['original_name']);
        $etag = '"' . substr((string)$m['hash'], 0, 32) . '"';
        $variants = $this->app->mediaVariants();
        // ?w= asks for a reduced copy; when it cannot be made right now the original stands in, but must not be kept
        // by the browser as that copy.
        $exact = true;
        $w = $request->queryString('w');
        $width = $w !== '' && ctype_digit($w) && strlen($w) <= 5 ? MediaVariants::pick($m, (int)$w) : null;
        if ($width !== null) {
            $variant = $variants->file($m, $width);
            if ($variant !== null) {
                $path = $variant['path'];
                $mime = $variant['mime'];
                $name = (pathinfo($name, PATHINFO_FILENAME) ?: 'file') . '-' . $width . '.' . $variant['ext'];
                $etag = '"' . $variants->version($m) . '-' . $width . '"';
            } else {
                $exact = false;
            }
        }
        $public = $m['visibility'] === 'public';
        // The address Aktora writes into pages carries the version: with the current one it never changes.
        $immutable = $public && $exact && hash_equals($variants->version($m), $request->queryString('v'));
        $size = (int)filesize($path);
        $inline = str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/') || $mime === 'application/pdf' || str_starts_with($mime, 'font/');

        // A year only in the visitor's own browser, never in shared caches (proxies, CDN): a file made private or
        // deleted must stop being served to others at once.
        $cache = $immutable ? 'private, max-age=31536000, immutable' : ($public ? 'public, no-cache' : 'private, no-store');
        if ($request->header('if-none-match') === $etag) {
            return (new Response('', 304))->withHeader('ETag', $etag)->withHeader('Cache-Control', $cache);
        }

        $start = 0;
        $end = $size - 1;
        $status = 200;
        $range = $request->header('range');
        if ($range !== null && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $mm) === 1 && $size > 0) {
            if ($mm[1] !== '') {
                $start = (int)$mm[1];
                $end = $mm[2] !== '' ? min((int)$mm[2], $size - 1) : $size - 1;
            } elseif ($mm[2] !== '') {
                $start = max(0, $size - (int)$mm[2]);
            }
            if ($start > $end || $start >= $size) {
                return (new Response('', 416))->withHeader('Content-Range', 'bytes */' . $size);
            }
            $status = 206;
        }

        $r = Response::file($path, $mime, $start, $end, $status)
            ->withHeader('Content-Length', (string)($end - $start + 1))
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('ETag', $etag)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Disposition', ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"')
            ->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox")
            // Public files without the current version are checked again at every view (a quick 304 while
            // unchanged): a file replaced keeps its address and must show at once everywhere.
            ->withHeader('Cache-Control', $cache);
        if ($status === 206) {
            $r->withHeader('Content-Range', "bytes $start-$end/$size");
        }
        return $r;
    }
}
