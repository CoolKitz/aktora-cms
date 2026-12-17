<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Update;

/**
 * Ed25519 signatures of the update lists (libsodium, bundled with PHP). The private key never leaves the
 * publisher's computer (tools/release.php); every installation only carries the public keys below. More than one
 * key is accepted so that a new key can be rolled out with an update signed by the old one.
 */
final class Signing
{
    /** Base64 public keys accepted for update lists. */
    public const PUBLIC_KEYS = [
        'hvGtyZbcoLmgfv0e6+nun0FzxDiiVs46dQYSKDnQrgM=',
    ];

    /** @param list<string> $publicKeys base64 */
    public static function verify(string $message, string $signatureB64, array $publicKeys): bool
    {
        $signature = base64_decode($signatureB64, true);
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        foreach ($publicKeys as $keyB64) {
            $key = base64_decode($keyB64, true);
            if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                continue;
            }
            if (sodium_crypto_sign_verify_detached($signature, $message, $key)) {
                return true;
            }
        }
        return false;
    }

    /** Used by tools/release.php and the tests: $secretKey is the 64-byte libsodium secret key. */
    public static function sign(string $message, string $secretKey): string
    {
        return base64_encode(sodium_crypto_sign_detached($message, $secretKey));
    }
}
