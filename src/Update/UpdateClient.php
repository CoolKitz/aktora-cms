<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Update;

use Aktora\I18n\PanelText;

/**
 * Talks to the update server: the signed list of a channel and the package of a version. Only HTTPS (plain HTTP
 * just for a server on this machine, in development). The site key travels in a header; the server can refuse it.
 */
final class UpdateClient
{
    public const DEFAULT_SERVER = \Aktora\Core\Brand::UPDATE_SERVER;
    private const MANIFEST_MAX = 1048576;

    /** @var \Closure(string, list<string>, ?string, int, ?string=, int=): array{status:int, body:string} */
    private \Closure $transport;

    /** @param (\Closure(string, list<string>, ?string, int, ?string=, int=): array{status:int, body:string})|null $transport */
    public function __construct(private string $server, private string $siteKey, private string $version, ?\Closure $transport = null)
    {
        $this->server = rtrim($server, '/');
        $this->transport = $transport ?? self::curl(...);
    }

    public static function serverAllowed(string $server): bool
    {
        $parts = parse_url($server);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        return $parts['scheme'] === 'https' || ($parts['scheme'] === 'http' && in_array($parts['host'], ['127.0.0.1', 'localhost', '[::1]'], true));
    }

    public function manifestBody(string $channel): string
    {
        $r = $this->get('/v1/manifest?channel=' . rawurlencode($channel), null, self::MANIFEST_MAX);
        return $r['body'];
    }

    /**
     * Tells the server how this site is doing (shown in the Hub). The server keeps one report a minute per site.
     * @param array<string,mixed> $report
     */
    public function report(array $report): void
    {
        $this->get('/v1/report', null, 4096, (string)json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** The Hub's commands for this site (held updates, "update now"); a small JSON object. */
    public function commandsBody(): string
    {
        // Five seconds at most: asked every half hour after a response, it must not hold a PHP worker for long.
        return $this->get('/v1/commands', null, 4096, null, 5)['body'];
    }

    /** Downloads the package of $version to $path (at most $maxBytes). */
    public function download(string $version, string $path, int $maxBytes): void
    {
        $this->get('/v1/package?version=' . rawurlencode($version), $path, $maxBytes);
    }

    /**
     * A GET, or a POST of $body (JSON).
     * @return array{status:int, body:string}
     */
    private function get(string $path, ?string $saveTo, int $maxBytes, ?string $body = null, int $timeout = 0): array
    {
        if (!self::serverAllowed($this->server)) {
            throw new UpdateException(PanelText::t('L\'indirizzo del server degli aggiornamenti non è valido (serve https).'));
        }
        if ($this->siteKey === '') {
            throw new UpdateException(PanelText::t('Manca la chiave di aggiornamento di questo sito.'));
        }
        $headers = ['X-Aktora-Key: ' . $this->siteKey, 'X-Aktora-Version: ' . $this->version, 'Accept: application/json'];
        $r = ($this->transport)($this->server . $path, $headers, $saveTo, $maxBytes, $body, $timeout);
        return match (true) {
            $r['status'] === 200 => $r,
            $r['status'] === 401, $r['status'] === 403 => throw new UpdateException(PanelText::t('Il server non riconosce la chiave di questo sito, oppure gli aggiornamenti non sono attivi per questo sito.')),
            $r['status'] === 404 => throw new UpdateException(PanelText::t('Il server degli aggiornamenti non ha trovato quanto richiesto.')),
            $r['status'] === 429 => throw new UpdateException(PanelText::t('Il server degli aggiornamenti chiede di riprovare più tardi.'), 429),
            $r['status'] === 0 => throw new UpdateException(PanelText::t('Server degli aggiornamenti non raggiungibile.')),
            default => throw new UpdateException(PanelText::t('Il server degli aggiornamenti ha risposto con un errore ({status}).', ['status' => $r['status']])),
        };
    }

    /**
     * The real transport (also used by the Hub): a GET, or a POST of $post as JSON. $timeout: seconds in all
     * (0: 120 for a download, 4 for a POST, 20 otherwise); a POST or a set timeout connects within 3 seconds.
     * @param list<string> $headers
     * @return array{status:int, body:string}
     */
    public static function curl(string $url, array $headers, ?string $saveTo, int $maxBytes, ?string $post = null, int $timeout = 0): array
    {
        if (!function_exists('curl_init')) {
            throw new UpdateException(PanelText::t('Su questo server manca l\'estensione PHP "curl".'));
        }
        $out = $saveTo !== null ? @fopen($saveTo, 'wb') : null;
        if ($out === false) {
            throw new UpdateException(PanelText::t('Impossibile scrivere il pacchetto scaricato.'));
        }
        $body = '';
        $received = 0;
        $tooBig = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => array_merge($headers, ['User-Agent: ' . \Aktora\Core\Brand::USER_AGENT], $post !== null ? ['Content-Type: application/json'] : []),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $post !== null || $timeout > 0 ? 3 : 10,
            CURLOPT_TIMEOUT => $timeout > 0 ? $timeout : ($saveTo !== null ? 120 : ($post !== null ? 4 : 20)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($out, &$body, &$received, &$tooBig, $maxBytes): int {
                $received += strlen($chunk);
                if ($received > $maxBytes) {
                    $tooBig = true;
                    return 0;
                }
                if ($out !== null) {
                    return (int)fwrite($out, $chunk);
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($post !== null) {
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
        }
        $ok = curl_exec($ch);
        $status = $ok === false ? 0 : (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($out !== null) {
            fclose($out);
        }
        if ($tooBig) {
            throw new UpdateException(PanelText::t('La risposta del server degli aggiornamenti è più grande del previsto.'));
        }
        return ['status' => $status, 'body' => $body];
    }
}
