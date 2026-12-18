<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Auth\WebAuthn;

use Aktora\I18n\PanelText;

/**
 * The checks of the two passkey ceremonies (W3C WebAuthn Level 2), with no state of its own: the caller keeps the
 * one-time challenge and the stored keys. Every check is strict: the browser's own data must name this ceremony,
 * this challenge and this exact origin; the authenticator data must be for this site (hash of the RP ID) and say
 * that the person was present and verified (fingerprint, face, PIN); the signature must hold with the stored key.
 * Attestation (who made the device) is not checked: the site asks for none, and a CMS does not need it.
 */
final class WebAuthn
{
    private const FLAG_UP = 0x01;
    private const FLAG_UV = 0x04;
    private const FLAG_BE = 0x08;
    private const FLAG_BS = 0x10;
    private const FLAG_AT = 0x40;
    private const FLAG_ED = 0x80;
    private const MAX_CLIENT_DATA = 4096;
    private const MAX_CREDENTIAL_ID = 1023;

    /**
     * A new passkey: what to keep of it.
     * @return array{id:string, alg:int, key:string, count:int, backup_eligible:bool, backed_up:bool}
     */
    public static function register(string $clientDataJson, string $attestationObject, string $challenge, string $origin, string $rpId): array
    {
        self::clientData($clientDataJson, 'webauthn.create', $challenge, $origin);
        if (strlen($attestationObject) > 16384) {
            throw new WebAuthnException(PanelText::t('Dati della passkey troppo grandi.'));
        }
        $att = Cbor::decodeAll($attestationObject);
        if (!is_array($att) || !is_string($att['fmt'] ?? null) || !is_array($att['attStmt'] ?? null) || !($att['authData'] ?? null) instanceof CborBytes) {
            throw new WebAuthnException(PanelText::t('Dati della passkey non validi.'));
        }
        $auth = self::authData($att['authData']->bytes, $rpId, true);
        return [
            'id' => (string)$auth['credential_id'],
            'alg' => (int)$auth['alg'],
            'key' => (string)$auth['key'],
            'count' => $auth['count'],
            'backup_eligible' => $auth['be'],
            'backed_up' => $auth['bs'],
        ];
    }

    /**
     * A sign-in with a stored passkey: its new signature counter. A counter that does not grow (when the device
     * keeps one) means a copied key: refused.
     */
    public static function assert(string $clientDataJson, string $authenticatorData, string $signature, string $challenge, string $origin, string $rpId, int $alg, string $key, int $storedCount): int
    {
        self::clientData($clientDataJson, 'webauthn.get', $challenge, $origin);
        $auth = self::authData($authenticatorData, $rpId, false);
        if (!CoseKey::verify($alg, $key, $authenticatorData . hash('sha256', $clientDataJson, true), $signature)) {
            throw new WebAuthnException(PanelText::t('Firma della passkey non valida.'));
        }
        if (($auth['count'] !== 0 || $storedCount !== 0) && $auth['count'] <= $storedCount) {
            throw new WebAuthnException(PanelText::t('Contatore della passkey non cresciuto: possibile copia della chiave.'));
        }
        return $auth['count'];
    }

    private static function clientData(string $json, string $type, string $challenge, string $origin): void
    {
        if ($json === '' || strlen($json) > self::MAX_CLIENT_DATA) {
            throw new WebAuthnException(PanelText::t('Dati del browser non validi.'));
        }
        $c = json_decode($json, true);
        if (!is_array($c) || ($c['type'] ?? null) !== $type) {
            throw new WebAuthnException(PanelText::t('Dati del browser non validi.'));
        }
        if (!is_string($c['challenge'] ?? null) || !hash_equals(self::b64url($challenge), $c['challenge'])) {
            throw new WebAuthnException(PanelText::t('Richiesta scaduta o già usata.'));
        }
        if (!is_string($c['origin'] ?? null) || !hash_equals($origin, $c['origin'])) {
            throw new WebAuthnException(PanelText::t('Passkey usata da un altro indirizzo.'));
        }
        if (($c['crossOrigin'] ?? false) !== false) {
            throw new WebAuthnException(PanelText::t('Passkey usata dentro un altro sito.'));
        }
    }

    /**
     * @return array{count:int, be:bool, bs:bool, credential_id?:string, alg?:int, key?:string}
     */
    private static function authData(string $data, string $rpId, bool $attested): array
    {
        if (strlen($data) < 37) {
            throw new WebAuthnException(PanelText::t('Dati della passkey troppo corti.'));
        }
        if (!hash_equals(hash('sha256', $rpId, true), substr($data, 0, 32))) {
            throw new WebAuthnException(PanelText::t('Passkey di un altro sito.'));
        }
        $flags = ord($data[32]);
        if (($flags & self::FLAG_UP) === 0 || ($flags & self::FLAG_UV) === 0) {
            throw new WebAuthnException(PanelText::t('La passkey non ha verificato la persona (impronta, volto o PIN).'));
        }
        if (($flags & self::FLAG_BS) !== 0 && ($flags & self::FLAG_BE) === 0) {
            throw new WebAuthnException(PanelText::t('Dati della passkey incoerenti.'));
        }
        $count = (int)unpack('N', substr($data, 33, 4))[1];
        $out = ['count' => $count, 'be' => ($flags & self::FLAG_BE) !== 0, 'bs' => ($flags & self::FLAG_BS) !== 0];
        $rest = substr($data, 37);
        if ($attested) {
            if (($flags & self::FLAG_AT) === 0 || strlen($rest) < 18) {
                throw new WebAuthnException(PanelText::t('La passkey non ha mandato la sua chiave.'));
            }
            $idLength = (int)unpack('n', substr($rest, 16, 2))[1];
            if ($idLength < 16 || $idLength > self::MAX_CREDENTIAL_ID || strlen($rest) < 18 + $idLength + 1) {
                throw new WebAuthnException(PanelText::t('Identificativo della passkey non valido.'));
            }
            $out['credential_id'] = substr($rest, 18, $idLength);
            $keyBytes = substr($rest, 18 + $idLength);
            $cose = Cbor::decode($keyBytes, $used);
            if (!is_array($cose)) {
                throw new WebAuthnException(PanelText::t('Chiave della passkey non valida.'));
            }
            $imported = CoseKey::import($cose);
            $out['alg'] = $imported['alg'];
            $out['key'] = $imported['key'];
            $rest = substr($keyBytes, $used);
        } elseif (($flags & self::FLAG_AT) !== 0) {
            throw new WebAuthnException(PanelText::t('Dati della passkey inattesi.'));
        }
        // Extensions only when announced, and then exactly one CBOR map; nothing else may follow.
        if (($flags & self::FLAG_ED) !== 0) {
            if (!is_array(Cbor::decodeAll($rest))) {
                throw new WebAuthnException(PanelText::t('Estensioni della passkey non valide.'));
            }
        } elseif ($rest !== '') {
            throw new WebAuthnException(PanelText::t('Dati della passkey con byte in più.'));
        }
        return $out;
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function fromB64url(string $text): ?string
    {
        if ($text === '' || preg_match('/^[A-Za-z0-9_-]+$/', $text) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
        return $raw === false ? null : $raw;
    }
}
