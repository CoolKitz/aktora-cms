<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Mcp;

use Aktora\Core\Request;

/**
 * Addresses and transport rules shared by the MCP endpoint and the OAuth authorization server.
 */
final class Endpoint
{
    /** Origin plus base path as the client reached us, e.g. https://example.com or https://example.com/sub. */
    public static function base(Request $request): string
    {
        $host = strtolower($request->header('host', '') ?? '');
        if (preg_match('/^[a-z0-9.\-]+(:\d{1,5})?$/', $host) !== 1) {
            $host = strtolower($request->host);
        }
        return ($request->secure ? 'https' : 'http') . '://' . $host . $request->basePath;
    }

    /** Canonical URI of the MCP server (RFC 8707 resource indicator). */
    public static function resource(Request $request): string
    {
        return self::base($request) . '/mcp';
    }

    /**
     * Where the protected resource metadata is served. Inside the application, so that it also works when Aktora
     * lives in a subfolder (the domain's own /.well-known is out of our reach there); for a root install this is
     * exactly the RFC 9728 well-known location.
     */
    public static function resourceMetadataUrl(Request $request): string
    {
        return self::base($request) . '/.well-known/oauth-protected-resource/mcp';
    }

    /** Lowercase scheme and host, no trailing slash, no fragment: the form resource values are compared in. */
    public static function normalize(string $uri): ?string
    {
        $p = parse_url(trim($uri));
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || isset($p['fragment']) || isset($p['user']) || isset($p['pass'])) {
            return null;
        }
        $path = rtrim($p['path'] ?? '', '/');
        return strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '') . $path
            . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /**
     * HTTPS, except for the built-in development server: loopback client AND a local Host header, so that a
     * reverse proxy on the same machine (every client looks like 127.0.0.1) does not open a hole.
     */
    public static function transportAllowed(Request $request): bool
    {
        if ($request->secure) {
            return true;
        }
        if ($request->ip !== '127.0.0.1' && $request->ip !== '::1') {
            return false;
        }
        $host = strtolower((string)preg_replace('/:\d+$/', '', $request->header('host', '') ?? ''));
        return in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true);
    }
}
