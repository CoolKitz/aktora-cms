<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Auth\WebAuthn;

use Aktora\I18n\PanelText;

/**
 * A passkey's public key (COSE, RFC 9053) and the signature check. Only the algorithms passkeys use and that are
 * strong: ES256 (P-256), EdDSA (Ed25519) and RS256 (RSA 2048–4096 bits). The key is kept as PEM (or, for Ed25519,
 * the raw 32 bytes in base64) and checked by OpenSSL or libsodium, never by code of ours.
 */
final class CoseKey
{
    public const ES256 = -7;
    public const EDDSA = -8;
    public const RS256 = -257;
    public const ALGORITHMS = [self::ES256, self::EDDSA, self::RS256];

    /**
     * @param array<int|string,mixed> $cose
     * @return array{alg:int, key:string}
     */
    public static function import(array $cose): array
    {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;
        $bytes = static function (mixed $v, ?int $len = null): string {
            if (!$v instanceof CborBytes || ($len !== null && strlen($v->bytes) !== $len)) {
                throw new WebAuthnException(PanelText::t('Chiave della passkey non valida.'));
            }
            return $v->bytes;
        };
        if ($alg === self::ES256 && $kty === 2 && ($cose[-1] ?? null) === 1) {
            $point = "\x04" . $bytes($cose[-2] ?? null, 32) . $bytes($cose[-3] ?? null, 32);
            $pem = self::pem(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point);
            // OpenSSL refuses a point that is not on the curve.
            if (openssl_pkey_get_public($pem) === false) {
                throw new WebAuthnException(PanelText::t('Chiave della passkey non valida.'));
            }
            return ['alg' => self::ES256, 'key' => $pem];
        }
        if ($alg === self::EDDSA && $kty === 1 && ($cose[-1] ?? null) === 6) {
            return ['alg' => self::EDDSA, 'key' => base64_encode($bytes($cose[-2] ?? null, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES))];
        }
        if ($alg === self::RS256 && $kty === 3) {
            $n = ltrim($bytes($cose[-1] ?? null), "\0");
            $e = ltrim($bytes($cose[-2] ?? null), "\0");
            $bits = strlen($n) * 8;
            // A real key has an odd modulus and an odd public exponent of at least 3 (65537 in practice): with
            // e = 1 a "signature" is the padded digest itself, which anyone could write.
            $exponent = strlen($e) <= 4 ? (int)hexdec(bin2hex($e)) : 0;
            if ($bits < 2048 || $bits > 4096 || $exponent < 3 || $exponent % 2 === 0 || (ord($n[strlen($n) - 1]) & 1) === 0) {
                throw new WebAuthnException(PanelText::t('Chiave RSA della passkey non ammessa.'));
            }
            $rsa = self::der(0x30, self::derInt($n) . self::derInt($e));
            $spki = self::der(0x30, self::der(0x30, hex2bin('06092a864886f70d0101010500')) . self::der(0x03, "\0" . $rsa));
            $pem = self::pem($spki);
            if (openssl_pkey_get_public($pem) === false) {
                throw new WebAuthnException(PanelText::t('Chiave della passkey non valida.'));
            }
            return ['alg' => self::RS256, 'key' => $pem];
        }
        throw new WebAuthnException(PanelText::t('Tipo di passkey non supportato.'));
    }

    /** Whether $signature signs $data with the stored key. */
    public static function verify(int $alg, string $key, string $data, string $signature): bool
    {
        if ($alg === self::EDDSA) {
            $raw = base64_decode($key, true);
            return is_string($raw) && strlen($raw) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
                && sodium_crypto_sign_verify_detached($signature, $data, $raw);
        }
        if ($alg !== self::ES256 && $alg !== self::RS256) {
            return false;
        }
        $public = openssl_pkey_get_public($key);
        return $public !== false && openssl_verify($data, $signature, $public, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function der(int $tag, string $content): string
    {
        $len = strlen($content);
        if ($len < 0x80) {
            return chr($tag) . chr($len) . $content;
        }
        $bytes = ltrim(pack('N', $len), "\0");
        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    private static function derInt(string $unsigned): string
    {
        // A leading zero keeps the number positive when its first bit is set.
        return self::der(0x02, (ord($unsigned[0]) & 0x80) !== 0 ? "\0" . $unsigned : $unsigned);
    }
}
