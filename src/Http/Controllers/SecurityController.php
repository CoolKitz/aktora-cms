<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Security\PublicCsp;

/** "Sicurezza del sito": the Content-Security-Policy of the public pages and what the browsers report about it. */
final class SecurityController extends BaseController
{
    private const REPORT_MAX = 16_384;

    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $csp = $this->app->publicCsp();
        return $this->view($csp->mode(), $csp->extra());
    }

    /** @param array<string,string> $params */
    public function save(Request $request, array $params): Response
    {
        $mode = $request->postString('mode');
        $errors = [];
        if (!isset(PublicCsp::MODES[$mode])) {
            $errors[] = PanelText::t('Scegli come applicare la protezione.');
            $mode = 'off';
        }
        $extra = ['script' => [], 'connect' => [], 'frame' => [], 'form' => []];
        foreach (array_keys(PublicCsp::KINDS) as $kind) {
            [$list, $bad] = PublicCsp::parseList($request->postString('extra_' . $kind));
            foreach ($bad as $b) {
                $errors[] = PanelText::t('"{site}" non è un indirizzo valido: scrivi un sito https, per esempio https://cdn.esempio.it (anche https://*.esempio.it, ma non su domini condivisi come *.github.io o *.co.uk).', ['site' => $b]);
            }
            if (count($list) > PublicCsp::EXTRA_MAX) {
                $errors[] = PanelText::t('Al massimo {n} siti per elenco.', ['n' => PublicCsp::EXTRA_MAX]);
            }
            $extra[$kind] = $list;
        }
        if ($errors !== []) {
            return $this->view($mode, $extra, $errors, 422);
        }
        $csp = $this->app->publicCsp();
        $was = $csp->mode();
        $this->app->settings()->set('csp_mode', $mode);
        $csp->saveExtra($extra);
        $this->audit($request, 'security.csp_saved', 'settings', 'csp', ['mode' => $mode] + array_map('count', $extra));
        $this->flash('success', match (true) {
            $mode === 'enforce' && $was !== 'enforce' => PanelText::t('Protezione attiva: da ora i browser bloccano quello che non è nell\'elenco.'),
            $mode === 'report' && $was !== 'report' => PanelText::t('Solo segnalazione: niente viene bloccato, ma qui sotto vedrai cosa lo sarebbe.'),
            $mode === 'off' && $was !== 'off' => PanelText::t('Protezione spenta.'),
            default => PanelText::t('Impostazioni salvate.'),
        });
        $open = array_values(array_filter(array_merge($extra['script'], $extra['connect']), [PublicCsp::class, 'isOpenHost']));
        if ($open !== []) {
            $this->flash('warn', PanelText::t('Attenzione: su {sites} chiunque può pubblicare file. Ammettendolo per gli script, ammetti il codice di tutti: tienilo solo se ti serve davvero.', ['sites' => implode(', ', array_unique($open))]));
        }
        return $this->redirect('/admin/security');
    }

    /**
     * "Ammetti": one site from the reports or the suggestions goes into one list. A site where anyone can publish
     * code needs the box ticked: reports can be forged by anyone, and one click must not let everybody's code in.
     * @param array<string,string> $params
     */
    public function allow(Request $request, array $params): Response
    {
        $kind = $request->postString('kind');
        $kind = isset(PublicCsp::KINDS[$kind]) ? $kind : 'script';
        $origin = PublicCsp::origin($request->postString('origin'));
        $csp = $this->app->publicCsp();
        $extra = $csp->extra();
        if ($origin === null) {
            $this->flash('error', PanelText::t('Indirizzo non valido: si possono ammettere solo siti https.'));
        } elseif (in_array($origin, $extra[$kind], true)) {
            $this->flash('success', PanelText::t('{site} era già ammesso.', ['site' => $origin]));
        } elseif (in_array($kind, ['script', 'connect'], true) && PublicCsp::isOpenHost($origin) && $request->postString('confirm_open') !== '1') {
            $this->flash('error', PanelText::t('Su {site} chiunque può pubblicare file: per ammetterlo spunta la conferma accanto al pulsante. Se non sai da dove arriva, non ammetterlo.', ['site' => $origin]));
        } elseif (count($extra[$kind]) >= PublicCsp::EXTRA_MAX) {
            $this->flash('error', PanelText::t('Elenco pieno: al massimo {n} siti.', ['n' => PublicCsp::EXTRA_MAX]));
        } else {
            $extra[$kind][] = $origin;
            $csp->saveExtra($extra);
            $this->audit($request, 'security.csp_allowed', 'settings', 'csp', ['origin' => $origin, 'kind' => $kind]);
            $this->flash('success', PanelText::t('{site} ammesso per {kind}.', ['site' => $origin, 'kind' => PublicCsp::kindLabel($kind)]));
        }
        return $this->redirect('/admin/security');
    }

    /** @param array<string,string> $params */
    public function clear(Request $request, array $params): Response
    {
        $this->app->publicCsp()->clearReports();
        $this->audit($request, 'security.csp_reports_cleared', 'settings', 'csp');
        $this->flash('success', PanelText::t('Segnalazioni cancellate.'));
        return $this->redirect('/admin/security');
    }

    /**
     * What the visitors' browsers send when something is (or would be) blocked. Always 204: nothing to learn here.
     * @param array<string,string> $params
     */
    public function report(Request $request, array $params): Response
    {
        $csp = $this->app->publicCsp();
        if ($csp->mode() !== 'off') {
            $body = $request->rawBody(self::REPORT_MAX);
            if ($body !== null && $body !== '') {
                try {
                    $csp->record($request, $body);
                } catch (\Throwable $e) {
                    $this->app->logger()->warning('CSP report not recorded: ' . $e->getMessage());
                }
            }
        }
        return (new Response('', 204))->withHeader('Cache-Control', 'no-store');
    }

    /**
     * @param array{script: list<string>, connect: list<string>, frame: list<string>, form: list<string>} $extra
     * @param list<string> $errors
     */
    private function view(string $mode, array $extra, array $errors = [], int $status = 200): Response
    {
        $csp = $this->app->publicCsp();
        $sources = $csp->sources(true);
        $base = PublicCsp::join($sources);
        $sources['script-src'][] = "'sha256-…'";
        $lines = [];
        foreach ($sources as $directive => $list) {
            $lines[] = trim($directive . ' ' . implode(' ', $list)) . ';';
        }
        return $this->render('admin/security', [
            'mode' => $mode,
            'extra' => $extra,
            'errors' => $errors,
            'manual' => $csp->manual(),
            'policyLines' => $lines,
            'baseLength' => strlen($base),
            'reports' => $csp->reports(),
            'suggestions' => $csp->suggestions(),
            'handlers' => $csp->inlineHandlers(),
            'gtm' => $this->app->tracking()->current()['services']['gtm']['id'] !== '',
        ], $status);
    }
}
