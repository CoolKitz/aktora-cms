<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Users\Roles;
use Aktora\Users\UserRepository;
use Aktora\I18n\PanelText;

final class UsersController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        return $this->render('admin/users/index', ['users' => $this->app->users()->all(), 'roleLabel' => fn(string $r) => Roles::label($r)]);
    }

    /** @param array<string,string> $params */
    public function create(Request $request, array $params): Response
    {
        return $this->render('admin/users/edit', ['target' => ['id' => 0, 'email' => '', 'username' => '', 'role' => Roles::EDITOR, 'status' => 'active', 'totp_enabled' => 0], 'isNew' => true, 'invite' => $this->app->invitations()->available(), 'roles' => Roles::all(), 'roleLabel' => fn(string $r) => Roles::label($r)]);
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params): Response
    {
        $email = trim($request->postString('email'));
        $username = trim($request->postString('username'));
        $role = $request->postString('role', Roles::EDITOR);
        // With email available the user is invited and chooses their own access; otherwise the password is set here.
        $invite = $this->app->invitations()->available();
        $password = $invite ? '' : $request->postString('password');
        $errors = array_merge(
            UserRepository::validateEmail($email),
            UserRepository::validateUsername($username),
            $invite ? [] : $this->app->hasher()->validatePolicy($password, $username, $email)
        );
        if (!Roles::isValid($role)) {
            $errors[] = PanelText::t('Ruolo non valido.');
        }
        if ($this->app->users()->emailExists($email)) {
            $errors[] = PanelText::t('Email già in uso.');
        }
        if ($this->app->users()->usernameExists($username)) {
            $errors[] = PanelText::t('Nome utente già in uso.');
        }
        if ($errors) {
            return $this->render('admin/users/edit', ['target' => ['id' => 0, 'email' => $email, 'username' => $username, 'role' => $role, 'status' => 'active', 'totp_enabled' => 0], 'isNew' => true, 'invite' => $invite, 'errors' => $errors, 'roles' => Roles::all(), 'roleLabel' => fn(string $r) => Roles::label($r)], 422);
        }
        // An invited user's password is random and never shown: nobody knows it until they choose their own.
        $id = $this->app->users()->create($email, $username, $this->app->hasher()->hash($invite ? bin2hex(random_bytes(32)) : $password), $role);
        $this->audit($request, 'user.create', 'user', (string)$id, ['username' => $username, 'role' => $role, 'invited' => $invite]);
        if ($invite) {
            $this->app->users()->update($id, ['has_password' => 0, 'password_set_at' => null]);
            $this->app->invitations()->send($this->app->users()->find($id) ?? [], $this->currentUserId(), $request);
            $this->flash('success', PanelText::t('Utente creato: l\'invito è stato inviato a {email} (vale 7 giorni).', ['email' => mb_strtolower($email)]));
        } else {
            $this->flash('success', PanelText::t('Utente creato.'));
        }
        return $this->redirect('/admin/users');
    }

    /** @param array<string,string> $params */
    public function edit(Request $request, array $params): Response
    {
        $target = $this->app->users()->find((int)$params['id']);
        if ($target === null) {
            return $this->notFound();
        }
        return $this->render('admin/users/edit', ['target' => $target, 'isNew' => false, 'targetPasskeys' => $this->app->passkeys()->count((int)$target['id']), 'roles' => Roles::all(), 'roleLabel' => fn(string $r) => Roles::label($r)]);
    }

    /** @param array<string,string> $params */
    public function update(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $target = $this->app->users()->find($id);
        if ($target === null) {
            return $this->notFound();
        }
        $self = $this->currentUserId() === $id;
        $email = trim($request->postString('email'));
        $username = trim($request->postString('username'));
        $role = $request->postString('role', (string)$target['role']);
        $status = $request->postString('status') === 'disabled' ? 'disabled' : 'active';
        $password = $request->postString('password');

        $errors = array_merge(UserRepository::validateEmail($email), UserRepository::validateUsername($username));
        if (!Roles::isValid($role)) {
            $errors[] = PanelText::t('Ruolo non valido.');
        }
        if ($this->app->users()->emailExists($email, $id)) {
            $errors[] = PanelText::t('Email già in uso.');
        }
        if ($this->app->users()->usernameExists($username, $id)) {
            $errors[] = PanelText::t('Nome utente già in uso.');
        }
        if ($self && ($role !== Roles::ADMIN || $status !== 'active')) {
            $errors[] = PanelText::t('Non puoi rimuovere i tuoi privilegi o disattivare il tuo account.');
        }
        if (!$self && $target['role'] === Roles::ADMIN && ($role !== Roles::ADMIN || $status !== 'active') && $this->app->users()->countAdmins() <= 1) {
            $errors[] = PanelText::t('Deve restare almeno un amministratore attivo.');
        }
        if ($password !== '') {
            $errors = array_merge($errors, $this->app->hasher()->validatePolicy($password, $username, $email));
        }
        if ($errors) {
            return $this->render('admin/users/edit', ['target' => array_merge($target, ['email' => $email, 'username' => $username, 'role' => $role, 'status' => $status]), 'isNew' => false, 'errors' => $errors, 'roles' => Roles::all(), 'roleLabel' => fn(string $r) => Roles::label($r)], 422);
        }
        $fields = ['email' => mb_strtolower($email), 'username' => $username, 'role' => $role, 'status' => $status];
        if ($password !== '') {
            $fields['password_hash'] = $this->app->hasher()->hash($password);
            $fields['has_password'] = 1;
            $fields['password_set_at'] = gmdate('Y-m-d H:i:s');
        }
        $this->app->users()->update($id, $fields);
        $emailChanged = mb_strtolower($email) !== mb_strtolower((string)$target['email']);
        if ($emailChanged || $status !== $target['status']) {
            // Links already sent may sit in a mailbox that is no longer the user's (a typo corrected), or predate a
            // suspension: none of them may open the account any more.
            $this->app->users()->forgetEmailLinks($id);
        }
        $reinvited = false;
        $updated = $this->app->users()->find($id);
        if ($emailChanged && $status === 'active' && $updated !== null && \Aktora\Auth\Invitation::pending($updated) && $this->app->invitations()->available()) {
            $this->app->invitations()->send($updated, $this->currentUserId(), $request);
            $reinvited = true;
        }
        if ($password !== '' || $status !== $target['status'] || $role !== $target['role']) {
            $this->app->auth()->invalidateSessions($id, $password !== '' && $status === 'active');
        }
        // A new address: the old one hears about it too, with the passkeys that still sign in.
        if ($emailChanged && $status !== 'active') {
            $this->app->passkeys()->addressChanged($id, (string)$target['email']);
        } elseif ($emailChanged && $password === '') {
            $this->app->passkeys()->remind($id, (string)$target['email']);
        } elseif ($emailChanged) {
            $this->app->passkeys()->remind($id, (string)$target['email'], onlyExtra: true);
        }
        $this->audit($request, 'user.update', 'user', (string)$id, ['role' => $role, 'status' => $status, 'password_changed' => $password !== '']);
        $this->flash('success', $reinvited ? PanelText::t('Utente aggiornato: il vecchio invito non vale più, ne è partito uno nuovo a {email}.', ['email' => mb_strtolower($email)]) : PanelText::t('Utente aggiornato.'));
        return $this->redirect('/admin/users');
    }

    /** @param array<string,string> $params */
    public function destroy(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $target = $this->app->users()->find($id);
        if ($target === null) {
            return $this->notFound();
        }
        if ($this->currentUserId() === $id) {
            $this->flash('error', PanelText::t('Non puoi eliminare il tuo account.'));
            return $this->redirect('/admin/users');
        }
        if ($target['role'] === Roles::ADMIN && $this->app->users()->countAdmins() <= 1) {
            $this->flash('error', PanelText::t('Deve restare almeno un amministratore.'));
            return $this->redirect('/admin/users');
        }
        $this->app->users()->delete($id);
        $this->audit($request, 'user.delete', 'user', (string)$id, ['username' => $target['username']]);
        $this->flash('success', PanelText::t('Utente eliminato.'));
        return $this->redirect('/admin/users');
    }

    /** @param array<string,string> $params */
    public function resetTwoFactor(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        if ($this->app->users()->find($id) === null) {
            return $this->notFound();
        }
        // Who acted is read first: an administrator resetting their own two-factor authentication is no longer
        // signed in once it is gone (their role requires it), and the record would have no author.
        $actor = $this->currentUserId();
        $this->app->auth()->resetTotp($id);
        $this->app->audit()->record($actor, 'user.2fa_reset', 'user', (string)$id, $request->ip, $request->userAgent());
        $this->flash('success', PanelText::t('2FA azzerata: l\'utente dovrà riconfigurarla al prossimo accesso.'));
        return $this->redirect('/admin/users/' . $id . '/edit');
    }

    /** @param array<string,string> $params */
    public function sendInvite(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $target = $this->app->users()->find($id);
        if ($target === null) {
            return $this->notFound();
        }
        $invites = $this->app->invitations();
        if (!\Aktora\Auth\Invitation::pending($target)) {
            $this->flash('error', PanelText::t('L\'utente ha già un accesso (password o Google): per cambiarlo usa il link per reimpostare la password.'));
        } elseif (!$invites->available()) {
            $this->flash('error', PanelText::t('Serve l\'invio email via SMTP e l\'indirizzo pubblico del sito (Impostazioni).'));
        } elseif ($target['status'] !== 'active') {
            $this->flash('error', PanelText::t('L\'utente è disattivato.'));
        } elseif (!$invites->canSendTo($id)) {
            $this->flash('error', PanelText::t('Sono già stati inviati diversi inviti nell\'ultima ora: riprova più tardi.'));
        } else {
            $invites->send($target, $this->currentUserId(), $request);
            $this->flash('success', PanelText::t('Nuovo invito inviato a {email}: vale 7 giorni, i precedenti non valgono più.', ['email' => (string)$target['email']]));
        }
        return $this->redirect('/admin/users/' . $id . '/edit');
    }

    /**
     * For a lost or compromised Google account. Without a password the user then needs a new invitation.
     * @param array<string,string> $params
     */
    public function unlinkGoogle(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $target = $this->app->users()->find($id);
        if ($target === null) {
            return $this->notFound();
        }
        $self = $this->currentUserId() === $id;
        $clearPassword = $request->postString('clear_password') === '1' && (int)$target['has_password'] === 1;
        if ($self && ((int)$target['has_password'] === 0 || $clearPassword)) {
            $this->flash('error', PanelText::t('Così resteresti senza modo di entrare: imposta prima una password dal tuo profilo.'));
            return $this->redirect('/admin/users/' . $id . '/edit');
        }
        $fields = ['google_sub' => null, 'google_email' => null];
        if ($clearPassword) {
            // For a compromised account: a password added by whoever held the Google account stops working too.
            $fields += ['password_hash' => $this->app->hasher()->hash(bin2hex(random_bytes(32))), 'has_password' => 0, 'password_set_at' => null];
        }
        $this->app->users()->update($id, $fields);
        $this->app->users()->forgetEmailLinks($id);
        $this->app->auth()->invalidateSessions($id);
        $this->audit($request, 'google.unlinked', 'user', (string)$id, ['by_admin' => true, 'password_cleared' => $clearPassword]);
        $this->flash('success', (int)$target['has_password'] === 1 && !$clearPassword
            ? PanelText::t('Account Google scollegato: sessioni dell\'utente chiuse e assistenti AI da ricollegare.')
            : PanelText::t('Account Google scollegato e sessioni chiuse. L\'utente non ha più una password: inviagli un nuovo invito.'));
        return $this->redirect('/admin/users/' . $id . '/edit');
    }

    /**
     * Emails the user a link to set a new password, so an administrator never needs to know or choose it.
     * @param array<string,string> $params
     */
    public function sendReset(Request $request, array $params): Response
    {
        $id = (int)$params['id'];
        $target = $this->app->users()->find($id);
        if ($target === null) {
            return $this->notFound();
        }
        $reset = $this->app->passwordReset();
        if (!$reset->available()) {
            $this->flash('error', PanelText::t('Serve l\'invio email via SMTP e l\'indirizzo pubblico del sito (Impostazioni).'));
        } elseif (!$reset->allowedFor($target)) {
            $this->flash('error', $target['status'] !== 'active'
                ? PanelText::t('L\'utente è disattivato.')
                : PanelText::t('Un amministratore senza verifica in due passaggi non può reimpostare la password via email: impostala tu modificando l\'utente, poi fagliela cambiare al primo accesso.'));
        } elseif (!$reset->canSendTo($id)) {
            $this->flash('error', PanelText::t('Sono già stati inviati diversi link nell\'ultima ora: riprova più tardi.'));
        } else {
            $reset->countSendTo($id);
            $reset->sendLink($target, 'admin', $request);
            $this->audit($request, 'user.reset_link_sent', 'user', (string)$id);
            $this->flash('success', PanelText::t('Link inviato a {email}: vale 30 minuti.', ['email' => (string)$target['email']]));
        }
        return $this->redirect('/admin/users/' . $id . '/edit');
    }
}
