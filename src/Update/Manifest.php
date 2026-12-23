<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Update;

use Aktora\I18n\PanelText;

/**
 * The signed list of versions of one channel, as served by the update server:
 * {"payload": "<JSON text>", "signature": "<base64 Ed25519 of the payload text>"}.
 * The payload is trusted only after the signature checks out, and only if it is not older than a list already seen
 * (an attacker replaying an old, validly signed list cannot hide a fix) and not past its expiry.
 */
final class Manifest
{
    public const VERSION_PATTERN = '/^(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})\z/';
    private const MAX_BYTES = 1048576;

    /** @param list<array{version:string, sha256:string, size:int, php_min:string, notes:string, released:string, listed:int}> $versions */
    private function __construct(public readonly string $channel, public readonly int $generated, public readonly int $expires, public readonly array $versions)
    {
    }

    /** @param list<string> $publicKeys */
    public static function parse(string $body, array $publicKeys, string $channel, int $now, int $notBefore = 0): self
    {
        if (strlen($body) > self::MAX_BYTES) {
            throw new UpdateException(PanelText::t('La risposta del server degli aggiornamenti è troppo grande.'));
        }
        $outer = json_decode($body, true);
        if (!is_array($outer) || !is_string($outer['payload'] ?? null) || !is_string($outer['signature'] ?? null)) {
            throw new UpdateException(PanelText::t('La risposta del server degli aggiornamenti non è valida.'));
        }
        if (!Signing::verify($outer['payload'], $outer['signature'], $publicKeys)) {
            throw new UpdateException(PanelText::t('La firma dell\'elenco delle versioni non è valida: aggiornamento bloccato.'));
        }
        $data = json_decode($outer['payload'], true);
        if (!is_array($data) || ($data['format'] ?? null) !== 1 || !is_int($data['generated'] ?? null) || !is_int($data['expires'] ?? null) || !is_array($data['versions'] ?? null)) {
            throw new UpdateException(PanelText::t('L\'elenco delle versioni non è nel formato atteso.'));
        }
        if (($data['channel'] ?? null) !== $channel) {
            throw new UpdateException(PanelText::t('L\'elenco ricevuto è di un altro canale.'));
        }
        if ($data['generated'] < $notBefore) {
            throw new UpdateException(PanelText::t('Il server ha mandato un elenco più vecchio di uno già visto: aggiornamento bloccato.'));
        }
        if ($data['expires'] < $now) {
            throw new UpdateException(PanelText::t('L\'elenco delle versioni è scaduto: va ripubblicato dal server degli aggiornamenti.'));
        }
        $versions = [];
        foreach ($data['versions'] as $v) {
            if (
                !is_array($v) || !is_string($v['version'] ?? null) || preg_match(self::VERSION_PATTERN, $v['version']) !== 1
                || !is_string($v['sha256'] ?? null) || preg_match('/^[a-f0-9]{64}$/', $v['sha256']) !== 1
                || !is_int($v['size'] ?? null) || $v['size'] < 1
            ) {
                throw new UpdateException(PanelText::t('L\'elenco delle versioni contiene una voce non valida.'));
            }
            $versions[] = [
                'version' => $v['version'],
                'sha256' => $v['sha256'],
                'size' => $v['size'],
                'php_min' => is_string($v['php_min'] ?? null) ? $v['php_min'] : '8.2',
                'notes' => is_string($v['notes'] ?? null) ? $v['notes'] : '',
                'released' => is_string($v['released'] ?? null) ? $v['released'] : '',
                // When it entered this channel (automatic updates wait a while after that); 0 = not recorded.
                'listed' => is_int($v['listed'] ?? null) ? $v['listed'] : 0,
            ];
        }
        usort($versions, static fn(array $a, array $b): int => version_compare($b['version'], $a['version']));
        return new self($channel, $data['generated'], $data['expires'], $versions);
    }

    /**
     * The newest version above $current, or null.
     * @return array{version:string, sha256:string, size:int, php_min:string, notes:string, released:string, listed:int}|null
     */
    public function newest(string $current): ?array
    {
        foreach ($this->versions as $v) {
            return version_compare($v['version'], $current, '>') ? $v : null;
        }
        return null;
    }

    /**
     * The newest fix release of the installed line (0.33.2 → 0.33.x), or null: what automatic updates may install.
     * @return array{version:string, sha256:string, size:int, php_min:string, notes:string, released:string, listed:int}|null
     */
    public function newestPatch(string $current): ?array
    {
        foreach ($this->versions as $v) {
            if (self::isPatch($current, $v['version'])) {
                return $v;
            }
        }
        return null;
    }

    /** @return array{version:string, sha256:string, size:int, php_min:string, notes:string, released:string, listed:int}|null */
    public function find(string $version): ?array
    {
        foreach ($this->versions as $v) {
            if ($v['version'] === $version) {
                return $v;
            }
        }
        return null;
    }

    /**
     * Notes of every version between $current (excluded) and $target (included), newest first.
     * @return list<array{version:string, notes:string, released:string}>
     */
    public function notesBetween(string $current, string $target): array
    {
        $out = [];
        foreach ($this->versions as $v) {
            if (version_compare($v['version'], $current, '>') && version_compare($v['version'], $target, '<=')) {
                $out[] = ['version' => $v['version'], 'notes' => $v['notes'], 'released' => $v['released']];
            }
        }
        return $out;
    }

    /** A fix release: same major and minor number (0.32.1 → 0.32.4). */
    public static function validVersion(string $v): bool
    {
        return preg_match(self::VERSION_PATTERN, $v) === 1;
    }

    public static function isPatch(string $from, string $to): bool
    {
        $a = explode('.', $from);
        $b = explode('.', $to);
        return count($a) === 3 && count($b) === 3 && $a[0] === $b[0] && $a[1] === $b[1] && version_compare($to, $from, '>');
    }
}
