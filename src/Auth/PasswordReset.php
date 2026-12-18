<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Auth;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\I18n\PanelText;
use Aktora\Notify\Email;

/**
 * "Forgotten password" by email. The answer to a request never says whether the account exists; the email goes
 * out after the response (same timing either way). Links are single-use, last 30 minutes and are built on the
 * configured site address, never on the request's Host header (which the requester controls).
 * Two-factor authentication still applies at the next login, and an administrator without it cannot reset
 * by email: whoever reads their mailbox would own the site.
 */
final class PasswordReset
{
    public const TTL = 1800;
    private const IP_MAX = 5;
    private const USER_MAX = 3;
    private const WINDOW = 3600;

    public function __construct(private App $app)
    {
    }

    /** Needs a working mail server and a known site address for the link. */
    public function available(): bool
    {
        $s = $this->app->settings();
        return $s->get('smtp_enabled', '0') === '1' && $s->get('smtp_host', '') !== '' && $s->get('site_url', '') !== '';
    }

    /** @param array<string,mixed> $user */
    public function allowedFor(array $user): bool
    {
        return $user['status'] === 'active'
            && (!$this->app->auth()->requires2fa((string)$user['role']) || (int)$user['totp_enabled'] === 1);
    }

    /** A request from the login page. Always silent about the outcome. */
    public function request(string $login, Request $request): void
    {
        $limiter = $this->app->limiter();
        if (!$this->available() || $limiter->retryAfter('reset-ip', $request->ip, self::IP_MAX, self::WINDOW, self::WINDOW) > 0) {
            return;
        }
        $limiter->hit('reset-ip', $request->ip, self::WINDOW);
        $login = trim($login);
        $user = $login !== '' ? $this->app->users()->findByLogin($login) : null;
        if ($user === null || $user['status'] !== 'active') {
            $this->app->audit()->record(null, 'password_reset.unknown', 'user', mb_substr($login, 0, 100), $request->ip, $request->userAgent());
            $this->decoy();
            return;
        }
        $id = (int)$user['id'];
        if ($limiter->used('reset-user', (string)$id, self::WINDOW) >= self::USER_MAX) {
            $this->app->audit()->record($id, 'password_reset.throttled', 'user', (string)$id, $request->ip, $request->userAgent());
            $this->decoy();
            return;
        }
        $limiter->consume('reset-user', (string)$id, 1, self::WINDOW);
        if (!$this->allowedFor($user)) {
            // Tell the owner (not the requester) why nothing came.
            $this->app->audit()->record($id, 'password_reset.refused', 'user', (string)$id, $request->ip, $request->userAgent(), ['reason' => 'admin_without_2fa']);
            $this->mail($user, static fn(): array => [PanelText::t('Reimpostazione della password non disponibile'), 'warn', PanelText::t('Richiesta non eseguita'),
                PanelText::t('Qualcuno ha chiesto di reimpostare la password del tuo account amministratore (utente {username}).', ['username' => (string)$user['username']]) . "\n\n"
                . PanelText::t('Per sicurezza un amministratore senza verifica in due passaggi non può reimpostarla via email: chiedi a un altro amministratore di farlo dal pannello (Utenti).') . "\n\n"
                . PanelText::t('Se non sei stato tu, non devi fare nulla.') . "\n"]);
            return;
        }
        $this->sendLink($user, 'self', $request);
    }

    /**
     * Issues a link for $user and emails it after the response.
     * @param array<string,mixed> $user
     */
    public function sendLink(array $user, string $by, Request $request): void
    {
        $token = $this->issue((int)$user['id'], $by);
        $site = $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME);
        $link = $this->app->panelLink('/admin/reset/' . $token);
        $this->app->audit()->record((int)$user['id'], 'password_reset.sent', 'user', (string)$user['id'], $request->ip, $request->userAgent(), ['by' => $by]);
        [$subject, $email] = PanelText::inLanguage(App::panelLanguageOf($user, $this->app->settings()), static function () use ($by, $site, $link, $user): array {
            $email = (new Email(PanelText::t('Sicurezza'), PanelText::t('Reimposta la password')))
                ->status('warn', PanelText::t('Il link scade tra 30 minuti'))
                ->para($by === 'self'
                    ? PanelText::t('Hai chiesto di reimpostare la password del pannello di {site}.', ['site' => $site])
                    : PanelText::t('Un amministratore di {site} ti ha inviato un link per impostare una nuova password del pannello.', ['site' => $site]))
                ->facts([[PanelText::t('Utente'), (string)$user['username']], [PanelText::t('Valido per'), PanelText::t('30 minuti, una volta sola')]])
                ->button(PanelText::t('Scegli una nuova password'), $link, '', '', true)
                ->note(PanelText::t('Se non hai chiesto nulla, ignora questa email: la password resta quella di prima.'));
            if ((int)$user['totp_enabled'] === 1) {
                $email->note(PanelText::t('Al prossimo accesso ti verrà comunque chiesto il codice della verifica in due passaggi.'));
            }
            return [PanelText::t('Reimposta la password'), $email];
        });
        $this->send($user, $subject, $email);
    }

    /**
     * The account a still-valid token belongs to.
     * @return array<string,mixed>|null
     */
    public function userFor(string $token): ?array
    {
        if (!self::wellFormed($token)) {
            return null;
        }
        $row = $this->app->db()->fetch('SELECT user_id FROM {password_resets} WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?', [self::hash($token), $this->app->db()->now()]);
        if ($row === null) {
            return null;
        }
        $user = $this->app->users()->find((int)$row['user_id']);
        return $user !== null && $this->allowedFor($user) ? $user : null;
    }

    /**
     * Sets the new password if the token is still valid (and spends it). Returns the user id, or null.
     */
    public function complete(string $token, string $passwordHash): ?int
    {
        $user = $this->userFor($token);
        if ($user === null) {
            return null;
        }
        $db = $this->app->db();
        $now = $db->now();
        // Spent in the same statement that checks it: two submissions cannot both use it.
        if ($db->run('UPDATE {password_resets} SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?', [$now, self::hash($token), $now])->rowCount() !== 1) {
            return null;
        }
        $id = (int)$user['id'];
        $db->run('DELETE FROM {password_resets} WHERE user_id = ? AND used_at IS NULL', [$id]);
        $this->app->users()->update($id, ['password_hash' => $passwordHash, 'has_password' => 1, 'password_set_at' => gmdate('Y-m-d H:i:s')]);
        // Closes every session and invalidates the assistant tokens and connections opened before.
        $this->app->auth()->invalidateSessions($id);
        $this->mail($user, static fn(): array => [PanelText::t('La tua password è stata cambiata'), 'ok', PanelText::t('Password cambiata'),
            PanelText::t('La password del tuo account (utente {username}) è stata appena reimpostata con il link ricevuto via email.', ['username' => (string)$user['username']]) . "\n\n"
            . PanelText::t('Tutte le sessioni aperte sono state chiuse e gli accessi degli assistenti AI vanno ricollegati.') . "\n\n"
            . PanelText::t('Se non sei stato tu, avvisa subito un amministratore del sito.') . "\n"]);
        return $id;
    }

    /**
     * The same database work as issuing a link, for nobody: a request for an unknown account takes as long as one
     * for a real account, so timing does not reveal which accounts exist.
     */
    private function decoy(): void
    {
        $db = $this->app->db();
        $hash = self::hash(rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
        $db->run('DELETE FROM {password_resets} WHERE user_id = 0 AND used_at IS NULL');
        $db->insert('password_resets', ['token_hash' => $hash, 'user_id' => 0, 'requested_by' => 'self', 'created_at' => $db->now(), 'expires_at' => $db->now()]);
        $db->run('DELETE FROM {password_resets} WHERE token_hash = ?', [$hash]);
        // A real request leaves an email to send after the response, and on servers that cannot end a request
        // early that work changes the response headers: the decoy leaves some too, so the answer is the same.
        $this->app->defer(static function (): void {
        });
    }

    /** Whether an administrator may send another link to this user now (the same hourly cap as requests). */
    public function canSendTo(int $userId): bool
    {
        return $this->app->limiter()->used('reset-user', (string)$userId, self::WINDOW) < self::USER_MAX;
    }

    public function countSendTo(int $userId): void
    {
        $this->app->limiter()->consume('reset-user', (string)$userId, 1, self::WINDOW);
    }

    public function purge(): void
    {
        $this->app->db()->run('DELETE FROM {password_resets} WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
    }

    public static function wellFormed(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
    }

    private function issue(int $userId, string $by): string
    {
        $db = $this->app->db();
        // Only the newest link works.
        $db->run('DELETE FROM {password_resets} WHERE user_id = ? AND used_at IS NULL', [$userId]);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $db->insert('password_resets', [
            'token_hash' => self::hash($token), 'user_id' => $userId, 'requested_by' => $by === 'self' ? 'self' : 'admin',
            'created_at' => $db->now(), 'expires_at' => gmdate('Y-m-d H:i:s', time() + self::TTL),
        ]);
        return $token;
    }

    /**
     * A short account notice in the email layout, written in the user's language.
     * @param array<string,mixed> $user
     * @param \Closure(): array{0: string, 1: string, 2: string, 3: string} $text subject, tone, label, body
     */
    private function mail(array $user, \Closure $text): void
    {
        [$subject, $email] = PanelText::inLanguage(App::panelLanguageOf($user, $this->app->settings()), static function () use ($text): array {
            [$subject, $tone, $label, $body] = $text();
            return [$subject, Email::notice(PanelText::t('Sicurezza'), $subject, $tone, $label, $body)];
        });
        $this->send($user, $subject, $email);
    }

    /** @param array<string,mixed> $user */
    private function send(array $user, string $subject, Email $body): void
    {
        $email = (string)$user['email'];
        $site = $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME);
        $this->app->defer(function () use ($email, $subject, $body, $site): void {
            $mailer = $this->app->mailer()->withTimeout(10);
            if (!$mailer->send([$email], "[$site] $subject", $body)) {
                $this->app->logger()->warning('Password reset email failed', ['error' => $mailer->lastError()]);
            }
        });
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
