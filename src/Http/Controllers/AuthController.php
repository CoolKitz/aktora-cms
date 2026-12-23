<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

final class AuthController extends BaseController
{
    /** @param array<string,string> $params */
    public function showLogin(Request $request, array $params): Response
    {
        // Coming from a plugin's own page (wp_login_url): back there after signing in.
        $back = $request->query['ritorno'] ?? null;
        $back = is_string($back) ? App::publicReturnPath($back) : null;
        if ($this->app->auth()->user() !== null) {
            return $back !== null ? $this->redirect($back) : $this->redirect($this->app->updateInProgress() ? '/admin/updates' : '/admin');
        }
        if ($back !== null) {
            $this->app->session()->remove('intended');
            $this->app->session()->set('intended_public', $back);
        } else {
            $this->app->session()->remove('intended_public');
        }
        return $this->render('admin/login', ['panelMoved' => isset($request->query['pannello']) && $this->app->panelAddress()->active(), 'turnstileSiteKey' => $this->loginSiteKey(), 'canReset' => $this->app->passwordReset()->available(), 'loginLink' => $this->app->loginLink()->enabled()]);
    }

    /** @param array<string,string> $params */
    public function showForgot(Request $request, array $params): Response
    {
        if (!$this->app->passwordReset()->available()) {
            return $this->render('admin/forgot', ['unavailable' => true]);
        }
        return $this->render('admin/forgot', ['turnstileSiteKey' => $this->loginSiteKey(), 'canReset' => $this->app->passwordReset()->available(), 'loginLink' => $this->app->loginLink()->enabled()]);
    }

    /** @param array<string,string> $params */
    public function forgot(Request $request, array $params): Response
    {
        if (!$this->app->passwordReset()->available()) {
            return $this->render('admin/forgot', ['unavailable' => true]);
        }
        $login = mb_substr($request->postString('login'), 0, 191);
        if (
            $this->app->turnstileOnLogin()
            && !$this->app->turnstile()->verify($this->app->turnstileSecret(), $request->postString('cf-turnstile-response'), $request->ip)
        ) {
            return $this->render('admin/forgot', ['error' => $this->turnstileRefused($request, 'forgot', $login), 'login' => $login, 'turnstileSiteKey' => $this->loginSiteKey(), 'canReset' => $this->app->passwordReset()->available(), 'loginLink' => $this->app->loginLink()->enabled()], 422);
        }
        $this->app->passwordReset()->request($login, $request);
        // The same answer whether or not the account exists.
        return $this->render('admin/forgot', ['sent' => true]);
    }

    /**
     * The link from the email: the token moves into the session and out of the address bar (history, logs).
     * @param array<string,string> $params
     */
    public function openReset(Request $request, array $params): Response
    {
        if (!\Aktora\Auth\PasswordReset::wellFormed($params['token'])) {
            return $this->render('admin/reset', ['valid' => false], 410);
        }
        $this->app->session()->regenerate();
        $this->app->session()->set('reset_token', $params['token']);
        return $this->sameSiteHop('/admin/reset');
    }

    /** @param array<string,string> $params */
    public function showReset(Request $request, array $params): Response
    {
        $token = $this->app->session()->get('reset_token');
        $user = is_string($token) ? $this->app->passwordReset()->userFor($token) : null;
        return $this->render('admin/reset', ['valid' => $user !== null, 'username' => $user['username'] ?? ''], $user !== null ? 200 : 410);
    }

    /** @param array<string,string> $params */
    public function reset(Request $request, array $params): Response
    {
        $token = $this->app->session()->get('reset_token');
        $user = is_string($token) ? $this->app->passwordReset()->userFor($token) : null;
        if (!is_string($token) || $user === null) {
            return $this->render('admin/reset', ['valid' => false], 410);
        }
        $new = $request->postString('new_password');
        $errors = $new !== $request->postString('confirm_password') ? [PanelText::t('Le due password non coincidono.')] : [];
        $errors = array_merge($errors, $this->app->hasher()->validatePolicy($new, (string)$user['username'], (string)$user['email']));
        if ($errors) {
            return $this->render('admin/reset', ['valid' => true, 'username' => $user['username'], 'errors' => $errors], 422);
        }
        $id = $this->app->passwordReset()->complete($token, $this->app->hasher()->hash($new));
        $this->app->session()->remove('reset_token');
        if ($id === null) {
            return $this->render('admin/reset', ['valid' => false], 410);
        }
        $this->app->session()->regenerate();
        $this->audit($request, 'user.password_reset', 'user', (string)$id);
        $this->flash('success', PanelText::t('Password aggiornata: ora accedi con quella nuova.'));
        return $this->redirect('/admin/login');
    }

    /** @param array<string,string> $params */
    public function login(Request $request, array $params): Response
    {
        $login = mb_substr($request->postString('login'), 0, 191);
        $password = $request->postString('password');
        if (
            $this->app->turnstileOnLogin()
            && !$this->app->turnstile()->verify($this->app->turnstileSecret(), $request->postString('cf-turnstile-response'), $request->ip)
        ) {
            return $this->render('admin/login', ['error' => $this->turnstileRefused($request, 'login', $login), 'login' => $login, 'turnstileSiteKey' => $this->loginSiteKey(), 'canReset' => $this->app->passwordReset()->available(), 'loginLink' => $this->app->loginLink()->enabled()], 422);
        }
        $result = $this->app->auth()->attemptPassword($login, $password, $request);

        return match ($result['status']) {
            'ok' => $this->afterLogin(),
            '2fa' => $this->redirect('/admin/login/2fa'),
            'enroll' => $this->redirect('/admin/2fa/setup'),
            'locked' => $this->render('admin/login', [
                'error' => PanelText::t('Troppi tentativi. Riprova tra {n} minuti.', ['n' => (int)ceil(($result['retry_after'] ?? 60) / 60)]),
                'login' => $login,
                'turnstileSiteKey' => $this->loginSiteKey(), 'canReset' => $this->app->passwordReset()->available(), 'loginLink' => $this->app->loginLink()->enabled(),
            ], 429),
            default => $this->render('admin/login', ['error' => PanelText::t('Credenziali non valide.'), 'login' => $login, 'turnstileSiteKey' => $this->loginSiteKey(), 'canReset' => $this->app->passwordReset()->available(), 'loginLink' => $this->app->loginLink()->enabled()], 401),
        };
    }

    private function loginSiteKey(): string
    {
        return $this->app->turnstileOnLogin() ? $this->app->settings()->get('turnstile_site_key', '') : '';
    }

    /** @param array<string,string> $params */
    public function showTwoFactor(Request $request, array $params): Response
    {
        if ($this->app->auth()->pendingUser('2fa') === null) {
            return $this->redirect('/admin/login');
        }
        return $this->render('admin/totp_verify');
    }

    /** @param array<string,string> $params */
    public function verifyTwoFactor(Request $request, array $params): Response
    {
        $code = $request->postString('code');
        $recovery = $request->postString('recovery');
        $auth = $this->app->auth();
        $result = $recovery !== '' ? $auth->verifyRecoveryCode($recovery, $request) : $auth->verifyTotp($code, $request);

        return match ($result['status']) {
            'ok' => $this->afterLogin(),
            'expired' => $this->redirect('/admin/login'),
            'locked' => $this->render('admin/totp_verify', ['error' => PanelText::t('Troppi tentativi. Riprova più tardi.')], 429),
            default => $this->render('admin/totp_verify', ['error' => PanelText::t('Codice non valido.')], 401),
        };
    }

    /** @param array<string,string> $params */
    public function showReauth(Request $request, array $params): Response
    {
        return $this->render('admin/reauth', $this->passkeyHint() + ['back' => $this->backFromReauth(), 'awaitingCode' => $this->app->auth()->awaitingReauthCode()]);
    }

    /**
     * The code after a confirmation through Google (users with two-factor authentication).
     * @param array<string,string> $params
     */
    public function reauthCode(Request $request, array $params): Response
    {
        $result = $this->app->auth()->reauthenticateCode($request->postString('code'), $request);
        return match ($result['status']) {
            'ok' => $this->afterLogin(),
            'locked' => $this->render('admin/reauth', $this->passkeyHint() + ['error' => PanelText::t('Troppi tentativi. Riprova più tardi.'), 'back' => $this->backFromReauth(), 'awaitingCode' => true], 429),
            'expired' => $this->redirect('/admin/reauth'),
            default => $this->render('admin/reauth', $this->passkeyHint() + ['error' => PanelText::t('Codice non valido.'), 'back' => $this->backFromReauth(), 'awaitingCode' => true], 401),
        };
    }

    /** "Annulla" on the confirmation page: back to where the user was, not to the dashboard. */
    private function backFromReauth(): string
    {
        $intended = $this->app->session()->get('intended');
        return (is_string($intended) ? App::adminReturnPath($intended) : null) ?? '/admin';
    }

    /** @param array<string,string> $params */
    public function reauth(Request $request, array $params): Response
    {
        $result = $this->app->auth()->reauthenticate($request->postString('password'), $request);
        return match ($result['status']) {
            'ok' => $this->afterLogin(),
            'locked' => $this->render('admin/reauth', $this->passkeyHint() + ['error' => PanelText::t('Troppi tentativi. Riprova più tardi.'), 'back' => $this->backFromReauth()], 429),
            'expired' => $this->redirect('/admin/login'),
            default => $this->render('admin/reauth', $this->passkeyHint() + ['error' => PanelText::t('Password non corretta.'), 'back' => $this->backFromReauth()], 401),
        };
    }

    /** @param array<string,string> $params */
    public function showSetup(Request $request, array $params): Response
    {
        $user = $this->app->auth()->enrollmentUser();
        if ($user === null) {
            return $this->redirect('/admin/login');
        }
        if ($this->app->auth()->user() !== null && !$this->app->auth()->hasSudo()) {
            $this->app->session()->set('intended', '/admin/2fa/setup');
            return $this->redirect('/admin/reauth');
        }
        $issuer = $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME);
        $enroll = $this->app->auth()->beginEnrollment((string)$user['email'], $issuer);
        return $this->render('admin/totp_setup', [
            'secret' => $enroll['secret'],
            'uri' => $enroll['uri'],
            'secretChunks' => trim(chunk_split($enroll['secret'], 4, ' ')),
            'qr' => self::qrDataUri($enroll['uri']),
            'account' => $user['email'],
            'alreadyEnabled' => (int)$user['totp_enabled'] === 1,
        ]);
    }

    /** @param array<string,string> $params */
    public function completeSetup(Request $request, array $params): Response
    {
        if ($this->app->auth()->enrollmentUser() === null) {
            return $this->redirect('/admin/login');
        }
        if ($this->app->auth()->user() !== null && !$this->app->auth()->hasSudo()) {
            return $this->redirect('/admin/reauth');
        }
        $codes = $this->app->auth()->completeEnrollment($request->postString('code'), $request);
        if ($codes === null) {
            $this->flash('error', PanelText::t('Codice non valido. Controlla l\'ora del dispositivo e riprova.'));
            return $this->redirect('/admin/2fa/setup');
        }
        return $this->render('admin/totp_done', ['codes' => $codes]);
    }

    /** @param array<string,string> $params */
    public function logout(Request $request, array $params): Response
    {
        $this->app->auth()->logout($request);
        return $this->redirect('/admin/login');
    }

    /**
     * Drawn on this server (the TOTP secret is never sent to a third-party QR service). Null when the address is too
     * long for a QR code (a very long site name in a non-Latin script): the page then shows the key to type in.
     */
    private static function qrDataUri(string $text): ?string
    {
        try {
            return \Aktora\Security\QrCode::svgDataUri($text);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @return array{passkeys: bool} whether the confirmation page offers "Conferma con una passkey" */
    private function passkeyHint(): array
    {
        $user = $this->app->auth()->user();
        return ['passkeys' => $user !== null && $this->app->passkeys()->count((int)$user['id']) > 0];
    }

    private function afterLogin(): Response
    {
        return $this->redirect($this->app->afterLoginPath());
    }
}
