<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Notify\Email;
use Aktora\I18n\PanelText;

final class ProfileController extends BaseController
{
    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->render('admin/profile', $this->passkeyList());
    }

    /**
     * Style and appearance of the panel for this user. Sent by the form, or in the background by the profile page
     * as soon as a choice is clicked (X-Aktora-Step: 1 → 204, the page has already changed its look).
     * @param array<string,string> $params
     */
    public function appearance(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null) {
            return $this->app->errorResponse(403, PanelText::t('Accesso richiesto.'));
        }
        $theme = \Aktora\Core\PanelTheme::theme($request->postString('theme'), '');
        $appearance = \Aktora\Core\PanelTheme::appearance($request->postString('appearance'), '');
        if ($theme === '' || $appearance === '') {
            return $this->app->errorResponse(422, PanelText::t('Scelta non valida.'));
        }
        $this->app->users()->update((int)$user['id'], ['theme' => $theme, 'appearance' => $appearance]);
        if ($request->header('x-aktora-step') === '1') {
            return (new Response('', 204))->withHeader('Cache-Control', 'no-store');
        }
        $this->flash('success', PanelText::t('Aspetto del pannello salvato.'));
        return $this->redirect('/admin/profile#appearance');
    }

    /**
     * Language of the panel for this user; empty = the site's (Impostazioni).
     * @param array<string,string> $params
     */
    public function language(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null) {
            return $this->app->errorResponse(403, \Aktora\I18n\PanelText::t('Accesso richiesto.'));
        }
        $lang = $request->postString('lang');
        if ($lang !== '' && !\Aktora\I18n\PanelText::isLanguage($lang)) {
            return $this->app->errorResponse(422, \Aktora\I18n\PanelText::t('Scelta non valida.'));
        }
        $this->app->users()->update((int)$user['id'], ['lang' => $lang === '' ? null : $lang]);
        $this->app->auth()->refresh();
        \Aktora\I18n\PanelText::reset();
        $this->flash('success', \Aktora\I18n\PanelText::t('Lingua del pannello salvata.'));
        return $this->redirect('/admin/profile#language');
    }

    /** @param array<string,mixed> $user */
    private function notifyPasswordAdded(array $user): void
    {
        if (!$this->app->passwordReset()->available()) {
            return;
        }
        $email = (string)$user['email'];
        $site = $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME);
        [$subject, $notice] = PanelText::inLanguage(\Aktora\Core\App::panelLanguageOf($user, $this->app->settings()), static function () use ($user): array {
            $subject = PanelText::t('Password aggiunta al tuo account');
            $body = PanelText::t('Al tuo utente {username}, che finora entrava solo con Google, è stata appena aggiunta una password.', ['username' => (string)$user['username']]) . "\n\n"
                . PanelText::t('Se non sei stato tu, qualcuno sta usando il tuo account Google: avvisa subito un amministratore del sito, che può scollegare Google e azzerare la password.') . "\n";
            return [$subject, Email::notice(PanelText::t('Sicurezza'), $subject, 'warn', PanelText::t('Controlla che sia stato tu'), $body)];
        });
        $this->app->defer(function () use ($email, $site, $subject, $notice): void {
            $mailer = $this->app->mailer()->withTimeout(10);
            if (!$mailer->send([$email], "[$site] $subject", $notice)) {
                $this->app->logger()->warning('Password notice email failed', ['error' => $mailer->lastError()]);
            }
        });
    }

    /** @param array<string,string> $params */
    public function changePassword(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null) {
            return $this->redirect('/admin/login');
        }
        $current = $request->postString('current_password');
        $new = $request->postString('new_password');
        $confirm = $request->postString('confirm_password');
        $errors = [];
        $limiter = $this->app->limiter();
        $bucketId = (string)$user['id'];
        $hasPassword = (int)($user['has_password'] ?? 1) === 1;
        if (!$hasPassword && !$this->app->auth()->hasSudo()) {
            // No current password to check: a recent confirmation (Google, and the code with 2FA) stands in for it.
            $this->app->session()->set('intended', '/admin/profile');
            return $this->redirect('/admin/reauth');
        }
        if ($limiter->retryAfter('reauth', $bucketId, 5, 900, 900) > 0) {
            return $this->render('admin/profile', $this->passkeyList() + ['errors' => [PanelText::t('Troppi tentativi. Riprova più tardi.')]], 429);
        }
        if ($hasPassword && !$this->app->hasher()->verify($current, (string)$user['password_hash'])) {
            $limiter->hit('reauth', $bucketId, 900);
            $this->audit($request, 'reauth.failed', 'user', $bucketId);
            $errors[] = PanelText::t('La password attuale non è corretta.');
        }
        if ($new !== $confirm) {
            $errors[] = PanelText::t('Le nuove password non coincidono.');
        }
        $errors = array_merge($errors, $this->app->hasher()->validatePolicy($new, (string)$user['username'], (string)$user['email']));
        if ($errors) {
            return $this->render('admin/profile', $this->passkeyList() + ['errors' => $errors], 422);
        }
        $this->app->users()->update((int)$user['id'], ['password_hash' => $this->app->hasher()->hash($new), 'has_password' => 1, 'password_set_at' => gmdate('Y-m-d H:i:s')]);
        if (!$hasPassword) {
            // A Google-only account gaining a password is a new way in: its owner hears about it (whoever holds a
            // stolen Google session could otherwise keep access after the Google account is unlinked).
            $this->notifyPasswordAdded($user);
        }
        $limiter->clear('reauth', $bucketId);
        $this->app->auth()->invalidateSessions((int)$user['id']);
        $this->app->session()->regenerate();
        $this->audit($request, $hasPassword ? 'user.password_changed' : 'user.password_added', 'user', (string)$user['id']);
        $this->flash('success', PanelText::t('Password aggiornata.'));
        return $this->redirect('/admin/profile');
    }

    /** @return array{passkeys: list<array<string,mixed>>, passkeyRequired: bool, passkeysUnavailable: ?string, passkeysPinned: bool} */
    private function passkeyList(): array
    {
        $user = $this->app->auth()->user() ?? [];
        return [
            'passkeys' => $this->app->passkeys()->forUser((int)($user['id'] ?? 0)),
            'passkeyRequired' => $this->app->auth()->requiresPasskey((string)($user['role'] ?? '')),
            'passkeysPinned' => $this->app->passkeys()->pinned(),
            'passkeysUnavailable' => ($request = $this->app->request()) !== null ? $this->app->passkeys()->unavailable($request) : PanelText::t('Richiesta non disponibile.'),
        ];
    }
}
