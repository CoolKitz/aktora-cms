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
use Aktora\Pages\ProposalCode;
use Aktora\Snippets\SnippetRepository;

final class SnippetsController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $snippets = $this->app->snippets()->all();
        foreach ($snippets as &$s) {
            $s['used_by'] = $this->app->snippets()->referencingPublishedPages((string)$s['snippet_key']);
        }
        unset($s);
        return $this->render('admin/snippets/index', ['snippets' => $snippets]);
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params): Response
    {
        return $this->editView($this->emptySnippet(), true);
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params): Response
    {
        [$data, $errors] = $this->validate($request, null);
        if (!$this->canPublish()) {
            // Never online by itself: no automatic insertion, no key that a page online already calls.
            $data['placement'] = 'none';
            $data['position'] = 'top';
            $data['placement_lang'] = '';
            $errors = array_merge($errors, $this->codeGuard($data, null), $this->keyCalledOnline((string)($data['snippet_key'] ?? '')));
        }
        if ($errors) {
            return $this->editView($data + ['id' => 0], true, $errors, 422);
        }
        $id = $this->app->snippets()->create($data, $this->currentUserId());
        if ($this->canPublish()) {
            $this->app->snippets()->setPageIds($id, $this->app->pages()->existingIds($request->post['pages'] ?? []));
        }
        $this->invalidate();
        $this->audit($request, 'snippet.create', 'snippet', (string)$id, ['key' => $data['snippet_key']]);
        $this->flash('success', PanelText::t('Frammento creato.'));
        return $this->redirect('/admin/snippets/' . $id . '/edit');
    }

    /** @param array<string,string> $params */
    public function edit(Request $request, array $params): Response
    {
        $snippet = $this->app->snippets()->find((int)$params['id']);
        if ($snippet === null) {
            return $this->notFound();
        }
        return $this->editView($snippet, false);
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $snippet = $this->app->snippets()->find($id);
        if ($snippet === null) {
            return $this->notFound();
        }
        if (!$this->canPublish()) {
            $usedBy = $this->app->snippets()->referencingPublishedPages((string)$snippet['snippet_key']);
            if ($usedBy !== []) {
                return $this->propose($request, $snippet, $usedBy);
            }
        }
        [$data, $errors] = $this->validate($request, $id);
        if (!$this->canPublish()) {
            // Where and how it is inserted stays as it is: switching it on would put it online without approval.
            $data['placement'] = (string)$snippet['placement'];
            $data['position'] = (string)$snippet['position'];
            $data['placement_lang'] = (string)($snippet['placement_lang'] ?? '');
            $errors = array_merge($errors, $this->codeGuard($data, $snippet));
            if ((string)($data['snippet_key'] ?? '') !== (string)$snippet['snippet_key']) {
                $errors = array_merge($errors, $this->keyCalledOnline((string)($data['snippet_key'] ?? '')));
            }
        }
        if ($errors) {
            return $this->editView($data + ['id' => $id], false, $errors, 422);
        }
        // A panel edit by someone who can publish is an informed, direct action (the UI already shows which pages
        // use this fragment); an author's or an assistant's edit of a fragment in use is a proposal instead.
        $this->app->snippets()->update($id, $data, $this->currentUserId());
        if ($this->canPublish()) {
            $this->app->snippets()->setPageIds($id, $this->app->pages()->existingIds($request->post['pages'] ?? []));
        }
        $this->invalidate();
        $this->audit($request, 'snippet.update', 'snippet', (string)$id, ['key' => $data['snippet_key'], 'placement' => $data['placement'] ?? null]);
        $this->flash('success', PanelText::t('Frammento salvato.'));
        return $this->redirect('/admin/snippets/' . $id . '/edit');
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $snippet = $this->app->snippets()->find($id);
        if ($snippet === null) {
            return $this->notFound();
        }
        if (!$this->canPublish() && $this->app->snippets()->referencingPublishedPages((string)$snippet['snippet_key']) !== []) {
            return $this->app->errorResponse(403, PanelText::t('Questo frammento è usato da pagine online: può eliminarlo solo chi può pubblicare.'));
        }
        $this->app->snippets()->delete($id);
        $this->invalidate();
        $this->audit($request, 'snippet.delete', 'snippet', (string)$id, ['key' => $snippet['snippet_key']]);
        $this->flash('success', PanelText::t('Frammento eliminato. Le pagine che lo richiamavano mostreranno un segnaposto vuoto.'));
        return $this->redirect('/admin/snippets');
    }

    /** @param array<string,string> $params */
    public function revisions(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $snippet = $this->app->snippets()->find($id);
        if ($snippet === null) {
            return $this->notFound();
        }
        $revisions = $this->app->snippets()->revisions($id);
        $codeRefused = [];
        foreach ($revisions as $r) {
            if (
                (int)$r['pending'] === 1 && ($full = $this->app->snippets()->revision($id, (int)$r['id'])) !== null
                && ($refused = ProposalCode::refused($this->app, $full, (string)$snippet['html'])) !== []
            ) {
                $codeRefused[(int)$r['id']] = ProposalCode::message($refused);
            }
        }
        return $this->render('admin/snippets/revisions', [
            'snippet' => $snippet,
            'revisions' => $revisions,
            'codeRefused' => $codeRefused,
            'usedBy' => $usedBy = $this->app->snippets()->referencingPublishedPages((string)$snippet['snippet_key']),
            'canDecide' => $this->canPublish() || $usedBy === [],
            'publisher' => $this->canPublish(),
            'me' => (int)$this->currentUserId(),
        ]);
    }

    /** @param array<string,string> $params */
    public function restore(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $rid = (int)$params['rid'];
        $rev = $this->app->snippets()->revision($id, $rid);
        $snippet = $this->app->snippets()->find($id);
        if ($rev === null || $snippet === null) {
            return $this->notFound();
        }
        $usedBy = $this->app->snippets()->referencingPublishedPages((string)$snippet['snippet_key']);
        // Applying a proposal to a fragment already live on published pages changes those pages immediately:
        // same rule as publishing a page.
        if ($usedBy !== [] && !$this->canPublish()) {
            return $this->app->errorResponse(403, PanelText::t('Non puoi pubblicare pagine, e questo frammento è usato da pagine pubblicate.'));
        }
        if (
            (int)$rev['pending'] === 1 && !$this->app->auth()->can('write_code')
            && ((string)$rev['js'] !== (string)$snippet['js'] || ActiveContent::added((string)$snippet['html'], (string)$rev['html']) !== [])
        ) {
            return $this->app->errorResponse(403, PanelText::t('Questa proposta contiene codice JavaScript: può applicarla solo chi può scriverlo.'));
        }
        // Whoever applies it: the code its author could not write never goes in (proposals saved before 0.60.1).
        if (($refused = ProposalCode::refused($this->app, $rev, (string)$snippet['html'])) !== []) {
            return $this->app->errorResponse(403, ProposalCode::message($refused));
        }
        $this->app->snippets()->applyRevision($id, $rid, $this->currentUserId());
        $this->invalidate();
        $this->audit($request, (int)$rev['pending'] === 1 ? 'snippet.proposal_apply' : 'snippet.restore', 'snippet', (string)$id, ['revision' => $rid]);
        if ((int)$rev['pending'] === 1) {
            $this->app->notifier()->proposalDecided('snippet', $id, (string)$snippet['name'], $rev['user_id'] !== null ? (int)$rev['user_id'] : null, 'applied', $this->currentUserId());
        }
        $this->flash('success', (int)$rev['pending'] === 1 ? PanelText::t('Proposta applicata.') : PanelText::t('Revisione ripristinata.'));
        return $this->redirect('/admin/snippets/' . $id . '/edit');
    }

    /**
     * What applying (or restoring) a revision would change, field by field, against the current version.
     * @param array<string,string> $params
     */
    public function diff(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $snippet = $this->app->snippets()->find($id);
        $rev = $this->app->snippets()->revision($id, (int)$params['rid']);
        if ($snippet === null || $rev === null) {
            return $this->notFound();
        }
        $usedBy = $this->app->snippets()->referencingPublishedPages((string)$snippet['snippet_key']);
        $sections = Comparison::build($snippet, $rev, [['name', PanelText::t('Nome'), 'text'], ['html', 'HTML', 'html'], ['css', 'CSS', 'css'], ['js', 'JS', 'js']]);
        return $this->render('admin/diff', [
            'title' => PanelText::t('Confronto: {title}', ['title' => (string)$snippet['name']]),
            'currentPath' => '/admin/snippets',
            'subject' => (string)$snippet['name'],
            'rev' => $rev,
            'sections' => $sections,
            'base' => '/admin/snippets/' . $id,
            'previewUrl' => '/admin/snippets/' . $id . '/revisions/' . (int)$rev['id'] . '/preview',
            'live' => $usedBy !== [],
            'liveNote' => PanelText::t('Usato da {pages}: applicando, quelle pagine cambiano subito.', ['pages' => implode(', ', array_map(fn($p) => $p['title'], $usedBy))]),
            'canDecide' => $this->canPublish() || $usedBy === [],
            'canDiscard' => $this->canPublish() || (int)($rev['user_id'] ?? 0) === (int)$this->currentUserId(),
            'codeRefused' => ($refused = ProposalCode::refused($this->app, $rev, (string)$snippet['html'])) !== [] ? ProposalCode::message($refused) : null,
        ]);
    }

    /** @param array<string,string> $params */
    public function discard(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $rev = $this->app->snippets()->revision($id, (int)$params['rid']);
        $snippet = $this->app->snippets()->find($id);
        if ($rev === null || $snippet === null || (int)$rev['pending'] !== 1) {
            return $this->notFound();
        }
        if (!$this->canPublish() && (int)($rev['user_id'] ?? 0) !== (int)$this->currentUserId()) {
            return $this->app->errorResponse(403, PanelText::t('Puoi ritirare solo le tue proposte.'));
        }
        if (!$this->app->snippets()->discardPending($id, (int)$params['rid'])) {
            return $this->notFound();
        }
        $this->audit($request, 'snippet.proposal_discard', 'snippet', (string)$id, ['revision' => (int)$params['rid']]);
        $this->app->notifier()->proposalDecided('snippet', $id, (string)$snippet['name'], $rev['user_id'] !== null ? (int)$rev['user_id'] : null, 'discarded', $this->currentUserId());
        $this->flash('success', PanelText::t('Proposta scartata.'));
        return $this->redirect('/admin/snippets/' . $id . '/revisions');
    }

    /**
     * Preview of a single revision, e.g. a change proposed by an AI assistant before it is applied.
     * @param array<string,string> $params
     */
    public function previewRevisionPage(Request $request, array $params): Response
    {
        $snippet = $this->app->snippets()->find((int)$params['id']);
        $rev = $this->app->snippets()->revision((int)$params['id'], (int)$params['rid']);
        if ($snippet === null || $rev === null) {
            return $this->notFound();
        }
        foreach (['name', 'html', 'css', 'js'] as $f) {
            $snippet[$f] = $rev[$f];
        }
        return $this->sandboxed($snippet);
    }

    /** @param array<string,string> $params */
    public function preview(Request $request, array $params): Response
    {
        $snippet = $this->app->snippets()->find((int)$params['id']);
        if ($snippet === null) {
            return $this->notFound();
        }
        return $this->previewFrame($request, PanelText::t('Frammento «{name}»', ['name' => (string)$snippet['name']]), '/admin/snippets/' . (int)$snippet['id'] . '/preview/pagina', '/admin/snippets/' . (int)$snippet['id'] . '/edit');
    }

    /** @param array<string,string> $params */
    public function previewRevision(Request $request, array $params): Response
    {
        $snippet = $this->app->snippets()->find((int)$params['id']);
        if ($snippet === null || $this->app->snippets()->revision((int)$params['id'], (int)$params['rid']) === null) {
            return $this->notFound();
        }
        return $this->previewFrame($request, PanelText::t('Frammento «{name}» — revisione', ['name' => (string)$snippet['name']]), '/admin/snippets/' . (int)$snippet['id'] . '/revisions/' . (int)$params['rid'] . '/preview/pagina', '/admin/snippets/' . (int)$snippet['id'] . '/revisions');
    }

    /**
     * The snippet itself, for the frame of the preview (or opened on its own).
     * @param array<string,string> $params
     */
    public function previewPage(Request $request, array $params): Response
    {
        $snippet = $this->app->snippets()->find((int)$params['id']);
        if ($snippet === null) {
            return $this->notFound();
        }
        return $this->sandboxed($snippet);
    }

    /**
     * Live preview in the editor: the snippet as it is in the editor now, alone with the site style; nothing saved.
     * @param array<string,string> $params
     */
    public function live(Request $request, array $params): Response
    {
        $refused = LivePreview::refusal($this->app, $request, ['html', 'css', 'js']);
        if ($refused !== null) {
            return $refused;
        }
        $page = $this->app->composer()->withSiteStyle([
            'title' => mb_substr(LivePreview::field($request, 'name'), 0, 255) ?: PanelText::t('Frammento'),
            'html' => LivePreview::field($request, 'html'), 'css' => LivePreview::field($request, 'css'), 'js' => LivePreview::field($request, 'js'),
        ]);
        $page['tools_body_end'] = LivePreview::bodyEnd($request);
        return LivePreview::respond($this->app->renderer()->render($page, $this->app->settings()->get('site_name', '')));
    }

    /**
     * A fragment alone isn't a page: wrap it the same way PageRenderer wraps an HTML fragment.
     * @param array<string,mixed> $snippet
     */
    private function sandboxed(array $snippet): Response
    {
        $html = $this->app->renderer()->render($this->app->composer()->withSiteStyle([
            'title' => $snippet['name'], 'html' => $snippet['html'], 'css' => $snippet['css'], 'js' => $snippet['js'],
        ]), $this->app->settings()->get('site_name', ''));
        return Response::html($html)
            ->withHeader('Content-Security-Policy', "sandbox allow-scripts allow-forms allow-popups; frame-ancestors 'self'")
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    private function canPublish(): bool
    {
        return $this->app->auth()->can('publish_pages');
    }

    /**
     * Without write_code: the JS field stays as it is and the HTML gains no code (ActiveContent).
     * @param array<string,mixed> $data
     * @param array<string,mixed>|null $snippet
     * @return list<string>
     */
    private function codeGuard(array &$data, ?array $snippet): array
    {
        if ($this->app->auth()->can('write_code')) {
            return [];
        }
        $data['js'] = (string)($snippet['js'] ?? '');
        $added = ActiveContent::added((string)($snippet['html'] ?? ''), (string)($data['html'] ?? ''));
        return $added === [] ? [] : [PanelText::t('Il tuo ruolo non può aggiungere codice JavaScript a un frammento: togli {what}.', ['what' => ActiveContent::describe($added[0])])];
    }

    /** @return list<string> */
    private function keyCalledOnline(string $key): array
    {
        $callers = $key !== '' ? $this->app->snippets()->referencingPublishedPages($key) : [];
        return $callers === [] ? [] : [PanelText::t('La chiave "{key}" è già richiamata da pagine online o programmate: un frammento con questa chiave andrebbe online senza approvazione. Usa un\'altra chiave.', ['key' => $key])];
    }

    /**
     * A change to a fragment used by pages online, by someone who cannot publish: a proposal of name, HTML and CSS
     * (key, insertion and JS stay as they are).
     * @param array<string,mixed> $snippet
     * @param list<array{id:int, slug:string, title:string}> $usedBy
     */
    private function propose(Request $request, array $snippet, array $usedBy): Response
    {
        $id = (int)$snippet['id'];
        $in = $request->post;
        $in['key'] = (string)$snippet['snippet_key'];
        unset($in['placement'], $in['position'], $in['placement_lang']);
        [$data, $errors] = $this->app->snippetValidator()->validate($in, $id);
        $errors = array_merge($errors, $this->codeGuard($data, $snippet));
        $proposal = array_intersect_key($data, array_flip(['name', 'html', 'css', 'js']));
        if ($errors) {
            return $this->editView(array_merge($snippet, $proposal), false, $errors, 422);
        }
        $same = true;
        foreach ($proposal as $field => $value) {
            if ((string)$value !== (string)($snippet[$field] ?? '')) {
                $same = false;
                break;
            }
        }
        if ($same) {
            $this->flash('success', PanelText::t('Nessuna modifica: il frammento è uguale a quello online.'));
            return $this->redirect('/admin/snippets/' . $id . '/edit');
        }
        if ($this->app->snippets()->countPending($id) >= SnippetRepository::MAX_PENDING) {
            return $this->editView(array_merge($snippet, $proposal), false, [PanelText::t('Ci sono già troppe proposte in attesa per questo frammento: aspetta che vengano riviste.')], 422);
        }
        $rid = $this->app->snippets()->propose($id, $proposal, $this->currentUserId(), 'author');
        $user = $this->app->auth()->user();
        $this->app->notifier()->proposalCreated('snippet', $id, $rid, (string)$snippet['name'], $this->app->snippets()->countPending($id), '', (string)($user['username'] ?? ''), array_map(static fn(array $p): string => $p['title'], $usedBy));
        $this->audit($request, 'snippet.proposal_create', 'snippet', (string)$id, ['revision' => $rid]);
        $this->flash('success', PanelText::t('Modifica salvata come proposta: andrà online quando chi può pubblicare la approverà.'));
        return $this->redirect('/admin/snippets/' . $id . '/revisions');
    }

    /** @return array{0: array<string,mixed>, 1: list<string>} */
    private function validate(Request $request, ?int $exceptId): array
    {
        return $this->app->snippetValidator()->validate($request->post, $exceptId);
    }

    /** A snippet's content is baked into every cached page that references it. */
    private function invalidate(): void
    {
        $this->app->pageCache()->clear();
    }

    /** @return array<string,mixed> */
    private function emptySnippet(): array
    {
        return ['id' => 0, 'name' => '', 'snippet_key' => '', 'html' => '', 'css' => '', 'js' => '', 'placement' => 'none', 'position' => 'top', 'placement_lang' => ''];
    }

    /**
     * @param array<string,mixed> $snippet
     * @param list<string> $errors
     */
    private function editView(array $snippet, bool $isNew, array $errors = [], int $status = 200): Response
    {
        $id = (int)($snippet['id'] ?? 0);
        return $this->render('admin/snippets/edit', [
            'snippet' => $snippet,
            'isNew' => $isNew,
            'errors' => $errors,
            'usedBy' => $id > 0 ? $this->app->snippets()->referencingPublishedPages((string)$snippet['snippet_key']) : [],
            'pendingCount' => $id > 0 ? $this->app->snippets()->countPending($id) : 0,
            'pages' => $this->app->pages()->all(),
            // After a validation error, show what was submitted; otherwise what is stored.
            'selectedPages' => $status === 422
                ? $this->app->pages()->existingIds(($request = $this->app->request()) !== null ? ($request->post['pages'] ?? []) : [])
                : ($id > 0 ? $this->app->snippets()->pageIds($id) : []),
        ], $status);
    }
}
