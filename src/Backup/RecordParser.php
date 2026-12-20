<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Backup;

use Aktora\I18n\PanelText;

/** Incremental parser for the decompressed record stream; streams file records straight to disk. */
final class RecordParser
{
    public const FILE_ROOTS = ['media', 'plugins', 'plugins-data'];

    private string $buf = '';
    /** @var array<string,mixed>|null */
    private ?array $header = null;
    private int $remaining = 0;
    /** @var resource|closed-resource|null */
    private $sink = null;
    private string $memory = '';
    /** @var array<string,mixed>|null */
    private ?array $manifest = null;
    private bool $ended = false;
    private int $total = 0;
    private int $records = 0;
    /** @var array<string,int> */
    private array $tableChunks = [];

    public function __construct(private string $dir)
    {
    }

    public function feed(string $data): void
    {
        if ($this->ended && $data !== '') {
            throw new BackupException(PanelText::t('Dati inattesi dopo la fine del backup.'));
        }
        $this->buf .= $data;
        // Records are consumed by moving an offset; the buffer is cut once per call, not once per record (many tiny
        // records in one large piece would otherwise copy the rest of the buffer every time).
        $off = 0;
        try {
            while (true) {
                if ($this->header === null) {
                    if ($off >= strlen($this->buf)) {
                        return;
                    }
                    $pos = strpos($this->buf, "\n", $off);
                    if ($pos === false) {
                        if (strlen($this->buf) - $off > ArchiveReader::maxHeader()) {
                            throw new BackupException(PanelText::t('Backup danneggiato (intestazione).'));
                        }
                        return;
                    }
                    $this->open(substr($this->buf, $off, $pos - $off));
                    $off = $pos + 1;
                }
                $take = min($this->remaining, strlen($this->buf) - $off);
                if ($take > 0) {
                    $part = substr($this->buf, $off, $take);
                    $off += $take;
                    $this->remaining -= $take;
                    if ($this->sink !== null) {
                        if (fwrite($this->sink, $part) !== $take) {
                            throw new BackupException(PanelText::t('Spazio su disco insufficiente per il ripristino.'));
                        }
                    } else {
                        $this->memory .= $part;
                    }
                }
                if ($this->remaining > 0) {
                    return;
                }
                $this->finish();
            }
        } finally {
            $this->buf = $off > 0 ? substr($this->buf, $off) : $this->buf;
        }
    }

    public function ended(): bool
    {
        return $this->ended && $this->header === null && $this->buf === '';
    }

    /** @return array<string,mixed> */
    public function manifest(): array
    {
        if ($this->manifest === null) {
            throw new BackupException(PanelText::t('Manifest mancante.'));
        }
        return $this->manifest;
    }

    private function open(string $line): void
    {
        if ($this->ended) {
            throw new BackupException(PanelText::t('Dati inattesi dopo la fine del backup.'));
        }
        $h = json_decode($line, true);
        if (!is_array($h) || !is_string($h['t'] ?? null) || !is_int($h['s'] ?? null) || $h['s'] < 0) {
            throw new BackupException(PanelText::t('Backup danneggiato (record).'));
        }
        if (++$this->records > ArchiveReader::maxRecords()) {
            throw new BackupException(PanelText::t('Backup con troppi elementi.'));
        }
        $this->total += $h['s'];
        if ($this->total > ArchiveReader::maxTotal()) {
            throw new BackupException(PanelText::t('Backup troppo grande.'));
        }
        if ($this->manifest === null && $h['t'] !== 'manifest') {
            throw new BackupException(PanelText::t('Backup danneggiato (manca il manifest).'));
        }
        $this->header = $h;
        $this->remaining = $h['s'];
        $this->memory = '';
        switch ($h['t']) {
            case 'manifest':
                if ($this->manifest !== null || $h['s'] > 1024 * 1024) {
                    throw new BackupException(PanelText::t('Manifest non valido.'));
                }
                break;
            case 'end':
                if ($h['s'] !== 0) {
                    throw new BackupException(PanelText::t('Record finale non valido.'));
                }
                break;
            case 'table':
                $name = (string)($h['n'] ?? '');
                if (preg_match('/^[a-z_][a-z0-9_]{0,63}$/', $name) !== 1 || $h['s'] > 64 * 1024 * 1024) {
                    throw new BackupException(PanelText::t('Tabella non valida nel backup.'));
                }
                $n = $this->tableChunks[$name] = ($this->tableChunks[$name] ?? 0) + 1;
                $this->sink = $this->openSink('tables/' . $name . '.' . str_pad((string)$n, 6, '0', STR_PAD_LEFT) . '.json');
                break;
            case 'file':
                $path = (string)($h['p'] ?? '');
                if (!self::isSafePath($path)) {
                    throw new BackupException(PanelText::t('Percorso non sicuro nel backup: {path}', ['path' => mb_substr($path, 0, 100)]));
                }
                $this->sink = $this->openSink('files/' . $path);
                break;
            default:
                throw new BackupException(PanelText::t('Tipo di record sconosciuto.'));
        }
    }

    private function finish(): void
    {
        $h = $this->header ?? [];
        if ($this->sink !== null) {
            fclose($this->sink);
            $this->sink = null;
        }
        if ($h['t'] === 'manifest') {
            $m = json_decode($this->memory, true);
            if (!is_array($m) || ($m['format'] ?? null) !== 1) {
                throw new BackupException(PanelText::t('Versione del backup non supportata.'));
            }
            $this->manifest = $m;
        } elseif ($h['t'] === 'end') {
            $this->ended = true;
        }
        $this->header = null;
        $this->memory = '';
    }

    /** @return resource */
    private function openSink(string $relative)
    {
        $target = $this->dir . '/' . $relative;
        $parent = dirname($target);
        if (!is_dir($parent) && !@mkdir($parent, 0750, true)) {
            throw new BackupException(PanelText::t('Impossibile creare la cartella di ripristino.'));
        }
        $fh = @fopen($target, 'xb');
        if ($fh === false) {
            throw new BackupException(PanelText::t('File duplicato o non scrivibile nel backup.'));
        }
        return $fh;
    }

    public static function isSafePath(string $path): bool
    {
        if (strlen($path) > 1024 || preg_match('#^(?:' . implode('|', array_map('preg_quote', self::FILE_ROOTS)) . ')(?:/[A-Za-z0-9._\-]+)+$#', $path) !== 1) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }
        return true;
    }
}
