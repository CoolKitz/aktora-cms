<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Seo\Crawlers;
use Aktora\Seo\LlmsText;

/**
 * "Crawler e AI": which AI bots robots.txt turns away (and optionally refuses), the editor's own robots.txt
 * lines, llms.txt / llms-full.txt, and the log of known crawlers' visits.
 */
final class CrawlersController extends BaseController
{
    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        $s = $this->app->settings();
        return $this->view([
            'blocked' => array_keys($this->app->crawlers()->blocked()),
            'ai_bots_enforce' => $s->get('ai_bots_enforce', '0'),
            'robots_extra' => $s->get('robots_extra', ''),
            'llms_enabled' => $s->get('llms_enabled', '0'),
            'llms_summary' => $s->get('llms_summary', ''),
            'llms_details' => $s->get('llms_details', ''),
            'crawler_log_enabled' => $s->get('crawler_log_enabled', '1'),
        ]);
    }

    /** @param array<string,string> $params */
    public function save(Request $request, array $params): Response
    {
        $chosen = $request->post['block'] ?? [];
        $chosen = is_array($chosen) ? array_values(array_filter($chosen, 'is_string')) : [];
        if ($request->postString('preset') === 'training') {
            $chosen = array_keys(array_filter(Crawlers::blockable(), static fn(array $b): bool => $b[2] === 'training'));
        }
        $blockable = Crawlers::blockable();
        $chosen = array_values(array_intersect(array_keys($blockable), $chosen));
        $v = [
            'blocked' => $chosen,
            'ai_bots_enforce' => $request->postString('ai_bots_enforce') === '1' ? '1' : '0',
            'robots_extra' => $request->postString('robots_extra'),
            'llms_enabled' => $request->postString('llms_enabled') === '1' ? '1' : '0',
            'llms_summary' => LlmsText::line($request->postString('llms_summary')),
            'llms_details' => LlmsText::cleanText($request->postString('llms_details')),
            'crawler_log_enabled' => $request->postString('crawler_log_enabled') === '1' ? '1' : '0',
        ];
        $errors = [];
        $robotsExtra = Crawlers::cleanRobotsExtra($v['robots_extra']);
        if ($robotsExtra === null) {
            $errors[] = PanelText::t('Righe aggiuntive di robots.txt non valide: al massimo {n} caratteri di testo normale.', ['n' => Crawlers::ROBOTS_EXTRA_MAX]);
        } else {
            $v['robots_extra'] = $robotsExtra;
        }
        if (mb_strlen($v['llms_summary']) > LlmsText::SUMMARY_MAX) {
            $errors[] = PanelText::t('Presentazione breve troppo lunga (massimo {n} caratteri).', ['n' => LlmsText::SUMMARY_MAX]);
        }
        if (mb_strlen($v['llms_details']) > LlmsText::DETAILS_MAX) {
            $errors[] = PanelText::t('Descrizione troppo lunga (massimo {n} caratteri).', ['n' => LlmsText::DETAILS_MAX]);
        }
        if ($v['llms_enabled'] === '1') {
            $siteUrl = $this->app->settings()->get('site_url', '');
            if ($siteUrl === '') {
                $errors[] = PanelText::t('llms.txt serve l\'indirizzo pubblico del sito: impostalo in Impostazioni prima di attivarlo.');
            } elseif (!LlmsText::usableSiteUrl($siteUrl)) {
                $errors[] = PanelText::t('llms.txt non può usare l\'indirizzo del sito impostato ({url}): servono solo lettere senza accenti, numeri, punti e trattini. Per un dominio con lettere accentate usa la forma xn--… in Impostazioni.', ['url' => $siteUrl]);
            }
        }
        if ($errors) {
            return $this->view($v, $errors, 422);
        }

        // A bot keeps the time it was first blocked: the log compares its later visits with that moment.
        $before = $this->app->crawlers()->blocked();
        $blocked = [];
        foreach ($chosen as $id) {
            $blocked[$id] = $before[$id] ?? time();
        }
        $s = $this->app->settings();
        $s->set('ai_bots_blocked', (string)json_encode((object)$blocked));
        foreach (['ai_bots_enforce', 'robots_extra', 'llms_enabled', 'llms_summary', 'llms_details', 'crawler_log_enabled'] as $key) {
            $s->set($key, $v[$key]);
        }
        $this->app->pageCache()->clear();
        $this->audit($request, 'settings.crawlers', null, null, [
            'blocked' => implode(',', $chosen), 'enforce' => $v['ai_bots_enforce'], 'llms' => $v['llms_enabled'],
        ]);
        $this->flash('success', PanelText::t('Impostazioni di crawler e AI salvate.'));
        return $this->redirect('/admin/crawlers');
    }

    /** @param array<string,string> $params */
    public function clearLog(Request $request, array $params): Response
    {
        $this->app->crawlers()->clearLog();
        $this->audit($request, 'crawlers.log_cleared');
        $this->flash('success', PanelText::t('Registro dei crawler svuotato.'));
        return $this->redirect('/admin/crawlers');
    }

    /**
     * @param array{blocked: list<string>, ai_bots_enforce: string, robots_extra: string, llms_enabled: string, llms_summary: string, llms_details: string, crawler_log_enabled: string} $values
     * @param list<string> $errors
     */
    private function view(array $values, array $errors = [], int $status = 200): Response
    {
        $base = rtrim($this->app->settings()->get('site_url', ''), '/');
        $crawlers = $this->app->crawlers();
        return $this->render('admin/crawlers', [
            'values' => $values,
            'errors' => $errors,
            'blockedSince' => $crawlers->blocked(),
            'report' => $crawlers->report(30),
            'robotsPreview' => $crawlers->robotsTxt(($base !== '' ? $base : rtrim($this->app->url('/'), '/')) . '/sitemap.xml'),
            'siteUrl' => $base,
        ], $status);
    }
}
