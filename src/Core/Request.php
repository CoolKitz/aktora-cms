<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

final class Request
{
    /** @var array<string,mixed> */
    private array $attributes = [];
    private ?string $rawBody = null;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $basePath,
        /** @var array<string,mixed> */
        public readonly array $query,
        /** @var array<string,mixed> */
        public readonly array $post,
        /** @var array<string,mixed> */
        public readonly array $cookies,
        /** @var array<string,mixed> */
        public readonly array $files,
        /** @var array<string,string> */
        public readonly array $headers,
        public readonly string $ip,
        public readonly bool $secure,
        public readonly string $host,
    ) {
    }

    /**
     * @param array<string,mixed> $server
     * @param array<array-key,mixed> $get
     * @param array<array-key,mixed> $post
     * @param array<array-key,mixed> $cookies
     * @param array<array-key,mixed> $files
     * @param array<string,mixed> $config
     */
    public static function fromGlobals(array $server, array $get, array $post, array $cookies, array $files, array $config = []): self
    {
        $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));

        $uri = (string)($server['REQUEST_URI'] ?? '/');
        // Not parse_url(): a URI starting with "//" would be read as scheme-relative and lose its first segment.
        $uriPath = explode('#', explode('?', $uri, 2)[0], 2)[0];

        $scriptName = (string)($server['SCRIPT_NAME'] ?? '/index.php');
        $basePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        if (str_ends_with($basePath, '/public')) {
            $basePath = substr($basePath, 0, -7);
        }
        $basePath = rtrim($basePath, '/');

        $path = $uriPath;
        if ($basePath !== '' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath));
        }
        if (str_starts_with($path, '/public/')) {
            $path = substr($path, 7);
        }
        $path = '/' . ltrim(rawurldecode($path), '/');
        $path = preg_replace('#/+#', '/', $path) ?? '/';
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }

        $headers = [];
        foreach ($server as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($k, 5)));
                $headers[$name] = (string)$v;
            }
        }
        if (isset($server['CONTENT_TYPE'])) {
            $headers['content-type'] = (string)$server['CONTENT_TYPE'];
        }
        if (isset($server['CONTENT_LENGTH'])) {
            $headers['content-length'] = (string)$server['CONTENT_LENGTH'];
        }
        // Apache under CGI/FastCGI drops Authorization unless a rewrite rule copies it (see public/.htaccess),
        // and the copy may come back prefixed with REDIRECT_.
        if (!isset($headers['authorization'])) {
            foreach (['REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] as $k) {
                if (isset($server[$k]) && $server[$k] !== '') {
                    $headers['authorization'] = (string)$server[$k];
                    break;
                }
            }
        }

        $secure = (($server['HTTPS'] ?? '') !== '' && $server['HTTPS'] !== 'off')
            || (int)($server['SERVER_PORT'] ?? 0) === 443;

        $remote = (string)($server['REMOTE_ADDR'] ?? '0.0.0.0');
        $ip = $remote;
        $trusted = $config['security']['trusted_proxies'] ?? [];
        $proxyHeader = $config['security']['trusted_proxy_header'] ?? null;
        if ($proxyHeader && self::ipIsTrusted($remote, $trusted)) {
            // Walk the chain from the right: the first address that is not one of our proxies is the client.
            // Anything further left was supplied by the client itself and can be forged.
            $chain = array_reverse(array_map('trim', explode(',', $headers[strtolower($proxyHeader)] ?? '')));
            foreach ($chain as $candidate) {
                if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                    break;
                }
                $ip = $candidate;
                if (!self::ipIsTrusted($candidate, $trusted)) {
                    break;
                }
            }
            if (($headers['x-forwarded-proto'] ?? '') === 'https' || str_contains($headers['cf-visitor'] ?? '', 'https')) {
                $secure = true;
            }
        }
        if (!empty($config['force_https'])) {
            $secure = true;
        }

        $host = (string)($server['SERVER_NAME'] ?? ($headers['host'] ?? 'localhost'));

        return new self($method, $path, $basePath, $get, $post, $cookies, $files, $headers, $ip, $secure, $host);
    }

    /** @param list<string> $trusted */
    private static function ipIsTrusted(string $ip, array $trusted): bool
    {
        foreach ($trusted as $t) {
            if ($t === '*' || $t === $ip) {
                return true;
            }
            if (str_contains($t, '/') && self::cidrMatch($ip, $t)) {
                return true;
            }
        }
        return false;
    }

    private static function cidrMatch(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr, 2);
        $ipBin = inet_pton($ip);
        $subBin = inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $bits = (int)$bits;
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
            return false;
        }
        if ($rem === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        return (ord($ipBin[$bytes]) & $mask) === (ord($subBin[$bytes]) & $mask);
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function input(string $key, ?string $default = null): ?string
    {
        $v = $this->post[$key] ?? $this->query[$key] ?? $default;
        if (is_array($v)) {
            return $default;
        }
        return $v === null ? null : (string)$v;
    }

    public function postString(string $key, string $default = ''): string
    {
        $v = $this->post[$key] ?? $default;
        return is_array($v) ? $default : (string)$v;
    }

    public function queryString(string $key, string $default = ''): string
    {
        $v = $this->query[$key] ?? $default;
        return is_array($v) ? $default : (string)$v;
    }

    public function isMethodSafe(): bool
    {
        return in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    public function wantsJson(): bool
    {
        return str_contains($this->header('accept', ''), 'application/json')
            || str_contains($this->header('content-type', ''), 'application/json');
    }

    /** Tests and internal callers can provide the body instead of reading php://input. */
    public function setRawBody(string $body): void
    {
        $this->rawBody = $body;
    }

    /**
     * The request body, or null when it is larger than $maxBytes (never reads more than $maxBytes + 1 bytes).
     */
    public function rawBody(int $maxBytes): ?string
    {
        if ($this->rawBody === null) {
            $declared = $this->header('content-length');
            if ($declared !== null && ctype_digit($declared) && (int)$declared > $maxBytes) {
                return null;
            }
            $fh = @fopen('php://input', 'rb');
            $this->rawBody = $fh === false ? '' : (string)stream_get_contents($fh, $maxBytes + 1);
            if ($fh !== false) {
                fclose($fh);
            }
        }
        return strlen($this->rawBody) > $maxBytes ? null : $this->rawBody;
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function userAgent(): string
    {
        return mb_substr($this->header('user-agent', '') ?? '', 0, 500);
    }
}
