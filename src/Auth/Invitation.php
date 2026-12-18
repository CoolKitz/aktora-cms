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
 * Invitations: a user created by an administrator without a password receives an email with a link (7 days,
 * single use, only the newest works). The link proves the mailbox is theirs: on its page they set a password,
 * link their Google account, or both. Administrators then set up two-factor authentication as on any first login.
 */
final class Invitation
{
    public const TTL = 7 * 86400;
    private const SEND_MAX = 5;
    private const WINDOW = 3600;

    public function __construct(private App $app)
    {
    }

    /** Same requirements as the password reset: a working mail server and the site address for the link. */
    public function available(): bool
    {
        return $this->app->passwordReset()->available();
    }

    /**
     * Whether the user still has to accept: no password and no Google account yet.
     * @param array<string,mixed> $user
     */
    public static function pending(array $user): bool
    {
        return (int)($user['has_password'] ?? 1) === 0 && ($user['google_sub'] ?? null) === null;
    }

    public function canSendTo(int $userId): bool
    {
        return $this->app->limiter()->used('invite-user', (string)$userId, self::WINDOW) < self::SEND_MAX;
    }

    /** @param array<string,mixed> $user */
    public function send(array $user, ?int $by, Request $request): void
    {
        $db = $this->app->db();
        $id = (int)$user['id'];
        $this->app->limiter()->consume('invite-user', (string)$id, 1, self::WINDOW);
        $db->run('DELETE FROM {user_invites} WHERE user_id = ? AND used_at IS NULL', [$id]);
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $db->insert('user_invites', [
            'token_hash' => hash('sha256', $token), 'user_id' => $id, 'created_by' => $by,
            'created_at' => $db->now(), 'expires_at' => gmdate('Y-m-d H:i:s', time() + self::TTL),
        ]);
        $site = $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME);
        $link = $this->app->panelLink('/admin/invito/' . $token);
        $google = $this->app->googleLogin()->configured();
        $twoStep = $this->app->auth()->requires2fa((string)$user['role']);
        // The user's language, or the site's for someone who has not chosen yet.
        [$subject, $body] = PanelText::inLanguage(\Aktora\Core\App::panelLanguageOf($user, $this->app->settings()), static function () use ($site, $google, $user, $link, $twoStep): array {
            $body = (new Email(PanelText::t('Invito'), PanelText::t('Sei stato invitato nel pannello di {site}', ['site' => $site])))
                ->status('info', PanelText::t('Il link vale 7 giorni'))
                ->para($google
                    ? PanelText::t('Apri il link entro 7 giorni (funziona una volta sola) per scegliere una password o collegare il tuo account Google.')
                    : PanelText::t('Apri il link entro 7 giorni (funziona una volta sola) per scegliere la tua password.'))
                ->facts([[PanelText::t('Utente'), (string)$user['username']], [PanelText::t('Valido per'), PanelText::t('7 giorni, una volta sola')]])
                ->button(PanelText::t('Accetta l\'invito'), $link, '', '', true);
            if ($twoStep) {
                $body->note(PanelText::t('Al primo accesso ti verrà chiesto di attivare la verifica in due passaggi con un\'app di autenticazione.'));
            }
            $body->note(PanelText::t('Se non aspettavi questo invito, ignora l\'email.'));
            return ['[' . $site . '] ' . PanelText::t('Invito al pannello'), $body];
        });
        $email = (string)$user['email'];
        $this->app->audit()->record($by, 'user.invite_sent', 'user', (string)$id, $request->ip, $request->userAgent());
        $this->app->defer(function () use ($email, $subject, $body): void {
            $mailer = $this->app->mailer()->withTimeout(10);
            if (!$mailer->send([$email], $subject, $body)) {
                $this->app->logger()->warning('Invitation email failed', ['error' => $mailer->lastError()]);
            }
        });
    }

    /**
     * The user a still-valid invitation belongs to (active, still without a password and without Google).
     * @return array<string,mixed>|null
     */
    public function userFor(string $token): ?array
    {
        if (!PasswordReset::wellFormed($token)) {
            return null;
        }
        $row = $this->app->db()->fetch('SELECT user_id FROM {user_invites} WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?', [hash('sha256', $token), $this->app->db()->now()]);
        $user = $row !== null ? $this->app->users()->find((int)$row['user_id']) : null;
        return $user !== null && $user['status'] === 'active' && self::pending($user) ? $user : null;
    }

    /** Spends the invitation (in the statement that checks it, so it cannot be used twice). Returns the user id. */
    public function spend(string $token): ?int
    {
        $user = $this->userFor($token);
        if ($user === null) {
            return null;
        }
        $db = $this->app->db();
        $now = $db->now();
        if ($db->run('UPDATE {user_invites} SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?', [$now, hash('sha256', $token), $now])->rowCount() !== 1) {
            return null;
        }
        $id = (int)$user['id'];
        $db->run('DELETE FROM {user_invites} WHERE user_id = ? AND used_at IS NULL', [$id]);
        return $id;
    }

    public function purge(): void
    {
        $this->app->db()->run('DELETE FROM {user_invites} WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
    }
}
