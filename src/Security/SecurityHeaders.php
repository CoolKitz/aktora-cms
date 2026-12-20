<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

use Aktora\Core\Response;

final class SecurityHeaders
{
    public static function nonce(): string
    {
        return base64_encode(random_bytes(16));
    }

    /**
     * @param list<string> $extraOrigins third-party origins allowed for scripts/frames (e.g. Turnstile)
     * @param list<string> $formTargets extra origins a form may lead to, including through a redirect
     *                                  (e.g. an OAuth client's redirect_uri after the consent form)
     */
    public static function adminCsp(string $nonce, array $extraOrigins = [], array $formTargets = []): string
    {
        $extra = $extraOrigins ? ' ' . implode(' ', $extraOrigins) : '';
        $forms = $formTargets ? ' ' . implode(' ', $formTargets) : '';
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-$nonce'$extra",
            "style-src 'self' 'nonce-$nonce'",
            "img-src 'self' data: blob:",
            "font-src 'self'",
            "connect-src 'self'",
            // 'self': the live previews of the tools' pages (sandboxed responses that only the same origin may frame).
            "frame-src 'self'$extra",
            "frame-ancestors 'none'",
            "form-action 'self'$forms",
            "base-uri 'none'",
            "object-src 'none'",
        ]);
    }

    /**
     * @param list<string> $extraOrigins third-party origins allowed for scripts/frames (e.g. Turnstile)
     * @param list<string> $formTargets origins a form may lead to through a redirect (e.g. Google's sign-in page)
     */
    public static function applyAdmin(Response $r, string $nonce, bool $secure, array $extraOrigins = [], array $formTargets = []): Response
    {
        if ($r->header('Content-Security-Policy') === null) {
            $r->withHeader('Content-Security-Policy', self::adminCsp($nonce, $extraOrigins, $formTargets));
        }
        // A response may allow its own origin to frame it (the tools' live preview); every other one is DENY.
        if ($r->header('X-Frame-Options') === null) {
            $r->withHeader('X-Frame-Options', 'DENY');
        }
        $r->withHeader('Cache-Control', 'no-store, max-age=0');
        $r->withHeader('Pragma', 'no-cache');
        // Nothing of the panel is meant to be embedded by another origin (an <img>/<script> of another site, or a
        // sandboxed preview, whose origin is opaque). Not on the site: its media may be shown by other sites, and
        // the previews load them from their opaque origin.
        if ($r->header('Cross-Origin-Resource-Policy') === null) {
            $r->withHeader('Cross-Origin-Resource-Policy', 'same-origin');
        }
        return self::applyCommon($r, $secure);
    }

    public static function applyPublic(Response $r, string $publicCsp, bool $secure): Response
    {
        // A value different from the panel's "same-origin": a panel window opened by a public page (or a public page
        // opened from the panel) lands in another browsing-context group, so neither can reach the other's window.
        if ($r->header('Cross-Origin-Opener-Policy') === null) {
            $r->withHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');
        }
        if ($publicCsp !== '') {
            $r->withHeader('Content-Security-Policy', $publicCsp);
        }
        if ($r->header('X-Frame-Options') === null) {
            $r->withHeader('X-Frame-Options', 'SAMEORIGIN');
        }
        return self::applyCommon($r, $secure);
    }

    public static function applyCommon(Response $r, bool $secure): Response
    {
        $r->withHeader('X-Content-Type-Options', 'nosniff');
        if ($r->header('Referrer-Policy') === null) {
            $r->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        }
        $r->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        if ($r->header('Cross-Origin-Opener-Policy') === null) {
            $r->withHeader('Cross-Origin-Opener-Policy', 'same-origin');
        }
        if ($secure) {
            $r->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        return $r;
    }
}
