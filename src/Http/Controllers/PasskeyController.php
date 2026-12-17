<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Auth\Passkeys;
use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Notify\Email;

/**
 * Passkeys from the panel: adding one (Profile, or the page that asks for it when the role requires it), signing in
 * with one, confirming the password with one, removing them. The ceremonies answer JSON to admin.js.
 */
final class PasskeyController extends BaseController
{
    /** Ceremonies a browser may start in a quarter of an hour from one address (sign-in and confirmation). */
    private const PER_IP = 60;

    /**
     * The page that asks for a passkey (required for the role, or chosen from the Profile).
     * @param array<string,string> $params
     */
    public function setup(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user() ?? [];
        return $this->render('admin/passkey_setup', [
            'required' => $this->app->auth()->requiresPasskey((string)($user['role'] ?? '')) && $this->app->passkeys()->count((int)($user['id'] ?? 0)) === 0,
            'unavailable' => $this->app->passkeys()->unavailable($request),
            'passkeysPinned' => $this->app->passkeys()->pinned(),
        ]);
    }

    /**
     * The site's public address alone, for an administrator who must add a passkey but cannot here because the
     * address is wrong: the only setting reachable before the passkey, and only towards an https address (which
     * keeps the requirement on).
     * @param array<string,string> $params
     */
    public function siteUrl(Request $request, array $params): Response
    {
        return $this->render('admin/passkey_site_url', ['siteUrl' => $this->app->settings()->get('site_url', ''), 'here' => self::here($request)]);
    }

    /**
     * Only one value is taken: https:// + the address the panel is open at now (the recovery this page exists for).
     * Any other address — another site's, a wrong port — goes through Impostazioni, after the passkey.
     * @param array<string,string> $params
     */
    public function saveSiteUrl(Request $request, array $params): Response
    {
        $here = self::here($request);
        if ($here === null) {
            return $this->render('admin/passkey_site_url', ['siteUrl' => $this->app->settings()->get('site_url', ''), 'here' => null], 422);
        }
        $old = $this->app->settings()->get('site_url', '');
        $this->app->settings()->set('site_url', $here);
        $this->app->pageCache()->clear();
        $this->audit($request, 'settings.site_url', null, null, ['from' => $old, 'to' => $here]);
        // The other administrators hear about it: links in emails (password resets, invitations) use this address.
        $user = $this->app->auth()->user() ?? [];
        $site = $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME);
        $to = array_values(array_filter(array_map('strval', array_column($this->app->db()->fetchAll("SELECT email FROM {users} WHERE role = 'admin' AND status = 'active' AND id <> ?", [(int)($user['id'] ?? 0)]), 'email'))));
        if ($to !== []) {
            $who = (string)($user['username'] ?? '');
            $this->app->defer(function () use ($to, $site, $old, $here, $who): void {
                $this->app->mailer()->withTimeout(10)->send($to, "[$site] Indirizzo del sito cambiato", Email::notice('Sicurezza', 'Indirizzo del sito cambiato', 'warn', 'Controlla che sia previsto', "$who ha cambiato l'indirizzo pubblico del sito da \"$old\" a \"$here\", dalla pagina che serve ad aggiungere la passkey.\nSe non te l'aspettavi, controlla Impostazioni e il registro attività."));
            });
        }
        $this->flash('success', 'Indirizzo del sito aggiornato.');
        return $this->redirect('/admin/passkey/setup');
    }

    /** https:// + the host (and port) the panel is open at, when it is a plausible address; else null. */
    private static function here(Request $request): ?string
    {
        $host = rtrim(strtolower($request->header('host') ?? ''), '.');
        if (preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*(:(\d{1,5}))?\z/', $host, $m) !== 1) {
            return null;
        }
        $port = isset($m[6]) ? (int)$m[6] : 443;
        if ($port < 1 || $port > 65535) {
            return null;
        }
        return 'https://' . preg_replace('/:443\z/', '', $host);
    }

    /** @param array<string,string> $params */
    public function createOptions(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null) {
            return Response::json(['error' => 'Sessione scaduta.'], 401);
        }
        if (($why = $this->app->passkeys()->unavailable($request)) !== null) {
            return Response::json(['error' => $why], 400);
        }
        return Response::json(['options' => $this->app->passkeys()->creationOptions($user, $request)]);
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null) {
            return Response::json(['error' => 'Sessione scaduta.'], 401);
        }
        $error = $this->app->passkeys()->create($user, $request, $request->postString('clientDataJSON'), $request->postString('attestationObject'), $request->postString('name'));
        if ($error !== null) {
            return Response::json(['error' => $error], 422);
        }
        $this->flash('success', 'Passkey aggiunta: d\'ora in poi puoi accedere con quella.');
        return Response::json(['ok' => true, 'redirect' => $this->app->url('/admin/profile#passkey')]);
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user() ?? [];
        $passkeys = $this->app->passkeys();
        // Only the last passkey that works here is kept: one made for another address (before the site moved) can go.
        if ($this->app->auth()->requiresPasskey((string)$user['role']) && $passkeys->worksHere((int)$user['id'], (int)$params['id']) && $passkeys->count((int)$user['id']) <= 1) {
            $this->flash('error', 'Il tuo ruolo richiede una passkey: aggiungine un\'altra prima di rimuovere questa.');
        } elseif ($passkeys->remove($user, (int)$params['id'], $request)) {
            $this->flash('success', 'Passkey rimossa.');
        }
        return $this->redirect('/admin/profile#passkey');
    }

    /**
     * An administrator removes all passkeys of a user (a lost device). The user signs in with the password and
     * the code, and adds a new one (asked at once when the role requires it).
     * @param array<string,string> $params
     */
    public function destroyForUser(Request $request, array $params): Response
    {
        $target = $this->app->users()->find((int)$params['id']);
        if ($target === null) {
            return $this->notFound();
        }
        if ((int)$target['id'] === $this->currentUserId() && $this->app->auth()->requiresPasskey((string)$target['role'])) {
            $this->flash('error', 'Le tue passkey si gestiscono dal Profilo: il tuo ruolo ne richiede almeno una.');
            return $this->redirect('/admin/users/' . (int)$target['id'] . '/edit');
        }
        $n = $this->app->passkeys()->removeAll($target, $request, $this->currentUserId() ?? 0);
        $this->flash('success', $n > 0 ? ($n === 1 ? '1 passkey rimossa.' : "$n passkey rimosse.") : 'Questo utente non ha passkey.');
        return $this->redirect('/admin/users/' . (int)$target['id'] . '/edit');
    }

    // ---- sign in, confirm -------------------------------------------------------------------------------------

    /** @param array<string,string> $params */
    public function loginOptions(Request $request, array $params): Response
    {
        if (($refused = $this->tooMany($request)) !== null) {
            return $refused;
        }
        if (($why = $this->app->passkeys()->unavailable($request)) !== null) {
            return Response::json(['error' => $why], 400);
        }
        return Response::json(['options' => $this->app->passkeys()->requestOptions('login', $request)]);
    }

    /** @param array<string,string> $params */
    public function login(Request $request, array $params): Response
    {
        if (($refused = $this->tooMany($request)) !== null) {
            return $refused;
        }
        $result = $this->app->passkeys()->verify('login', $request, $this->answer($request));
        if (!isset($result['user'])) {
            return Response::json(['error' => $result['error'] ?? 'Passkey non riconosciuta.'], 401);
        }
        $this->app->auth()->loggedInWithPasskey($result['user'], $request);
        return Response::json(['ok' => true, 'redirect' => $this->app->url($this->intended())]);
    }

    /** @param array<string,string> $params */
    public function confirmOptions(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null) {
            return Response::json(['error' => 'Sessione scaduta.'], 401);
        }
        if (($why = $this->app->passkeys()->unavailable($request)) !== null) {
            return Response::json(['error' => $why], 400);
        }
        return Response::json(['options' => $this->app->passkeys()->requestOptions('confirm', $request, $user)]);
    }

    /** @param array<string,string> $params */
    public function confirm(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null) {
            return Response::json(['error' => 'Sessione scaduta.'], 401);
        }
        if (($refused = $this->tooMany($request)) !== null) {
            return $refused;
        }
        $result = $this->app->passkeys()->verify('confirm', $request, $this->answer($request));
        if (!isset($result['user']) || (int)$result['user']['id'] !== (int)$user['id']) {
            return Response::json(['error' => $result['error'] ?? 'Passkey non riconosciuta.'], 401);
        }
        $this->app->auth()->reauthenticatedWithPasskey($user, $request);
        return Response::json(['ok' => true, 'redirect' => $this->app->url($this->intended())]);
    }

    // ---- helpers ----------------------------------------------------------------------------------------------

    /** @return array{id:string, clientDataJSON:string, authenticatorData:string, signature:string, userHandle:string} */
    private function answer(Request $request): array
    {
        return [
            'id' => $request->postString('id'),
            'clientDataJSON' => $request->postString('clientDataJSON'),
            'authenticatorData' => $request->postString('authenticatorData'),
            'signature' => $request->postString('signature'),
            'userHandle' => $request->postString('userHandle'),
        ];
    }

    private function intended(): string
    {
        return $this->app->afterLoginPath();
    }

    private function tooMany(Request $request): ?Response
    {
        $limiter = $this->app->limiter();
        if ($limiter->used('passkey-ip', $request->ip, 900) >= self::PER_IP) {
            return Response::json(['error' => 'Troppi tentativi: riprova tra qualche minuto.'], 429);
        }
        $limiter->hit('passkey-ip', $request->ip, 900);
        return null;
    }
}
