<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

final class PasswordHasher
{
    private const MIN_LENGTH = 12;
    private const MAX_LENGTH = 256;

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, [
            'memory_cost' => 65536,
            'time_cost' => 3,
            'threads' => 1,
        ]);
    }

    public function verify(string $password, string $hash): bool
    {
        if ($hash === '' || strlen($password) > self::MAX_LENGTH) {
            return false;
        }
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, [
            'memory_cost' => 65536,
            'time_cost' => 3,
            'threads' => 1,
        ]);
    }

    /** Dummy verify to equalise timing when the user does not exist. */
    public function dummyVerify(string $password): void
    {
        static $dummy = null;
        $dummy ??= $this->hash('aktora-dummy-password-for-timing');
        // The result does not matter: only the time the check takes.
        if (password_verify($password, $dummy)) {
            return;
        }
    }

    /** @return list<string> validation errors (empty = valid) */
    public function validatePolicy(string $password, string $username = '', string $email = ''): array
    {
        $errors = [];
        $len = mb_strlen($password);
        if ($len < self::MIN_LENGTH) {
            $errors[] = \Aktora\I18n\PanelText::t('La password deve avere almeno {n} caratteri.', ['n' => self::MIN_LENGTH]);
        }
        if ($len > self::MAX_LENGTH) {
            $errors[] = \Aktora\I18n\PanelText::t('La password è troppo lunga.');
        }
        $lower = mb_strtolower($password);
        if ($username !== '' && str_contains($lower, mb_strtolower($username))) {
            $errors[] = \Aktora\I18n\PanelText::t('La password non può contenere il nome utente.');
        }
        if ($email !== '') {
            $local = mb_strtolower(explode('@', $email)[0]);
            if (mb_strlen($local) >= 4 && str_contains($lower, $local)) {
                $errors[] = \Aktora\I18n\PanelText::t('La password non può contenere la tua email.');
            }
        }
        if (preg_match('/^(.)\1+$/u', $password) === 1) {
            $errors[] = \Aktora\I18n\PanelText::t('La password è troppo semplice.');
        }
        $common = ['password', 'qwertyuiop', '123456789012', 'adminadmin', 'letmeinletmein', 'welcome12345'];
        foreach ($common as $c) {
            if (str_contains($lower, $c)) {
                $errors[] = \Aktora\I18n\PanelText::t('La password è troppo comune.');
                break;
            }
        }
        return $errors;
    }
}
