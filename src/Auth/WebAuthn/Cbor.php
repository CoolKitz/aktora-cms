<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Auth\WebAuthn;

use Aktora\I18n\PanelText;

/**
 * The part of CBOR (RFC 8949) that WebAuthn uses: unsigned and negative integers, byte and text strings, arrays,
 * maps, true/false/null. Definite lengths only, a depth and size limit, nothing else: anything unexpected is an
 * error, never a guess.
 */
final class Cbor
{
    private const MAX_DEPTH = 8;
    private const MAX_ITEMS = 256;

    private int $pos = 0;

    private function __construct(private string $data)
    {
    }

    /**
     * Decodes one item; $used tells how many bytes it took (authenticator data carries more after the key).
     * @param-out int $used
     */
    public static function decode(string $data, mixed &$used = 0): mixed
    {
        $c = new self($data);
        $value = $c->item(0);
        $used = $c->pos;
        return $value;
    }

    /** Decodes one item that must fill $data exactly. */
    public static function decodeAll(string $data): mixed
    {
        $value = self::decode($data, $used);
        if ($used !== strlen($data)) {
            throw new WebAuthnException(PanelText::t('Dati CBOR con byte in più.'));
        }
        return $value;
    }

    private function take(int $n): string
    {
        if ($n < 0 || $this->pos + $n > strlen($this->data)) {
            throw new WebAuthnException(PanelText::t('Dati CBOR troncati.'));
        }
        $out = substr($this->data, $this->pos, $n);
        $this->pos += $n;
        return $out;
    }

    private function length(int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        $bytes = match ($info) {
            24 => 1, 25 => 2, 26 => 4, 27 => 8,
            default => throw new WebAuthnException(PanelText::t('Lunghezza CBOR non ammessa.')),
        };
        $value = 0;
        foreach (str_split($this->take($bytes)) as $b) {
            if ($value > (PHP_INT_MAX >> 8)) {
                throw new WebAuthnException(PanelText::t('Numero CBOR troppo grande.'));
            }
            $value = ($value << 8) | ord($b);
        }
        return $value;
    }

    private function item(int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new WebAuthnException(PanelText::t('Dati CBOR troppo annidati.'));
        }
        $head = ord($this->take(1));
        $major = $head >> 5;
        $info = $head & 0x1f;
        if ($info === 31) {
            throw new WebAuthnException(PanelText::t('Lunghezze CBOR indefinite non ammesse.'));
        }
        switch ($major) {
            case 0:
                return $this->length($info);
            case 1:
                return -1 - $this->length($info);
            case 2:
                return new CborBytes($this->take($this->length($info)));
            case 3:
                $text = $this->take($this->length($info));
                if (!mb_check_encoding($text, 'UTF-8')) {
                    throw new WebAuthnException(PanelText::t('Testo CBOR non valido.'));
                }
                return $text;
            case 4:
                $n = $this->length($info);
                if ($n > self::MAX_ITEMS) {
                    throw new WebAuthnException(PanelText::t('Troppi elementi CBOR.'));
                }
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = $this->item($depth + 1);
                }
                return $out;
            case 5:
                $n = $this->length($info);
                if ($n > self::MAX_ITEMS) {
                    throw new WebAuthnException(PanelText::t('Troppi elementi CBOR.'));
                }
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $key = $this->item($depth + 1);
                    if (!is_int($key) && !is_string($key)) {
                        throw new WebAuthnException(PanelText::t('Chiave CBOR non ammessa.'));
                    }
                    if (array_key_exists($key, $out)) {
                        throw new WebAuthnException(PanelText::t('Chiave CBOR ripetuta.'));
                    }
                    $out[$key] = $this->item($depth + 1);
                }
                return $out;
            case 7:
                return match ($info) {
                    20 => false, 21 => true, 22 => null,
                    default => throw new WebAuthnException(PanelText::t('Valore CBOR non ammesso.')),
                };
            default:
                throw new WebAuthnException(PanelText::t('Tipo CBOR non ammesso.'));
        }
    }
}
