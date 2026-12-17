<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Seo;

use Aktora\Core\App;

/**
 * IndexNow (indexnow.org): tells Bing, Yandex and the other participants "this address changed, look at it
 * again", instead of waiting for their next crawl. Google does not take part (it retired its own sitemap ping
 * endpoint in June 2023; there is no working replacement from Google for an automatic push).
 *
 * Off by default. The only outbound call Aktora makes on its own: fixed destination host, short timeout,
 * fire-and-forget after the response, failures only logged (never shown to the editor, never block a save).
 */
final class IndexNow
{
    private const ENDPOINT = 'https://api.indexnow.org/indexnow';
    private const TIMEOUT = 5;

    /** @var callable(string $url): bool */
    private $transport;

    /** @param null|callable(string): bool $transport */
    public function __construct(private App $app, ?callable $transport = null)
    {
        $this->transport = $transport ?? [self::class, 'httpGet'];
    }

    public function available(): bool
    {
        $s = $this->app->settings();
        return $s->get('indexnow_enabled', '0') === '1' && $s->get('site_url', '') !== '';
    }

    /**
     * The key, generating and storing one the first time it is needed. Always 32 hex characters, checked again
     * on every read: Settings is a single untyped store (its taint, in static analysis, is not tracked per
     * key), but this value itself is never anything other than server-generated hex, regenerated if it is not.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public function key(): string
    {
        $s = $this->app->settings();
        $key = $s->get('indexnow_key', '');
        if (preg_match('/^[0-9a-f]{32}$/', $key) !== 1) {
            $key = bin2hex(random_bytes(16));
            $s->set('indexnow_key', $key);
        }
        return $key;
    }

    /** A new key: the old key file stops answering at once (404), the next notification uses the new one. */
    public function rotate(): string
    {
        $key = bin2hex(random_bytes(16));
        $this->app->settings()->set('indexnow_key', $key);
        return $key;
    }

    /** True only for the current key: an old one (feature re-enabled) never matches, so it 404s like before. */
    public function keyFile(string $requested): ?string
    {
        if (!$this->available() || !hash_equals($this->key(), $requested)) {
            return null;
        }
        return $this->key();
    }

    /**
     * Tells IndexNow that a page's address changed (published, edited, withdrawn). Queued to run after the
     * response: the editor is never kept waiting on a third party, and a slow or dead endpoint cannot stall Aktora.
     */
    public function notify(string $pageUrl): void
    {
        if (!$this->available()) {
            return;
        }
        $site = rtrim($this->app->settings()->get('site_url', ''), '/');
        $url = self::ENDPOINT . '?' . http_build_query([
            'url' => $pageUrl,
            'key' => $this->key(),
            'keyLocation' => $site . '/' . $this->key() . '.txt',
        ]);
        $transport = $this->transport;
        $this->app->defer(function () use ($transport, $url): void {
            if (!$transport($url)) {
                $this->app->logger()->warning('IndexNow notification failed', ['url' => parse_url($url, PHP_URL_PATH) ?: '']);
            }
        });
    }

    public static function httpGet(string $url): bool
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return false;
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            $ok = curl_exec($ch) !== false;
            unset($ch);
            return $ok;
        }
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => self::TIMEOUT, 'follow_location' => 0]]);
        return @file_get_contents($url, false, $ctx) !== false;
    }
}
