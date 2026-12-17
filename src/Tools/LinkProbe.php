<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Import\SafeFetcher;

/**
 * Asks another site whether a linked address still exists ("Link rotti"). Only http/https on the usual ports,
 * never an address that resolves to a private, loopback or reserved IP (the same ranges as the WordPress import);
 * the connection goes to the IP that was checked, redirects are followed by hand and checked again, and no body is
 * kept (HEAD first, then a GET cut off after the first bytes for sites that refuse HEAD).
 */
final class LinkProbe
{
    private const MAX_REDIRECTS = 5;
    private const TIMEOUT = 10;

    /** @var \Closure(string): list<string> */
    private \Closure $resolve;
    /** @var \Closure(string, string, string, int): array{status:int, location:?string, error:?string} */
    private \Closure $transport;

    /**
     * @param null|\Closure(string $host): list<string> $resolve
     * @param null|\Closure(string $url, string $ip, string $method, int $timeout): array{status:int, location:?string, error:?string} $transport
     */
    public function __construct(?\Closure $resolve = null, ?\Closure $transport = null)
    {
        $this->resolve = $resolve ?? static fn(string $host): array => self::dnsLookup($host);
        $this->transport = $transport ?? static fn(string $url, string $ip, string $method, int $timeout): array => self::curlRequest($url, $ip, $method, $timeout);
    }

    /** @return array{state: 'ok'|'broken'|'warning', detail: string} */
    public function check(string $url): array
    {
        $seen = [];
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $p = parse_url($url);
            $scheme = is_array($p) ? strtolower($p['scheme'] ?? '') : '';
            if (!is_array($p) || !in_array($scheme, ['http', 'https'], true) || !isset($p['host']) || strlen($url) > 2000 || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
                return ['state' => 'warning', 'detail' => 'indirizzo non controllabile'];
            }
            if (isset($p['user']) || isset($p['pass']) || (isset($p['port']) && $p['port'] !== ($scheme === 'https' ? 443 : 80))) {
                return ['state' => 'warning', 'detail' => 'porta o credenziali nell\'indirizzo: non controllato'];
            }
            $host = strtolower(trim($p['host'], '[]'));
            if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                $ips = [$host];
            } else {
                $ips = array_values(array_filter(($this->resolve)($host), static fn(string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
            }
            if ($ips === []) {
                return ['state' => 'broken', 'detail' => 'dominio inesistente'];
            }
            foreach ($ips as $ip) {
                if (!SafeFetcher::isPublicIp($ip)) {
                    return ['state' => 'warning', 'detail' => 'indirizzo interno o riservato: non controllato'];
                }
            }
            $res = ($this->transport)($url, $ips[0], 'HEAD', self::TIMEOUT);
            // Many servers answer HEAD badly (405, 403, 404, nothing): ask again with GET before judging.
            if ($res['error'] !== null || $res['status'] >= 400 || $res['status'] === 0) {
                $res = ($this->transport)($url, $ips[0], 'GET', self::TIMEOUT);
            }
            if ($res['error'] !== null) {
                return ['state' => 'broken', 'detail' => $res['error']];
            }
            $status = $res['status'];
            if (in_array($status, [301, 302, 303, 307, 308], true) && $res['location'] !== null) {
                $seen[$url] = true;
                $url = self::absolute($res['location'], $url);
                if (isset($seen[$url])) {
                    return ['state' => 'broken', 'detail' => 'reindirizzamento circolare'];
                }
                continue;
            }
            return self::judge($status);
        }
        return ['state' => 'broken', 'detail' => 'troppi reindirizzamenti'];
    }

    /** @return array{state: 'ok'|'broken'|'warning', detail: string} */
    public static function judge(int $status): array
    {
        return match (true) {
            $status >= 200 && $status < 300 => ['state' => 'ok', 'detail' => (string)$status],
            in_array($status, [404, 410], true) => ['state' => 'broken', 'detail' => 'pagina non trovata (' . $status . ')'],
            // Sites that keep robots out (LinkedIn answers 999, many CDNs 403 or 429): nothing to conclude.
            in_array($status, [401, 403, 405, 406, 429, 999], true) => ['state' => 'warning', 'detail' => 'il sito non permette la verifica (' . $status . ')'],
            $status >= 500 && $status < 600 => ['state' => 'broken', 'detail' => 'errore del sito (' . $status . ')'],
            default => ['state' => 'broken', 'detail' => 'risposta ' . $status],
        };
    }

    private static function absolute(string $location, string $base): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $p = parse_url($base);
        $origin = strtolower($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($location, '//')) {
            return strtolower($p['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/') ?: '/';
        return $origin . $dir . $location;
    }

    /** @return list<string> */
    private static function dnsLookup(string $host): array
    {
        $ips = [];
        foreach ([DNS_A, DNS_AAAA] as $type) {
            foreach (@dns_get_record($host, $type) ?: [] as $r) {
                $ip = $r['ip'] ?? $r['ipv6'] ?? null;
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }
        }
        return $ips;
    }

    /** @return array{status:int, location:?string, error:?string} */
    private static function curlRequest(string $url, string $ip, string $method, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'location' => null, 'error' => 'estensione cURL non disponibile sul server'];
        }
        $p = parse_url($url);
        if (!is_array($p)) {
            return ['status' => 0, 'location' => null, 'error' => 'indirizzo non valido'];
        }
        $host = $p['host'] ?? '';
        $port = $p['port'] ?? (strtolower($p['scheme'] ?? '') === 'https' ? 443 : 80);
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'location' => null, 'error' => 'richiesta non avviata'];
        }
        $cut = false;
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE => [trim($host, '[]') . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            // A proxy from the environment would resolve the name itself and undo the pinning to the checked IP.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => ('Mozilla/5.0 (compatible; ' . \Aktora\Core\Brand::NAME . ' CMS link checker)'),
            CURLOPT_HTTPHEADER => ['Accept: text/html,application/xhtml+xml,*/*;q=0.8'],
            CURLOPT_HEADER => false,
            // The status is all that matters: stop at the first bytes of the body.
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$cut): int {
                $cut = true;
                return 0;
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $errno = curl_errno($ch);
        unset($ch);
        if ($ok === false && !($cut && $status > 0)) {
            return ['status' => 0, 'location' => null, 'error' => match ($errno) {
                CURLE_OPERATION_TIMEDOUT => 'il sito non risponde (tempo scaduto)',
                CURLE_COULDNT_CONNECT => 'connessione rifiutata',
                // 60: CURLE_PEER_FAILED_VERIFICATION (not defined on every PHP build).
                CURLE_SSL_CONNECT_ERROR, 60 => 'certificato HTTPS non valido',
                default => 'il sito non risponde',
            }];
        }
        return ['status' => $status, 'location' => is_string($location) && $location !== '' ? $location : null, 'error' => null];
    }
}
