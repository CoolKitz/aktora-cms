<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;

/**
 * The address a web cron calls (hosting such as Ionos can only call an address, once a day): answers at once, then
 * does the daily housekeeping, the link check and the automatic updates. Without the secret in the address it
 * answers like an address that does not exist; with it, at most three calls a minute.
 */
final class CronController extends BaseController
{
    /** @param array<string,string> $params */
    public function run(Request $request, array $params): Response
    {
        $limiter = $this->app->limiter();
        // The key first: wrong keys never touch the counter of the real cron (nobody can block it, and a 429 would
        // tell that the address exists). Someone trying keys gets 404s, and after 30 a minute 404s with no check.
        if ($limiter->used('web-cron-guess', $request->ip, 60) >= 30) {
            return $this->notFound();
        }
        if (!$this->app->autoUpdater()->cronKeyMatches((string)($params['key'] ?? ''))) {
            $limiter->consume('web-cron-guess', $request->ip, 1, 60);
            return $this->notFound();
        }
        if ($limiter->used('web-cron', 'site', 60) >= 3) {
            return Response::text("troppo presto\n", 429)->withHeader('Retry-After', '60');
        }
        $limiter->consume('web-cron', 'site', 1, 60);
        $this->app->settings()->set('update_cron_last', (string)time());
        $this->app->defer(function (): void {
            @set_time_limit(600);
            foreach (['maintenance' => fn() => $this->app->maintenance()->runIfDue(), 'links' => fn() => $this->app->linkChecker()->tickIfDue()] as $what => $job) {
                try {
                    $job();
                } catch (\Throwable $e) {
                    $this->app->logger()->error('Web cron, ' . $what . ': ' . $e->getMessage());
                }
            }
            $this->app->autoUpdater()->work();
        });
        return Response::text("ok\n")->withHeader('Cache-Control', 'no-store')->withHeader('X-Robots-Tag', 'noindex');
    }
}
