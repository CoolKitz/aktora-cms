<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Auth;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\I18n\PanelText;
use Aktora\Notify\Email;
use Aktora\Users\Roles;

/**
 * Signing in with a link by email, in place of the password (the code of two-factor authentication still follows).
 * Off by default; never for administrators (they sign in with a passkey). The answer to a request never says
 * whether the account exists, and the email goes out after the response. A link lasts 15 minutes, works once and
 * only in the browser that asked for it (a random value kept in that browser's session, of which the server keeps
 * a keyed hash); the email also carries a 6-digit code to type in that browser when the mail is read elsewhere.
 * Opening the link only shows a button: a mail scanner that follows links signs nobody in.
 */
final class LoginLink
{
    public const TTL = 900;
    public const CODE_TRIES = 5;
    private const IP_MAX = 5;
    private const USER_MAX = 3;
    private const WINDOW = 3600;
    private const CODE_IP_MAX = 20;
    /** The session key of the browser's own random value. */
    private const BROWSER = 'login_link_browser';

    public function __construct(private App $app)
    {
    }

    /** Needs a working mail server and the site address (the link is built on it, never on the Host header). */
    public function available(): bool
    {
        return $this->app->passwordReset()->available();
    }

    public function enabled(): bool
    {
        return $this->available() && $this->app->settings()->get('login_link_enabled', '0') === '1';
    }

    /** @param array<string,mixed> $user */
    public function allowedFor(array $user): bool
    {
        $role = (string)$user['role'];
        return $user['status'] === 'active' && $role !== Roles::ADMIN && !$this->app->auth()->requiresPasskey($role);
    }

    /** A request from the sign-in page. Always silent about the outcome. */
    public function request(string $login, Request $request): void
    {
        // Every request leaves the same mark in the session, whether or not the account exists.
        $browser = $this->browserHash(true);
        $limiter = $this->app->limiter();
        if (!$this->enabled() || $limiter->retryAfter('login-link-ip', $request->ip, self::IP_MAX, self::WINDOW, self::WINDOW) > 0) {
            return;
        }
        $limiter->hit('login-link-ip', $request->ip, self::WINDOW);
        $login = trim($login);
        $user = $login !== '' ? $this->app->users()->findByLogin($login) : null;
        if ($user === null || $user['status'] !== 'active') {
            $this->app->audit()->record(null, 'login_link.unknown', 'user', mb_substr($login, 0, 100), $request->ip, $request->userAgent());
            $this->decoy();
            return;
        }
        $id = (int)$user['id'];
        if ($limiter->used('login-link-user', (string)$id, self::WINDOW) >= self::USER_MAX) {
            $this->app->audit()->record($id, 'login_link.throttled', 'user', (string)$id, $request->ip, $request->userAgent());
            $this->decoy();
            return;
        }
        $limiter->consume('login-link-user', (string)$id, 1, self::WINDOW);
        if (!$this->allowedFor($user)) {
            // The owner (not the requester) learns why nothing came. The same database work as a link, no row left.
            $this->app->audit()->record($id, 'login_link.refused', 'user', (string)$id, $request->ip, $request->userAgent(), ['reason' => 'administrator']);
            $this->decoy();
            $this->send($user, static fn(): array => [PanelText::t('Accesso con link non disponibile'), Email::notice(
                PanelText::t('Sicurezza'),
                PanelText::t('Accesso con link non disponibile'),
                'warn',
                PanelText::t('Richiesta non eseguita'),
                PanelText::t('Qualcuno ha chiesto un link per entrare nel pannello con il tuo account (utente {username}).', ['username' => (string)$user['username']]) . "\n\n"
                . PanelText::t('Gli amministratori non possono entrare con un link via email: usa la tua passkey, oppure la password.') . "\n\n"
                . PanelText::t('Se non sei stato tu, non devi fare nulla.')
            )]);
            return;
        }
        [$token, $code] = $this->issue($id, $browser);
        $this->app->audit()->record($id, 'login_link.sent', 'user', (string)$id, $request->ip, $request->userAgent());
        $this->send($user, fn(): array => [PanelText::t('Il tuo link per accedere'), $this->linkEmail($user, $token, $code)]);
    }

    /** @param array<string,mixed> $user */
    private function linkEmail(array $user, string $token, string $code): Email
    {
        $site = $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME);
        $link = $this->app->panelLink('/admin/login/link/' . $token);
        $email = (new Email(PanelText::t('Sicurezza'), PanelText::t('Accedi al pannello')))
            ->status('warn', PanelText::t('Il link scade tra 15 minuti'))
            ->para(PanelText::t('Hai chiesto di entrare nel pannello di {site} senza password.', ['site' => $site]))
            ->facts([[PanelText::t('Utente'), (string)$user['username']], [PanelText::t('Codice'), substr($code, 0, 3) . ' ' . substr($code, 3)], [PanelText::t('Valido per'), PanelText::t('15 minuti, una volta sola')]])
            ->button(PanelText::t('Accedi'), $link, '', '', true)
            ->note(PanelText::t('Il link funziona solo nel browser in cui hai chiesto l\'accesso. Se leggi questa email su un altro dispositivo, scrivi il codice nella pagina rimasta aperta su quel browser.'))
            ->note(PanelText::t('Se non hai chiesto nulla, ignora questa email: senza il link o il codice nessuno entra.'));
        if ((int)$user['totp_enabled'] === 1) {
            $email->note(PanelText::t('Dopo il link ti verrà chiesto il codice della verifica in due passaggi.'));
        }
        return $email;
    }

    /**
     * What a link (kept in the session after it was opened) allows in this browser: 'ok' with the user, 'elsewhere'
     * when it is valid but was asked for in another browser, 'invalid' when expired, used or unknown.
     * @return array{status: string, user?: array<string,mixed>}
     */
    public function check(string $token): array
    {
        $row = self::wellFormed($token) ? $this->byToken($this->mac('link', $token)) : null;
        $user = $row !== null ? $this->app->users()->find((int)$row['user_id']) : null;
        if ($row === null || $user === null || !$this->enabled() || !$this->allowedFor($user)) {
            return ['status' => 'invalid'];
        }
        $browser = $this->browserHash(false);
        if ($browser === null || !hash_equals((string)$row['browser_hash'], $browser)) {
            return ['status' => 'elsewhere'];
        }
        return ['status' => 'ok', 'user' => $user];
    }

    /**
     * Spends the link opened in this browser and returns its user, or null.
     * @return array<string,mixed>|null
     */
    public function useLink(string $token, Request $request): ?array
    {
        $check = $this->check($token);
        if ($check['status'] !== 'ok' || !isset($check['user'])) {
            return null;
        }
        // Spent by the same statement that checks it: two submissions cannot both sign in.
        $db = $this->app->db();
        if ($db->run('DELETE FROM {login_links} WHERE token_hash = ? AND browser_hash = ? AND expires_at > ?', [$this->mac('link', $token), (string)$this->browserHash(false), $db->now()])->rowCount() !== 1) {
            return null;
        }
        $this->app->audit()->record((int)$check['user']['id'], 'login_link.used', 'user', (string)$check['user']['id'], $request->ip, $request->userAgent(), ['by' => 'link']);
        return $check['user'];
    }

    /**
     * The code from the email, typed in the browser that asked: the newest link of this browser, five tries.
     * @return array{status: string, user?: array<string,mixed>} ok, invalid, expired (no link left), locked
     */
    public function useCode(string $code, Request $request): array
    {
        $limiter = $this->app->limiter();
        if ($limiter->retryAfter('login-link-code', $request->ip, self::CODE_IP_MAX, self::WINDOW, self::WINDOW) > 0) {
            return ['status' => 'locked'];
        }
        $browser = $this->browserHash(false);
        $db = $this->app->db();
        $row = $browser !== null ? $this->newestFor($browser) : null;
        if ($row === null) {
            $limiter->hit('login-link-code', $request->ip, self::WINDOW);
            return ['status' => 'expired'];
        }
        $code = preg_replace('/\D+/', '', $code) ?? '';
        // Each try is counted before it is checked; the fifth wrong one ends the link.
        $db->run('UPDATE {login_links} SET attempts = attempts + 1 WHERE token_hash = ?', [(string)$row['token_hash']]);
        $user = $this->app->users()->find((int)$row['user_id']);
        $right = strlen($code) === 6 && hash_equals((string)$row['code_hash'], $this->mac('code', (string)$row['token_hash'] . '|' . $code));
        if (!$right || $user === null || !$this->enabled() || !$this->allowedFor($user)) {
            $limiter->hit('login-link-code', $request->ip, self::WINDOW);
            $db->run('DELETE FROM {login_links} WHERE token_hash = ? AND attempts >= ?', [(string)$row['token_hash'], self::CODE_TRIES]);
            $this->app->audit()->record((int)$row['user_id'], 'login_link.code_failed', 'user', (string)$row['user_id'], $request->ip, $request->userAgent());
            return ['status' => 'invalid'];
        }
        if ($db->run('DELETE FROM {login_links} WHERE token_hash = ? AND attempts <= ? AND expires_at > ?', [(string)$row['token_hash'], self::CODE_TRIES, $db->now()])->rowCount() !== 1) {
            return ['status' => 'invalid'];
        }
        $this->app->audit()->record((int)$user['id'], 'login_link.used', 'user', (string)$user['id'], $request->ip, $request->userAgent(), ['by' => 'code']);
        return ['status' => 'ok', 'user' => $user];
    }

    public function purge(): void
    {
        $this->app->db()->run('DELETE FROM {login_links} WHERE expires_at < ?', [$this->app->db()->now()]);
    }

    public static function wellFormed(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
    }

    /** @return array<string,mixed>|null the still valid link with this hash */
    private function byToken(string $hash): ?array
    {
        $db = $this->app->db();
        return $db->fetch('SELECT * FROM {login_links} WHERE token_hash = ? AND expires_at > ?', [$hash, $db->now()]);
    }

    /** @return array<string,mixed>|null the newest still valid link asked for by this browser */
    private function newestFor(string $browser): ?array
    {
        $db = $this->app->db();
        return $db->fetch('SELECT * FROM {login_links} WHERE browser_hash = ? AND expires_at > ? ORDER BY created_at DESC LIMIT 1', [$browser, $db->now()]);
    }

    /** @return array{0: string, 1: string} the link token and the code, of which only keyed hashes are stored */
    private function issue(int $userId, string $browser): array
    {
        $db = $this->app->db();
        // Only the newest link of an account works.
        $db->run('DELETE FROM {login_links} WHERE user_id = ?', [$userId]);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $hash = $this->mac('link', $token);
        $db->insert('login_links', [
            'token_hash' => $hash, 'user_id' => $userId, 'browser_hash' => $browser,
            'code_hash' => $this->mac('code', $hash . '|' . $code), 'attempts' => 0,
            'created_at' => $db->now(), 'expires_at' => gmdate('Y-m-d H:i:s', time() + self::TTL),
        ]);
        return [$token, $code];
    }

    /**
     * The same database work as issuing a link, for nobody: a request for an unknown account takes as long and
     * leaves the same deferred work as one for a real account.
     */
    private function decoy(): void
    {
        $db = $this->app->db();
        $hash = $this->mac('link', bin2hex(random_bytes(16)));
        $db->run('DELETE FROM {login_links} WHERE user_id = 0');
        $db->insert('login_links', ['token_hash' => $hash, 'user_id' => 0, 'browser_hash' => '', 'code_hash' => '', 'attempts' => 0, 'created_at' => $db->now(), 'expires_at' => $db->now()]);
        $db->run('DELETE FROM {login_links} WHERE token_hash = ?', [$hash]);
        // The email a real request prepares, for nobody (built and dropped).
        $this->linkEmail(['username' => 'utente', 'totp_enabled' => 0], rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='), '000000')->text();
        $this->app->defer(static function (): void {
        });
    }

    /** The keyed hash of this browser's random value, made when $create and missing. */
    private function browserHash(bool $create): ?string
    {
        $session = $this->app->session();
        $value = $session->get(self::BROWSER);
        if (!is_string($value) || strlen($value) !== 64) {
            if (!$create) {
                return null;
            }
            $value = bin2hex(random_bytes(32));
            $session->set(self::BROWSER, $value);
        }
        return $this->mac('browser', $value);
    }

    private function mac(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $purpose . '|' . $value, (string)($this->app->config()['app_key'] ?? ''));
    }

    /**
     * @param array<string,mixed> $user
     * @param \Closure(): array{0: string, 1: Email} $write subject and email, written in the user's language
     */
    private function send(array $user, \Closure $write): void
    {
        [$subject, $body] = PanelText::inLanguage(App::panelLanguageOf($user, $this->app->settings()), $write);
        $email = (string)$user['email'];
        $site = $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME);
        $this->app->defer(function () use ($email, $subject, $body, $site): void {
            $mailer = $this->app->mailer()->withTimeout(10);
            if (!$mailer->send([$email], "[$site] $subject", $body)) {
                $this->app->logger()->warning('Login link email failed', ['error' => $mailer->lastError()]);
            }
        });
    }
}
