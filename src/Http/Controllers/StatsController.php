<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Tools\Stats;

/** "Statistiche senza cookie": what the counting script sends, and the page that shows the numbers. */
final class StatsController extends BaseController
{
    private const BODY_MAX = 2048;
    public const PERIODS = [7 => 'Ultimi 7 giorni', 30 => 'Ultimi 30 giorni', 90 => 'Ultimi 90 giorni', 365 => 'Ultimo anno'];

    /**
     * Always an empty 204, whatever was sent: the script never needs an answer and nothing is given away.
     * @param array<string,string> $params
     */
    public function record(Request $request, array $params): Response
    {
        if ($this->app->tools()->enabled('stats')) {
            $body = $request->rawBody(self::BODY_MAX);
            $in = $body !== null ? json_decode($body, true, 4) : null;
            if (is_array($in)) {
                try {
                    $this->app->stats()->record($request, $in);
                } catch (\Throwable $e) {
                    $this->app->logger()->warning('Statistics not recorded: ' . $e->getMessage());
                }
            }
        }
        return (new Response('', 204))->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $tools = $this->app->tools();
        $days = (int)$request->queryString('giorni', '30');
        $days = array_key_exists($days, self::PERIODS) ? $days : 30;
        $page = max(1, min(1000, (int)$request->queryString('pagina', '1')));
        $stats = $this->app->stats();
        return $this->render('admin/stats', [
            'enabled' => $tools->enabled('stats'),
            'searchOn' => $tools->enabled('search'),
            'days' => $days,
            'report' => $stats->report($days),
            'visits' => $stats->visits($page),
            'visitPage' => $page,
            'retention' => Stats::RETENTION[$stats->retentionMonths()],
        ]);
    }

    /**
     * The period on screen as a file: CSV for spreadsheets, PDF report with charts.
     * @param array<string,string> $params
     */
    public function export(Request $request, array $params): Response
    {
        $days = (int)$request->queryString('giorni', '30');
        $days = array_key_exists($days, self::PERIODS) ? $days : 30;
        $stats = $this->app->stats();
        $report = $stats->report($days);
        $export = $this->app->statsExport();
        $name = PanelText::t('statistiche-{from}-{to}', ['from' => $report['from'], 'to' => $report['to']]);
        $this->audit($request, 'stats.exported', 'tool', 'stats', ['format' => $params['format'], 'days' => $days]);
        if ($params['format'] === 'csv') {
            return (new Response($export->csv($report)))
                ->withHeader('Content-Type', 'text/csv; charset=utf-8')
                ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '.csv"');
        }
        $previous = $stats->visitsBetween($stats->daysAgo(2 * $days - 1), $stats->daysAgo($days));
        return (new Response($export->pdf($report, $previous > 0 ? $previous : null)))
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '.pdf"');
    }

    /** @param array<string,string> $params */
    public function clear(Request $request, array $params): Response
    {
        $this->app->stats()->clear();
        $this->audit($request, 'stats.cleared', 'tool', 'stats');
        $this->flash('success', PanelText::t('Statistiche azzerate.'));
        return $this->redirect('/admin/stats');
    }
}
