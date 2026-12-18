<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\DomainChange;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

/** Sistema → Cambio di dominio: what moves with the site, then the move itself (administrators, with sudo). */
final class DomainController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $dc = $this->app->domainChange();
        $from = DomainChange::normalize($this->app->settings()->get('site_url', ''));
        $asked = $request->queryString('verso');
        $to = $asked !== '' ? DomainChange::normalize($asked) : ($dc->mismatch($request)['to'] ?? null);
        $error = $asked !== '' && $to === null ? PanelText::t('Indirizzo non valido: scrivilo come https://www.esempio.it') : null;
        if ($to !== null && $from !== null && $to === $from) {
            $error = PanelText::t('È già l\'indirizzo del sito.');
            $to = null;
        }
        if ($to !== null && $from !== null && self::downgrade($from, $to)) {
            $error = PanelText::t('Il sito è in https: anche il nuovo indirizzo deve esserlo (senza, cookie e passkey restano senza protezione).');
            $to = null;
        }
        $here = DomainChange::requestBase($request);
        return $this->render('admin/domain', [
            'from' => $from,
            'to' => $to,
            'asked' => $asked,
            'error' => $error,
            'preview' => $from !== null && $to !== null ? $dc->preview($from, $to) : null,
            'result' => null,
            'here' => $here,
            // A move to a domain other than the one in use: possible (preparing the new hosting), but worth a look.
            'elsewhere' => $to !== null && $here !== null && \Aktora\Security\PanelAddress::hostOf($to) !== \Aktora\Security\PanelAddress::hostOf($here),
        ]);
    }

    private static function downgrade(string $from, string $to): bool
    {
        return str_starts_with($from, 'https://') && !str_starts_with($to, 'https://');
    }

    /** @param array<string,string> $params */
    public function apply(Request $request, array $params): Response
    {
        $from = DomainChange::normalize($this->app->settings()->get('site_url', ''));
        $to = DomainChange::normalize($request->postString('to'));
        // The page was prepared for this exact move: a site address changed in the meantime stops it.
        if ($from === null || $to === null || $to === $from || $request->postString('from') !== $from || self::downgrade($from, $to)) {
            $this->flash('error', PanelText::t('Cambio di dominio non applicato: l\'indirizzo del sito è cambiato o quello nuovo non è valido. Ricontrolla e riprova.'));
            return $this->redirect('/admin/domain');
        }
        $result = $this->app->domainChange()->apply($from, $to, (int)$this->currentUserId());
        $this->flash('success', PanelText::t('Indirizzo del sito cambiato in {url}.', ['url' => $to]));
        return $this->render('admin/domain', ['from' => $from, 'to' => $to, 'asked' => '', 'error' => null, 'preview' => null, 'result' => $result, 'here' => DomainChange::requestBase($request), 'elsewhere' => false]);
    }
}
