<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

final class RecoveryCodes
{
    /** @return list<string> plaintext codes (show once) */
    public function generate(int $count = 8): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $raw = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5, 5);
        }
        return $codes;
    }

    /**
     * @param list<string> $codes
     * @return list<string> hashes
     */
    public function hashAll(array $codes): array
    {
        return array_map(fn(string $c) => password_hash($this->normalize($c), PASSWORD_BCRYPT), $codes);
    }

    /**
     * @param list<string> $hashes
     * @return list<string>|null remaining hashes if a code matched, null otherwise
     */
    public function consume(array $hashes, string $code): ?array
    {
        $code = $this->normalize($code);
        foreach ($hashes as $i => $hash) {
            if (password_verify($code, $hash)) {
                unset($hashes[$i]);
                return array_values($hashes);
            }
        }
        return null;
    }

    private function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }
}
