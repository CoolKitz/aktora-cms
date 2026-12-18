<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Notify\Email;
use Aktora\I18n\PanelText;

/**
 * Sign-in with Google: login, linking from the profile, confirmation of sensitive actions, invitations
 * (see Aktora\Auth\GoogleLogin for the protocol and why the return goes through /oauth/google/callback).
 */
final class GoogleController extends BaseController
{
    /** @param array<string,string> $params */
    public function login(Request $request, array $params): Response
    {
        $google = $this->app->googleLogin();
        if (!$google->configured()) {
            return $this->redirect('/admin/login');
        }
        if ($this->app->auth()->user() !== null) {
            return $this->redirect('/admin');
        }
        return Response::redirect($google->start('login'));
    }

    /** @param array<string,string> $params */
    public function link(Request $request, array $params): Response
    {
        $google = $this->app->googleLogin();
        $id = $this->currentUserId();
        if (!$google->configured() || $id === null) {
            return $this->redirect('/admin/profile');
        }
        return Response::redirect($google->start('link', ['user' => $id]));
    }

    /** @param array<string,string> $params */
    public function reauth(Request $request, array $params): Response
    {
        $google = $this->app->googleLogin();
        $user = $this->app->auth()->user();
        if (!$google->configured() || $user === null || ($user['google_sub'] ?? null) === null) {
            return $this->redirect('/admin/reauth');
        }
        return Response::redirect($google->start('reauth', ['user' => (int)$user['id']]));
    }

    /**
     * Where Google sends the browser back. No session here (see GoogleLogin): a same-site navigation carries the
     * answer on to /admin/login/google/finish. Nothing in it is trusted until the state matches the session.
     * @param array<string,string> $params
     */
    public function callback(Request $request, array $params): Response
    {
        $pick = static function (string $key, int $max) use ($request): string {
            $v = $request->query[$key] ?? '';
            return is_string($v) && strlen($v) <= $max && preg_match('/^[A-Za-z0-9._~\/+=-]*$/D', $v) === 1 ? $v : '';
        };
        $next = $this->app->url('/admin/login/google/finish') . '?' . http_build_query(
            ['state' => $pick('state', 100), 'code' => $pick('code', 2048), 'error' => $pick('error', 64)],
            '',
            '&',
            PHP_QUERY_RFC3986
        );
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $wait = $e(PanelText::t('Accesso in corso…'));
        return Response::html('<!DOCTYPE html><html lang="' . $e(PanelText::lang()) . '"><head><meta charset="utf-8"><meta name="robots" content="noindex">'
            . '<meta http-equiv="refresh" content="0;url=' . $e($next) . '"><title>' . $wait . '</title></head>'
            . '<body style="font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:90vh;color:#333">'
            . '<p>' . $wait . ' <a href="' . $e($next) . '">' . $e(PanelText::t('Continua')) . '</a></p></body></html>')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string,string> $params */
    public function finish(Request $request, array $params): Response
    {
        $q = static fn(string $k): string => is_string($request->query[$k] ?? null) ? (string)$request->query[$k] : '';
        // Its own counter, fed only by attempts that carried this session's state: any site can send a browser to
        // this address, and must not be able to lock the visitor's password login (or this one) by doing so.
        $limiter = $this->app->limiter();
        if ($limiter->retryAfter('google-ip', $request->ip, 20, 900, 900) > 0) {
            return $this->loginError(PanelText::t('Troppi tentativi. Riprova più tardi.'), 429);
        }
        $result = $this->app->googleLogin()->finish($q('state'), $q('code'), $q('error'));
        if (!$result['ok']) {
            if ($result['state']) {
                $limiter->hit('google-ip', $request->ip, 900);
            }
            $this->audit($request, 'google.failed', 'user', null, ['reason' => mb_substr($result['error'], 0, 80)]);
            return $this->app->auth()->user() !== null
                ? $this->back($result['error'])
                : $this->loginError($result['error'], 400);
        }
        return match ($result['purpose']) {
            'link' => $this->linked($request, $result['sub'], $result['email'], (int)($result['context']['user'] ?? 0)),
            'reauth' => $this->confirmed($request, $result['sub'], (int)($result['context']['user'] ?? 0)),
            'invite' => $this->invited($request, $result['sub'], $result['email'], (string)($result['context']['token'] ?? '')),
            default => $this->loggedIn($request, $result['sub']),
        };
    }

    private function loggedIn(Request $request, string $sub): Response
    {
        $user = $this->app->users()->findByGoogleSub($sub);
        if ($user === null || $user['status'] !== 'active') {
            $this->app->limiter()->hit('google-ip', $request->ip, 900);
            $this->audit($request, 'login.failed', 'user', $user !== null ? (string)$user['id'] : null, ['method' => 'google']);
            return $this->loginError(PanelText::t('Questo account Google non è collegato a nessun utente attivo. Accedi con la password e collegalo dal tuo profilo, oppure usa il link dell\'invito.'), 401);
        }
        return $this->afterIdentified($this->app->auth()->identified($user, $request, 'google'));
    }

    private function linked(Request $request, string $sub, string $email, int $userId): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null || (int)$user['id'] !== $userId) {
            return $this->loginError(PanelText::t('La sessione è cambiata durante il collegamento. Riprova dal profilo.'), 400);
        }
        $other = $this->app->users()->findByGoogleSub($sub);
        if ($other !== null && (int)$other['id'] !== $userId) {
            $this->audit($request, 'google.link_refused', 'user', (string)$userId, ['reason' => 'already_linked']);
            return $this->back(PanelText::t('Questo account Google è già collegato a un altro utente.'), '/admin/profile');
        }
        try {
            $this->app->users()->update($userId, ['google_sub' => $sub, 'google_email' => $email]);
        } catch (\PDOException) {
            return $this->back(PanelText::t('Questo account Google è già collegato a un altro utente.'), '/admin/profile');
        }
        if (($user['google_sub'] ?? null) !== null && $user['google_sub'] !== $sub) {
            // A different Google account replaces the old one: sessions opened with the old one end here.
            $this->app->auth()->invalidateSessions($userId);
        }
        $this->audit($request, 'google.linked', 'user', (string)$userId, ['email' => $email]);
        $this->notify($user, static fn(): array => [PanelText::t('Account Google collegato'), PanelText::t('L\'account Google {email} è stato collegato al tuo utente {username}: da ora puoi entrare anche con Google.', ['email' => $email, 'username' => (string)$user['username']]) . "\n\n"
            . PanelText::t('Se non sei stato tu, avvisa subito un amministratore del sito.') . "\n"]);
        $this->flash('success', PanelText::t('Account Google {email} collegato: da ora puoi entrare anche con Google.', ['email' => $email]));
        return $this->redirect('/admin/profile');
    }

    private function confirmed(Request $request, string $sub, int $userId): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null || (int)$user['id'] !== $userId) {
            return $this->redirect('/admin/login');
        }
        $linked = (string)($user['google_sub'] ?? '');
        if ($linked === '' || !hash_equals($linked, $sub)) {
            $this->app->limiter()->hit('reauth', (string)$userId, 900);
            $this->audit($request, 'reauth.failed', 'user', (string)$userId, ['method' => 'google', 'reason' => 'other_account']);
            return $this->back(PanelText::t('Hai scelto un account Google diverso da quello collegato al tuo utente.'), '/admin/reauth');
        }
        if ($this->app->auth()->reauthenticatedWithGoogle($user, $request) === 'totp') {
            return $this->redirect('/admin/reauth');
        }
        return $this->afterLogin();
    }

    private function invited(Request $request, string $sub, string $email, string $token): Response
    {
        $invites = $this->app->invitations();
        $user = $invites->userFor($token);
        if ($user === null) {
            return $this->loginError(PanelText::t('L\'invito non è più valido (vale 7 giorni e una volta sola). Chiedi all\'amministratore di inviarne uno nuovo.'), 410);
        }
        if ($this->app->users()->findByGoogleSub($sub) !== null) {
            return $this->back(PanelText::t('Questo account Google è già collegato a un altro utente: scegline un altro o imposta una password.'), '/admin/invito');
        }
        // Spent and linked together: if the same Google account is being linked elsewhere at this very moment, the
        // unique index refuses this one and the invitation stays usable.
        try {
            $id = $this->app->db()->transaction(function () use ($invites, $token, $sub, $email): ?int {
                $id = $invites->spend($token);
                if ($id !== null) {
                    $this->app->users()->update($id, ['google_sub' => $sub, 'google_email' => $email]);
                }
                return $id;
            });
        } catch (\PDOException) {
            return $this->back(PanelText::t('Questo account Google è già collegato a un altro utente: scegline un altro o imposta una password.'), '/admin/invito');
        }
        if ($id === null) {
            return $this->loginError(PanelText::t('L\'invito non è più valido. Chiedi all\'amministratore di inviarne uno nuovo.'), 410);
        }
        $this->app->session()->remove('invite_token');
        $this->audit($request, 'user.invite_accepted', 'user', (string)$id, ['method' => 'google', 'email' => $email]);
        $user = $this->app->users()->find($id) ?? $user;
        return $this->afterIdentified($this->app->auth()->identified($user, $request, 'google'));
    }

    /** @param array<string,string> $params */
    public function unlink(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null) {
            return $this->redirect('/admin/login');
        }
        if ((int)$user['has_password'] === 0) {
            $this->flash('error', PanelText::t('Prima imposta una password: senza, scollegando Google non potresti più entrare.'));
            return $this->redirect('/admin/profile');
        }
        $this->app->users()->update((int)$user['id'], ['google_sub' => null, 'google_email' => null]);
        // Sessions opened elsewhere with that Google account (maybe by whoever took it) end; this one stays.
        $this->app->auth()->invalidateSessions((int)$user['id']);
        $this->audit($request, 'google.unlinked', 'user', (string)$user['id']);
        $this->flash('success', PanelText::t('Account Google scollegato: le altre sessioni sono state chiuse e gli assistenti AI collegati vanno ricollegati.'));
        return $this->redirect('/admin/profile');
    }

    /** Where a step of the login leads: the code, the 2FA setup, or the panel. */
    private function afterIdentified(string $status): Response
    {
        return match ($status) {
            '2fa' => $this->redirect('/admin/login/2fa'),
            'enroll' => $this->redirect('/admin/2fa/setup'),
            default => $this->afterLogin(),
        };
    }

    private function afterLogin(): Response
    {
        return $this->redirect($this->app->afterLoginPath());
    }

    private function loginError(string $message, int $status): Response
    {
        $this->flash('error', $message);
        return $this->redirect('/admin/login');
    }

    private function back(string $message, string $path = '/admin/profile'): Response
    {
        $this->flash('error', $message);
        return $this->redirect($path);
    }

    /**
     * @param array<string,mixed> $user
     * @param \Closure(): array{0: string, 1: string} $write subject and body, written in the user's language
     */
    private function notify(array $user, \Closure $write): void
    {
        if (!$this->app->passwordReset()->available()) {
            return;
        }
        $email = (string)$user['email'];
        $site = $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME);
        [$subject, $notice] = PanelText::inLanguage(App::panelLanguageOf($user, $this->app->settings()), static function () use ($write): array {
            [$subject, $body] = $write();
            return [$subject, Email::notice(PanelText::t('Sicurezza'), $subject, 'warn', PanelText::t('Controlla che sia stato tu'), $body)];
        });
        $this->app->defer(function () use ($email, $subject, $notice, $site): void {
            $mailer = $this->app->mailer()->withTimeout(10);
            if (!$mailer->send([$email], "[$site] $subject", $notice)) {
                $this->app->logger()->warning('Google notice email failed', ['error' => $mailer->lastError()]);
            }
        });
    }
}
