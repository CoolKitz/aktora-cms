<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Diff\Comparison;
use Aktora\Http\LivePreview;
use Aktora\I18n\PanelText;
use Aktora\Pages\ActiveContent;
use Aktora\Pages\PageRepository;
use Aktora\Pages\ProposalCode;
use Aktora\Pages\ScheduleInput;
use Aktora\Seo\Seo;

final class PagesController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        return $this->render('admin/pages/index', [
            'pages' => $this->app->pages()->all(),
            'homeSlug' => $this->app->settings()->get('home_slug', 'home'),
            'canDuplicate' => $this->app->tools()->enabled('duplicate'),
        ]);
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params): Response
    {
        return $this->editView($this->emptyPage(), true);
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params): Response
    {
        // Same rule as update(): creating a page already published is publishing it.
        if (!$this->app->auth()->can('publish_pages') && $request->postString('status') === 'published') {
            return $this->app->errorResponse(403, PanelText::t('Non puoi pubblicare pagine.'));
        }
        [$data, $errors] = $this->validate($request, null);
        [$publishAt, $unpublishAt, $scheduleErrors] = $this->scheduleInput($request, (string)$data['status'], null);
        $errors = array_merge($errors, $scheduleErrors);
        // Delivery settings, not content: saved directly, not revisioned, never reachable via MCP.
        $data['no_cache'] = $this->noCacheInput($request);
        $data['no_site_style'] = $request->postString('no_site_style') === '1' ? 1 : 0;
        $data += $this->sitemapInput($request);
        [$access, $accessErrors] = $this->accessInput($request);
        $errors = array_merge($errors, $accessErrors, $this->codeGuard($data, null));
        if ($data['status'] === 'published' || $publishAt !== null) {
            $errors = array_merge($errors, $this->fragmentsChangedWhileEditing($request, (string)$data['html']));
        }
        if ($errors) {
            return $this->editView($data + ['id' => 0] + $this->typedSchedule($request), true, $errors, 422);
        }
        $id = $this->app->pages()->create($data, $this->currentUserId());
        $this->saveAccess($request, $id, $access);
        $this->saveSchedule($id, null, $publishAt, $unpublishAt);
        $this->invalidate((string)$data['slug']);
        if ($data['status'] === 'published' && $access === null) {
            $this->notifyIndexNow((string)$data['slug']);
        }
        $this->audit($request, 'page.create', 'page', (string)$id, ['slug' => $data['slug']] + self::scheduleDetails($publishAt, $unpublishAt));
        $this->flash('success', PanelText::t('Pagina creata.'));
        return $this->redirect('/admin/pages/' . $id . '/edit');
    }

    /**
     * "Duplica pagina" (Strumenti): a draft copy, then its editor.
     * @param array<string,string> $params
     */
    public function duplicate(Request $request, array $params): Response
    {
        if (!$this->app->tools()->enabled('duplicate')) {
            return $this->notFound();
        }
        $id = $this->app->pages()->duplicate((int)$params['id'], $this->currentUserId());
        if ($id === null) {
            return $this->notFound();
        }
        $this->app->pageAccess()->refresh();
        $this->audit($request, 'page.duplicate', 'page', (string)$id, ['from' => (int)$params['id']]);
        $this->flash('success', PanelText::t('Copia creata in bozza: cambia titolo e indirizzo prima di pubblicarla.'));
        return $this->redirect('/admin/pages/' . $id . '/edit');
    }

    /** @param array<string,string> $params */
    public function edit(Request $request, array $params): Response
    {
        $page = $this->app->pages()->find((int)$params['id']);
        if ($page === null) {
            return $this->notFound();
        }
        return $this->editView($page, false);
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $page = $this->app->pages()->find($id);
        if ($page === null) {
            return $this->notFound();
        }
        if (!$this->canPublish() && $this->isLive($page)) {
            return $this->propose($request, $page);
        }
        if (!$this->canPublish() && $request->postString('status') === 'published' && $page['status'] !== 'published') {
            return $this->app->errorResponse(403, PanelText::t('Non puoi pubblicare pagine.'));
        }
        [$data, $errors] = $this->validate($request, $id);
        [$publishAt, $unpublishAt, $scheduleErrors] = $this->scheduleInput($request, (string)$data['status'], $page);
        $errors = array_merge($errors, $scheduleErrors);
        $data['no_cache'] = $this->noCacheInput($request);
        $data['no_site_style'] = $request->postString('no_site_style') === '1' ? 1 : 0;
        $data += $this->sitemapInput($request);
        [$access, $accessErrors] = $this->accessInput($request);
        $errors = array_merge($errors, $accessErrors, $this->codeGuard($data, $page));
        // Going online now (draft → published) or at a new date: the fragments the page calls must be the ones the
        // person saw. An assistant may change those of a draft at any time; this stops it from slipping a version
        // in between the preview and the click.
        $goesOnline = ($data['status'] === 'published' && $page['status'] !== 'published')
            || ($publishAt !== null && $publishAt !== self::str($page['publish_at'] ?? null));
        if ($goesOnline) {
            $errors = array_merge($errors, $this->fragmentsChangedWhileEditing($request, (string)$data['html']));
        }
        if ($errors) {
            return $this->editView($data + ['id' => $id] + $this->typedSchedule($request), false, $errors, 422);
        }
        if (!$this->canPublish()) {
            // Only while it is still a plain draft: published or scheduled meanwhile, the change must be a proposal.
            if (!$this->app->pages()->updateUnscheduledDraft($id, $data, $this->currentUserId())) {
                $this->flash('error', PanelText::t('Nel frattempo la pagina è stata pubblicata o programmata: salva di nuovo, la modifica diventerà una proposta.'));
                return $this->redirect('/admin/pages/' . $id . '/edit');
            }
        } else {
            $this->app->pages()->update($id, $data, $this->currentUserId());
        }
        $this->saveAccess($request, $id, $access);
        $this->saveSchedule($id, $page, $publishAt, $unpublishAt);
        // A published page moved: its old address keeps working, and says so.
        if ($page['status'] === 'published' && (string)$data['slug'] !== (string)$page['slug']) {
            $rid = $this->app->redirects()->forSlugChange((string)$page['slug'], (string)$data['slug'], $id, $this->currentUserId());
            if ($rid !== null) {
                $this->app->notFoundLog()->forget('/' . (string)$page['slug']);
                $this->audit($request, 'redirect.auto', 'redirect', (string)$rid, ['from' => '/' . $page['slug'], 'page' => $id]);
                $this->app->session()->set('redirect_notice', ['id' => $rid, 'from' => '/' . (string)$page['slug']]);
            }
        }
        $this->invalidate((string)$page['slug']);
        $this->invalidate((string)$data['slug']);
        if ($data['status'] === 'published' && !\Aktora\Tools\PageAccess::isProtected($this->app->pages()->find($id) ?? [])) {
            // Also pinged for an edit to an already-published page: a harmless re-notification, IndexNow does
            // not mind being told about the same address twice.
            $this->notifyIndexNow((string)$data['slug']);
        }
        $this->audit($request, 'page.update', 'page', (string)$id, ['slug' => $data['slug'], 'status' => $data['status']] + self::scheduleDetails($publishAt, $unpublishAt));
        $this->flash('success', PanelText::t('Pagina salvata.'));
        return $this->redirect('/admin/pages/' . $id . '/edit');
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $page = $this->app->pages()->find($id);
        if ($page === null) {
            return $this->notFound();
        }
        if (!$this->canPublish() && $this->isLive($page)) {
            return $this->app->errorResponse(403, PanelText::t('Non puoi eliminare una pagina pubblicata o programmata.'));
        }
        $choice = $request->postString('redirect_choice', 'none');
        $toPage = (int)$request->postString('redirect_page_id', '0');
        $rid = $this->app->redirects()->forDeletedPage($id, (string)$page['slug'], $page['status'] === 'published', in_array($choice, ['page', 'gone'], true) ? $choice : 'none', $toPage > 0 ? $toPage : null, $this->currentUserId());
        $this->app->pages()->delete($id);
        $this->app->scheduler()->refresh();
        if ($rid !== null) {
            $this->audit($request, 'redirect.auto', 'redirect', (string)$rid, ['from' => '/' . $page['slug'], 'choice' => $choice]);
        }
        $this->invalidate((string)$page['slug']);
        $this->audit($request, 'page.delete', 'page', (string)$id, ['slug' => $page['slug']]);
        $this->flash('success', PanelText::t('Pagina eliminata.'));
        return $this->redirect('/admin/pages');
    }

    /** @param array<string,string> $params */
    public function revisions(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $page = $this->app->pages()->find($id);
        if ($page === null) {
            return $this->notFound();
        }
        $revisions = $this->app->pages()->revisions($id);
        // For each proposal, what the fragments it calls are now: the apply form carries it (snippetsChanged()).
        $seen = [];
        $changed = [];
        $codeRefused = [];
        foreach ($revisions as $r) {
            if ((int)$r['pending'] === 1 && ($full = $this->app->pages()->revision($id, (int)$r['id'])) !== null) {
                $seen[(int)$r['id']] = $this->app->snippets()->fingerprintFor((string)$full['html']);
                $changed[(int)$r['id']] = $this->snippetsChangedAfter($full);
                if (($refused = ProposalCode::refused($this->app, $full, (string)$page['html'])) !== []) {
                    $codeRefused[(int)$r['id']] = ProposalCode::message($refused);
                }
            }
        }
        return $this->render('admin/pages/revisions', ['page' => $page, 'revisions' => $revisions, 'snippetsSeen' => $seen, 'snippetsChanged' => $changed, 'codeRefused' => $codeRefused,
            'canDecide' => $this->canPublish() || !$this->isLive($page), 'me' => (int)$this->currentUserId(), 'publisher' => $this->canPublish()]);
    }

    /** @param array<string,string> $params */
    public function restore(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $rid = (int)$params['rid'];
        $rev = $this->app->pages()->revision($id, $rid);
        $page = $this->app->pages()->find($id);
        if ($rev === null || $page === null) {
            return $this->notFound();
        }
        // Applying a proposal or an old version to a published page publishes it: same rule as saving it as published.
        if ($this->isLive($page) && !$this->canPublish()) {
            return $this->app->errorResponse(403, PanelText::t('Non puoi pubblicare pagine.'));
        }
        // A proposal applied to a draft by someone who cannot write code must not bring code in with it.
        if (
            (int)$rev['pending'] === 1 && !$this->app->auth()->can('write_code')
            && ((string)$rev['js'] !== (string)$page['js'] || (string)$rev['head'] !== (string)$page['head'] || ActiveContent::added((string)$page['html'], (string)$rev['html']) !== [])
        ) {
            return $this->app->errorResponse(403, PanelText::t('Questa proposta contiene codice JavaScript: può applicarla solo chi può scriverlo.'));
        }
        // Whoever applies it: the code its author could not write never goes in (proposals saved before 0.60.1).
        if (($refused = ProposalCode::refused($this->app, $rev, (string)$page['html'])) !== []) {
            return $this->app->errorResponse(403, ProposalCode::message($refused));
        }
        if ((int)$rev['pending'] === 1 && $this->fragmentsMoved($request, $rev)) {
            return $this->redirect('/admin/pages/' . $id . '/revisions/' . $rid . '/diff');
        }
        $this->app->pages()->applyRevision($id, $rid, $this->currentUserId());
        $this->app->scheduler()->refresh();
        $this->invalidate((string)$page['slug']);
        $this->audit($request, (int)$rev['pending'] === 1 ? 'page.proposal_apply' : 'page.restore', 'page', (string)$id, ['revision' => $rid]);
        if ((int)$rev['pending'] === 1) {
            $this->app->notifier()->proposalDecided('page', $id, (string)$page['title'], $rev['user_id'] !== null ? (int)$rev['user_id'] : null, 'applied', $this->currentUserId());
        }
        $this->flash('success', (int)$rev['pending'] === 1 ? PanelText::t('Proposta applicata.') : PanelText::t('Revisione ripristinata.'));
        return $this->redirect('/admin/pages/' . $id . '/edit');
    }

    /**
     * What applying (or restoring) a revision would change, field by field, against the current version.
     * @param array<string,string> $params
     */
    public function diff(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $page = $this->app->pages()->find($id);
        $rev = $this->app->pages()->revision($id, (int)$params['rid']);
        if ($page === null || $rev === null) {
            return $this->notFound();
        }
        $fields = [
            ['title', PanelText::t('Titolo'), 'text'], ['meta_title', 'Meta title', 'text'], ['meta_description', 'Meta description', 'text'],
            ['head', '<head>', 'html'], ['html', 'HTML', 'html'], ['css', 'CSS', 'css'], ['js', 'JS', 'js'],
        ];
        // Revisions saved before the sharing fields existed (no og_type) do not touch them: nothing to compare.
        if (($rev['og_type'] ?? null) !== null) {
            $imageName = function (mixed $id): string {
                $m = is_numeric($id) ? $this->app->mediaRepo()->find((int)$id) : null;
                return $m === null ? '' : (string)$m['original_name'] . ' (#' . (int)$m['id'] . ')';
            };
            $page['og_image_label'] = $imageName($page['og_image_id'] ?? null);
            $rev['og_image_label'] = $imageName($rev['og_image_id'] ?? null);
            array_push(
                $fields,
                ['og_title', PanelText::t('Titolo social'), 'text'],
                ['og_description', PanelText::t('Descrizione social'), 'text'],
                ['og_image_label', PanelText::t('Immagine di condivisione'), 'text'],
                ['og_type', PanelText::t('Tipo'), 'text'],
                ['jsonld', 'JSON-LD', 'js']
            );
        }
        // Same idea for no_index (0.15.0): older revisions never touched it.
        if (($rev['no_index'] ?? null) !== null) {
            $label = static fn(mixed $v): string => (int)$v === 1 ? PanelText::t('sì (noindex)') : PanelText::t('no');
            $page['no_index_label'] = $label($page['no_index']);
            $rev['no_index_label'] = $label($rev['no_index']);
            $fields[] = ['no_index_label', PanelText::t('Escludi dai motori di ricerca'), 'text'];
        }
        $sections = Comparison::build($page, $rev, $fields, ['meta_title', 'meta_description']);
        $pendingRev = (int)$rev['pending'] === 1;
        return $this->render('admin/diff', [
            'title' => PanelText::t('Confronto: {title}', ['title' => (string)$page['title']]),
            'currentPath' => '/admin/pages',
            'subject' => (string)$page['title'],
            'rev' => $rev,
            'sections' => $sections,
            'base' => '/admin/pages/' . $id,
            'previewUrl' => '/admin/preview/' . $id . '/revisions/' . (int)$rev['id'],
            'live' => $page['status'] === 'published',
            'liveNote' => PanelText::t('La pagina è pubblicata: applicando, la modifica va subito online.'),
            'snippetsSeen' => $pendingRev ? $this->app->snippets()->fingerprintFor((string)$rev['html']) : '',
            'snippetsChanged' => $pendingRev ? $this->snippetsChangedAfter($rev) : [],
            'canDecide' => $this->canPublish() || !$this->isLive($page),
            'canDiscard' => $this->canPublish() || (int)($rev['user_id'] ?? 0) === (int)$this->currentUserId(),
            'codeRefused' => ($refused = ProposalCode::refused($this->app, $rev, (string)$page['html'])) !== [] ? ProposalCode::message($refused) : null,
        ]);
    }

    /** @param array<string,string> $params */
    public function discard(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $rev = $this->app->pages()->revision($id, (int)$params['rid']);
        $page = $this->app->pages()->find($id);
        if ($rev === null || $page === null || (int)$rev['pending'] !== 1) {
            return $this->notFound();
        }
        // An author withdraws their own proposals; deciding on the others' is for who can publish.
        if (!$this->canPublish() && (int)($rev['user_id'] ?? 0) !== (int)$this->currentUserId()) {
            return $this->app->errorResponse(403, PanelText::t('Puoi ritirare solo le tue proposte.'));
        }
        if (!$this->app->pages()->discardPending($id, (int)$params['rid'])) {
            return $this->notFound();
        }
        $this->app->scheduler()->refresh();
        $this->audit($request, 'page.proposal_discard', 'page', (string)$id, ['revision' => (int)$params['rid']]);
        $this->app->notifier()->proposalDecided('page', $id, (string)$page['title'], $rev['user_id'] !== null ? (int)$rev['user_id'] : null, 'discarded', $this->currentUserId());
        $this->flash('success', PanelText::t('Proposta scartata.'));
        return $this->redirect('/admin/pages/' . $id . '/revisions');
    }

    /**
     * Applies a pending proposal at a given time (empty date = cancel). Like applying it now, this needs the
     * right to publish; the scheduler checks that right again when the time comes.
     * @param array<string,string> $params
     */
    public function scheduleProposal(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $rid = (int)$params['rid'];
        $rev = $this->app->pages()->revision($id, $rid);
        if ($rev === null || (int)$rev['pending'] !== 1) {
            return $this->notFound();
        }
        if (!$this->app->auth()->can('publish_pages')) {
            return $this->app->errorResponse(403, PanelText::t('Non puoi pubblicare pagine.'));
        }
        $raw = $request->postString('apply_at');
        // Scheduling is approving: same check as applying now (cancelling a date needs none).
        if (trim($raw) !== '' && $this->fragmentsMoved($request, $rev)) {
            return $this->redirect('/admin/pages/' . $id . '/revisions');
        }
        $applyAt = null;
        if (trim($raw) !== '') {
            // Same rules as a publication date; the page status does not matter here.
            [$applyAt, , $errors] = ScheduleInput::check($this->app->time(), 'draft', $raw, '', 'di applicazione');
            if ($errors) {
                $this->flash('error', implode(' ', $errors));
                return $this->redirect('/admin/pages/' . $id . '/revisions');
            }
        }
        $this->app->pages()->scheduleProposal($id, $rid, $applyAt, $this->currentUserId());
        $this->app->scheduler()->refresh();
        $this->audit($request, $applyAt !== null ? 'page.proposal_schedule' : 'page.proposal_unschedule', 'page', (string)$id, ['revision' => $rid, 'apply_at' => $applyAt]);
        $this->flash('success', $applyAt !== null ? PanelText::t('La proposta verrà applicata il {date}.', ['date' => $this->app->time()->format($applyAt)]) : PanelText::t('Applicazione programmata annullata.'));
        return $this->redirect('/admin/pages/' . $id . '/revisions');
    }

    /**
     * Preview of a single revision, e.g. a change proposed by an AI assistant before it is applied.
     * @param array<string,string> $params
     */
    public function previewRevisionPage(Request $request, array $params): Response
    {
        $page = $this->app->pages()->find((int)$params['id']);
        $rev = $this->app->pages()->revision((int)$params['id'], (int)$params['rid']);
        if ($page === null || $rev === null) {
            return $this->notFound();
        }
        foreach (['title', 'head', 'html', 'css', 'js', 'meta_title', 'meta_description'] as $f) {
            if ($rev[$f] !== null || !in_array($f, ['meta_title', 'meta_description'], true)) {
                $page[$f] = $rev[$f];
            }
        }
        if (($rev['og_type'] ?? null) !== null) {
            foreach (\Aktora\Pages\PageRepository::SHARING_FIELDS as $f) {
                $page[$f] = $rev[$f];
            }
        }
        return $this->sandboxed($page);
    }

    /**
     * The preview of a page: a panel page with the page in an isolated frame, at computer, tablet or phone width
     * and in light or dark (?vista=…&tema=…); the page itself is at …/pagina.
     * @param array<string,string> $params
     */
    public function preview(Request $request, array $params): Response
    {
        $page = $this->app->pages()->find((int)$params['id']);
        if ($page === null) {
            return $this->notFound();
        }
        return $this->previewFrame($request, (string)$page['title'], '/admin/preview/' . (int)$page['id'] . '/pagina', '/admin/pages/' . (int)$page['id'] . '/edit');
    }

    /** @param array<string,string> $params */
    public function previewRevision(Request $request, array $params): Response
    {
        $page = $this->app->pages()->find((int)$params['id']);
        if ($page === null || $this->app->pages()->revision((int)$params['id'], (int)$params['rid']) === null) {
            return $this->notFound();
        }
        return $this->previewFrame($request, PanelText::t('{title} — revisione', ['title' => (string)$page['title']]), '/admin/preview/' . (int)$page['id'] . '/revisions/' . (int)$params['rid'] . '/pagina', '/admin/pages/' . (int)$page['id'] . '/revisions');
    }

    /**
     * The page itself, for the frame of the preview (or opened on its own).
     * @param array<string,string> $params
     */
    public function previewPage(Request $request, array $params): Response
    {
        $page = $this->app->pages()->find((int)$params['id']);
        if ($page === null) {
            return $this->notFound();
        }
        return $this->sandboxed($page);
    }

    /**
     * Live preview in the editor: the page as visitors would see it with what is in the editor now (automatic
     * snippets, forms, site style and tools included), nothing saved. {id} 0 is a page not created yet.
     * @param array<string,string> $params
     */
    public function live(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $base = $id > 0 ? $this->app->pages()->find($id) : null;
        if ($id > 0 && $base === null) {
            return LivePreview::notice(PanelText::t('Questa pagina non esiste più: forse è stata eliminata da un\'altra parte. Copia il lavoro che vuoi tenere prima di lasciare l\'editor.'), 404);
        }
        $refused = LivePreview::refusal($this->app, $request, ['html', 'css', 'js', 'head']);
        if ($refused !== null) {
            return $refused;
        }
        $base ??= ['id' => 0, 'slug' => '', 'lang' => 'it', 'status' => 'draft'];
        $lang = $request->postString('lang', (string)($base['lang'] ?? 'it'));
        $page = [
            'title' => mb_substr(LivePreview::field($request, 'title'), 0, 255),
            'meta_title' => mb_substr(LivePreview::field($request, 'meta_title'), 0, 255),
            'meta_description' => mb_substr(LivePreview::field($request, 'meta_description'), 0, 500),
            'html' => LivePreview::field($request, 'html'),
            'css' => LivePreview::field($request, 'css'),
            'js' => LivePreview::field($request, 'js'),
            'head' => LivePreview::field($request, 'head'),
            'lang' => preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,4})?\z/', $lang) === 1 ? $lang : (string)($base['lang'] ?? 'it'),
            'no_site_style' => $request->postString('no_site_style') === '1' ? 1 : 0,
        ] + $base;
        $page['tools_body_end'] = LivePreview::bodyEnd($request);
        return LivePreview::respond($this->app->composer()->render($page));
    }

    /**
     * "Apri in una finestra": a panel page whose frame the editor that opened it fills (admin.js).
     * @param array<string,string> $params
     */
    public function liveWindow(Request $request, array $params): Response
    {
        return $this->render('admin/live_window', []);
    }

    private function canPublish(): bool
    {
        return $this->app->auth()->can('publish_pages');
    }

    /**
     * Online, or about to be (a publication date), or shown to visitors as the maintenance page: what someone who
     * cannot publish changes there becomes a proposal.
     * @param array<string,mixed> $page
     */
    private function isLive(array $page): bool
    {
        return $page['status'] === 'published' || self::str($page['publish_at'] ?? null) !== null
            || (int)$page['id'] === $this->app->snippets()->maintenancePageId();
    }

    /**
     * Without write_code the JS and head fields stay as they are, and the HTML may keep the code it has but gain
     * none (ActiveContent).
     * @param array<string,mixed> $data
     * @param array<string,mixed>|null $page
     * @return list<string>
     */
    private function codeGuard(array &$data, ?array $page): array
    {
        if ($this->app->auth()->can('write_code')) {
            return [];
        }
        $data['js'] = (string)($page['js'] ?? '');
        $data['head'] = (string)($page['head'] ?? '');
        $added = ActiveContent::added((string)($page['html'] ?? ''), (string)($data['html'] ?? ''));
        if ($added === []) {
            return [];
        }
        $what = ActiveContent::describe($added[0]);
        return [count($added) > 1
            ? PanelText::t('Il tuo ruolo non può aggiungere codice JavaScript a una pagina: togli {what} (e altri {n} punti con codice).', ['what' => $what, 'n' => count($added) - 1])
            : PanelText::t('Il tuo ruolo non può aggiungere codice JavaScript a una pagina: togli {what}.', ['what' => $what])];
    }

    /**
     * A change to a page online by someone who cannot publish: saved as a proposal, the page stays as it is.
     * Address, language, status, dates and delivery settings are not part of a proposal and stay as they are.
     * @param array<string,mixed> $page
     */
    private function propose(Request $request, array $page): Response
    {
        $id = (int)$page['id'];
        $in = $request->post;
        $in['slug'] = (string)$page['slug'];
        $in['lang'] = (string)$page['lang'];
        $in['status'] = 'published';
        $anchor = $this->app->pageValidator()->translationAnchor($page);
        if ($anchor > 0) {
            $in['translation_of'] = (string)$anchor;
        } else {
            unset($in['translation_of']);
        }
        [$data, $errors] = $this->app->pageValidator()->validate($in, $id);
        $errors = array_merge($errors, $this->codeGuard($data, $page));
        if ($errors) {
            return $this->editView(array_merge($page, array_intersect_key($data, array_flip(PageRepository::PROPOSABLE))), false, $errors, 422);
        }
        $proposal = array_intersect_key($data, array_flip(PageRepository::PROPOSABLE));
        $same = true;
        foreach ($proposal as $field => $value) {
            if ((string)$value !== (string)($page[$field] ?? '')) {
                $same = false;
                break;
            }
        }
        if ($same) {
            $this->flash('success', PanelText::t('Nessuna modifica: la pagina è uguale a quella online.'));
            return $this->redirect('/admin/pages/' . $id . '/edit');
        }
        if ($this->app->pages()->countPending($id) >= PageRepository::MAX_PENDING) {
            return $this->editView(array_merge($page, $proposal), false, [PanelText::t('Ci sono già troppe proposte in attesa per questa pagina: aspetta che vengano riviste.')], 422);
        }
        $rid = $this->app->pages()->propose($id, $proposal, $this->currentUserId(), 'author');
        $user = $this->app->auth()->user();
        $this->app->notifier()->proposalCreated('page', $id, $rid, (string)$page['title'], $this->app->pages()->countPending($id), '', (string)($user['username'] ?? ''), [(string)$page['title']]);
        $this->audit($request, 'page.proposal_create', 'page', (string)$id, ['revision' => $rid]);
        $this->flash('success', PanelText::t('Modifica salvata come proposta: andrà online quando chi può pubblicare la approverà.'));
        return $this->redirect('/admin/pages/' . $id . '/revisions');
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * The fragments called by $html that were changed after the editor was opened (the form says when): publishing
     * is refused, the form comes back with the fragments as they are now.
     * @return list<string>
     */
    private function fragmentsChangedWhileEditing(Request $request, string $html): array
    {
        $opened = $request->postString('opened_at');
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $opened) !== 1) {
            $opened = '';
        }
        $changed = [];
        foreach (array_keys($this->app->snippets()->indexedByKeysReferencedIn($html)) as $key) {
            $s = $this->app->snippets()->findByKey($key);
            if ($s !== null && (string)$s['updated_at'] > $opened) {
                $changed[] = (string)$s['name'];
            }
        }
        if ($changed === []) {
            return [];
        }
        $this->audit($request, 'page.publish_snippets_changed', 'page', null, ['snippets' => $changed]);
        return [count($changed) === 1
            ? PanelText::t('Mentre modificavi la pagina è cambiato il frammento {names}: non è stata pubblicata. Guarda l\'anteprima con la versione attuale, poi salva di nuovo.', ['names' => $changed[0]])
            : PanelText::t('Mentre modificavi la pagina sono cambiati i frammenti {names}: non è stata pubblicata. Guarda l\'anteprima con la versione attuale, poi salva di nuovo.', ['names' => implode(', ', $changed)])];
    }

    /**
     * Whether a fragment called by the proposal changed after the page with the apply button was opened (the form
     * carries what they were then). Then nothing is applied: the person looks again at what would go online.
     * @param array<string,mixed> $rev
     */
    private function fragmentsMoved(Request $request, array $rev): bool
    {
        $now = $this->app->snippets()->fingerprintFor((string)$rev['html']);
        if (hash_equals($now, $request->postString('snippets_seen'))) {
            return false;
        }
        $this->audit($request, 'page.proposal_snippets_changed', 'page', (string)$rev['page_id'], ['revision' => (int)$rev['id']]);
        $this->flash('error', PanelText::t('Un frammento richiamato da questa proposta è cambiato da quando hai aperto la pagina: guarda di nuovo l\'anteprima, poi applica.'));
        return true;
    }

    /**
     * The fragments called by a proposal that were changed after it was made: shown beside it, so who approves
     * knows the preview includes changes the proposal itself does not list.
     * @param array<string,mixed> $rev
     * @return list<string>
     */
    private function snippetsChangedAfter(array $rev): array
    {
        $out = [];
        foreach (array_keys($this->app->snippets()->indexedByKeysReferencedIn((string)$rev['html'])) as $key) {
            $s = $this->app->snippets()->findByKey($key);
            if ($s !== null && (string)$s['updated_at'] > (string)$rev['created_at']) {
                $out[] = (string)$s['name'];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $page */
    private function sandboxed(array $page): Response
    {
        $html = $this->app->composer()->render($page);
        // "sandbox" gives the preview an opaque origin: page scripts run but cannot touch admin cookies or endpoints.
        // Only the panel may frame it (the preview page): an opaque origin cannot reach the panel that holds it.
        return Response::html($html)
            ->withHeader('Content-Security-Policy', "sandbox allow-scripts allow-forms allow-popups; frame-ancestors 'self'")
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /**
     * "Password della pagina" (Strumenti → Pagine protette): a new password, '' to remove it, null to leave it as
     * it is. Only with the tool on and the right to publish: who decides who may read a published page.
     * @return array{0: ?string, 1: list<string>}
     */
    private function accessInput(Request $request): array
    {
        if (!$this->app->tools()->enabled('protected') || !$this->app->auth()->can('publish_pages')) {
            return [null, []];
        }
        if ($request->postString('access_remove') === '1') {
            return ['', []];
        }
        $password = $request->postString('access_password');
        if ($password === '') {
            return [null, []];
        }
        $errors = \Aktora\Tools\PageAccess::check($password);
        return [$errors === [] ? $password : null, $errors];
    }

    private function saveAccess(Request $request, int $id, ?string $access): void
    {
        if ($access === null) {
            return;
        }
        $page = $this->app->pages()->find($id);
        if ($access === '' && ($page === null || !\Aktora\Tools\PageAccess::isProtected($page))) {
            return;
        }
        $this->app->pageAccess()->setPassword($id, $access === '' ? null : $access);
        $this->audit($request, $access === '' ? 'page.access_removed' : 'page.access_set', 'page', (string)$id);
        $this->flash('success', $access === '' ? PanelText::t('Password tolta: la pagina è visibile a tutti.') : PanelText::t('Password impostata: chi apre la pagina deve inserirla (chi era già entrato deve rimetterla).'));
    }

    private function noCacheInput(Request $request): int
    {
        return $request->postString('no_cache') === '1' ? 1 : 0;
    }

    /**
     * Sitemap settings: operational like no_cache, not revisioned, not reachable via MCP.
     * @return array{no_sitemap:int, sitemap_priority:?string, sitemap_changefreq:?string}
     */
    private function sitemapInput(Request $request): array
    {
        return [
            'no_sitemap' => $request->postString('no_sitemap') === '1' ? 1 : 0,
            'sitemap_priority' => Seo::fromAllowlist($request->postString('sitemap_priority'), Seo::SITEMAP_PRIORITIES),
            'sitemap_changefreq' => Seo::fromAllowlist($request->postString('sitemap_changefreq'), Seo::SITEMAP_CHANGEFREQ),
        ];
    }

    /**
     * Publication dates from the form. Without the right to publish they cannot be changed: the current ones stay.
     * @param array<string,mixed>|null $page
     * @return array{0: ?string, 1: ?string, 2: list<string>}
     */
    private function scheduleInput(Request $request, string $status, ?array $page): array
    {
        $current = [
            $page !== null && $status !== 'published' ? self::nullableString($page['publish_at'] ?? null) : null,
            $page !== null ? self::nullableString($page['unpublish_at'] ?? null) : null,
        ];
        if (!$this->app->auth()->can('publish_pages')) {
            return [$current[0], $current[1], []];
        }
        $time = $this->app->time();
        $publish = $request->postString('publish_at');
        $unpublish = $request->postString('unpublish_at');
        // A date shown in the form and sent back unchanged is kept as it is (it may be only minutes away).
        $same = static fn(string $typed, ?string $stored): bool => $stored !== null && $typed === $time->input($stored);
        [$publishAt, $unpublishAt, $errors] = ScheduleInput::check(
            $time,
            $status,
            $same($publish, $current[0]) ? '' : $publish,
            $same($unpublish, $current[1]) ? '' : $unpublish
        );
        $publishAt = $same($publish, $current[0]) ? $current[0] : $publishAt;
        $unpublishAt = $same($unpublish, $current[1]) ? $current[1] : $unpublishAt;
        // Back to draft with no publication date: a withdrawal date carried over from before has nothing to do.
        if ($status !== 'published' && $publishAt === null && $same($unpublish, $current[1])) {
            $unpublishAt = null;
        }
        if ($errors === []) {
            $errors = ScheduleInput::consistency($status, $publishAt, $unpublishAt);
        }
        return [$publishAt, $unpublishAt, $errors];
    }

    /**
     * @param array<string,mixed>|null $page
     */
    private function saveSchedule(int $id, ?array $page, ?string $publishAt, ?string $unpublishAt): void
    {
        $unchanged = $page !== null
            && self::nullableString($page['publish_at'] ?? null) === $publishAt
            && self::nullableString($page['unpublish_at'] ?? null) === $unpublishAt;
        if ($unchanged || ($page === null && $publishAt === null && $unpublishAt === null)) {
            return;
        }
        $this->app->pages()->setSchedule($id, $publishAt, $unpublishAt, $this->currentUserId());
        $this->app->scheduler()->refresh();
    }

    /** @return array<string,string> what was typed, to show it again next to the errors */
    private function typedSchedule(Request $request): array
    {
        return ['publish_at_typed' => $request->postString('publish_at'), 'unpublish_at_typed' => $request->postString('unpublish_at')];
    }

    /** @return array<string,string> */
    private static function scheduleDetails(?string $publishAt, ?string $unpublishAt): array
    {
        return array_filter(['publish_at' => $publishAt, 'unpublish_at' => $unpublishAt], static fn($v) => $v !== null);
    }

    private static function nullableString(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * @return array{0: array<string,mixed>, 1: list<string>}
     */
    private function validate(Request $request, ?int $exceptId): array
    {
        return $this->app->pageValidator()->validate($request->post, $exceptId);
    }

    /** Pages link to each other (hreflang), so any change can affect other cached pages. */
    private function invalidate(string $slug): void
    {
        $this->app->pageCache()->clear();
    }

    /** @return array<string,mixed> */
    private function emptyPage(): array
    {
        return ['id' => 0, 'og_title' => '', 'og_description' => '', 'og_image_id' => null, 'og_type' => 'website', 'jsonld' => null, 'no_index' => 0, 'publish_at' => null, 'unpublish_at' => null, 'no_cache' => 0, 'no_site_style' => 0, 'no_sitemap' => 0, 'sitemap_priority' => null, 'sitemap_changefreq' => null, 'title' => '', 'slug' => '', 'status' => 'draft', 'lang' => 'it', 'translation_group' => null, 'head' => '', 'html' => '', 'css' => '', 'js' => '', 'meta_title' => '', 'meta_description' => ''];
    }

    /**
     * @param array<string,mixed> $page
     * @param list<string> $errors
     */
    private function editView(array $page, bool $isNew, array $errors = [], int $status = 200): Response
    {
        $id = (int)($page['id'] ?? 0);
        $group = (string)($page['translation_group'] ?? '');
        $others = array_values(array_filter($this->app->pages()->all(), fn($p) => (int)$p['id'] !== $id));
        $current = 0;
        foreach ($others as $p) {
            if ($group !== '' && (string)($p['translation_group'] ?? '') === $group) {
                $current = (int)$p['id'];
                break;
            }
        }
        return $this->render('admin/pages/edit', [
            // When the editor was opened: publishing checks that the fragments the page calls did not change after.
            'openedAt' => $this->app->db()->now(),
            'canDuplicate' => $this->app->tools()->enabled('duplicate'),
            'accessTool' => $this->app->tools()->enabled('protected'),
            'isProtected' => $id > 0 && \Aktora\Tools\PageAccess::isProtected($this->app->pages()->find($id) ?? []),
            'page' => $page,
            'isNew' => $isNew,
            'errors' => $errors,
            'otherPages' => $others,
            'translationOf' => $current,
            'translations' => $group !== '' ? array_values(array_filter($others, fn($p) => (string)($p['translation_group'] ?? '') === $group)) : [],
            'pendingCount' => $id > 0 ? $this->app->pages()->countPending($id) : 0,
            'proposing' => $id > 0 && !$this->canPublish() && ($stored = $this->app->pages()->find($id)) !== null && $this->isLive($stored),
            'snippets' => $this->app->snippets()->all(),
            'autoSnippets' => $id > 0 ? $this->app->snippets()->automaticFor($id, (string)($page['lang'] ?? '')) : ['top' => [], 'bottom' => []],
            'forms' => $this->app->forms()->all(),
            'autoForms' => $id > 0 ? $this->app->forms()->automaticFor($id, (string)($page['lang'] ?? '')) : ['top' => [], 'bottom' => []],
            'shareImages' => $this->app->seo()->shareableImages(),
            'shareImageGroups' => $this->app->seo()->byFolder($this->app->seo()->shareableImages()),
            'redirectNotice' => $this->pullRedirectNotice(),
            'homeSlug' => $this->app->settings()->get('home_slug', 'home'),
            'incomingRedirects' => $id > 0 ? (int)$this->app->db()->value('SELECT COUNT(*) FROM {redirects} WHERE target_page_id = ?', [$id]) : 0,
            'defaultShareImage' => $this->app->seo()->image((int)$this->app->settings()->get('seo_default_image', '0'), rtrim($this->app->url('/'), '/')),
            'publicBase' => $this->publicBase(),
            'jsonldTemplates' => \Aktora\Seo\JsonLdTemplates::all(
                (string)($page['title'] ?? ''),
                $this->publicBase() . '/' . (string)($page['slug'] ?? ''),
                $this->publicBase() . '/'
            ),
        ], $status);
    }

    /** @return array{id:int, from:string}|null the redirect just created by a slug change, shown once */
    private function pullRedirectNotice(): ?array
    {
        $n = $this->app->session()->get('redirect_notice');
        $this->app->session()->remove('redirect_notice');
        return is_array($n) && isset($n['id'], $n['from']) ? ['id' => (int)$n['id'], 'from' => (string)$n['from']] : null;
    }

    /** The public address of the site, for previews and templates (configured, or this request's host). */
    /** Built on the configured site address only, never the request's Host: IndexNow ignores the call otherwise. */
    private function notifyIndexNow(string $slug): void
    {
        $site = rtrim($this->app->settings()->get('site_url', ''), '/');
        if ($site === '') {
            return;
        }
        $this->app->indexNow()->notify($site . $this->app->redirects()->pagePath($slug));
    }

    private function publicBase(): string
    {
        $configured = rtrim($this->app->settings()->get('site_url', ''), '/');
        if ($configured !== '') {
            return $configured;
        }
        $req = $this->app->request();
        $host = $req !== null ? ($req->header('host') ?? $req->host) : 'localhost';
        $host = preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host) === 1 ? $host : 'localhost';
        return ($req !== null && $req->secure ? 'https' : 'http') . '://' . $host . rtrim($this->app->url('/'), '/');
    }
}
