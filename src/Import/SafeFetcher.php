<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Import;

use Aktora\I18n\PanelText;

/**
 * Downloads a file of the site being imported, and nothing else: https only, only the host named in the export
 * (or its www./bare twin), never an address that resolves to a private, loopback or reserved IP. The connection
 * goes to the IP that was checked (no second DNS lookup to rebind), redirects are followed by hand and checked
 * again, and the body is cut off past the size limit.
 */
final class SafeFetcher
{
    private const TIMEOUT = 20;
    private const MAX_REDIRECTS = 3;

    /** @var \Closure(string): list<string> */
    private \Closure $resolve;
    /** @var \Closure(string, string, int, int, array<string,string>): array{status:int, body:string, location:?string, error:?string} */
    private \Closure $transport;

    /**
     * @param null|\Closure(string $host): list<string> $resolve
     * @param null|\Closure(string $url, string $ip, int $maxBytes, int $timeout, array<string,string> $headers): array{status:int, body:string, location:?string, error:?string} $transport
     */
    public function __construct(private string $allowedHost, private int $maxBytes, ?\Closure $resolve = null, ?\Closure $transport = null)
    {
        $this->allowedHost = strtolower((string)preg_replace('/^www\./i', '', $allowedHost));
        $this->resolve = $resolve ?? static fn(string $host): array => self::dnsLookup($host);
        $this->transport = $transport ?? static fn(string $url, string $ip, int $max, int $timeout = self::TIMEOUT, array $headers = []): array => self::curlGet($url, $ip, $max, $timeout, $headers);
    }

    public function host(): string
    {
        return $this->allowedHost;
    }

    /**
     * @param float|null $deadline microtime() by which to be done: each request gets what is left (3–20 s)
     * @return array{0: ?string, 1: ?string} body, or an error for the report
     */
    public function fetch(string $url, ?float $deadline = null): array
    {
        [$status, $body, $error] = $this->request($url, $deadline);
        if ($error !== null) {
            return [null, $error];
        }
        if ($status !== 200) {
            return [null, PanelText::t('il sito ha risposto {status}', ['status' => $status])];
        }
        if ($body === '') {
            return [null, PanelText::t('file vuoto')];
        }
        return [$body, null];
    }

    /**
     * Like fetch, but any final status comes back with its body (an API answers 401 or 404 with a JSON error).
     * Request headers (an API's Authorization) are sent only to the very host first asked: a redirect elsewhere,
     * even to the www. twin, goes without them.
     * @param array<string,string> $headers
     * @return array{0: int, 1: string, 2: ?string} status, body, error (then status 0)
     */
    public function request(string $url, ?float $deadline = null, array $headers = []): array
    {
        $firstHost = strtolower((string)parse_url($url, PHP_URL_HOST));
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $timeout = $deadline === null ? self::TIMEOUT : (int)max(3, min(self::TIMEOUT, ceil($deadline - microtime(true))));
            [$host, $error] = $this->check($url);
            if ($error !== null || $host === null) {
                return [0, '', $error ?? PanelText::t('indirizzo non valido')];
            }
            $ips = array_values(array_filter(($this->resolve)($host), static fn(string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
            if ($ips === []) {
                return [0, '', PanelText::t('dominio non raggiungibile')];
            }
            foreach ($ips as $ip) {
                if (!self::isPublicIp($ip)) {
                    return [0, '', PanelText::t('il dominio porta a un indirizzo interno o riservato')];
                }
            }
            $sent = $host === $firstHost ? $headers : [];
            $res = ($this->transport)($url, $ips[0], $this->maxBytes, $timeout, $sent);
            if ($res['error'] !== null) {
                return [0, '', $res['error']];
            }
            if (in_array($res['status'], [301, 302, 303, 307, 308], true) && $res['location'] !== null) {
                $url = self::absolute($res['location'], $url);
                continue;
            }
            return [$res['status'], $res['body'], null];
        }
        return [0, '', PanelText::t('troppi reindirizzamenti')];
    }

    /** @return array{0: ?string, 1: ?string} host, error */
    private function check(string $url): array
    {
        if (strlen($url) > 2000 || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return [null, PanelText::t('indirizzo non valido')];
        }
        $p = parse_url($url);
        if (!is_array($p) || strtolower($p['scheme'] ?? '') !== 'https' || !isset($p['host'])) {
            return [null, PanelText::t('solo indirizzi https')];
        }
        if (isset($p['user']) || isset($p['pass']) || (isset($p['port']) && $p['port'] !== 443)) {
            return [null, PanelText::t('indirizzo non consentito')];
        }
        $host = strtolower($p['host']);
        if ((string)preg_replace('/^www\./', '', $host) !== $this->allowedHost) {
            return [null, PanelText::t('l\'indirizzo porta a un altro dominio ({host})', ['host' => $host])];
        }
        return [$host, null];
    }

    /** Not public: private, loopback, link-local, shared, documentation, multicast, translation and tunnel ranges. */
    private const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4',
        '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32',
        '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    public static function isPublicIp(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        foreach (self::BLOCKED as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $netBin = (string)inet_pton($net);
            if (strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bits = (int)$bits;
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($bin[$bytes]) ^ ord($netBin[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return false;
            }
        }
        return true;
    }

    private static function absolute(string $location, string $base): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $p = parse_url($base);
        $origin = 'https://' . ($p['host'] ?? '');
        return str_starts_with($location, '/') ? $origin . $location : $origin . '/' . $location;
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

    /**
     * @param array<string,string> $headers
     * @return array{status:int, body:string, location:?string, error:?string}
     */
    private static function curlGet(string $url, string $ip, int $maxBytes, int $timeout = self::TIMEOUT, array $headers = []): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'location' => null, 'error' => PanelText::t('estensione cURL non disponibile sul server')];
        }
        $host = (string)parse_url($url, PHP_URL_HOST);
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'location' => null, 'error' => PanelText::t('download non avviato')];
        }
        $body = '';
        $tooBig = false;
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE => [$host . ':443:' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            // A proxy from the environment would resolve the name itself and undo the pinning to the checked IP.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => (\Aktora\Core\Brand::NAME . ' CMS (importazione da WordPress)'),
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => array_map(static fn(string $k, string $v): string => $k . ': ' . $v, array_keys($headers), array_values($headers)),
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$tooBig, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooBig = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $error = curl_error($ch);
        unset($ch);
        if ($tooBig) {
            return ['status' => 0, 'body' => '', 'location' => null, 'error' => PanelText::t('file troppo grande (max {n} MB)', ['n' => (int)round($maxBytes / 1048576)])];
        }
        if ($ok === false) {
            return ['status' => 0, 'body' => '', 'location' => null, 'error' => $error !== '' ? PanelText::t('download non riuscito ({error})', ['error' => $error]) : PanelText::t('download non riuscito')];
        }
        return ['status' => $status, 'body' => $body, 'location' => is_string($location) && $location !== '' ? $location : null, 'error' => null];
    }
}
