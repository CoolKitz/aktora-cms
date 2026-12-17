<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Backup;

/**
 * Streaming backup archive: "AKTORABK1" + mode byte [+ key material] + length-prefixed chunks.
 * The payload is a sequence of records (JSON header line + raw bytes), deflate-compressed and,
 * unless mode is PLAIN, sealed with libsodium secretstream (authenticated, truncation-proof).
 */
final class ArchiveWriter
{
    public const MAGIC = 'AKTORABK1';
    public const MODE_PLAIN = 0;
    public const MODE_PASSWORD = 1;
    public const MODE_KEY = 2;
    private const CHUNK = 65536;

    /** @var resource|closed-resource */
    private $fh;
    private ?string $state = null;
    private \DeflateContext $deflate;
    private string $buffer = '';
    private bool $closed = false;

    public function __construct(string $path, int $mode, ?string $secret)
    {
        $fh = fopen($path, 'xb');
        if ($fh === false) {
            throw new \RuntimeException('Impossibile creare il file di backup');
        }
        $this->fh = $fh;
        $this->raw(self::MAGIC . chr($mode));
        $key = null;
        if ($mode === self::MODE_PASSWORD) {
            if ($secret === null || $secret === '') {
                throw new \InvalidArgumentException('Password richiesta');
            }
            $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE;
            $mem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE;
            $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $secret, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $this->raw($salt . pack('J', $ops) . pack('J', $mem));
        } elseif ($mode === self::MODE_KEY) {
            if ($secret === null || strlen($secret) < 32) {
                throw new \InvalidArgumentException('Chiave richiesta');
            }
            $key = self::deriveFromKey($secret);
        } elseif ($mode !== self::MODE_PLAIN) {
            throw new \InvalidArgumentException('Modalità non valida');
        }
        if ($key !== null) {
            [$this->state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
            sodium_memzero($key);
            $this->raw($header);
        }
        $ctx = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 6]);
        if ($ctx === false) {
            throw new \RuntimeException('zlib non disponibile');
        }
        $this->deflate = $ctx;
    }

    public static function deriveFromKey(string $rawKey): string
    {
        return sodium_crypto_generichash('aktora-backup-v1', $rawKey, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
    }

    /** @param array<string,mixed> $meta */
    public function record(array $meta, string $data): void
    {
        $meta['s'] = strlen($data);
        $this->write(json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        $this->write($data);
    }

    public function file(string $archivePath, string $source): void
    {
        $size = filesize($source);
        $fh = fopen($source, 'rb');
        if ($size === false || $fh === false) {
            throw new \RuntimeException("Impossibile leggere $source");
        }
        $this->write(json_encode(['t' => 'file', 'p' => $archivePath, 's' => $size], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        $left = $size;
        while ($left > 0 && !feof($fh)) {
            $chunk = fread($fh, min(self::CHUNK, $left));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $this->write($chunk);
            $left -= strlen($chunk);
        }
        fclose($fh);
        if ($left !== 0) {
            throw new \RuntimeException("File cambiato durante il backup: $source");
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->record(['t' => 'end'], '');
        $this->buffer .= deflate_add($this->deflate, '', ZLIB_FINISH);
        while (strlen($this->buffer) > self::CHUNK) {
            $this->emit(substr($this->buffer, 0, self::CHUNK), false);
            $this->buffer = substr($this->buffer, self::CHUNK);
        }
        $this->emit($this->buffer, true);
        $this->buffer = '';
        fclose($this->fh);
        $this->closed = true;
    }

    private function write(string $data): void
    {
        $this->buffer .= deflate_add($this->deflate, $data, ZLIB_NO_FLUSH);
        while (strlen($this->buffer) >= self::CHUNK) {
            $this->emit(substr($this->buffer, 0, self::CHUNK), false);
            $this->buffer = substr($this->buffer, self::CHUNK);
        }
    }

    private function emit(string $chunk, bool $final): void
    {
        if ($this->state !== null) {
            $tag = $final ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
            $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $chunk, '', $tag);
            $this->raw(pack('N', strlen($sealed)) . $sealed);
            return;
        }
        if ($chunk !== '') {
            $this->raw(pack('N', strlen($chunk)) . $chunk);
        }
        if ($final) {
            $this->raw(pack('N', 0));
        }
    }

    private function raw(string $bytes): void
    {
        if (fwrite($this->fh, $bytes) !== strlen($bytes)) {
            throw new \RuntimeException('Scrittura del backup fallita (spazio su disco?)');
        }
    }
}
