<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

final class Response
{
    /** @var array<string,string> */
    private array $headers = [];
    private ?string $filePath = null;
    private ?int $fileStart = null;
    private ?int $fileEnd = null;

    public function __construct(
        private string $body = '',
        private int $status = 200,
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        $r = new self($body, $status);
        $r->headers['Content-Type'] = 'text/html; charset=utf-8';
        return $r;
    }

    public static function text(string $body, int $status = 200): self
    {
        $r = new self($body, $status);
        $r->headers['Content-Type'] = 'text/plain; charset=utf-8';
        return $r;
    }

    /** @param array<mixed> $data */
    public static function json(array $data, int $status = 200): self
    {
        $r = new self(self::encodeJson($data), $status);
        $r->headers['Content-Type'] = 'application/json; charset=utf-8';
        return $r;
    }

    /**
     * A downloaded file (Content-Disposition: attachment) is saved, not rendered.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public static function attachment(string $body, string $mime, string $filename): self
    {
        $r = new self($body, 200);
        $r->headers['Content-Type'] = $mime;
        $r->headers['Content-Disposition'] = 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', $filename) . '"';
        $r->headers['X-Content-Type-Options'] = 'nosniff';
        return $r;
    }

    public static function redirect(string $location, int $status = 303): self
    {
        $r = new self('', $status);
        $r->headers['Location'] = $location;
        return $r;
    }

    public static function file(string $path, string $mime, ?int $start = null, ?int $end = null, int $status = 200): self
    {
        $r = new self('', $status);
        $r->filePath = $path;
        $r->fileStart = $start;
        $r->fileEnd = $end;
        $r->headers['Content-Type'] = $mime;
        return $r;
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function withoutHeader(string $name): self
    {
        unset($this->headers[$name]);
        return $this;
    }

    public function header(string $name): ?string
    {
        return $this->headers[$name] ?? null;
    }

    /** @return array<string,string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function filePath(): ?string
    {
        return $this->filePath;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . self::sanitizeHeaderValue($value));
        }
        if ($this->filePath !== null) {
            $this->streamFile();
            return;
        }
        echo $this->body;
    }

    /**
     * <, >, &, ' and " are emitted as \u escapes: the body stays inert even if something renders it as HTML.
     * @param array<mixed> $data
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function encodeJson(array $data): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        return (string)json_encode($data, $flags);
    }

    /** @psalm-taint-escape header */
    private static function sanitizeHeaderValue(string $value): string
    {
        return str_replace(["\r", "\n", "\0"], '', $value);
    }

    private function streamFile(): void
    {
        $fh = fopen((string)$this->filePath, 'rb');
        if ($fh === false) {
            return;
        }
        $start = $this->fileStart ?? 0;
        $size = (int)filesize((string)$this->filePath);
        $end = $this->fileEnd ?? ($size - 1);
        fseek($fh, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($fh)) {
            $chunk = fread($fh, min(65536, $remaining));
            if ($chunk === false) {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
            flush();
        }
        fclose($fh);
    }
}
