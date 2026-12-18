<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Update;

use Aktora\Core\App;
use Aktora\Notify\Email;
use Aktora\I18n\PanelText;

/**
 * "Modalità Hub": the overview of the sites that take updates from the update server, in the publisher's own Aktora.
 * On only when config.php has a hub secret (the same one as hub.json on the server). The Hub reads what the
 * server knows (keys, last contacts, the sites' reports) with signed requests; it never signs or publishes versions.
 */
final class Hub
{
    public const CACHE_TTL = 300;
    /** After a failed read, the server is left alone this long (the last good list is shown meanwhile). */
    public const RETRY_AFTER = 300;
    /** At most this many sites are taken from the server; the email lists at most MAIL_LINES problems. */
    public const MAX_SITES = 2000;
    public const MAIL_LINES = 50;
    /** A site that has not called for this long is a problem. */
    public const SILENT_AFTER = 172800;

    /** @var \Closure(string, list<string>, ?string, int, ?string=): array{status:int, body:string} */
    private \Closure $transport;
    /** @var \Closure(): int */
    private \Closure $now;

    /**
     * @param (\Closure(string, list<string>, ?string, int, ?string=): array{status:int, body:string})|null $transport
     * @param (\Closure(): int)|null $now
     */
    public function __construct(private App $app, ?\Closure $transport = null, ?\Closure $now = null)
    {
        // Eight seconds at most (connection within three): the Hub reads after the response, but the daily email does not.
        $this->transport = $transport ?? static fn(string $url, array $headers, ?string $saveTo, int $max, ?string $post = null): array => UpdateClient::curl($url, $headers, $saveTo, $max, $post, 8);
        $this->now = $now ?? static fn(): int => time();
    }

    public function enabled(): bool
    {
        return strlen($this->secret()) >= 32;
    }

    public function server(): string
    {
        $hub = (array)($this->app->config()['hub'] ?? []);
        return rtrim(is_string($hub['server'] ?? null) && $hub['server'] !== '' ? $hub['server'] : $this->app->updater()->server(), '/');
    }

    private function secret(): string
    {
        $hub = (array)($this->app->config()['hub'] ?? []);
        return is_string($hub['secret'] ?? null) ? $hub['secret'] : '';
    }

    /** What is signed: a fixed label, the method, the address from /v1/ on, the time, the nonce, the body's hash. */
    public static function sign(string $secret, string $method, string $canonical, int $time, string $nonce, string $body): string
    {
        return hash_hmac('sha256', "aktora-hub-v1\n$method\n$canonical\n$time\n$nonce\n" . hash('sha256', $body), $secret);
    }

    // ---- the overview ---------------------------------------------------------------------------------------

    /**
     * The sites as the server knows them, from the cache: what the page shows at once. "stale" when a new read is
     * due (older than five minutes, or from a clock that was ahead), unless the last read failed less than five
     * minutes ago.
     * @return array{fetched:int, latest:array<string,string>, sites:list<array<string,mixed>>, error:string, stale:bool}
     */
    public function cached(): array
    {
        $now = ($this->now)();
        $c = json_decode((string)@file_get_contents($this->cacheFile()), true);
        $c = is_array($c) ? $c : [];
        $fetched = is_int($c['fetched'] ?? null) && $c['fetched'] <= $now + 60 ? $c['fetched'] : 0;
        $failed = is_int($c['failed_at'] ?? null) && $c['failed_at'] <= $now + 60 ? $c['failed_at'] : 0;
        $out = [
            'fetched' => $fetched,
            'latest' => self::latest($c['latest'] ?? null),
            'sites' => $fetched > 0 ? self::sites($c['sites'] ?? null, $now) : [],
            'error' => $failed > 0 && is_string($c['error'] ?? null) ? mb_substr($c['error'], 0, 300) : '',
        ];
        // Also out of date when this site was updated since (its own version in the list was the old one).
        $out['stale'] = ($now - $fetched >= self::CACHE_TTL && $now - $failed >= self::RETRY_AFTER) || ($c['dirty'] ?? null) === true
            || ($fetched > 0 && ($c['self'] ?? null) !== App::VERSION);
        return $out;
    }

    /**
     * Reads the server when the cache is stale (always with $fresh) and keeps the answer; when the server cannot
     * be reached, the last good list with the reason, and no new try for five minutes.
     * @return array{fetched:int, latest:array<string,string>, sites:list<array<string,mixed>>, error:string}
     */
    public function overview(bool $fresh = false): array
    {
        $cached = $this->cached();
        $stale = $cached['stale'];
        unset($cached['stale']);
        if (!$fresh && !$stale) {
            return $cached;
        }
        @mkdir(dirname($this->cacheFile()), 0750, true);
        // One read at a time (a page opened while "Aggiorna l'elenco" is still reading does not start another).
        $lock = @fopen($this->cacheFile() . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return $cached;
        }
        try {
            $now = ($this->now)();
            try {
                $data = ['fetched' => $now] + $this->fetch() + ['error' => ''];
                $this->store($data + ['failed_at' => 0, 'self' => App::VERSION]);
            } catch (UpdateException $e) {
                $data = ['fetched' => $cached['fetched'], 'latest' => $cached['latest'], 'sites' => $cached['sites'], 'error' => $e->getMessage()];
                $this->store($data + ['failed_at' => $now, 'self' => App::VERSION]);
            }
            return $data;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** A read of the server is under way (in another request). */
    public function reading(): bool
    {
        $lock = @fopen($this->cacheFile() . '.lock', 'c');
        if ($lock === false) {
            return false;
        }
        $free = flock($lock, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($lock, LOCK_UN);
        }
        fclose($lock);
        return !$free;
    }

    /** The cached list is out of date: the next page reads the server again (after its response). */
    public function markStale(): void
    {
        $c = json_decode((string)@file_get_contents($this->cacheFile()), true);
        if (is_array($c)) {
            $this->store(['dirty' => true, 'failed_at' => 0] + $c);
        }
    }

    private function cacheFile(): string
    {
        return $this->app->storageDir() . '/cache/hub-sites.json';
    }

    /** @param array<string,mixed> $data */
    private function store(array $data): void
    {
        $file = $this->cacheFile();
        @mkdir(dirname($file), 0750, true);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
            @chmod($tmp, 0600);
            @rename($tmp, $file);
        }
    }

    /** @return array{latest:array<string,string>, sites:list<array<string,mixed>>} */
    private function fetch(): array
    {
        $r = $this->request('GET', '/v1/hub/sites', '', 4 * 1048576);
        $data = json_decode($r['body'], true);
        if (!is_array($data)) {
            throw new UpdateException(PanelText::t('Il server degli aggiornamenti ha risposto con un errore ({status}).', ['status' => $r['status']]));
        }
        return ['latest' => self::latest($data['latest'] ?? null), 'sites' => self::sites($data['sites'] ?? null, ($this->now)())];
    }

    /**
     * One signed request to the update server; a 200 answer, or the reason in an exception.
     * @return array{status:int, body:string}
     */
    private function request(string $method, string $path, string $body, int $max): array
    {
        if (!$this->enabled()) {
            throw new UpdateException(PanelText::t('La modalità Hub non è attiva.'));
        }
        $server = $this->server();
        if (!UpdateClient::serverAllowed($server)) {
            throw new UpdateException(PanelText::t('L\'indirizzo del server degli aggiornamenti non è valido (serve https).'));
        }
        $time = ($this->now)();
        $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $headers = [
            'X-Aktora-Hub-Time: ' . $time,
            'X-Aktora-Hub-Nonce: ' . $nonce,
            'X-Aktora-Hub-Signature: ' . self::sign($this->secret(), $method, $path, $time, $nonce, $body),
            'Accept: application/json',
        ];
        $r = ($this->transport)($server . $path, $headers, null, $max, $method === 'POST' ? $body : null);
        $word = (string)(json_decode($r['body'], true)['error'] ?? '');
        return match (true) {
            $r['status'] === 200 => $r,
            $r['status'] === 0 => throw new UpdateException(PanelText::t('Server degli aggiornamenti non raggiungibile.')),
            $r['status'] === 401 => throw new UpdateException(PanelText::t('Il server degli aggiornamenti non riconosce la firma dell\'Hub: controlla che il segreto in config.php sia lo stesso di hub.json sul server e che l\'ora di questo server sia giusta.')),
            $r['status'] === 404 => throw new UpdateException(PanelText::t('Il server degli aggiornamenti non ha questa funzione dell\'Hub: carica la versione nuova di www/index.php (e hub.json).')),
            $r['status'] === 400 && $word === 'exists' => throw new UpdateException(PanelText::t('Esiste già un sito con questo identificativo.')),
            $r['status'] === 400 && $word === 'unknown' => throw new UpdateException(PanelText::t('Il server non conosce questo sito.')),
            $r['status'] === 400 && $word === 'storage' => throw new UpdateException(PanelText::t('Il server non riesce a leggere o scrivere i suoi dati (keys.json o commands.json): nulla è stato cambiato. Controlla i file in aktora-updates-data sul server (c\'è anche keys.json.bak).')),
            $r['status'] === 400 => throw new UpdateException(PanelText::t('Il server ha rifiutato la richiesta (dati non validi o versione non disponibile per quel sito).')),
            default => throw new UpdateException(PanelText::t('Il server degli aggiornamenti ha risposto con un errore ({status}).', ['status' => $r['status']])),
        };
    }

    // ---- what the Hub does ----------------------------------------------------------------------------------

    /** @param array<string,mixed> $payload */
    private function act(array $payload): void
    {
        $r = $this->request('POST', '/v1/hub/action', (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 65536);
        // Done only when the server says so: any other 200 (an error page, a proxy) is not a success.
        if ((json_decode($r['body'], true)['ok'] ?? null) !== true) {
            throw new UpdateException(PanelText::t('Il server degli aggiornamenti non ha confermato l\'operazione: ricarica l\'elenco e controlla.'));
        }
        // The list changed: read again after the response (the page says so and reloads by itself).
        $this->markStale();
    }

    /**
     * A new site key: made here, shown once (returned), only its SHA-256 goes to the server.
     */
    public function createKey(string $id, string $name, string $domain, bool $preview): string
    {
        $key = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->act(['action' => 'create_key', 'id' => $id, 'name' => $name, 'domain' => $domain, 'preview' => $preview, 'hash' => hash('sha256', $key)]);
        return $key;
    }

    public function editKey(string $id, string $name, string $domain, bool $preview): void
    {
        $this->act(['action' => 'edit_key', 'id' => $id, 'name' => $name, 'domain' => $domain, 'preview' => $preview]);
    }

    public function setHold(string $id, bool $hold): void
    {
        $this->act(['action' => 'set_hold', 'id' => $id, 'hold' => $hold]);
    }

    public function setActive(string $id, bool $active): void
    {
        $this->act(['action' => 'set_active', 'id' => $id, 'active' => $active]);
    }

    /** @param list<string> $ids */
    public function updateNow(array $ids, string $version): void
    {
        $this->act(['action' => 'command', 'ids' => $ids, 'version' => $version]);
    }

    public function cancelCommand(string $id): void
    {
        $this->act(['action' => 'cancel', 'id' => $id]);
    }

    /** A domain as typed (with or without https:// and www.), or null when it is not one. */
    public static function normalizeDomain(string $raw): ?string
    {
        $d = strtolower(trim($raw));
        $d = (string)preg_replace('#^https?://#', '', $d);
        $d = rtrim((string)preg_replace('#[/?\#].*$#', '', $d), '.');
        $d = (string)preg_replace('/^www\./', '', $d);
        if ($d === '') {
            // Something typed that cleans away to nothing ("//a.com", "https://") is not "no domain".
            return trim($raw) === '' ? '' : null;
        }
        return strlen($d) <= 253 && preg_match('/^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}[a-z0-9]\z/', $d) === 1 ? $d : null;
    }

    /** @return array<string,string> newest version per channel */
    private static function latest(mixed $raw): array
    {
        $out = [];
        foreach (['stable', 'preview'] as $c) {
            $v = is_array($raw) ? ($raw[$c] ?? '') : '';
            $out[$c] = is_string($v) && Manifest::validVersion($v) ? $v : '';
        }
        return $out;
    }

    /**
     * The server's answer, checked field by field: it comes from another machine, and the reports from the sites.
     * Times after $now (a few minutes of tolerance) count as unknown: a date in the future must not keep a silent
     * site looking alive.
     * @return list<array<string,mixed>>
     */
    private static function sites(mixed $raw, int $now): array
    {
        $raw = is_array($raw) ? array_slice($raw, 0, self::MAX_SITES) : [];
        $text = static fn(mixed $v, int $max): string => is_string($v) ? mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v)), 0, $max) : '';
        $int = static fn(mixed $v): int => is_int($v) && $v >= 0 && $v <= $now + 300 ? $v : 0;
        $version = static fn(mixed $v): string => is_string($v) && Manifest::validVersion($v) ? $v : '';
        $out = [];
        foreach ($raw as $s) {
            if (!is_array($s) || !is_string($s['id'] ?? null) || preg_match('/^[a-z0-9][a-z0-9-]{1,40}\z/', $s['id']) !== 1) {
                continue;
            }
            $seen = is_array($s['seen'] ?? null) ? $s['seen'] : [];
            $r = is_array($s['report'] ?? null) ? $s['report'] : null;
            $seenAt = $int(is_string($seen['at'] ?? null) ? (int)strtotime($seen['at']) : 0);
            $report = null;
            if ($r !== null) {
                $url = $text($r['site_url'] ?? null, 200);
                $last = is_array($r['last_update'] ?? null) ? $r['last_update'] : null;
                $window = $text($r['window'] ?? null, 5);
                $report = [
                    'received' => $int($r['received'] ?? null),
                    'version' => $version($r['version'] ?? null),
                    'php' => is_string($r['php'] ?? null) && preg_match('/^\d{1,2}\.\d{1,2}(\.\d{1,3})?\z/', $r['php']) === 1 ? $r['php'] : '',
                    'db' => in_array($r['db'] ?? null, ['mysql', 'sqlite'], true) ? (string)$r['db'] : '',
                    'db_version' => $text($r['db_version'] ?? null, 60),
                    'site_name' => $text($r['site_name'] ?? null, 120),
                    'site_url' => preg_match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[A-Za-z0-9._~\-/]*)?\z#', $url) === 1 ? $url : '',
                    'channel' => in_array($r['channel'] ?? null, ['stable', 'preview'], true) ? (string)$r['channel'] : '',
                    'auto' => ($r['auto'] ?? null) === true,
                    'window' => preg_match('/^(\d{1,2})-(\d{1,2})\z/', $window, $w) === 1 ? [min(23, (int)$w[1]), min(23, (int)$w[2])] : null,
                    'backup_last' => $int($r['backup_last'] ?? null),
                    'cron_last' => $int($r['cron_last'] ?? null),
                    'accepts_commands' => ($r['accepts_commands'] ?? null) === true,
                    'last_update' => $last !== null && in_array($last['result'] ?? null, ['ok', 'failed', 'rolledback'], true)
                        ? ['result' => (string)$last['result'], 'version' => $version($last['version'] ?? null), 'at' => $int($last['at'] ?? null)]
                        : null,
                ];
            }
            $c = is_array($s['command'] ?? null) ? $s['command'] : null;
            $domain = is_string($s['domain'] ?? null) && preg_match('/^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}[a-z0-9]\z/', $s['domain']) === 1 ? $s['domain'] : '';
            $out[] = [
                'id' => $s['id'],
                'name' => $text($s['name'] ?? null, 120) ?: $s['id'],
                'active' => ($s['active'] ?? null) === true,
                'preview' => ($s['preview'] ?? null) === true,
                'created' => $text($s['created'] ?? null, 10),
                'domain' => $domain,
                'hold' => ($s['hold'] ?? null) === true,
                'command' => $c !== null && $version($c['version'] ?? null) !== '' ? ['version' => $version($c['version']), 'at' => $int($c['at'] ?? null)] : null,
                'seen_version' => $version($seen['version'] ?? null),
                'seen_at' => $seenAt,
                'report' => $report,
            ];
        }
        usort($out, static fn(array $a, array $b): int => strcasecmp((string)$a['name'], (string)$b['name']));
        return $out;
    }

    // ---- what the overview says -----------------------------------------------------------------------------

    /**
     * The state of one site: "off" (key disabled), "err" (silent, never seen, last update gone wrong), "warn"
     * (behind the newest version of its channel), "ok".
     * @param array<string,mixed> $site
     * @param array<string,string> $latest
     * Also: "held" (the Hub holds its updates), "command" (an "Aggiorna ora" waiting), "domain_ok" (the address the
     * site declares is on the domain registered with its key, or none is registered).
     * @return array{level:string, label:string, version:string, channel:string, contact:int, newest:string, held:bool, command:?array{version:string, at:int}, domain_ok:bool}
     */
    public function status(array $site, array $latest, int $now): array
    {
        $r = is_array($site['report'] ?? null) ? $site['report'] : [];
        // A time in the future is unknown (sites() already drops them; this holds for any caller).
        $known = static fn(mixed $t): int => is_int($t) && $t > 0 && $t <= $now + 300 ? $t : 0;
        $seenAt = $known($site['seen_at'] ?? 0);
        $received = $known($r['received'] ?? 0);
        $contact = max($seenAt, $received);
        // The version told last: a list read after the report (right after an update, when the server kept the
        // report of a minute before) knows better than the report.
        $seenVersion = (string)($site['seen_version'] ?? '');
        $reportVersion = (string)($r['version'] ?? '');
        $version = $seenVersion !== '' && ($seenAt >= $received || $reportVersion === '') ? $seenVersion : ($reportVersion ?: $seenVersion);
        $channel = (string)(($r['channel'] ?? '') ?: (!empty($site['preview']) ? 'preview' : 'stable'));
        $newest = $latest[$channel] ?? '';
        $behind = $version !== '' && $newest !== '' && version_compare($version, $newest, '<');
        $domain = (string)($site['domain'] ?? '');
        $host = strtolower((string)parse_url((string)($r['site_url'] ?? ''), PHP_URL_HOST));
        $domainOk = $domain === '' || $host === '' || $host === $domain || str_ends_with($host, '.' . $domain);
        $command = is_array($site['command'] ?? null) ? $site['command'] : null;
        $out = ['level' => 'ok', 'label' => PanelText::t('Aggiornato'), 'version' => $version, 'channel' => $channel, 'contact' => $contact, 'newest' => $newest,
            'held' => !empty($site['hold']), 'command' => $command, 'domain_ok' => $domainOk];
        $last = is_array($r['last_update'] ?? null) ? $r['last_update'] : null;
        if (empty($site['active'])) {
            return ['level' => 'off', 'label' => PanelText::t('Chiave disattivata')] + $out;
        }
        if ($contact === 0) {
            return ['level' => 'err', 'label' => PanelText::t('Mai collegato')] + $out;
        }
        if ($now - $contact > self::SILENT_AFTER) {
            return ['level' => 'err', 'label' => PanelText::t('Nessun contatto da {n} giorni', ['n' => intdiv($now - $contact, 86400)])] + $out;
        }
        if ($behind && $last !== null && $last['result'] !== 'ok') {
            return ['level' => 'err', 'label' => $last['result'] === 'failed' ? PanelText::t('Aggiornamento non riuscito') : ($last['version'] ? PanelText::t('Tornato alla {version}', ['version' => (string)$last['version']]) : PanelText::t('Tornato alla versione precedente'))] + $out;
        }
        if ($behind) {
            return ['level' => 'warn', 'label' => PanelText::t('Da aggiornare alla {version}', ['version' => $newest])] + $out;
        }
        if ($version === '') {
            return ['level' => 'warn', 'label' => PanelText::t('Versione sconosciuta')] + $out;
        }
        if (!$domainOk) {
            return ['level' => 'warn', 'label' => PanelText::t('Indirizzo su un altro dominio')] + $out;
        }
        return $out;
    }

    /**
     * Once a day (Maintenance): an email to the update recipients only when something is wrong. Returns how
     * many problems were reported (0: no email).
     */
    public function dailyDigest(): int
    {
        if (!$this->enabled()) {
            return 0;
        }
        $now = ($this->now)();
        $o = $this->overview(true);
        $groups = $this->app->autoUpdater()->recipientsByLanguage();
        // The problems, written in a language (the labels of status() follow it).
        $problems = function () use ($o, $now): array {
            $lines = [];
            if ($o['error'] !== '') {
                $lines[] = PanelText::t('Server degli aggiornamenti: {error}', ['error' => $o['error']]);
            }
            foreach ($o['sites'] as $site) {
                $st = $this->status($site, $o['latest'], $now);
                if ($st['level'] === 'err') {
                    $lines[] = $st['version'] !== ''
                        ? PanelText::t('{name} ({id}): {status}, versione {version}', ['name' => $site['name'], 'id' => $site['id'], 'status' => $st['label'], 'version' => $st['version']])
                        : PanelText::t('{name} ({id}): {status}', ['name' => $site['name'], 'id' => $site['id'], 'status' => $st['label']]);
                }
            }
            return $lines;
        };
        $count = count(PanelText::inLanguage(PanelText::DEFAULT, $problems));
        if ($count === 0 || $groups === []) {
            return 0;
        }
        $site = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME)));
        $mailer = $this->app->mailer()->withTimeout(10);
        $to = 0;
        foreach ($groups as $lang => $addresses) {
            [$subject, $text] = PanelText::inLanguage($lang, function () use ($problems, $count, $site): array {
                $lines = $problems();
                if ($count > self::MAIL_LINES) {
                    $lines = array_slice($lines, 0, self::MAIL_LINES);
                    $lines[] = PanelText::t('… e altri {count} nella pagina Siti collegati.', ['count' => $count - self::MAIL_LINES]);
                }
                $label = $count === 1 ? PanelText::t('1 problema') : PanelText::t('{count} problemi', ['count' => $count]);
                $text = (new Email(PanelText::t('Hub'), $count === 1 ? PanelText::t('C\'è un problema nei siti collegati') : PanelText::t('Ci sono {count} problemi nei siti collegati', ['count' => $count])))
                    ->status('err', $label)
                    ->items($lines, '', false)
                    ->button(PanelText::t('Apri Siti collegati'), $this->app->panelLink('/admin/hub'))
                    ->note(PanelText::t('Questa email arriva una volta al giorno finché c\'è un problema.'))
                    ->footer(PanelText::t('Gli indirizzi sono quelli degli avvisi in Sistema → Aggiornamenti.'));
                return ['[' . $site . '] ' . PanelText::t('Hub: {problems}', ['problems' => $label]), $text];
            });
            foreach ($addresses as $address) {
                if (!$mailer->send([$address], $subject, $text)) {
                    $this->app->logger()->warning('Hub digest failed: ' . $mailer->lastError());
                }
            }
            $to += count($addresses);
        }
        $this->app->audit()->record(null, 'hub.digest', 'aktora', null, 'system', 'aktora', ['problems' => $count, 'to' => $to]);
        return $count;
    }
}
