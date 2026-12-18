<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Seo\Seo;

/**
 * Site-wide sharing defaults and the structured data that describes who runs the site (shown on the home page).
 */
final class SeoController extends BaseController
{
    private const KEYS = [
        'seo_default_image', 'site_icon', 'seo_twitter', 'org_type', 'org_business_type', 'org_name', 'org_logo', 'org_same_as',
        'org_email', 'org_phone', 'org_street', 'org_postal', 'org_city', 'org_region', 'org_country', 'org_hours', 'org_area',
        'indexnow_enabled',
    ];

    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->view($this->values());
    }

    /**
     * Read-only diagnostic over the published pages' own title/description/HTML: a heuristic, not a rule the
     * site is forced to follow.
     * @param array<string,string> $params
     */
    public function check(Request $request, array $params): Response
    {
        $results = \Aktora\Seo\PageCheck::run($this->app->pages()->publishedForSeoCheck());
        return $this->render('admin/seo_check', [
            'results' => $results,
            'withIssues' => count(array_filter($results, static fn(array $r): bool => !$r['excluded'] && $r['issues'] !== [])),
            'excluded' => count(array_filter($results, static fn(array $r): bool => $r['excluded'])),
        ]);
    }

    /**
     * A new IndexNow key, e.g. if the current one leaked: harmless (it only proves the site owns the
     * notifications), but replacing it must not require editing the database by hand.
     * @param array<string,string> $params
     */
    public function rotateIndexNowKey(Request $request, array $params): Response
    {
        $this->app->indexNow()->rotate();
        $this->audit($request, 'settings.indexnow_key_rotated');
        $this->flash('success', PanelText::t('Nuova chiave IndexNow generata: il vecchio file di verifica non risponde più.'));
        return $this->redirect('/admin/seo');
    }

    /** @param array<string,string> $params */
    public function save(Request $request, array $params): Response
    {
        $text = static fn(string $key, int $max): string => mb_substr(trim(str_replace(["\r", "\n"], ' ', $request->postString($key))), 0, $max);
        $v = [
            'seo_default_image' => (string)max(0, (int)$request->postString('seo_default_image', '0')),
            'site_icon' => (string)max(0, (int)$request->postString('site_icon', '0')),
            'seo_twitter' => trim($request->postString('seo_twitter')),
            'org_type' => $request->postString('org_type'),
            'org_business_type' => $request->postString('org_business_type', 'LocalBusiness'),
            'org_name' => $text('org_name', 150),
            'org_logo' => (string)max(0, (int)$request->postString('org_logo', '0')),
            'org_same_as' => implode("\n", Seo::lines($request->postString('org_same_as'))),
            'org_email' => mb_strtolower($text('org_email', 191)),
            'org_phone' => $text('org_phone', 40),
            'org_street' => $text('org_street', 150),
            'org_postal' => $text('org_postal', 20),
            'org_city' => $text('org_city', 100),
            'org_region' => $text('org_region', 100),
            'org_country' => strtoupper($text('org_country', 10)),
            'org_hours' => '',
            'org_area' => implode(', ', Seo::lines($request->postString('org_area'), true)),
            'indexnow_enabled' => $request->postString('indexnow_enabled') === '1' ? '1' : '0',
        ];
        $errors = [];
        if ($v['seo_twitter'] !== '') {
            $handle = '@' . ltrim($v['seo_twitter'], '@');
            if (preg_match('/^@[A-Za-z0-9_]{1,15}$/', $handle) !== 1) {
                $errors[] = PanelText::t('Account X non valido (es. @nomeaccount).');
            }
            $v['seo_twitter'] = $handle;
        }
        $invalid = [
            'seo_default_image' => static fn(): string => PanelText::t('Immagine predefinita non valida: scegli un\'immagine pubblica JPG, PNG, WebP o GIF.'),
            'org_logo' => static fn(): string => PanelText::t('Logo non valido: scegli un\'immagine pubblica JPG, PNG, WebP o GIF.'),
            'site_icon' => static fn(): string => PanelText::t('Icona del sito non valida: scegli un\'immagine pubblica JPG, PNG, WebP o GIF.'),
        ];
        foreach ($invalid as $key => $message) {
            if ($v[$key] !== '0' && !Seo::isShareableImage($this->app, (int)$v[$key])) {
                $errors[] = $message();
            }
            if ($v[$key] === '0') {
                $v[$key] = '';
            }
        }
        if (!array_key_exists($v['org_type'], Seo::ORG_TYPES)) {
            $errors[] = PanelText::t('Tipo non valido.');
        }
        if (!array_key_exists($v['org_business_type'], Seo::BUSINESS_TYPES)) {
            $errors[] = PanelText::t('Tipo di attività non valido.');
        }
        foreach (Seo::lines($v['org_same_as']) as $link) {
            if (strlen($link) > 300 || preg_match('#^https://[^\s<>"\']+$#', $link) !== 1 || filter_var($link, FILTER_VALIDATE_URL) === false) {
                $errors[] = PanelText::t('Profilo social non valido: "{link}" (serve un indirizzo https://).', ['link' => mb_substr($link, 0, 60)]);
                break;
            }
        }
        if ($v['org_email'] !== '' && filter_var($v['org_email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = PanelText::t('Email non valida.');
        }
        if ($v['org_phone'] !== '' && preg_match('#^\+?[0-9 ()./\-]{5,30}$#', $v['org_phone']) !== 1) {
            $errors[] = PanelText::t('Telefono non valido (es. +39 011 1234567).');
        }
        if ($v['org_country'] !== '' && preg_match('/^[A-Z]{2}$/', $v['org_country']) !== 1) {
            $errors[] = PanelText::t('Paese non valido: usa il codice di due lettere (IT, CH…).');
        }
        [$hours, $hourErrors] = self::readHours($request->post['hours'] ?? null);
        $errors = array_merge($errors, $hourErrors);
        $v['org_hours'] = $hours === [] ? '' : (string)json_encode($hours);
        if (mb_strlen($v['org_area']) > 1000) {
            $errors[] = PanelText::t('Area servita troppo lunga.');
        }
        if ($v['indexnow_enabled'] === '1' && $this->app->settings()->get('site_url', '') === '') {
            $errors[] = PanelText::t('IndexNow serve l\'indirizzo pubblico del sito: impostalo in Impostazioni prima di attivarlo.');
        }

        if ($errors) {
            return $this->view($v, $errors, 422);
        }
        $s = $this->app->settings();
        foreach ($v as $key => $value) {
            $s->set($key, $value);
        }
        if ($v['indexnow_enabled'] === '1') {
            // Generated now (a write, fine in a POST) so the key file is already live if the user checks it
            // right after enabling, instead of waiting for the first publish to create it.
            $this->app->indexNow()->key();
        }
        $this->app->pageCache()->clear();
        $this->audit($request, 'settings.seo', null, null, ['org_type' => $v['org_type']]);
        $this->flash('success', PanelText::t('Impostazioni SEO e condivisione salvate.'));
        return $this->redirect('/admin/seo');
    }

    /**
     * Opening hours from the form: hours[Monday][0][open] … up to two intervals a day; empty = closed.
     * @return array{0: array<string, list<array{0:string, 1:string}>>, 1: list<string>}
     */
    private static function readHours(mixed $raw): array
    {
        $out = [];
        $errors = [];
        if (!is_array($raw)) {
            return [$out, $errors];
        }
        foreach (Seo::dayLabels() as $day => $label) {
            $intervals = $raw[$day] ?? null;
            if (!is_array($intervals)) {
                continue;
            }
            for ($i = 0; $i < 2; $i++) {
                $slot = $intervals[$i] ?? null;
                $open = is_array($slot) && is_string($slot['open'] ?? null) ? trim($slot['open']) : '';
                $close = is_array($slot) && is_string($slot['close'] ?? null) ? trim($slot['close']) : '';
                if ($open === '' && $close === '') {
                    continue;
                }
                if (!Seo::isTime($open) || !Seo::isTime($close) || $open >= $close) {
                    $errors[] = PanelText::t('Orario non valido per {day}: indica apertura e chiusura (es. 09:00 – 13:00).', ['day' => $label]);
                    continue;
                }
                $out[$day][] = [$open, $close];
            }
        }
        return [$out, array_values(array_unique($errors))];
    }

    /** @return array<string,string> */
    private function values(): array
    {
        $s = $this->app->settings();
        $v = [];
        foreach (self::KEYS as $key) {
            $v[$key] = $s->get($key, '');
        }
        if ($v['org_business_type'] === '') {
            $v['org_business_type'] = 'LocalBusiness';
        }
        return $v;
    }

    /**
     * @param array<string,string> $values
     * @param list<string> $errors
     */
    private function view(array $values, array $errors = [], int $status = 200): Response
    {
        $base = rtrim($this->app->settings()->get('site_url', ''), '/');
        $preview = $errors === [] ? $this->app->seo()->siteJsonLd($base !== '' ? $base : rtrim($this->app->url('/'), '/')) : null;
        $indexNow = $this->app->indexNow();
        // Only read the key when it is known to already exist (enabled => save() generated it): a GET must
        // never create or write one on its own.
        $indexNowKeyUrl = $values['indexnow_enabled'] === '1' && $base !== '' ? $base . '/' . $indexNow->key() . '.txt' : '';
        return $this->render('admin/seo', [
            'values' => $values,
            'errors' => $errors,
            'images' => $this->app->seo()->shareableImages(),
            'imageGroups' => $this->app->seo()->byFolder($this->app->seo()->shareableImages()),
            'hours' => Seo::parseHours($values['org_hours']),
            'jsonPreview' => $preview !== null ? (string)json_encode(json_decode($preview, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
            'siteUrl' => $base,
            'indexNowKeyUrl' => $indexNowKeyUrl,
        ], $status);
    }
}
