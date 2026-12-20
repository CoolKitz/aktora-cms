<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Forms\FormFields;
use Aktora\Forms\FormRepository;
use Aktora\I18n\PanelText;
use Aktora\Pages\Composer;
use Aktora\Snippets\SnippetRepository;

final class FormsController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        return $this->render('admin/forms/index', ['forms' => $this->app->forms()->all()]);
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params): Response
    {
        return $this->render('admin/forms/edit', ['form' => $this->emptyForm(), 'isNew' => true] + $this->viewExtras(null));
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params): Response
    {
        [$data, $errors] = $this->validate($request, null);
        if ($errors) {
            return $this->render('admin/forms/edit', ['form' => $data + ['id' => 0], 'isNew' => true, 'errors' => $errors] + $this->viewExtras(null), 422);
        }
        $id = $this->app->forms()->create($data);
        $this->app->forms()->setPageIds($id, $this->app->pages()->existingIds($request->post['pages'] ?? []));
        $this->app->pageCache()->clear();
        $this->audit($request, 'form.create', 'form', (string)$id, ['slug' => $data['slug']]);
        $this->flash('success', PanelText::t('Modulo creato. Copia lo snippet HTML nella pagina che preferisci.'));
        return $this->redirect('/admin/forms/' . $id . '/edit');
    }

    /** @param array<string,string> $params */
    public function edit(Request $request, array $params): Response
    {
        $form = $this->app->forms()->find((int)$params['id']);
        if ($form === null) {
            return $this->notFound();
        }
        return $this->render('admin/forms/edit', ['form' => $form, 'isNew' => false] + $this->viewExtras($form));
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        if ($this->app->forms()->find($id) === null) {
            return $this->notFound();
        }
        [$data, $errors] = $this->validate($request, $id);
        if ($errors) {
            return $this->render('admin/forms/edit', ['form' => $data + ['id' => $id], 'isNew' => false, 'errors' => $errors] + $this->viewExtras($data + ['id' => $id]), 422);
        }
        $this->app->forms()->update($id, $data);
        $this->app->forms()->setPageIds($id, $this->app->pages()->existingIds($request->post['pages'] ?? []));
        $this->app->pageCache()->clear();
        $this->audit($request, 'form.update', 'form', (string)$id, ['slug' => $data['slug']]);
        $this->flash('success', PanelText::t('Modulo salvato.'));
        return $this->redirect('/admin/forms/' . $id . '/edit');
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $form = $this->app->forms()->find($id);
        if ($form === null) {
            return $this->notFound();
        }
        $this->app->forms()->delete($id);
        $this->app->pageCache()->clear();
        $this->audit($request, 'form.delete', 'form', (string)$id, ['slug' => $form['slug']]);
        $this->flash('success', PanelText::t('Modulo e relativi messaggi eliminati.'));
        return $this->redirect('/admin/forms');
    }

    /** @param array<string,string> $params */
    public function submissions(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $form = $this->app->forms()->find($id);
        if ($form === null) {
            return $this->notFound();
        }
        $perPage = 50;
        $total = $this->app->forms()->countSubmissions($id);
        $pages = max(1, (int)ceil($total / $perPage));
        // Clamped to the last page: a huge ?p= would turn the offset into a float (TypeError, 500).
        $page = min($pages, max(1, (int)$request->queryString('p', '1')));
        $rows = $this->app->forms()->submissions($id, $perPage, ($page - 1) * $perPage);
        $this->app->forms()->markRead($id);
        [$fields] = FormFields::parse((string)$form['fields']);
        return $this->render('admin/forms/submissions', [
            'form' => $form,
            'fields' => $fields,
            'rows' => $rows,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ]);
    }

    /** @param array<string,string> $params */
    public function export(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $form = $this->app->forms()->find($id);
        if ($form === null) {
            return $this->notFound();
        }
        [$fields] = FormFields::parse((string)$form['fields']);
        $names = array_map(fn($f) => (string)$f['name'], $fields);
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            return $this->app->errorResponse(500, PanelText::t('Export fallito.'));
        }
        fputcsv($out, array_merge(['id', 'data', 'ip'], $names), ';', '"', '');
        foreach ($this->app->forms()->submissions($id, 1000) as $row) {
            $line = [(string)$row['id'], (string)$row['created_at'], (string)$row['ip']];
            foreach ($names as $n) {
                $line[] = self::csvSafe((string)($row['fields'][$n] ?? ''));
            }
            fputcsv($out, $line, ';', '"', '');
        }
        rewind($out);
        $csv = (string)stream_get_contents($out);
        fclose($out);
        $this->audit($request, 'form.export', 'form', (string)$id);
        return (new Response("\xEF\xBB\xBF" . $csv))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="modulo-' . preg_replace('/[^a-z0-9-]/', '', (string)$form['slug']) . '.csv"');
    }

    /** @param array<string,string> $params */
    public function destroySubmission(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $this->app->forms()->deleteSubmission($id, (int)$params['sid']);
        $this->audit($request, 'form.submission_delete', 'form', (string)$id, ['submission' => (int)$params['sid']]);
        return $this->redirect('/admin/forms/' . $id . '/submissions');
    }

    /**
     * Preview of the saved form, with its own CSS.
     * @param array<string,string> $params
     */
    public function preview(Request $request, array $params): Response
    {
        $form = $this->app->forms()->find((int)$params['id']);
        if ($form === null) {
            return $this->notFound();
        }
        return $this->previewResponse($form);
    }

    /**
     * Preview of what is in the editor right now, before saving (the editor posts here in a new tab).
     * @param array<string,string> $params
     */
    public function previewDraft(Request $request, array $params): Response
    {
        $id = (int)$request->postString('id', '0');
        [$data, $errors] = $this->validate($request, $id > 0 ? $id : null);
        // The slug does not matter for a preview (a new, unsaved form may not have one yet).
        $errors = array_values(array_filter($errors, fn($e) => !in_array($e, [self::slugInvalid(), self::slugTaken()], true)));
        if ($errors) {
            return Response::html('<!DOCTYPE html><meta charset="utf-8"><title>' . htmlspecialchars(PanelText::t('Anteprima'), ENT_QUOTES, 'UTF-8') . '</title><body style="font-family:system-ui;margin:2rem"><h1>' . htmlspecialchars(PanelText::t('Il modulo ha degli errori'), ENT_QUOTES, 'UTF-8') . '</h1><ul>'
                . implode('', array_map(fn($e) => '<li>' . htmlspecialchars($e, ENT_QUOTES, 'UTF-8') . '</li>', $errors)) . '</ul></body>', 422)
                ->withHeader('Content-Security-Policy', "sandbox; frame-ancestors 'none'");
        }
        if (!FormRepository::isValidSlug((string)$data['slug'])) {
            $data['slug'] = 'anteprima';
        }
        return $this->previewResponse($data);
    }

    /** @param array<string,mixed> $form */
    private function previewResponse(array $form): Response
    {
        $html = '<main class="aktora-preview"><h1>' . htmlspecialchars((string)$form['name'], ENT_QUOTES, 'UTF-8') . '</h1>'
            . Composer::formHtml($this->app, $form, $this->app->settings()->get('turnstile_site_key', '')) . '</main>';
        $frame = 'body{margin:0;font-family:system-ui,sans-serif;color:#111;background:#fff}.aktora-preview{max-width:48rem;margin:3rem auto;padding:0 1.25rem}';
        $page = ['title' => PanelText::t('Anteprima: {name}', ['name' => (string)$form['name']]), 'html' => $html, 'css' => $frame . "\n" . (string)($form['css'] ?? '')];
        // Same sandbox as page previews: scripts and forms run in an opaque origin, away from the admin.
        return Response::html($this->app->renderer()->render($this->app->composer()->withSiteStyle($page), $this->app->settings()->get('site_name', '')))
            ->withHeader('Content-Security-Policy', "sandbox allow-scripts allow-forms; frame-ancestors 'none'")
            ->withHeader('X-Robots-Tag', 'noindex');
    }

    /** Neutralises spreadsheet formula injection. */
    private static function csvSafe(string $v): string
    {
        return preg_match('/^[=+\-@\t\r]/', $v) === 1 ? "'" . $v : $v;
    }

    private static function slugInvalid(): string
    {
        return PanelText::t('Identificativo non valido (minuscole, numeri e trattini).');
    }

    private static function slugTaken(): string
    {
        return PanelText::t('Esiste già un modulo con questo identificativo.');
    }

    /** @return array{0: array<string,mixed>, 1: list<string>} */
    private function validate(Request $request, ?int $exceptId): array
    {
        $errors = [];
        $name = mb_substr(trim($request->postString('name')), 0, 120);
        $slug = mb_strtolower(trim($request->postString('slug')));
        if ($name === '') {
            $errors[] = PanelText::t('Inserisci un nome.');
        }
        if (!FormRepository::isValidSlug($slug)) {
            $errors[] = self::slugInvalid();
        } elseif ($this->app->forms()->slugExists($slug, $exceptId)) {
            $errors[] = self::slugTaken();
        }
        $fieldsJson = $request->postString('fields');
        [$fields, $fieldErrors] = FormFields::parse($fieldsJson);
        $errors = array_merge($errors, $fieldErrors);

        $recipients = [];
        foreach (preg_split('/[\s,;]+/', $request->postString('recipients')) ?: [] as $r) {
            if ($r === '') {
                continue;
            }
            if (filter_var($r, FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = PanelText::t('Destinatario non valido: {address}', ['address' => $r]);
            } else {
                $recipients[] = mb_strtolower($r);
            }
        }
        $successUrl = trim($request->postString('success_url'));
        if ($successUrl !== '' && preg_match('#^(/[^\s]*|https?://[^\s]+)$#', $successUrl) !== 1) {
            $errors[] = PanelText::t('URL di conferma non valido (usa un percorso relativo o un URL https).');
        }
        $honeypot = trim($request->postString('honeypot', 'website'));
        if (preg_match('/^[a-z][a-z0-9_-]{0,59}$/', $honeypot) !== 1) {
            $errors[] = PanelText::t('Nome del campo honeypot non valido.');
        } elseif (in_array($honeypot, array_map(fn($f) => $f['name'], $fields), true)) {
            $errors[] = PanelText::t('Il campo honeypot non può avere lo stesso nome di un campo del modulo.');
        }
        $css = str_replace("\r\n", "\n", $request->postString('css'));
        if (strlen($css) > 200_000) {
            $errors[] = PanelText::t('Il CSS del modulo è troppo lungo.');
        }
        $placement = $request->postString('placement', 'none');
        $position = $request->postString('position', 'bottom');
        if (!in_array($placement, SnippetRepository::PLACEMENTS, true) || !in_array($position, SnippetRepository::POSITIONS, true)) {
            $errors[] = PanelText::t('Inserimento automatico non valido.');
        }
        $store = $request->postString('store') === '1';
        if (!$store && $recipients === []) {
            $errors[] = PanelText::t('Scegli almeno una destinazione: salva i messaggi oppure indica un destinatario email.');
        }
        $data = [
            'name' => $name,
            'slug' => $slug,
            'fields' => $errors ? $fieldsJson : (json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '[]'),
            'recipients' => implode(', ', array_unique($recipients)),
            'subject' => mb_substr(trim($request->postString('subject')), 0, 200),
            'success_message' => mb_substr(trim($request->postString('success_message')), 0, 500),
            'success_url' => mb_substr($successUrl, 0, 500),
            'turnstile' => $request->postString('turnstile') === '1' ? 1 : 0,
            'honeypot' => $honeypot,
            'store' => $store ? 1 : 0,
            'active' => $request->postString('active') === '1' ? 1 : 0,
            'css' => $css,
            'submit_label' => mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $request->postString('submit_label')) ?? ''), 0, 60),
            'placement' => $placement,
            'position' => $position,
            'placement_lang' => preg_match('/^[a-z]{2,3}$/D', $request->postString('placement_lang')) === 1 ? $request->postString('placement_lang') : '',
        ];
        return [$data, $errors];
    }

    /** Labels the form builder gives new fields (S('…') in form-builder.js). */
    private const FIELD_DEFAULTS = ['Nuovo campo', 'Email', 'Telefono', 'Numero', 'Data', 'Messaggio', 'Scegli', 'Accetto la privacy policy', 'Origine', 'Opzione 1', 'Opzione 2', '{label} (copia)'];

    /**
     * @param array<string,mixed>|null $form
     * @return array<string,mixed>
     */
    private function viewExtras(?array $form): array
    {
        $siteKey = $this->app->settings()->get('turnstile_site_key', '');
        $snippet = '';
        $id = (int)($form['id'] ?? 0);
        if ($form !== null && !empty($form['slug'])) {
            $snippet = Composer::formHtml($this->app, $form, $siteKey);
        }
        $request = $this->app->request();
        $posted = $request !== null && $request->method === 'POST';
        // The labels a new field starts with end up in the public form: in the site's main language when the
        // panel knows it (English otherwise), not in the language of whoever is editing.
        $main = $this->app->languages()->main();
        $fieldDefaults = [];
        if ($main !== PanelText::DEFAULT) {
            $script = PanelText::inLanguage('en', static fn(): array => PanelText::scriptTexts());
            foreach (self::FIELD_DEFAULTS as $it) {
                $fieldDefaults[$it] = $script[$it] ?? $it;
            }
        }
        return [
            'fieldDefaults' => $fieldDefaults,
            'snippet' => $snippet,
            'turnstileConfigured' => $siteKey !== '' && $this->app->turnstileSecret() !== '',
            'types' => FormFields::TYPES,
            'baseCss' => FormFields::baseCss((string)($form['slug'] ?? '') ?: 'contatti'),
            'pages' => $this->app->pages()->all(),
            'selectedPages' => $posted
                ? $this->app->pages()->existingIds($request->post['pages'] ?? [])
                : ($id > 0 ? $this->app->forms()->pageIds($id) : []),
        ];
    }

    /** @return array<string,mixed> */
    private function emptyForm(): array
    {
        return ['id' => 0, 'name' => '', 'slug' => '', 'fields' => FormFields::example(), 'recipients' => '', 'subject' => '', 'success_message' => 'Grazie! Il messaggio è stato inviato.', 'success_url' => '', 'turnstile' => 1, 'honeypot' => 'website', 'store' => 1, 'active' => 1,
            'css' => '', 'submit_label' => '', 'placement' => 'none', 'position' => 'bottom', 'placement_lang' => ''];
    }
}
