<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Auth;

use Aktora\Audit\AuditLog;
use Aktora\Core\Request;
use Aktora\Security\Crypto;
use Aktora\Security\PasswordHasher;
use Aktora\Security\RateLimiter;
use Aktora\Security\RecoveryCodes;
use Aktora\Security\SessionManager;
use Aktora\Security\Totp;
use Aktora\Users\Roles;
use Aktora\Users\UserRepository;

final class AuthService
{
    /** @var array<string,mixed>|null|false */
    private array|null|false $cachedUser = false;

    /** @param array<string,mixed> $security */
    public function __construct(
        private UserRepository $users,
        private PasswordHasher $hasher,
        private Totp $totp,
        private RecoveryCodes $recovery,
        private Crypto $crypto,
        private SessionManager $session,
        private RateLimiter $limiter,
        private AuditLog $audit,
        private array $security,
    ) {
    }

    public function refresh(): void
    {
        $this->cachedUser = false;
    }

    /** @return array<string,mixed>|null */
    public function user(): ?array
    {
        if ($this->cachedUser !== false) {
            return $this->cachedUser;
        }
        $id = $this->session->get('user_id');
        if (!is_int($id)) {
            return $this->cachedUser = null;
        }
        $user = $this->users->find($id);
        if ($user === null || $user['status'] !== 'active') {
            $this->session->remove('user_id');
            return $this->cachedUser = null;
        }
        // Password change / 2FA reset / admin edit invalidates sessions opened before it.
        $changedAt = $user['auth_changed_at'] !== null ? strtotime((string)$user['auth_changed_at'] . ' UTC') : false;
        if ($changedAt !== false && $changedAt > (int)$this->session->get('login_at', 0)) {
            $this->session->destroy();
            return $this->cachedUser = null;
        }
        if ($this->requires2fa((string)$user['role']) && !(int)$user['totp_enabled']) {
            // 2FA became mandatory after login: force enrollment.
            $this->session->remove('user_id');
            $this->session->set('pending_enroll_user_id', $id);
            return $this->cachedUser = null;
        }
        return $this->cachedUser = $user;
    }

    public function can(string $capability): bool
    {
        $u = $this->user();
        return $u !== null && Roles::can((string)$u['role'], $capability);
    }

    public function requires2fa(string $role): bool
    {
        $roles = $this->security['require_2fa_roles'] ?? ['admin'];
        return in_array($role, $roles, true);
    }

    /** Whether this role must have a passkey (security.require_passkey_roles, administrators by default). */
    public function requiresPasskey(string $role): bool
    {
        $roles = $this->security['require_passkey_roles'] ?? ['admin'];
        return is_array($roles) && in_array($role, $roles, true);
    }

    /**
     * Signed in with a passkey: the device and the fingerprint, face or PIN that unlocked it are both factors, so
     * no password and no code follow.
     * @param array<string,mixed> $user an active user whose passkey was just verified
     */
    public function loggedInWithPasskey(array $user, Request $request): void
    {
        $this->completeLogin($user, $request, 'passkey');
    }

    /**
     * Password confirmed with a passkey of the user signed in.
     * @param array<string,mixed> $user
     */
    public function reauthenticatedWithPasskey(array $user, Request $request): void
    {
        $this->grantSudo($user, $request, 'passkey');
    }

    /**
     * @return array{status:string, retry_after?:int}
     */
    public function attemptPassword(string $login, string $password, Request $request): array
    {
        $login = trim($login);
        $max = (int)($this->security['login_max_attempts'] ?? 5);
        $window = (int)($this->security['login_window'] ?? 900);
        $lockout = (int)($this->security['login_lockout'] ?? 900);

        $user = $login !== '' ? $this->users->findByLogin($login) : null;
        $throttleKey = $this->loginThrottleKey($login, $user);

        // Per-IP and per-(user, IP) limits stop brute force; the per-user limit is deliberately high so that
        // an attacker cannot lock a legitimate user out with a handful of failed attempts.
        $userIpKey = $throttleKey . '|' . $request->ip;
        $ipWait = $this->limiter->retryAfter('login-ip', $request->ip, $max * 4, $window, $lockout);
        $userIpWait = $login !== '' ? $this->limiter->retryAfter('login-user-ip', $userIpKey, $max, $window, $lockout) : 0;
        $userWait = $login !== '' ? $this->limiter->retryAfter('login-user', $throttleKey, $max * 10, $window, $lockout) : 0;
        if ($ipWait > 0 || $userIpWait > 0 || $userWait > 0) {
            $this->audit->record(null, 'login.locked', 'user', $login, $request->ip, $request->userAgent());
            return ['status' => 'locked', 'retry_after' => max($ipWait, $userIpWait, $userWait)];
        }

        $valid = $user !== null && $this->hasher->verify($password, (string)$user['password_hash']);
        if ($user === null) {
            $this->hasher->dummyVerify($password);
        }

        if ($user === null || !$valid || $user['status'] !== 'active') {
            $this->limiter->hit('login-ip', $request->ip, $window);
            if ($login !== '') {
                $this->limiter->hit('login-user-ip', $userIpKey, $window);
                $this->limiter->hit('login-user', $throttleKey, $window);
            }
            $this->audit->record($user['id'] ?? null, 'login.failed', 'user', $login, $request->ip, $request->userAgent());
            return ['status' => 'invalid'];
        }

        if ($this->hasher->needsRehash((string)$user['password_hash'])) {
            $this->users->update((int)$user['id'], ['password_hash' => $this->hasher->hash($password)]);
        }

        return ['status' => $this->identified($user, $request, 'password')];
    }

    /**
     * The identity the per-user login counters are kept under. MySQL/MariaDB compare names with an accent- and
     * case-insensitive collation, so "edïtör" finds the account "editor": keying on the typed text would give every
     * spelling of one account a counter of its own. A known account counts under the name (or address) it was found
     * by, as stored; an unknown one under the typed text lower-cased and stripped of accents, so that the spellings of
     * a name that does not exist share a counter too, exactly like those of one that does, and the throttle does not
     * tell which accounts exist. Username and email keep separate counters, as before: merging them would reveal
     * which address belongs to which name.
     * @param array<string,mixed>|null $user
     */
    private function loginThrottleKey(string $login, ?array $user): string
    {
        if ($user !== null) {
            // Usernames are ASCII without "@": a login with "@" can only have matched the email.
            return mb_strtolower(str_contains($login, '@') ? (string)$user['email'] : (string)$user['username']);
        }
        $key = mb_strtolower($login);
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($key, \Normalizer::FORM_KD);
            if (is_string($decomposed)) {
                $key = (string)preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        }
        return $key;
    }

    /**
     * The user has proved who they are (password, Google, an invitation): what follows is the same for every way
     * in — the second factor if they have it, its setup if their role requires it, otherwise the login.
     * @param array<string,mixed> $user an active user
     * @return string ok | 2fa | enroll
     */
    public function identified(array $user, Request $request, string $method): string
    {
        $this->session->regenerate();
        $this->session->remove('pending_2fa_user_id');
        $this->session->remove('pending_enroll_user_id');
        // Remembered until the login completes (after the code, or the setup of two-factor authentication).
        $this->session->set('login_first_factor', $method);

        if ((int)$user['totp_enabled'] === 1) {
            $this->session->set('pending_2fa_user_id', (int)$user['id']);
            $this->session->set('pending_at', time());
            return '2fa';
        }
        if ($this->requires2fa((string)$user['role'])) {
            $this->session->set('pending_enroll_user_id', (int)$user['id']);
            $this->session->set('pending_at', time());
            return 'enroll';
        }
        $this->completeLogin($user, $request, $method);
        return 'ok';
    }

    /** @return array<string,mixed>|null */
    public function pendingUser(string $kind): ?array
    {
        $key = $kind === 'enroll' ? 'pending_enroll_user_id' : 'pending_2fa_user_id';
        $id = $this->session->get($key);
        $at = (int)$this->session->get('pending_at', 0);
        if (!is_int($id) || time() - $at > 600) {
            $this->session->remove($key);
            return null;
        }
        $user = $this->users->find($id);
        if ($user === null || $user['status'] !== 'active') {
            $this->session->remove($key);
            return null;
        }
        return $user;
    }

    /** @return array{status:string, retry_after?:int} */
    public function verifyTotp(string $code, Request $request): array
    {
        $user = $this->pendingUser('2fa');
        if ($user === null) {
            return ['status' => 'expired'];
        }
        $id = (int)$user['id'];
        $wait = $this->limiter->retryAfter('totp', (string)$id, 6, 300, 600);
        if ($wait > 0) {
            return ['status' => 'locked', 'retry_after' => $wait];
        }
        $secret = $this->crypto->decrypt((string)$user['totp_secret']);
        $lastStep = $user['totp_last_step'] !== null ? (int)$user['totp_last_step'] : null;
        $step = $this->totp->verify($secret, $code, null, $lastStep);
        if ($step === null) {
            $this->limiter->hit('totp', (string)$id, 300);
            $this->audit->record($id, 'login.2fa_failed', 'user', (string)$id, $request->ip, $request->userAgent());
            return ['status' => 'invalid'];
        }
        $this->users->update($id, ['totp_last_step' => $step]);
        $this->limiter->clear('totp', (string)$id);
        $this->completeLogin($user, $request, 'totp');
        return ['status' => 'ok'];
    }

    /** @return array{status:string, retry_after?:int, remaining?:int} */
    public function verifyRecoveryCode(string $code, Request $request): array
    {
        $user = $this->pendingUser('2fa');
        if ($user === null) {
            return ['status' => 'expired'];
        }
        $id = (int)$user['id'];
        $wait = $this->limiter->retryAfter('totp', (string)$id, 6, 300, 600);
        if ($wait > 0) {
            return ['status' => 'locked', 'retry_after' => $wait];
        }
        $hashes = json_decode((string)($user['recovery_codes'] ?? '[]'), true);
        $remaining = is_array($hashes) ? $this->recovery->consume($hashes, $code) : null;
        if ($remaining === null) {
            $this->limiter->hit('totp', (string)$id, 300);
            $this->audit->record($id, 'login.recovery_failed', 'user', (string)$id, $request->ip, $request->userAgent());
            return ['status' => 'invalid'];
        }
        $this->users->update($id, ['recovery_codes' => json_encode($remaining)]);
        $this->limiter->clear('totp', (string)$id);
        $this->completeLogin($user, $request, 'recovery');
        $this->audit->record($id, 'login.recovery_used', 'user', (string)$id, $request->ip, $request->userAgent(), ['remaining' => count($remaining)]);
        return ['status' => 'ok', 'remaining' => count($remaining)];
    }

    /** @return array<string,mixed>|null user allowed to enroll (pending or logged in) */
    public function enrollmentUser(): ?array
    {
        return $this->user() ?? $this->pendingUser('enroll');
    }

    /** @return array{secret:string, uri:string} */
    public function beginEnrollment(string $account, string $issuer): array
    {
        $secret = $this->session->get('enroll_secret');
        if (!is_string($secret) || $secret === '') {
            $secret = $this->totp->generateSecret();
            $this->session->set('enroll_secret', $secret);
        }
        return ['secret' => $secret, 'uri' => $this->totp->provisioningUri($secret, $account, $issuer)];
    }

    /** @return list<string>|null recovery codes on success */
    public function completeEnrollment(string $code, Request $request): ?array
    {
        $user = $this->enrollmentUser();
        $secret = $this->session->get('enroll_secret');
        if ($user === null || !is_string($secret) || $secret === '') {
            return null;
        }
        $id = (int)$user['id'];
        $wait = $this->limiter->retryAfter('totp', (string)$id, 6, 300, 600);
        if ($wait > 0) {
            return null;
        }
        $step = $this->totp->verify($secret, $code);
        if ($step === null) {
            $this->limiter->hit('totp', (string)$id, 300);
            return null;
        }
        $codes = $this->recovery->generate();
        $this->users->update($id, [
            'totp_secret' => $this->crypto->encrypt($secret),
            'totp_enabled' => 1,
            'totp_last_step' => $step,
            'recovery_codes' => json_encode($this->recovery->hashAll($codes)),
        ]);
        $this->session->remove('enroll_secret');
        $this->limiter->clear('totp', (string)$id);
        $this->audit->record($id, 'user.2fa_enabled', 'user', (string)$id, $request->ip, $request->userAgent());
        if ($this->user() === null) {
            $user = $this->users->find($id) ?? $user;
            $this->completeLogin($user, $request, 'enroll');
        }
        return $codes;
    }

    /** @param array<string,mixed> $user */
    private function completeLogin(array $user, Request $request, string $method): void
    {
        $first = $this->session->get('login_first_factor');
        $this->session->regenerate();
        $this->session->remove('pending_2fa_user_id');
        $this->session->remove('pending_enroll_user_id');
        $this->session->remove('pending_at');
        $this->session->remove('login_first_factor');
        $this->session->set('user_id', (int)$user['id']);
        $this->session->set('login_at', time());
        // A login counts as a recent confirmation, except with a link by email: reading a mailbox is not knowing the
        // password, and must not be enough to add a passkey, link a Google account or approve an assistant.
        $this->session->set('sudo_until', $method === 'email_link' || $first === 'email_link' ? 0 : time() + self::SUDO_SECONDS);
        foreach ([(string)$user['username'], (string)$user['email']] as $login) {
            $this->limiter->clear('login-user', $login);
            $this->limiter->clear('login-user-ip', $login . '|' . $request->ip);
        }
        $this->users->update((int)$user['id'], ['last_login_at' => gmdate('Y-m-d H:i:s')]);
        $this->cachedUser = false;
        $this->audit->record((int)$user['id'], 'login.success', 'user', (string)$user['id'], $request->ip, $request->userAgent(), ['method' => $method]);
    }

    public function logout(Request $request): void
    {
        $u = $this->user();
        if ($u !== null) {
            $this->audit->record((int)$u['id'], 'logout', 'user', (string)$u['id'], $request->ip, $request->userAgent());
        }
        $this->session->destroy();
        $this->cachedUser = false;
    }

    public function resetTotp(int $userId): void
    {
        $this->users->update($userId, ['totp_secret' => null, 'totp_enabled' => 0, 'totp_last_step' => null, 'recovery_codes' => null]);
        $this->invalidateSessions($userId);
    }

    /** @var (\Closure(int): void)|null told after the credentials of a user changed (App: the passkeys reminder) */
    private ?\Closure $credentialsChanged = null;

    /** @param \Closure(int): void $then */
    public function onCredentialsChanged(\Closure $then): void
    {
        $this->credentialsChanged = $then;
    }

    /**
     * Marks all existing sessions of the user as stale (except the current one, which is refreshed). $credentials:
     * the way in changed (password, code, Google), so the user is told which passkeys still sign in; false for a
     * suspension or a new role, where that message would not be true or not useful.
     */
    public function invalidateSessions(int $userId, bool $credentials = true): void
    {
        $this->users->update($userId, ['auth_changed_at' => gmdate('Y-m-d H:i:s')]);
        // A "forgotten password" link sent before no longer applies to these credentials.
        $this->users->forgetPasswordResets($userId);
        $current = $this->session->get('user_id');
        if ($current === $userId) {
            $this->session->set('login_at', time() + 1);
        }
        $this->cachedUser = false;
        if ($credentials && $this->credentialsChanged !== null) {
            ($this->credentialsChanged)($userId);
        }
    }

    // ---- sudo mode: recent password confirmation for sensitive actions ----

    public const SUDO_SECONDS = 300;

    public function hasSudo(): bool
    {
        return $this->user() !== null && (int)$this->session->get('sudo_until', 0) > time();
    }

    /** @return array{status:string, retry_after?:int} */
    public function reauthenticate(string $password, Request $request): array
    {
        $user = $this->user();
        if ($user === null) {
            return ['status' => 'expired'];
        }
        $id = (string)$user['id'];
        $wait = $this->limiter->retryAfter('reauth', $id, 5, 900, 900);
        if ($wait > 0) {
            return ['status' => 'locked', 'retry_after' => $wait];
        }
        if (!$this->hasher->verify($password, (string)$user['password_hash'])) {
            $this->limiter->hit('reauth', $id, 900);
            $this->audit->record((int)$user['id'], 'reauth.failed', 'user', $id, $request->ip, $request->userAgent());
            return ['status' => 'invalid'];
        }
        $this->limiter->clear('reauth', $id);
        $this->grantSudo($user, $request, 'password');
        return ['status' => 'ok'];
    }

    /**
     * Confirmation through Google (the linked account came back). Google cannot be asked for a fresh sign-in, so
     * with two-factor authentication the code is asked too, as at login.
     * @param array<string,mixed> $user the logged-in user, whose google_sub matched
     * @return string ok | totp
     */
    public function reauthenticatedWithGoogle(array $user, Request $request): string
    {
        if ((int)$user['totp_enabled'] === 1) {
            $this->session->set('reauth_google_at', time());
            return 'totp';
        }
        $this->grantSudo($user, $request, 'google');
        return 'ok';
    }

    /** Whether the Google step of a confirmation was done in the last 5 minutes and only the code is missing. */
    public function awaitingReauthCode(): bool
    {
        return $this->user() !== null && time() - (int)$this->session->get('reauth_google_at', 0) <= self::SUDO_SECONDS;
    }

    /** @return array{status:string, retry_after?:int} */
    public function reauthenticateCode(string $code, Request $request): array
    {
        $user = $this->user();
        if ($user === null || !$this->awaitingReauthCode()) {
            return ['status' => 'expired'];
        }
        $id = (string)$user['id'];
        $wait = $this->limiter->retryAfter('reauth', $id, 5, 900, 900);
        if ($wait > 0) {
            return ['status' => 'locked', 'retry_after' => $wait];
        }
        $lastStep = $user['totp_last_step'] !== null ? (int)$user['totp_last_step'] : null;
        $step = $this->totp->verify($this->crypto->decrypt((string)$user['totp_secret']), $code, null, $lastStep);
        if ($step === null) {
            $this->limiter->hit('reauth', $id, 900);
            $this->audit->record((int)$user['id'], 'reauth.failed', 'user', $id, $request->ip, $request->userAgent(), ['method' => 'google+totp']);
            return ['status' => 'invalid'];
        }
        $this->users->update((int)$user['id'], ['totp_last_step' => $step]);
        $this->limiter->clear('reauth', $id);
        $this->session->remove('reauth_google_at');
        $this->grantSudo($user, $request, 'google+totp');
        return ['status' => 'ok'];
    }

    /** @param array<string,mixed> $user */
    private function grantSudo(array $user, Request $request, string $method): void
    {
        $this->session->regenerate();
        $this->session->set('sudo_until', time() + self::SUDO_SECONDS);
        $this->audit->record((int)$user['id'], 'reauth.success', 'user', (string)$user['id'], $request->ip, $request->userAgent(), ['method' => $method]);
    }
}
