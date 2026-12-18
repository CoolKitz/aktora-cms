<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Auth\PasswordReset;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

/**
 * The invitation page: the link from the email moves its token into the session (out of the address bar), then
 * the user chooses a password, links Google, or both, and goes on to the login steps (2FA for administrators).
 */
final class InviteController extends BaseController
{
    /** @param array<string,string> $params */
    public function open(Request $request, array $params): Response
    {
        if (!PasswordReset::wellFormed($params['token'])) {
            return $this->render('admin/invite', ['valid' => false], 410);
        }
        $this->app->session()->regenerate();
        $this->app->session()->set('invite_token', $params['token']);
        return $this->sameSiteHop('/admin/invito');
    }

    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        $user = $this->invitedUser();
        return $this->view($user, [], $user !== null ? 200 : 410);
    }

    /** @param array<string,string> $params */
    public function password(Request $request, array $params): Response
    {
        $token = $this->app->session()->get('invite_token');
        $user = $this->invitedUser();
        if (!is_string($token) || $user === null) {
            return $this->view(null, [], 410);
        }
        $new = $request->postString('new_password');
        $errors = $new !== $request->postString('confirm_password') ? [PanelText::t('Le due password non coincidono.')] : [];
        $errors = array_merge($errors, $this->app->hasher()->validatePolicy($new, (string)$user['username'], (string)$user['email']));
        if ($errors !== []) {
            return $this->view($user, $errors, 422);
        }
        $id = $this->app->invitations()->spend($token);
        if ($id === null) {
            return $this->view(null, [], 410);
        }
        $this->app->session()->remove('invite_token');
        $this->app->users()->update($id, ['password_hash' => $this->app->hasher()->hash($new), 'has_password' => 1, 'password_set_at' => gmdate('Y-m-d H:i:s')]);
        $this->audit($request, 'user.invite_accepted', 'user', (string)$id, ['method' => 'password']);
        $user = $this->app->users()->find($id) ?? $user;
        return match ($this->app->auth()->identified($user, $request, 'invite')) {
            '2fa' => $this->redirect('/admin/login/2fa'),
            'enroll' => $this->redirect('/admin/2fa/setup'),
            default => $this->welcome(),
        };
    }

    /** @param array<string,string> $params */
    public function google(Request $request, array $params): Response
    {
        $token = $this->app->session()->get('invite_token');
        if (!is_string($token) || $this->invitedUser() === null || !$this->app->googleLogin()->configured()) {
            return $this->redirect('/admin/invito');
        }
        return Response::redirect($this->app->googleLogin()->start('invite', ['token' => $token]));
    }

    /** @return array<string,mixed>|null */
    private function invitedUser(): ?array
    {
        $token = $this->app->session()->get('invite_token');
        return is_string($token) ? $this->app->invitations()->userFor($token) : null;
    }

    private function welcome(): Response
    {
        $this->flash('success', PanelText::t('Benvenuto! Il tuo accesso è pronto.'));
        return $this->redirect('/admin');
    }

    /**
     * @param array<string,mixed>|null $user
     * @param list<string> $errors
     */
    private function view(?array $user, array $errors, int $status): Response
    {
        return $this->render('admin/invite', [
            'valid' => $user !== null,
            'username' => (string)($user['username'] ?? ''),
            'email' => (string)($user['email'] ?? ''),
            'google' => $this->app->googleLogin()->configured(),
            'needs2fa' => $user !== null && $this->app->auth()->requires2fa((string)$user['role']),
            'errors' => $errors,
        ], $status);
    }
}
