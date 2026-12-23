<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Backup;

use Aktora\I18n\PanelText;

/**
 * Reads an archive produced by ArchiveWriter and extracts it into a staging directory:
 *   {dir}/tables/{table}.{n}.json   row chunks
 *   {dir}/files/{media|plugins|plugins-data}/...
 * Nothing is applied here; the caller restores only after extraction completed and authenticated.
 */
final class ArchiveReader
{
    private const MAX_HEADER = 8192;
    private const MAX_TOTAL = 4 * 1024 * 1024 * 1024;
    private const MAX_RECORDS = 200000;
    /** Compressed bytes inflated per call, and the most one call may give back (deflate's limit is ~1032:1). */
    private const INFLATE_SLICE = 4096;
    private const MAX_INFLATED_SLICE = 4096 * 1040;

    public static function mode(string $path): ?int
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        $head = fread($fh, strlen(ArchiveWriter::MAGIC) + 1);
        fclose($fh);
        if (!is_string($head) || strlen($head) !== strlen(ArchiveWriter::MAGIC) + 1 || !str_starts_with($head, ArchiveWriter::MAGIC)) {
            return null;
        }
        return ord($head[strlen(ArchiveWriter::MAGIC)]);
    }

    /**
     * @param string|null $password for MODE_PASSWORD archives
     * @param string|null $rawKey   raw application key for MODE_KEY archives
     * @return array<string,mixed> manifest
     */
    public static function extract(string $path, string $dir, ?string $password, ?string $rawKey): array
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new BackupException(PanelText::t('Backup non leggibile.'));
        }
        try {
            $head = self::read($fh, strlen(ArchiveWriter::MAGIC) + 1);
            if (!str_starts_with($head, ArchiveWriter::MAGIC)) {
                throw new BackupException(PanelText::t('Il file non è un backup di {brand}.', ['brand' => \Aktora\Core\Brand::NAME]));
            }
            $mode = ord($head[strlen(ArchiveWriter::MAGIC)]);
            $state = null;
            if ($mode === ArchiveWriter::MODE_PASSWORD) {
                if ($password === null || $password === '') {
                    throw new BackupException(PanelText::t('Questo backup è protetto da password.'));
                }
                $salt = self::read($fh, SODIUM_CRYPTO_PWHASH_SALTBYTES);
                $ops = unpack('J', self::read($fh, 8))[1];
                $mem = unpack('J', self::read($fh, 8))[1];
                // Bound attacker-controlled KDF parameters to avoid a DoS on restore.
                if (
                    $ops < SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE || $ops > SODIUM_CRYPTO_PWHASH_OPSLIMIT_SENSITIVE
                    || $mem < SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE || $mem > SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE
                ) {
                    throw new BackupException(PanelText::t('Parametri di cifratura non validi.'));
                }
                $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $password, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
                $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(self::read($fh, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $key);
            } elseif ($mode === ArchiveWriter::MODE_KEY) {
                if ($rawKey === null) {
                    throw new BackupException(PanelText::t('Chiave di cifratura mancante.'));
                }
                $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(self::read($fh, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), ArchiveWriter::deriveFromKey($rawKey));
            } elseif ($mode !== ArchiveWriter::MODE_PLAIN) {
                throw new BackupException(PanelText::t('Formato di backup sconosciuto.'));
            }

            $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
            if ($inflate === false) {
                throw new BackupException(PanelText::t('zlib non disponibile.'));
            }
            $parser = new RecordParser($dir);
            $first = true;
            while (true) {
                $len = unpack('N', self::read($fh, 4))[1];
                if ($state === null && $len === 0) {
                    break;
                }
                if ($len > 1024 * 1024) {
                    throw new BackupException(PanelText::t('Backup danneggiato.'));
                }
                $chunk = self::read($fh, $len);
                $final = false;
                if ($state !== null) {
                    $res = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);
                    if ($res === false) {
                        throw new BackupException($first && $mode === ArchiveWriter::MODE_PASSWORD ? PanelText::t('Password errata o backup danneggiato.') : PanelText::t('Backup danneggiato o manomesso.'));
                    }
                    [$chunk, $tag] = $res;
                    $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
                }
                $first = false;
                // Inflated a slice at a time: deflate expands at most ~1032:1, so one call never yields more than a
                // few MB, whatever the chunk holds (a 1 MB "bomb" chunk would otherwise expand to 1 GB in memory).
                // The parser's own limits (record sizes, MAX_TOTAL, MAX_RECORDS) bound the total.
                $size = strlen($chunk);
                for ($off = 0; $off < $size || ($off === 0 && $final); $off += self::INFLATE_SLICE) {
                    $last = $off + self::INFLATE_SLICE >= $size;
                    $plain = inflate_add($inflate, substr($chunk, $off, self::INFLATE_SLICE), $final && $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
                    if ($plain === false || strlen($plain) > self::MAX_INFLATED_SLICE) {
                        throw new BackupException(PanelText::t('Backup danneggiato (decompressione).'));
                    }
                    $parser->feed($plain);
                }
                if ($final) {
                    break;
                }
            }
            if (!$parser->ended()) {
                throw new BackupException(PanelText::t('Backup incompleto (troncato).'));
            }
            return $parser->manifest();
        } finally {
            fclose($fh);
        }
    }

    /** @param resource $fh */
    private static function read($fh, int $n): string
    {
        if ($n === 0) {
            return '';
        }
        $out = '';
        while (strlen($out) < $n) {
            $part = fread($fh, $n - strlen($out));
            if ($part === false || $part === '') {
                throw new BackupException(PanelText::t('Backup troncato.'));
            }
            $out .= $part;
        }
        return $out;
    }

    public static function maxTotal(): int
    {
        return self::MAX_TOTAL;
    }

    public static function maxRecords(): int
    {
        return self::MAX_RECORDS;
    }

    public static function maxHeader(): int
    {
        return self::MAX_HEADER;
    }
}
