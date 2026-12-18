<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

/** GDPR tooling: retention settings and data-subject requests (access / erasure) on form submissions. */
final class PrivacyController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $q = trim($request->queryString('q'));
        $results = mb_strlen($q) >= 3 ? $this->app->forms()->search($q) : [];
        if ($q !== '') {
            $this->audit($request, 'privacy.search', null, null, ['matches' => count($results)]);
        }
        return $this->render('admin/privacy', [
            'q' => $q,
            'results' => $results,
            'values' => $this->values(),
        ]);
    }

    /** @param array<string,string> $params */
    public function export(Request $request, array $params): Response
    {
        $q = trim($request->queryString('q'));
        if (mb_strlen($q) < 3) {
            return $this->redirect('/admin/privacy');
        }
        $rows = array_map(fn($r) => [
            'modulo' => $r['form_name'],
            'data' => $r['created_at'],
            'ip' => $r['ip'],
            'campi' => $r['fields'],
        ], $this->app->forms()->search($q, 5000));
        $this->audit($request, 'privacy.export', null, null, ['matches' => count($rows)]);
        $payload = [
            'sito' => $this->app->settings()->get('site_name', ''),
            'generato_il' => gmdate('c'),
            'criterio' => $q,
            'dati' => $rows,
        ];
        return Response::attachment(
            self::downloadBody((string)json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)),
            'application/json; charset=utf-8',
            'dati-personali-' . gmdate('Ymd') . '.json'
        );
    }

    /** @param array<string,string> $params */
    public function erase(Request $request, array $params): Response
    {
        $q = trim($request->postString('q'));
        if (mb_strlen($q) < 3 || !PanelText::typed($request->postString('confirm'), 'ELIMINA')) {
            $this->flash('error', PanelText::t('Per confermare scrivi {word} nel campo di conferma.', ['word' => PanelText::t('ELIMINA')]));
            return $this->redirect('/admin/privacy?q=' . rawurlencode($q));
        }
        $ids = array_map(fn($r) => (int)$r['id'], $this->app->forms()->search($q, 5000));
        $deleted = $this->app->forms()->deleteSubmissions($ids);
        $this->audit($request, 'privacy.erase', null, null, ['deleted' => $deleted]);
        $this->flash('success', PanelText::t('Eliminati {n} messaggi. Ricorda di cancellare anche eventuali copie nelle caselle email dei destinatari e nei backup scaricati.', ['n' => $deleted]));
        return $this->redirect('/admin/privacy');
    }

    /** @param array<string,string> $params */
    public function save(Request $request, array $params): Response
    {
        $formDays = max(0, min(3650, (int)$request->postString('form_retention_days', '0')));
        $auditDays = max(0, min(3650, (int)$request->postString('audit_retention_days', '365')));
        $s = $this->app->settings();
        $s->set('form_retention_days', (string)$formDays);
        $s->set('audit_retention_days', (string)$auditDays);
        $s->set('anonymize_ip', $request->postString('anonymize_ip') === '1' ? '1' : '0');
        $this->audit($request, 'privacy.settings', null, null, ['form_days' => $formDays, 'audit_days' => $auditDays]);
        $this->flash('success', PanelText::t('Impostazioni privacy salvate. La pulizia dei dati scaduti avviene una volta al giorno.'));
        return $this->redirect('/admin/privacy');
    }

    /**
     * The export is served as a JSON attachment (saved, never rendered), with <, > and & hex-escaped.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function downloadBody(string $json): string
    {
        return $json;
    }

    /** @return array<string,string> */
    private function values(): array
    {
        $s = $this->app->settings();
        return [
            'form_retention_days' => $s->get('form_retention_days', '0'),
            'audit_retention_days' => $s->get('audit_retention_days', '365'),
            'anonymize_ip' => $s->get('anonymize_ip', '1'),
        ];
    }
}
