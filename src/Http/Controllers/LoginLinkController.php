<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Auth\LoginLink;
use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

/** Signing in with a link by email (LoginLink): the request, the link opened, the code typed. */
final class LoginLinkController extends BaseController
{
    /** The session key of the link opened in this browser (out of the address bar after the first hop). */
    private const OPENED = 'login_link_token';

    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        if ($this->app->auth()->user() !== null) {
            return $this->redirect('/admin');
        }
        if (!$this->app->loginLink()->enabled()) {
            return $this->redirect('/admin/login');
        }
        return $this->render('admin/login_link', ['turnstileSiteKey' => $this->siteKey()]);
    }

    /** @param array<string,string> $params */
    public function send(Request $request, array $params): Response
    {
        if (!$this->app->loginLink()->enabled()) {
            return $this->redirect('/admin/login');
        }
        $login = mb_substr($request->postString('login'), 0, 191);
        if (
            $this->app->turnstileOnLogin()
            && !$this->app->turnstile()->verify($this->app->turnstileSecret(), $request->postString('cf-turnstile-response'), $request->ip)
        ) {
            return $this->render('admin/login_link', ['error' => $this->turnstileRefused($request, 'login_link', $login), 'login' => $login, 'turnstileSiteKey' => $this->siteKey()], 422);
        }
        $this->app->loginLink()->request($login, $request);
        // The same answer whether or not the account exists, or may use a link.
        return $this->render('admin/login_link', ['sent' => true]);
    }

    /** @param array<string,string> $params */
    public function code(Request $request, array $params): Response
    {
        if (!$this->app->loginLink()->enabled()) {
            return $this->redirect('/admin/login');
        }
        $result = $this->app->loginLink()->useCode($request->postString('code'), $request);
        if ($result['status'] === 'ok' && isset($result['user'])) {
            return $this->signIn($result['user'], $request);
        }
        $error = match ($result['status']) {
            'locked' => PanelText::t('Troppi tentativi: riprova più tardi.'),
            'expired' => PanelText::t('Nessun link valido chiesto da questo browser: chiedine uno nuovo.'),
            default => PanelText::t('Codice non valido. Dopo {n} tentativi sbagliati il link non vale più.', ['n' => LoginLink::CODE_TRIES]),
        };
        return $this->render('admin/login_link', ['sent' => true, 'error' => $error], $result['status'] === 'locked' ? 429 : 422);
    }

    /**
     * The link as it arrives from the email. Opened from a webmail, the session cookie does not come along: no
     * session is touched here (a new one would replace the browser's own, and with it the mark of who asked), the
     * page only moves on to an address of this site.
     * @param array<string,string> $params
     */
    public function open(Request $request, array $params): Response
    {
        if (!LoginLink::wellFormed($params['token'])) {
            return $this->sameSiteHop('/admin/login/link/conferma');
        }
        return $this->sameSiteHop('/admin/login/link/' . $params['token'] . '/apri');
    }

    /**
     * Same-site now: the link moves into the session and out of the address bar (history, logs).
     * @param array<string,string> $params
     */
    public function keep(Request $request, array $params): Response
    {
        if (LoginLink::wellFormed($params['token'])) {
            $this->app->session()->set(self::OPENED, $params['token']);
        }
        return $this->redirect('/admin/login/link/conferma');
    }

    /** @param array<string,string> $params */
    public function showConfirm(Request $request, array $params): Response
    {
        if ($this->app->auth()->user() !== null) {
            return $this->redirect('/admin');
        }
        $token = $this->app->session()->get(self::OPENED);
        $check = is_string($token) ? $this->app->loginLink()->check($token) : ['status' => 'invalid'];
        if ($check['status'] === 'elsewhere') {
            $this->app->audit()->record(null, 'login_link.other_browser', null, null, $request->ip, $request->userAgent());
        }
        return $this->render('admin/login_link_confirm', [
            'state' => $check['status'],
            'username' => $check['status'] === 'ok' ? (string)($check['user']['username'] ?? '') : '',
        ], $check['status'] === 'invalid' ? 410 : 200);
    }

    /** @param array<string,string> $params */
    public function confirm(Request $request, array $params): Response
    {
        $token = $this->app->session()->get(self::OPENED);
        $user = is_string($token) ? $this->app->loginLink()->useLink($token, $request) : null;
        $this->app->session()->remove(self::OPENED);
        if ($user === null) {
            return $this->render('admin/login_link_confirm', ['state' => 'invalid', 'username' => ''], 410);
        }
        return $this->signIn($user, $request);
    }

    /**
     * The link took the place of the password: the rest is as for any way in (code of two-factor authentication,
     * its setup, then back to the page the user had started from, a connection of an assistant included).
     * @param array<string,mixed> $user
     */
    private function signIn(array $user, Request $request): Response
    {
        return match ($this->app->auth()->identified($user, $request, 'email_link')) {
            '2fa' => $this->redirect('/admin/login/2fa'),
            'enroll' => $this->redirect('/admin/2fa/setup'),
            default => $this->afterLogin(),
        };
    }

    private function afterLogin(): Response
    {
        return $this->redirect($this->app->afterLoginPath());
    }

    private function siteKey(): string
    {
        return $this->app->turnstileOnLogin() ? $this->app->settings()->get('turnstile_site_key', '') : '';
    }
}
