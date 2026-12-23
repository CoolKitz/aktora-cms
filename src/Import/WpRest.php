<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Import;

use Aktora\I18n\PanelText;

/**
 * Talks to the REST API of a WordPress site, through SafeFetcher only (https, public addresses, the site's own host).
 * Finds the API by itself, with pretty permalinks (/wp-json/) or without (?rest_route=). The application password,
 * when given, goes in each request's Authorization header and nowhere else.
 */
final class WpRest
{
    /** Big enough for a page of 50 long posts, small enough for a shared host's memory. */
    public const MAX_BYTES = 16 * 1024 * 1024;

    /**
     * @param string $root "https://host/path/wp-json/" (pretty) or "https://host/path/" (rest_route)
     */
    private function __construct(private SafeFetcher $fetcher, private string $root, private bool $pretty, private ?string $auth)
    {
    }

    /**
     * The site address as typed (with or without https://, with or without a path), made into an https address
     * without query or fragment. Null when it is not a site address.
     */
    public static function siteUrl(string $input): ?string
    {
        $input = trim($input);
        if ($input === '' || strlen($input) > 250 || preg_match('/[\x00-\x20\x7F<>"\'\\\\]/', $input) === 1) {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $input) !== 1) {
            $input = 'https://' . $input;
        }
        $p = parse_url($input);
        if (
            !is_array($p) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || !isset($p['host'])
            || isset($p['user']) || isset($p['pass']) || (isset($p['port']) && $p['port'] !== 443)
        ) {
            return null;
        }
        $host = strtolower($p['host']);
        // A name, never an address in disguise: the last label (the domain ending) has letters ("127.1" is refused).
        if (
            preg_match('/^[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?)+$/D', $host) !== 1 || filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/\.[0-9]+$/D', $host) === 1
        ) {
            return null;
        }
        $path = rtrim($p['path'] ?? '', '/');
        // Someone may paste the address of the API itself, or of the admin.
        $path = (string)preg_replace('#/(wp-json|wp-admin|wp-login\.php|index\.php)(/.*)?$#i', '', $path);
        if (preg_match('#^(/[A-Za-z0-9._~%\-]+)*$#D', $path) !== 1) {
            return null;
        }
        return 'https://' . $host . $path;
    }

    /**
     * Finds the API of the site and reads its index.
     * @param \Closure(string $host, int $maxBytes): SafeFetcher $fetcherFor
     * @return array{0: ?self, 1: array<string,mixed>, 2: ?string} the client, the index (name, description, home,
     *         namespaces), or an error for the user
     */
    public static function discover(string $siteUrl, ?string $auth, \Closure $fetcherFor, float $deadline): array
    {
        $host = (string)parse_url($siteUrl, PHP_URL_HOST);
        $fetcher = $fetcherFor($host, self::MAX_BYTES);
        $lastError = null;
        $blocked = false;
        foreach ([true, false] as $pretty) {
            $client = new self($fetcher, $siteUrl . ($pretty ? '/wp-json/' : '/'), $pretty, null);
            [$status, $data, $error] = $client->get('/', ['_fields' => 'name,description,url,home,namespaces']);
            if ($error !== null && $status === 0) {
                // Not an API answer (no connection, an address refused): the other form will not do better.
                return [null, [], self::networkError($error)];
            }
            if ($status === 200 && is_array($data) && in_array('wp/v2', array_map('strval', (array)($data['namespaces'] ?? [])), true)) {
                $client->auth = $auth;
                return [$client, $data, null];
            }
            $blocked = $blocked || in_array($status, [401, 403], true);
            $lastError = $error;
        }
        if ($blocked) {
            return [null, [], PanelText::t('Il sito risponde, ma blocca l\'API REST (di solito un plugin di sicurezza o una protezione come Cloudflare). Riattivala per il tempo dell\'importazione, oppure usa il file di esportazione qui sotto.')];
        }
        return [null, [], $lastError !== null
            ? PanelText::t('A questo indirizzo non risponde un sito WordPress con l\'API REST attiva ({error}). Controlla l\'indirizzo, oppure usa il file di esportazione qui sotto.', ['error' => $lastError])
            : PanelText::t('A questo indirizzo non risponde un sito WordPress con l\'API REST attiva. Controlla l\'indirizzo, oppure usa il file di esportazione qui sotto.')];
    }

    /** A client for an API already found (a later step of the same import). */
    public static function resume(string $root, bool $pretty, ?string $auth, SafeFetcher $fetcher): self
    {
        return new self($fetcher, $root, $pretty, $auth);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function pretty(): bool
    {
        return $this->pretty;
    }

    public function authenticated(): bool
    {
        return $this->auth !== null;
    }

    /**
     * One GET to the API, the answer decoded.
     * @param array<string, string|int> $query
     * @return array{0: int, 1: mixed, 2: ?string} status, decoded JSON (null if not JSON), error for the user
     */
    public function get(string $route, array $query = [], ?float $deadline = null): array
    {
        $route = '/' . ltrim($route, '/');
        if ($this->pretty) {
            $url = $this->root . ltrim($route, '/');
            $url = $query === [] ? $url : $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        } else {
            $url = $this->root . '?' . http_build_query(['rest_route' => $route] + $query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = ['Accept' => 'application/json'];
        if ($this->auth !== null) {
            $headers['Authorization'] = 'Basic ' . base64_encode($this->auth);
        }
        [$status, $body, $error] = $this->fetcher->request($url, $deadline, $headers);
        if ($error !== null) {
            return [0, null, $error];
        }
        $data = json_decode(self::stripBom($body), true, 64);
        if (!is_array($data)) {
            return [$status, null, $status === 200 ? PanelText::t('risposta non in formato JSON') : PanelText::t('il sito ha risposto {status}', ['status' => $status])];
        }
        if ($status !== 200) {
            $message = is_string($data['message'] ?? null) ? WpContent::plain($data['message'], 200) : '';
            return [$status, $data, $message !== '' ? PanelText::t('il sito ha risposto {status}: {message}', ['status' => $status, 'message' => $message]) : PanelText::t('il sito ha risposto {status}', ['status' => $status])];
        }
        return [$status, $data, null];
    }

    /**
     * The user the application password belongs to, with what they may do.
     * @return array{0: ?array{name: string, caps: array<string,bool>}, 1: ?string}
     */
    public function me(?float $deadline = null): array
    {
        [$status, $data, $error] = $this->get('/wp/v2/users/me', ['context' => 'edit', '_fields' => 'id,name,capabilities'], $deadline);
        if ($status === 401 || $status === 403) {
            return [null, PanelText::t('Nome utente o password per le applicazioni non accettati dal sito WordPress. Controlla di aver copiato la password per le applicazioni (non quella con cui accedi) e il nome utente.')];
        }
        if ($error !== null || !is_array($data)) {
            return [null, PanelText::t('Non è stato possibile verificare l\'utente WordPress ({error}).', ['error' => $error ?? PanelText::t('risposta inattesa')])];
        }
        $caps = [];
        foreach (['edit_pages', 'edit_posts', 'edit_others_pages', 'edit_others_posts', 'read_private_pages', 'read_private_posts', 'activate_plugins', 'manage_options'] as $cap) {
            $caps[$cap] = ($data['capabilities'][$cap] ?? false) === true;
        }
        return [['name' => WpContent::plain((string)($data['name'] ?? ''), 100), 'caps' => $caps], null];
    }

    private static function stripBom(string $s): string
    {
        // Some plugins print a BOM or blank lines before the API's JSON.
        return ltrim(str_starts_with($s, "\xEF\xBB\xBF") ? substr($s, 3) : $s);
    }

    private static function networkError(string $error): string
    {
        return PanelText::t('Il sito non è raggiungibile: {error}. {brand} si collega solo in https a indirizzi pubblici.', ['error' => $error, 'brand' => \Aktora\Core\Brand::NAME]);
    }
}
