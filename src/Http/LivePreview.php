<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http;

use Aktora\Core\Request;
use Aktora\Core\Response;

/**
 * The live previews of the panel (page and snippet editors, tools): unsaved content rendered in a sandbox. The
 * response gets an opaque origin (its scripts run but cannot reach the panel's cookies or endpoints) and may be
 * framed only by the panel itself.
 */
final class LivePreview
{
    /**
     * Links and forms stay put: a click would try to leave the sandbox (WhatsApp, phone, other pages) and the
     * browser would show its "content blocked" page instead. Buttons keep working.
     */
    public const GUARD = '<script>document.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest("a[href]");if(a){e.preventDefault();e.stopImmediatePropagation()}},true);'
        . 'document.addEventListener("submit",function(e){e.preventDefault();e.stopImmediatePropagation()},true);</script>'
        . '<style>a[href]{cursor:default}</style>';

    /** Previews a user may ask for in a minute (one per pause in typing is far below this). */
    public const PER_MINUTE = 120;
    /** Largest code field taken, as when saving a page. */
    public const MAX_FIELD = 2_000_000;

    /** Furthest scroll position taken from the panel (pixels). */
    private const MAX_SCROLL = 1000000;

    /**
     * What goes at the end of the previewed body: the guard, and the scroll position kept across refreshes (the
     * panel sends the last one it was told; the page tells the panel, or the window that opened it, as it scrolls).
     */
    public static function bodyEnd(Request $request): string
    {
        $y = max(0, min(self::MAX_SCROLL, (int)$request->postString('_preview_scroll', '0')));
        // Told only to the panel: the frame sits in a panel page (the editor, or the preview window).
        $origin = (string)json_encode(self::panelOrigin($request), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return self::GUARD
            . '<script>(function(){var y=' . $y . ',k=null;'
            . 'if(y>0){var go=function(){window.scrollTo(0,y)};if(document.readyState==="complete"){go()}else{addEventListener("load",go)}}'
            . 'addEventListener("scroll",function(){clearTimeout(k);k=setTimeout(function(){if(window.parent!==window){window.parent.postMessage({aktoraPreview:1,y:Math.round(window.scrollY)},' . $origin . ')}},120)},{passive:true})})();</script>';
    }

    /**
     * Why this preview is not rendered (a field too large, too many previews in the last minute), or null.
     * @param list<string> $fields
     */
    public static function refusal(\Aktora\Core\App $app, Request $request, array $fields): ?Response
    {
        foreach ($fields as $f) {
            if (strlen($request->postString($f)) > self::MAX_FIELD) {
                return self::notice(\Aktora\I18n\PanelText::t('Il campo {field} è troppo grande per l\'anteprima (come per il salvataggio, al massimo 2 MB).', ['field' => $f]), 413);
            }
        }
        $who = (string)($app->auth()->user()['id'] ?? $request->ip);
        if ($app->limiter()->used('live-preview', $who, 60) >= self::PER_MINUTE) {
            return self::notice(\Aktora\I18n\PanelText::t('Troppe anteprime in un minuto: aspetta qualche secondo e premi "Aggiorna".'), 429);
        }
        $app->limiter()->hit('live-preview', $who, 60);
        return null;
    }

    /**
     * The panel's origin as the browser sees it. Best from the request's own Origin header (the form token check
     * already matched its host to this site): right even behind an HTTPS proxy this site was not told about.
     * Otherwise scheme, host and port of this request.
     */
    public static function panelOrigin(Request $request): string
    {
        $origin = strtolower((string)$request->header('origin'));
        $self = strtolower(explode(':', $request->header('host') ?? $request->host)[0]);
        if (preg_match('#^(https?)://([a-z0-9.\-]{1,253})(:\d{1,5})?\z#', $origin, $m) === 1 && $m[2] === $self) {
            return $origin;
        }
        $host = $request->headers['host'] ?? '';
        $host = preg_match('/^[A-Za-z0-9.\-]{1,253}(:\d{1,5})?\z/', $host) === 1 ? $host : $request->host;
        return ($request->secure ? 'https' : 'http') . '://' . strtolower($host);
    }

    /**
     * What the frame shows instead of a preview (session over, form token changed, too many previews…): a plain
     * sandboxed page the panel may frame, instead of an error page the browser would refuse to show in it.
     */
    public static function notice(string $message, int $status = 200): Response
    {
        $html = '<!DOCTYPE html><html lang="' . \Aktora\I18n\PanelText::lang() . '"><head><meta charset="utf-8"><title>' . htmlspecialchars(\Aktora\I18n\PanelText::t('Anteprima'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</title>'
            . '<style>body{font:15px/1.5 system-ui,sans-serif;color:#3b3355;background:#f7f5fc;margin:0;display:grid;place-items:center;min-height:100vh}p{max-width:30rem;padding:1.25rem 1.5rem;margin:1rem;background:#fff;border:1px solid #ddd6f3;border-radius:12px}</style>'
            . '</head><body><p>' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p></body></html>';
        return Response::html($html, $status)
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'")
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('Cache-Control', 'no-store');
    }

    public static function respond(string $html): Response
    {
        return Response::html($html)
            ->withHeader('Content-Security-Policy', "sandbox allow-scripts; frame-ancestors 'self'")
            ->withHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * A field of the editor, as posted: the editor's own markup, unsaved, is the point of a preview, so it is not
     * escaped. It is safe because a live preview only ever leaves through respond(), whose sandbox gives it an
     * opaque origin (no panel cookies, no panel requests) and whose frame-ancestors lets only the panel show it;
     * the request needs a logged-in editor and the form token. Use it only in the live preview actions.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public static function field(Request $request, string $key): string
    {
        return $request->postString($key);
    }
}
