<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Update\Hub;
use Aktora\Update\UpdateException;

/**
 * Sistema → Siti collegati: the modalità Hub. The page shows the cached list at once; the server is read after the
 * response (session already closed), never while the administrator waits. The actions (new key, edit, "Sospendi",
 * "Disattiva", "Aggiorna ora", one site or all those behind) are signed requests to the update server.
 */
final class HubController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $hub = $this->app->hub();
        if (!$hub->enabled()) {
            return $this->notFound();
        }
        $o = $hub->cached();
        if ($o['stale']) {
            $this->app->defer(static fn() => $hub->overview());
        }
        $now = time();
        $rows = [];
        $counts = ['ok' => 0, 'warn' => 0, 'err' => 0, 'off' => 0];
        foreach ($o['sites'] as $site) {
            $st = $hub->status($site, $o['latest'], $now);
            $counts[$st['level']]++;
            $rows[] = ['site' => $site, 'status' => $st, 'can_update' => self::canUpdate($site, $st)];
        }
        // Problems first, then the sites to update, then the rest; by name within each.
        $order = ['err' => 0, 'warn' => 1, 'ok' => 2, 'off' => 3];
        usort($rows, static fn(array $a, array $b): int => [$order[$a['status']['level']], mb_strtolower((string)$a['site']['name'])]
            <=> [$order[$b['status']['level']], mb_strtolower((string)$b['site']['name'])]);
        return $this->render('admin/hub', [
            'overview' => $o,
            'rows' => $rows,
            'behind' => array_values(array_filter($rows, static fn(array $r): bool => $r['can_update'])),
            'counts' => $counts,
            'server' => $hub->server(),
            'reading' => $o['stale'] || $hub->reading(),
            'now' => $now,
        ]);
    }

    /** @param array<string,string> $params */
    public function refresh(Request $request, array $params): Response
    {
        $hub = $this->app->hub();
        if (!$hub->enabled()) {
            return $this->notFound();
        }
        // The page that follows says the list is being read.
        $this->app->defer(static fn() => $hub->overview(true));
        return $this->redirect('/admin/hub');
    }

    /**
     * A new site: its key is made here and shown once.
     * @param array<string,string> $params
     */
    public function createKey(Request $request, array $params): Response
    {
        $hub = $this->app->hub();
        if (!$hub->enabled()) {
            return $this->notFound();
        }
        $name = trim($request->postString('name'));
        $id = trim($request->postString('id'));
        if ($id === '') {
            $id = self::slug($name);
        }
        $domain = Hub::normalizeDomain($request->postString('domain'));
        if ($name === '' || mb_strlen($name) > 120 || preg_match('/^[a-z0-9][a-z0-9-]{1,40}\z/', $id) !== 1 || $domain === null) {
            $this->flash('error', PanelText::t('Scrivi il nome del sito, un identificativo di lettere minuscole, numeri e trattini (2–41 caratteri) e un dominio valido (es. studiorossi.it), oppure lascia vuoto il dominio.'));
            return $this->redirect('/admin/hub');
        }
        $preview = $request->postString('preview') === '1';
        try {
            $key = $hub->createKey($id, $name, $domain, $preview);
        } catch (UpdateException $e) {
            // No answer: the server may have kept the key all the same, and the key itself is lost.
            $this->flash('error', PanelText::t('{error} Se il sito "{id}" compare comunque nell\'elenco, la sua chiave è andata persa: disattivalo e crea il sito di nuovo con un altro identificativo.', ['error' => $e->getMessage(), 'id' => $id]));
            return $this->redirect('/admin/hub');
        }
        $this->audit($request, 'hub.key_created', 'site', $id, ['domain' => $domain, 'preview' => $preview]);
        return $this->render('admin/hub_key', ['siteId' => $id, 'siteName' => $name, 'key' => $key, 'preview' => $preview, 'server' => $hub->server()]);
    }

    /** @param array<string,string> $params */
    public function editKey(Request $request, array $params): Response
    {
        $domain = Hub::normalizeDomain($request->postString('domain'));
        $name = trim($request->postString('name'));
        if ($name === '' || mb_strlen($name) > 120 || $domain === null) {
            $this->flash('error', PanelText::t('Nome o dominio non validi.'));
            return $this->redirect('/admin/hub');
        }
        $preview = $request->postString('preview') === '1';
        return $this->act($request, $params, 'hub.key_edited', static fn(Hub $hub, string $id) => $hub->editKey($id, $name, $domain, $preview), PanelText::t('Dati del sito salvati.'), ['domain' => $domain, 'preview' => $preview]);
    }

    /** @param array<string,string> $params */
    public function hold(Request $request, array $params): Response
    {
        $hold = $request->postString('hold') === '1';
        return $this->act(
            $request,
            $params,
            $hold ? 'hub.hold' : 'hub.unhold',
            static fn(Hub $hub, string $id) => $hub->setHold($id, $hold),
            $hold ? PanelText::t('Aggiornamenti del sito sospesi: lo saprà al prossimo controllo (entro un\'ora, se ha visite o il cron).') : PanelText::t('Aggiornamenti del sito ripresi.')
        );
    }

    /** @param array<string,string> $params */
    public function active(Request $request, array $params): Response
    {
        $active = $request->postString('active') === '1';
        return $this->act(
            $request,
            $params,
            $active ? 'hub.key_enabled' : 'hub.key_disabled',
            static fn(Hub $hub, string $id) => $hub->setActive($id, $active),
            $active ? PanelText::t('Chiave riattivata.') : PanelText::t('Chiave disattivata: il server non risponde più a questo sito.')
        );
    }

    /** @param array<string,string> $params */
    public function cancel(Request $request, array $params): Response
    {
        return $this->act($request, $params, 'hub.command_cancelled', static fn(Hub $hub, string $id) => $hub->cancelCommand($id), PanelText::t('Richiesta di aggiornamento annullata.'));
    }

    /**
     * "Aggiorna ora" for one site: to the newest version of its channel.
     * @param array<string,string> $params
     */
    public function updateOne(Request $request, array $params): Response
    {
        $hub = $this->app->hub();
        $id = (string)($params['id'] ?? '');
        if (!$hub->enabled()) {
            return $this->notFound();
        }
        try {
            $target = $this->targets([$id]);
        } catch (UpdateException $e) {
            $this->flash('error', $e->getMessage());
            return $this->redirect('/admin/hub');
        }
        if ($target === []) {
            $this->flash('error', PanelText::t('Questo sito non ha una versione nuova da installare, è sospeso o ha già una richiesta in attesa.'));
            return $this->redirect('/admin/hub');
        }
        return $this->send($request, $target);
    }

    /**
     * "Aggiorna tutti quelli da aggiornare", after the confirmation with the list.
     * @param array<string,string> $params
     */
    public function updateAll(Request $request, array $params): Response
    {
        $hub = $this->app->hub();
        if (!$hub->enabled()) {
            return $this->notFound();
        }
        $ids = array_values(array_filter(explode(',', $request->postString('ids')), static fn(string $i): bool => preg_match('/^[a-z0-9][a-z0-9-]{1,40}\z/', $i) === 1));
        try {
            $target = $this->targets($ids);
        } catch (UpdateException $e) {
            $this->flash('error', $e->getMessage());
            return $this->redirect('/admin/hub');
        }
        if ($target === [] || $request->postString('confirm') !== '1') {
            $this->flash('error', $target === [] ? PanelText::t('Nessun sito da aggiornare.') : PanelText::t('Conferma prima l\'elenco dei siti da aggiornare.'));
            return $this->redirect('/admin/hub');
        }
        return $this->send($request, $target);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /**
     * @param array<string,mixed> $site
     * @param array<string,mixed> $st
     */
    private static function canUpdate(array $site, array $st): bool
    {
        return !empty($site['active']) && !$st['held'] && $st['command'] === null && $st['version'] !== '' && $st['newest'] !== ''
            && version_compare((string)$st['version'], (string)$st['newest'], '<');
    }

    /**
     * Version to send to each of $ids (the newest of its channel), only for sites that can take it; grouped by
     * version, as the server takes one version per request.
     * @param list<string> $ids
     * @return array<string, list<string>> version => ids
     * @throws UpdateException when the server cannot be read now
     */
    private function targets(array $ids): array
    {
        // Always decided on a list read now: the cached one may be minutes old (a site updated meanwhile).
        $o = $this->app->hub()->overview(true);
        if ($o['error'] !== '') {
            throw new UpdateException(PanelText::t('Non riesco a rileggere l\'elenco dei siti dal server, quindi non ho chiesto nulla: {error}', ['error' => $o['error']]));
        }
        $now = time();
        $out = [];
        foreach ($o['sites'] as $site) {
            if (!in_array($site['id'], $ids, true)) {
                continue;
            }
            $st = $this->app->hub()->status($site, $o['latest'], $now);
            if (self::canUpdate($site, $st)) {
                $out[(string)$st['newest']][] = (string)$site['id'];
            }
        }
        return $out;
    }

    /** @param array<string, list<string>> $target */
    private function send(Request $request, array $target): Response
    {
        $count = 0;
        try {
            foreach ($target as $version => $ids) {
                $this->app->hub()->updateNow($ids, $version);
                $count += count($ids);
                $this->audit($request, 'hub.update_now', 'site', count($ids) === 1 ? $ids[0] : count($ids) . ' siti', ['version' => $version, 'sites' => $ids]);
            }
        } catch (UpdateException $e) {
            $this->flash('error', $e->getMessage());
            return $this->redirect('/admin/hub');
        }
        $this->flash('success', $count === 1
            ? PanelText::t('Richiesta mandata al sito: si aggiorna al prossimo controllo (entro un\'ora, se ha visite o il cron).')
            : PanelText::t('Richiesta mandata a {n} siti: si aggiorna al prossimo controllo (entro un\'ora, se ha visite o il cron).', ['n' => $count]));
        return $this->redirect('/admin/hub');
    }

    /**
     * One action on one site, then back to the page.
     * @param array<string,string> $params
     * @param \Closure(Hub, string): void $do
     * @param array<string,mixed> $details
     */
    private function act(Request $request, array $params, string $audit, \Closure $do, string $done, array $details = []): Response
    {
        $hub = $this->app->hub();
        $id = (string)($params['id'] ?? '');
        if (!$hub->enabled()) {
            return $this->notFound();
        }
        if (preg_match('/^[a-z0-9][a-z0-9-]{1,40}\z/', $id) !== 1) {
            return $this->notFound();
        }
        try {
            $do($hub, $id);
        } catch (UpdateException $e) {
            $this->flash('error', $e->getMessage());
            return $this->redirect('/admin/hub');
        }
        $this->audit($request, $audit, 'site', $id, $details);
        $this->flash('success', $done);
        return $this->redirect('/admin/hub');
    }

    private static function slug(string $name): string
    {
        $s = strtolower((string)iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name));
        $s = trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-');
        return substr($s, 0, 41);
    }
}
