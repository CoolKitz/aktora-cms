<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Mcp\Guide;

/** "Istruzioni per l'AI": the guide for assistants (view, copy, download) and the site's own rules. */
final class AiGuideController extends BaseController
{
    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->render('admin/ai_guide', [
            'guide' => (new Guide($this->app))->markdown(),
            'rules' => $this->app->settings()->get(Guide::RULES_SETTING, ''),
            'rulesMax' => Guide::RULES_MAX,
            'topics' => Guide::TOPICS,
            'canEditRules' => $this->app->auth()->can('manage_settings'),
        ]);
    }

    /** @param array<string,string> $params */
    public function download(Request $request, array $params): Response
    {
        $topic = $request->query['compito'] ?? null;
        $markdown = (new Guide($this->app))->markdown(is_string($topic) ? $topic : null);
        $name = 'aktora-istruzioni-ai' . (is_string($topic) && isset(Guide::TOPICS[$topic]) ? '-' . $topic : '') . '.md';
        // A Markdown file to save (attachment, nosniff): never rendered as a page.
        return Response::attachment(self::markdownFile($markdown), 'text/markdown; charset=utf-8', $name)->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * The guide is sent as text/markdown, as a download, with nosniff: no browser renders it as a page, so the site
     * texts in it (site name, fragment and form names, the administrator's rules) need no HTML escaping.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function markdownFile(string $markdown): string
    {
        return $markdown;
    }

    /** @param array<string,string> $params */
    public function saveRules(Request $request, array $params): Response
    {
        $rules = str_replace("\r\n", "\n", trim($request->postString('rules')));
        if (mb_strlen($rules) > Guide::RULES_MAX) {
            $this->flash('error', PanelText::t('Le regole superano {n} caratteri.', ['n' => PanelText::number(Guide::RULES_MAX)]));
            return $this->redirect('/admin/ai-guide');
        }
        $this->app->settings()->set(Guide::RULES_SETTING, $rules);
        $this->audit($request, 'ai_guide.rules', 'settings', Guide::RULES_SETTING, ['chars' => mb_strlen($rules)]);
        $this->flash('success', PanelText::t('Regole del sito salvate: da ora sono nella guida per l\'AI.'));
        return $this->redirect('/admin/ai-guide');
    }
}
