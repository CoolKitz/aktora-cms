<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Update;

use Aktora\Backup\BackupException;
use Aktora\Core\App;
use Aktora\Core\Migrator;
use Aktora\I18n\PanelText;

/**
 * Updates this installation from the update server, one step per request (shared hosting time limits):
 * download → check and unpack → backup → swap the code → verify on the new code → finish.
 * After the swap, any failure is undone by a rescue script written beforehand from the old code
 * (public/aktora-rescue-<token>.php): it puts the old code back, then the database as it was, and removes itself.
 * State lives in storage/updates/state.json.
 */
final class Updater
{
    public const LOCK = '.aktora-updating';
    public const STEPS = [
        'download' => 'Scaricamento del pacchetto',
        'extract' => 'Controllo del pacchetto',
        'backup' => 'Backup di database e file',
        'swap' => 'Preparazione e sostituzione del codice',
        'verify' => 'Verifica della nuova versione',
        'finish' => 'Pulizia',
    ];
    public const CHANNELS = ['stable' => 'Stabile', 'preview' => 'Anteprima'];
    private const RESCUE_TTL = 7200;

    /** The name of a step (STEPS) in the language of the panel. */
    public static function stepLabel(string $step): string
    {
        return match ($step) {
            'download' => \Aktora\I18n\PanelText::t('Scaricamento del pacchetto'),
            'extract' => \Aktora\I18n\PanelText::t('Controllo del pacchetto'),
            'backup' => \Aktora\I18n\PanelText::t('Backup di database e file'),
            'swap' => \Aktora\I18n\PanelText::t('Preparazione e sostituzione del codice'),
            'verify' => \Aktora\I18n\PanelText::t('Verifica della nuova versione'),
            'finish' => \Aktora\I18n\PanelText::t('Pulizia'),
            default => self::STEPS[$step] ?? $step,
        };
    }

    /** The name of a channel (CHANNELS) in the language of the panel. */
    public static function channelLabel(string $channel): string
    {
        return match ($channel) {
            'stable' => \Aktora\I18n\PanelText::t('Stabile'),
            'preview' => \Aktora\I18n\PanelText::t('Anteprima'),
            default => self::CHANNELS[$channel] ?? $channel,
        };
    }

    private string $root;
    private string $dir;
    /** @var \Closure(): string */
    private \Closure $runningVersion;
    /** @var array{url:string, secret:string} the rescue prepared by the last swap */
    private array $lastRescue = ['url' => '', 'secret' => ''];

    /** @var list<string> */
    private array $publicKeys;

    /**
     * @param (\Closure(): string)|null $runningVersion for tests: the version of the code now in place
     * @param list<string>|null $publicKeys for tests: keys accepted instead of Signing::PUBLIC_KEYS
     */
    public function __construct(private App $app, ?string $root = null, private ?UpdateClient $client = null, ?\Closure $runningVersion = null, ?array $publicKeys = null)
    {
        $this->publicKeys = $publicKeys ?? Signing::PUBLIC_KEYS;
        $this->root = $root ?? $app->rootDir();
        $this->dir = $app->storageDir() . '/updates';
        $this->runningVersion = $runningVersion ?? static fn(): string => App::VERSION;
    }

    public function runningVersion(): string
    {
        return ($this->runningVersion)();
    }

    /** The version written in the files now on disk ('' if unreadable). */
    public function versionOnDisk(): string
    {
        return self::versionIn($this->root);
    }

    // ---- settings -------------------------------------------------------------------------------------------

    public function server(): string
    {
        return (string)($this->app->config()['update_server'] ?? UpdateClient::DEFAULT_SERVER);
    }

    public function channel(): string
    {
        $c = $this->app->settings()->get('update_channel', 'stable');
        return isset(self::CHANNELS[$c]) ? $c : 'stable';
    }

    public function hasKey(): bool
    {
        return $this->app->settings()->get('update_key', '') !== '';
    }

    public function saveSettings(?string $key, string $channel, bool $report = true, bool $commands = true): void
    {
        $s = $this->app->settings();
        $s->set('update_report', $report ? '1' : '0');
        $s->set('update_accept_commands', $commands ? '1' : '0');
        if ($key !== null) {
            // Another key (or none): the hold and the commands of the old one no longer apply.
            $s->set('update_hold', '0');
            $s->set('update_hold_at', '0');
            $s->set('update_cmd_next', '0');
            $s->set('update_key', $key === '' ? '' : $this->app->crypto()->encrypt($key));
        }
        $s->set('update_channel', isset(self::CHANNELS[$channel]) ? $channel : 'stable');
        $s->set('update_check', '');
    }

    private function client(): UpdateClient
    {
        if ($this->client !== null) {
            return $this->client;
        }
        $enc = $this->app->settings()->get('update_key', '');
        $key = '';
        if ($enc !== '') {
            try {
                $key = $this->app->crypto()->decrypt($enc);
            } catch (\Throwable) {
                $key = '';
            }
        }
        return $this->client = new UpdateClient($this->server(), $key, ($this->runningVersion)());
    }

    // ---- what is available ----------------------------------------------------------------------------------

    /** Fetches and verifies the signed list; remembers the newest list seen so an older one is refused later. */
    public function manifest(): Manifest
    {
        // One mark per channel: the two lists are signed at different times.
        $s = $this->app->settings();
        $key = 'update_seen_' . $this->channel();
        $seen = (int)$s->get($key, '0');
        $m = Manifest::parse($this->client()->manifestBody($this->channel()), $this->publicKeys, $this->channel(), time(), $seen);
        if ($m->generated > $seen) {
            $s->set($key, (string)$m->generated);
        }
        return $m;
    }

    /**
     * Looks for a newer version and keeps the answer for the panel.
     * @return array{checked:int, newest:?array{version:string, sha256:string, size:int, php_min:string, notes:string, released:string, listed:int}, patch?:?array{version:string, sha256:string, size:int, php_min:string, notes:string, released:string, listed:int}, notes:list<array{version:string, notes:string, released:string}>, error:string}
     */
    public function check(): array
    {
        $current = ($this->runningVersion)();
        try {
            $m = $this->manifest();
            $newest = $m->newest($current);
            $result = ['checked' => time(), 'newest' => $newest, 'patch' => $m->newestPatch($current), 'notes' => $newest !== null ? $m->notesBetween($current, $newest['version']) : [], 'error' => ''];
            $this->sendReport(true);
        } catch (UpdateException $e) {
            $result = ['checked' => time(), 'newest' => null, 'patch' => null, 'notes' => [], 'error' => $e->getMessage()];
        }
        $this->app->settings()->set('update_check', (string)json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $result;
    }

    /**
     * How this site is doing, for the Hub: versions (PHP without its last number), database, backups, the last update
     * (for a finished way back, by itself or by hand, the version gone back to), automatic updates, cron.
     * Nothing personal: no users, no content. Not sent when the site turned it off (update_report).
     * @return array<string,mixed>
     */
    public function report(): array
    {
        $s = $this->app->settings();
        $db = $this->app->db();
        try {
            $dbVersion = (string)$db->pdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable) {
            $dbVersion = '';
        }
        $last = $db->fetch("SELECT action, target_id, created_at FROM {audit_log} WHERE action IN ('update.completed', 'update.failed', 'update.rolledback') ORDER BY id DESC LIMIT 1");
        $auto = $this->app->autoUpdater();
        [$from, $to] = $auto->window();
        return [
            'version' => ($this->runningVersion)(),
            'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'db' => $db->driver(),
            'db_version' => mb_substr($dbVersion, 0, 60),
            'site_name' => $s->get('site_name', ''),
            'site_url' => $s->get('site_url', ''),
            'channel' => $this->channel(),
            'auto' => $auto->enabled(),
            'window' => $from . '-' . $to,
            'backup_last' => (int)$s->get('backup_last', '0'),
            'cron_last' => (int)$s->get('update_cron_last', '0'),
            'accepts_commands' => $this->acceptsCommands(),
            'last_update' => $last === null ? null : [
                'result' => match ($last['action']) {
            'update.completed' => 'ok', 'update.failed' => 'failed', default => 'rolledback'
                },
                'version' => (string)$last['target_id'],
                'at' => (int)strtotime($last['created_at'] . ' UTC'),
            ],
        ];
    }

    public function reports(): bool
    {
        return $this->app->settings()->get('update_report', '1') === '1';
    }

    /**
     * What the Hub asks of this site (server's GET /v1/commands): updates held, and maybe "update to version X now".
     * @return array{hold:bool, update:?array{id:string, version:string}}
     */
    public function commands(): array
    {
        $data = json_decode($this->client()->commandsBody(), true);
        // Only a real answer of the server changes anything (not an error page of a proxy that answers 200).
        if (!is_array($data) || !is_bool($data['hold'] ?? null)) {
            throw new UpdateException('Risposta del server dei comandi non valida.');
        }
        $u = is_array($data['update'] ?? null) ? $data['update'] : null;
        $update = $u !== null && is_string($u['id'] ?? null) && preg_match('/^[a-f0-9]{16}\z/', $u['id']) === 1
            && is_string($u['version'] ?? null) && Manifest::validVersion($u['version']) ? ['id' => $u['id'], 'version' => $u['version']] : null;
        $hold = $data['hold'];
        $s = $this->app->settings();
        $s->set('update_hold', $hold ? '1' : '0');
        // When it was last confirmed: a hold the server stops confirming (no answer, key switched off) runs out.
        $s->set('update_hold_at', $hold ? (string)time() : '0');
        return ['hold' => $hold, 'update' => $hold ? null : $update];
    }

    /** Best effort: a report that does not arrive changes nothing for the site (4 seconds at most). */
    /**
     * Sends the report. Refused because one came less than a minute ago (right after an update, the report of the
     * old version was sent just before), it is tried again once a minute or so later ($retry), not at the next check.
     */
    public function sendReport(bool $retry): void
    {
        $s = $this->app->settings();
        if (!$this->reports()) {
            return;
        }
        try {
            $this->client()->report($this->report());
            $s->set('update_report_retry', '0');
        } catch (\Throwable $e) {
            if ($retry && $e instanceof UpdateException && $e->getCode() === 429) {
                $s->set('update_report_retry', (string)(time() + self::REPORT_RETRY));
                return;
            }
            $this->app->logger()->warning('Update report not sent: ' . $e->getMessage());
        }
    }

    /** @return array{checked:int, newest:?array{version:string, sha256:string, size:int, php_min:string, notes:string, released:string, listed:int}, patch?:?array{version:string, sha256:string, size:int, php_min:string, notes:string, released:string, listed:int}, notes:list<array{version:string, notes:string, released:string}>, error:string}|null */
    public function lastCheck(): ?array
    {
        $data = json_decode($this->app->settings()->get('update_check', ''), true);
        if (!is_array($data) || !isset($data['checked'])) {
            return null;
        }
        /** @var array{checked:int, newest:?array{version:string, sha256:string, size:int, php_min:string, notes:string, released:string, listed:int}, patch?:?array{version:string, sha256:string, size:int, php_min:string, notes:string, released:string, listed:int}, notes:list<array{version:string, notes:string, released:string}>, error:string} $data */
        return $data;
    }

    /**
     * What the server must allow before an update starts.
     * @return list<array{label:string, ok:bool, detail:string}>
     */
    public function requirements(?string $phpMin = null, int $size = 0): array
    {
        $writable = [];
        foreach (array_unique(array_merge(['', 'public'], Package::ITEMS)) as $item) {
            $path = $this->root . ($item === '' ? '' : '/' . $item);
            if (file_exists($path) && !is_writable($path)) {
                $writable[] = $item === '' ? PanelText::t('cartella principale') : $item;
            }
        }
        $space = @disk_free_space($this->app->storageDir());
        $free = $space === false ? null : (int)$space;
        $need = max(80 * 1048576, $size * 6);
        $out = [
            ['label' => PanelText::t('PHP {version} o successivo', ['version' => $phpMin ?? '8.2']), 'ok' => version_compare(PHP_VERSION, $phpMin ?? '8.2', '>='), 'detail' => PanelText::t('Questo server: PHP {version}', ['version' => PHP_VERSION])],
            ['label' => PanelText::t('Estensioni zip, curl e sodium'), 'ok' => class_exists(\ZipArchive::class) && function_exists('curl_init') && function_exists('sodium_crypto_sign_verify_detached'), 'detail' => ''],
            ['label' => PanelText::t('Cartelle del codice scrivibili da PHP'), 'ok' => $writable === [], 'detail' => $writable === [] ? '' : PanelText::t('Non scrivibili: {list}', ['list' => implode(', ', $writable)])],
            ['label' => PanelText::t('Spazio libero'), 'ok' => $free === null || $free >= $need, 'detail' => $free === null ? PanelText::t('Non misurabile su questo server') : PanelText::t('Liberi {free} MB, servono circa {need} MB', ['free' => intdiv($free, 1048576), 'need' => intdiv($need, 1048576)])],
            ['label' => PanelText::t('Chiave di aggiornamento del sito'), 'ok' => $this->hasKey(), 'detail' => ''],
        ];
        return $out;
    }

    // ---- the update itself ----------------------------------------------------------------------------------

    /** @return array<string,mixed>|null */
    public function state(): ?array
    {
        $data = is_file($this->dir . '/state.json') ? json_decode((string)file_get_contents($this->dir . '/state.json'), true) : null;
        return is_array($data) ? $data : null;
    }

    public function busy(): bool
    {
        $s = $this->state();
        return $s !== null && in_array($s['step'] ?? '', array_keys(self::STEPS), true);
    }

    /**
     * Starts an update to the newest version of the channel; returns the target version. $expected is the version
     * the page showed: if the list changed meanwhile, nothing starts.
     */
    public function start(?int $userId, string $expected = '', bool $auto = false, ?int $now = null, bool $command = false): string
    {
        return $this->exclusive(fn(): string => $this->startLocked($userId, $expected, $auto || $command, $now ?? time(), $command));
    }

    /** A hold not confirmed by the server for this long runs out (a server gone silent cannot hold a site for ever). */
    public const HOLD_LASTS = 604800;

    /** Seconds before a report refused as too soon is sent again (the server takes one a minute). */
    public const REPORT_RETRY = 70;

    /**
     * Updates held by whoever manages the updates (the Hub's "Sospendi"): nothing starts, by hand or by itself,
     * while the server keeps confirming it (asked every half hour); unconfirmed for a week, or with another key, it is gone.
     */
    public function held(): bool
    {
        $s = $this->app->settings();
        return $s->get('update_hold', '0') === '1' && time() - (int)$s->get('update_hold_at', '0') < self::HOLD_LASTS;
    }

    /** Whether "Aggiorna ora" from the Hub is accepted (on unless the site turned it off). */
    public function acceptsCommands(): bool
    {
        return $this->app->settings()->get('update_accept_commands', '1') === '1';
    }

    /**
     * $auto: started by AutoUpdater, nobody at the page; only to the fix release $expected of the installed line,
     * and on the stable channel only once it has been listed for AutoUpdater::STABLE_DELAY (checked again on the
     * list just fetched: a cached check could be older than a withdrawal and a new build).
     * $command: asked by the Hub ("Aggiorna ora"), also nobody at the page: to $expected, any newer version listed
     * in the site's channel (still signed and checked like every other).
     */
    private function startLocked(?int $userId, string $expected, bool $auto, int $now, bool $command = false): string
    {
        if ($this->held()) {
            throw new UpdateException(PanelText::t('Gli aggiornamenti di questo sito sono sospesi da chi gestisce gli aggiornamenti.'));
        }
        if ($this->busy()) {
            throw new UpdateException(PanelText::t('C\'è già un aggiornamento in corso.'));
        }
        $current = ($this->runningVersion)();
        // A process still holding the code of before an update (the files on disk are another version) must not
        // start anything: it would update from a version that is no longer there.
        $onDisk = self::versionIn($this->root);
        if ($onDisk !== '' && $onDisk !== $current) {
            throw new UpdateException(PanelText::t('Il codice è appena cambiato (ora è la {version}): riprova.', ['version' => $onDisk]));
        }
        $manifest = $this->manifest();
        $target = $auto ? $manifest->find($expected) : $manifest->newest($current);
        if ($command) {
            if ($target === null || !version_compare($target['version'], $current, '>')) {
                throw new UpdateException(PanelText::t('La versione {version} chiesta da chi gestisce gli aggiornamenti non è più nuova di quella installata o non è nell\'elenco.', ['version' => $expected]));
            }
        } elseif ($auto) {
            if ($target === null || !Manifest::isPatch($current, $target['version'])) {
                throw new UpdateException(PanelText::t('La versione {version} non è una correzione installabile da sola.', ['version' => $expected]));
            }
            if ($this->channel() === 'stable' && ($target['listed'] <= 0 || $target['listed'] + AutoUpdater::STABLE_DELAY > $now)) {
                throw new UpdateException(PanelText::t('La versione {version} non è ancora installabile da sola sul canale stabile.', ['version' => $expected]));
            }
        }
        if ($target === null) {
            throw new UpdateException(PanelText::t('Questo sito ha già la versione più recente.'));
        }
        if ($expected !== '' && $expected !== $target['version']) {
            throw new UpdateException(PanelText::t('La versione disponibile è cambiata (ora è la {version}): controlla le novità e riprova.', ['version' => $target['version']]));
        }
        foreach ($this->requirements($target['php_min'], $target['size']) as $r) {
            if (!$r['ok']) {
                throw new UpdateException($r['detail'] !== '' ? PanelText::t('Requisito mancante: {label} ({detail}).', ['label' => $r['label'], 'detail' => $r['detail']]) : PanelText::t('Requisito mancante: {label}.', ['label' => $r['label']]));
            }
        }
        $this->cleanWork();
        @mkdir($this->dir, 0750, true);
        if (!is_file($this->dir . '/.htaccess')) {
            @file_put_contents($this->dir . '/.htaccess', "Require all denied\n");
        }
        $this->save([
            'id' => bin2hex(random_bytes(8)), 'from' => $current, 'to' => $target['version'], 'sha256' => $target['sha256'], 'size' => $target['size'],
            'step' => 'download', 'started' => time(), 'user' => $userId, 'message' => '', 'backup' => '', 'rescue' => '', 'auto' => $auto,
            'command' => $command,
        ]);
        $this->app->audit()->record($userId, 'update.started', 'aktora', $target['version'], '', '', ['from' => $current]);
        return $target['version'];
    }

    /**
     * Does the current step and moves on.
     * @return array{status:string, step:string, label:string, message:string, rescue?:array{url:string, secret:string}}
     */
    public function step(): array
    {
        try {
            return $this->exclusive(fn(): array => $this->stepLocked(), false);
        } catch (Busy) {
            $s = $this->state();
            $step = (string)($s['step'] ?? '');
            return ['status' => 'wait', 'step' => $step, 'label' => isset(self::STEPS[$step]) ? self::stepLabel($step) : '', 'message' => ''];
        }
    }

    /** @return array{status:string, step:string, label:string, message:string, rescue?:array{url:string, secret:string}} */
    private function stepLocked(): array
    {
        $s = $this->state();
        if ($s === null || !isset(self::STEPS[$s['step'] ?? ''])) {
            return ['status' => 'idle', 'step' => '', 'label' => '', 'message' => ''];
        }
        $step = (string)$s['step'];
        // The new code is on disk but this process still holds another one: not its job, nothing failed.
        if ($step === 'verify' && ($this->runningVersion)() !== $s['to'] && self::versionIn($this->root) === $s['to']) {
            return ['status' => 'wait', 'step' => $step, 'label' => self::stepLabel($step), 'message' => ''];
        }
        @set_time_limit(300);
        try {
            $next = match ($step) {
                'download' => $this->doDownload($s),
                'extract' => $this->doCheck($s),
                'backup' => $this->doBackup($s),
                'swap' => $this->doSwap($s),
                'verify' => $this->doVerify($s),
                default => $this->doFinish($s),
            };
        } catch (\Throwable $e) {
            $message = $e instanceof UpdateException || $e instanceof BackupException ? $e->getMessage() : PanelText::t('Errore imprevisto (i dettagli sono nel registro del sito).');
            $this->app->logger()->error('Update ' . $step . ' failed: ' . $e->getMessage());
            if (in_array($step, ['verify', 'finish'], true)) {
                // The new code is in place: the rescue script puts the old one back. Until then the site stays
                // closed to visitors (the lock no longer expires): the new code did not pass the check.
                $s['step'] = 'rescue';
                $s['message'] = $message;
                $this->save($s);
                $this->lock(true, empty($s['auto']) ? 'hold' : 'auto');
                return ['status' => 'rescue', 'step' => $step, 'label' => self::stepLabel($step), 'message' => $message];
            }
            $this->fail($s, $message);
            return ['status' => 'failed', 'step' => $step, 'label' => self::stepLabel($step), 'message' => $message];
        }
        if ($next === 'done') {
            return ['status' => 'done', 'step' => $step, 'label' => self::stepLabel($step), 'message' => PanelText::t('{brand} è aggiornato alla versione {version}.', ['brand' => \Aktora\Core\Brand::NAME, 'version' => (string)$s['to']])];
        }
        $out = ['status' => 'running', 'step' => $next, 'label' => self::stepLabel($next), 'message' => ''];
        if ($step === 'swap') {
            $out['rescue'] = $this->lastRescue;
        }
        return $out;
    }

    /** @param array<string,mixed> $s */
    private function doDownload(array $s): string
    {
        $zip = $this->dir . '/package.zip';
        $this->client()->download((string)$s['to'], $zip, (int)$s['size']);
        if (!is_file($zip) || filesize($zip) !== (int)$s['size'] || !hash_equals((string)$s['sha256'], (string)hash_file('sha256', $zip))) {
            @unlink($zip);
            throw new UpdateException(PanelText::t('Il pacchetto scaricato non corrisponde a quello firmato: aggiornamento bloccato.'));
        }
        return $this->advance($s, 'extract');
    }

    /** @param array<string,mixed> $s */
    private function doCheck(array $s): string
    {
        $zip = $this->packageChecked($s);
        // Tables the new version's migrations create: the only ones a way back may drop.
        $db = $this->app->db();
        $s['added_tables'] = array_map(static fn(string $t): string => $db->table($t), array_values(array_diff(Package::declaredTables($zip), Migrator::declaredTables($this->root . '/migrations'))));
        return $this->advance($s, 'backup');
    }

    /**
     * The downloaded package, checked again (it sits on disk between two requests).
     * @param array<string,mixed> $s
     */
    private function packageChecked(array $s): string
    {
        $zip = $this->dir . '/package.zip';
        if (!is_file($zip) || !hash_equals((string)$s['sha256'], (string)hash_file('sha256', $zip))) {
            throw new UpdateException(PanelText::t('Il pacchetto è cambiato dopo lo scaricamento: aggiornamento bloccato.'));
        }
        Package::check($zip, (string)$s['to']);
        return $zip;
    }

    /** @param array<string,mixed> $s */
    private function doBackup(array $s): string
    {
        $tables = SchemaSnapshot::capture($this->app->db(), Migrator::ownTables($this->app->db(), Migrator::declaredTables($this->root . '/migrations')));
        $added = array_values(array_filter((array)($s['added_tables'] ?? []), 'is_string'));
        file_put_contents($this->dir . '/schema.json', SchemaSnapshot::seal(['tables' => $tables, 'added' => $added], $this->sealKey()));
        $s['backup'] = basename($this->app->backups()->create(null, 'aggiornamento'));
        return $this->advance($s, 'swap');
    }

    /** @param array<string,mixed> $s */
    private function doSwap(array $s): string
    {
        if (!is_file($this->dir . '/schema.json') || $this->app->backups()->path((string)$s['backup']) === null) {
            throw new UpdateException(PanelText::t('Preparazione incompleta: aggiornamento interrotto prima di toccare il codice.'));
        }
        // A swap that stopped half way (time limit, memory, a restart of the server): put back what it moved, then
        // start again. The copy of the old code in previous/ is never thrown away while the swap is not finished.
        $ours = is_file($this->dir . '/previous/.tag') && (string)file_get_contents($this->dir . '/previous/.tag') === (string)($s['id'] ?? '');
        if (is_file($this->dir . '/swap-started') || ($ours && self::versionIn($this->root) !== (string)$s['to'])) {
            $problems = CodeSwap::restore($this->root, $this->dir . '/previous', Package::ITEMS, $this->dir . '/trash-' . bin2hex(random_bytes(4)));
            if ($problems !== []) {
                throw new UpdateException(PanelText::t('Una sostituzione interrotta non si è potuta annullare ({items}): ricarica la versione precedente via FTP.', ['items' => implode(', ', $problems)]));
            }
            @unlink($this->dir . '/swap-started');
        } elseif (is_dir($this->dir . '/previous/src') && self::versionIn($this->root) === (string)$s['to']) {
            // Already swapped (a step repeated on a stale state): never move the copy of the old code again.
            return $this->advance($s, 'verify');
        }
        // Unpacked now, from the package checked again, and moved into place in the same request: nothing on disk
        // can be swapped in between.
        $zip = $this->packageChecked($s);
        CodeSwap::rrmdir($this->dir . '/staging');
        Package::extract($zip, $this->dir . '/staging');
        CodeSwap::rrmdir($this->dir . '/previous');
        $this->prepareRescueCopy();
        if (empty($s['auto'])) {
            $this->lastRescue = $this->writeRescue($s);
            $s = (array)$this->state();
        }
        $this->lock(true, empty($s['auto']) ? '' : 'auto');
        file_put_contents($this->dir . '/swap-started', (string)time());
        try {
            CodeSwap::apply($this->root, $this->dir . '/staging', $this->dir . '/previous', Package::ITEMS, (string)($s['id'] ?? ''));
        } catch (\Throwable $e) {
            @unlink($this->dir . '/swap-started');
            $this->lock(false);
            $this->removeRescue($s);
            CodeSwap::rrmdir($this->dir . '/staging');
            throw new UpdateException(self::swapMessage($e->getMessage()));
        }
        $next = $this->advance($s, 'verify');
        @unlink($this->dir . '/swap-started');
        // Starts that failed while files were moving do not count against the new code.
        CodeSwap::rrmdir($this->dir . '/boots');
        return $next;
    }

    /**
     * Runs on the new code: right version, every migration applied, templates and database working.
     * @param array<string,mixed> $s
     */
    private function doVerify(array $s): string
    {
        if (($this->runningVersion)() !== $s['to']) {
            throw new UpdateException(PanelText::t('Dopo la sostituzione risulta ancora la versione {version}.', ['version' => ($this->runningVersion)()]));
        }
        $this->app->migrator()->migrate();
        if (is_file($this->app->storageDir() . '/cache/schema.failed')) {
            throw new UpdateException(PanelText::t('Le modifiche al database della nuova versione non sono andate a buon fine.'));
        }
        $this->app->db()->fetchAll('SELECT name FROM {migrations}');
        $this->app->view()->render('admin/error', ['status' => 503, 'message' => 'verifica', 'nonce' => 'verifica', 'url' => fn(string $p): string => $this->app->url($p)]);
        return $this->advance($s, 'finish');
    }

    /** @param array<string,mixed> $s */
    private function doFinish(array $s): string
    {
        $this->removeRescue($s);
        CodeSwap::rrmdir($this->dir . '/staging');
        CodeSwap::rrmdir($this->dir . '/boots');
        @unlink($this->dir . '/package.zip');
        $this->lock(false);
        $s['step'] = 'done';
        $s['finished'] = time();
        $s['message'] = '';
        $this->save($s);
        $this->app->settings()->set('update_check', '');
        // A fresh look at the list (and a report with the new version) on the next request, by hand as automatically.
        $this->app->settings()->set('update_next_check', '0');
        $this->app->settings()->set('update_next_tick', '0');
        $this->app->audit()->record(isset($s['user']) ? (int)$s['user'] : null, 'update.completed', 'aktora', (string)$s['to'], '', '', ['from' => $s['from']]);
        return 'done';
    }

    /**
     * Back to the version before the last update: same rescue as a failed update (code, then the database as it
     * was just before the update; whatever changed since is lost).
     * @return array{url:string, secret:string}
     */
    public function prepareRollback(?int $userId): array
    {
        return $this->exclusive(fn(): array => $this->prepareRollbackLocked($userId));
    }

    /** @return array{url:string, secret:string} */
    private function prepareRollbackLocked(?int $userId): array
    {
        $s = $this->state();
        if (!$this->canRollback()) {
            throw new UpdateException(PanelText::t('Non c\'è una versione precedente da rimettere.'));
        }
        /** @var array<string,mixed> $s */
        $this->removeRescue($s);
        // Back from a finished update, maybe days later: tokens, OAuth apps and sessions of that moment would come
        // back, so they are revoked as in any restore. During an update (nothing changed meanwhile) they are kept.
        $s['revoke'] = ($s['step'] ?? '') === 'done' || !empty($s['revoke']);
        // The automatic updates must not install the same version again the next night.
        $this->app->settings()->set('update_auto_skip', (string)($s['to'] ?? ''));
        $s['step'] = 'rollback';
        $this->save($s);
        $this->prepareRescueCopy();
        $rescue = $this->writeRescue($s);
        $this->lock(true, 'hold');
        $this->app->audit()->record($userId, 'update.rollback', 'aktora', (string)$s['from'], '', '', ['from' => $s['to']]);
        return $rescue;
    }

    /** After an update, or when one stopped after the swap (page closed, rescue not finished). */
    public function canRollback(): bool
    {
        $s = $this->state();
        if ($s === null || !is_dir($this->dir . '/previous') || !is_file($this->dir . '/schema.json') || $this->app->backups()->path((string)($s['backup'] ?? '')) === null) {
            return false;
        }
        $step = (string)($s['step'] ?? '');
        return ($step === 'done' && ($this->runningVersion)() === ($s['to'] ?? '')) || in_array($step, ['verify', 'finish', 'rescue', 'rescue-db', 'rollback'], true);
    }

    /**
     * Gives up an update that stopped before the swap, or closes the report of one that failed or went back.
     * Decided on the state alone: once the code may have been swapped, only the way back can close it.
     */
    public function dismiss(): void
    {
        $this->exclusive(function (): void {
            $s = $this->state();
            if ($s !== null && !in_array($s['step'] ?? '', ['failed', 'rolledback', 'download', 'extract', 'backup'], true)) {
                throw new UpdateException(PanelText::t('Il codice potrebbe essere già stato sostituito: usa "Torna alla versione precedente".'));
            }
            if ($s !== null) {
                $this->removeRescue($s);
                if (!empty($s['auto']) && isset(self::STEPS[(string)$s['step']])) {
                    // An automatic update given up from the page: not started again by itself.
                    $this->app->settings()->set('update_auto_skip', (string)($s['to'] ?? ''));
                }
            }
            $this->cleanWork();
            @unlink($this->dir . '/state.json');
        });
    }

    // ---- helpers --------------------------------------------------------------------------------------------

    /** @param array<string,mixed> $s */
    private function advance(array $s, string $next): string
    {
        $s['step'] = $next;
        $this->save($s);
        return $next;
    }

    /** @param array<string,mixed> $s */
    private function fail(array $s, string $message): void
    {
        $this->cleanWork();
        $s['step'] = 'failed';
        $s['message'] = $message;
        $this->save($s);
        $this->app->audit()->record(isset($s['user']) ? (int)$s['user'] : null, 'update.failed', 'aktora', (string)($s['to'] ?? ''), '', '', ['message' => $message]);
    }

    private function cleanWork(): void
    {
        CodeSwap::rrmdir($this->dir . '/staging');
        @unlink($this->dir . '/package.zip');
    }

    /** @param array<string,mixed> $s */
    private function save(array $s): void
    {
        @mkdir($this->dir, 0750, true);
        $tmp = $this->dir . '/state.json.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, (string)json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        rename($tmp, $this->dir . '/state.json');
    }

    /**
     * The visitor lock read by public/index.php. Plain: expires after 30 minutes. "hold": kept until the way back
     * (new code not verified, someone at the page). "auto": an automatic update; index.php lets it move on after
     * answering visitors, and puts the old code back by itself if the new one stays unverified for 10 minutes.
     */
    private function lock(bool $on, string $mode = ''): void
    {
        $file = $this->root . '/public/' . self::LOCK;
        if (!$on) {
            @unlink($file);
            return;
        }
        $content = match ($mode) {
            'hold' => 'hold',
            'auto' => 'auto',
            default => (string)time(),
        };
        @file_put_contents($file, $content);
    }

    // ---- the way back without anyone at the page (automatic updates) -------------------------------------------

    /** Step one: the old code back in place (runs on the new code). The database follows on the next request. */
    public function autoRescueCode(): bool
    {
        return $this->exclusive(function (): bool {
            $s = $this->state();
            if ($s === null || empty($s['auto']) || !in_array($s['step'] ?? '', ['verify', 'finish', 'rescue'], true)) {
                return false;
            }
            $problems = CodeSwap::restore($this->root, $this->dir . '/previous', Package::ITEMS, $this->dir . '/trash-' . bin2hex(random_bytes(4)));
            if ($problems !== []) {
                $this->app->logger()->error('Automatic update, way back: could not restore ' . implode(', ', $problems));
                return false;
            }
            @file_put_contents($this->dir . '/rescue/code-done', (string)time());
            CodeSwap::rrmdir($this->dir . '/boots');
            @unlink($this->dir . '/swap-started');
            $s['step'] = 'rescue-db';
            $this->save($s);
            return true;
        }, false);
    }

    /** Step two, on the old code again: the database as it was just before the update. */
    public function autoRescueDb(): bool
    {
        return $this->exclusive(function (): bool {
            $s = $this->state();
            if ($s === null || ($s['step'] ?? '') !== 'rescue-db' || !is_file($this->dir . '/rescue/code-done')) {
                return false;
            }
            $message = PanelText::t('Versione {version} rimessa da sola, con il database com\'era prima dell\'aggiornamento.', ['version' => (string)($s['from'] ?? '')]);
            try {
                $schema = SchemaSnapshot::open((string)@file_get_contents($this->dir . '/schema.json'), $this->sealKey());
                if ($schema === null) {
                    throw new \RuntimeException('schema.json missing or not sealed by this installation');
                }
                SchemaSnapshot::restore($this->app->db(), $schema['tables'], $schema['added']);
                $this->app->backups()->restore((string)$s['backup'], null, true);
            } catch (\Throwable $e) {
                $this->app->logger()->error('Automatic update, way back of the database: ' . $e->getMessage());
                $message = PanelText::t('Il codice precedente è a posto, ma il database non è stato ripristinato: ripristina il backup {backup} dalla pagina Backup.', ['backup' => (string)$s['backup']]);
            }
            // After the database came back (with the settings of before the update): this version is not tried again.
            $this->app->settings()->set('update_auto_skip', (string)($s['to'] ?? ''));
            $s['step'] = 'rolledback';
            $s['message'] = trim(((string)($s['message'] ?? '')) . ' ' . $message);
            $this->save($s);
            @unlink($this->dir . '/rescue/code-done');
            CodeSwap::rrmdir($this->dir . '/boots');
            CodeSwap::rrmdir($this->dir . '/previous');
            $this->cleanWork();
            $this->lock(false);
            $this->app->audit()->record(null, 'update.rolledback', 'aktora', (string)($s['from'] ?? ''), 'system', 'aktora', ['from' => $s['to'] ?? '', 'auto' => true]);
            return true;
        }, false);
    }

    /**
     * Runs $fn holding the update lock (one step, start, way back or dismiss at a time: two tabs or a double click
     * must never run two steps together). With $wait it tries for up to 10 seconds, then gives a message; without,
     * a busy lock throws Busy at once.
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    private function exclusive(\Closure $fn, bool $wait = true): mixed
    {
        @mkdir($this->dir, 0750, true);
        $fh = @fopen($this->dir . '/step.lock', 'c');
        if ($fh === false) {
            throw new UpdateException(PanelText::t('Impossibile bloccare l\'aggiornamento: la cartella storage non è scrivibile.'));
        }
        try {
            // Never an endless wait: a step may hold the lock for minutes (download, backup).
            $tries = $wait ? 50 : 0;
            while (!flock($fh, LOCK_EX | LOCK_NB)) {
                if ($tries-- <= 0) {
                    throw $wait ? new UpdateException(PanelText::t('Un altro passo dell\'aggiornamento è in corso: riprova tra qualche secondo.')) : new Busy();
                }
                usleep(200000);
            }
            return $fn();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * CodeSwap's message in the language of the panel (CodeSwap itself stays plain: the rescue script runs a copy
     * of it without the rest of the code).
     */
    private static function swapMessage(string $message): string
    {
        if ($message === 'Impossibile preparare la copia della versione attuale.') {
            return PanelText::t('Impossibile preparare la copia della versione attuale.');
        }
        if (preg_match('/^Impossibile sostituire (.+): il codice precedente è stato rimesso a posto\.\z/su', $message, $m) === 1) {
            return PanelText::t('Impossibile sostituire {item}: il codice precedente è stato rimesso a posto.', ['item' => $m[1]]);
        }
        return $message;
    }

    /** The version written in the code at $root (src/Core/App.php), or '' if unreadable. */
    private static function versionIn(string $root): string
    {
        $app = @file_get_contents($root . '/src/Core/App.php');
        return is_string($app) && preg_match("/^[ \t]*public const VERSION = '([0-9.]+)';/m", $app, $m) === 1 ? $m[1] : '';
    }

    /** Key that seals schema.json: the rescue runs its SQL, so it must come from this installation. */
    private function sealKey(): string
    {
        return (string)($this->app->config()['app_key'] ?? '');
    }

    /** Copies of the self-contained helpers (and the list of items) the way back runs even if the new code cannot. */
    private function prepareRescueCopy(): void
    {
        @mkdir($this->dir . '/rescue', 0750, true);
        @unlink($this->dir . '/rescue/code-done');
        if (
            !copy(__DIR__ . '/CodeSwap.php', $this->dir . '/rescue/CodeSwap.php') || !copy(__DIR__ . '/SchemaSnapshot.php', $this->dir . '/rescue/SchemaSnapshot.php')
            || @file_put_contents($this->dir . '/rescue/items.json', (string)json_encode(Package::ITEMS)) === false
        ) {
            throw new UpdateException(PanelText::t('Impossibile preparare il ritorno alla versione precedente.'));
        }
    }

    /**
     * Writes the rescue script from this (old) code: a copy of CodeSwap and a small entry point in public/ with a
     * random name, answering only to POST with the secret, for two hours. The secret goes to the browser only.
     * @param array<string,mixed> $s
     * @return array{url:string, secret:string}
     */
    private function writeRescue(array $s): array
    {
        $this->prepareRescueCopy();
        $token = bin2hex(random_bytes(16));
        $secret = bin2hex(random_bytes(32));
        $file = 'aktora-rescue-' . $token . '.php';
        $code = strtr((string)file_get_contents(__DIR__ . '/rescue.php.txt'), [
            "'__STORAGE__'" => var_export($this->app->storageDir(), true),
            "'__ROOT__'" => var_export($this->root, true),
            "'__HASH__'" => var_export(hash('sha256', $secret), true),
            "'__EXPIRES__'" => (string)(time() + self::RESCUE_TTL),
            "'__ITEMS__'" => var_export(Package::ITEMS, true),
        ]);
        if (@file_put_contents($this->root . '/public/' . $file, $code) === false) {
            throw new UpdateException(PanelText::t('Impossibile preparare il ritorno alla versione precedente.'));
        }
        $s['rescue'] = $file;
        $this->save($s);
        return ['url' => $this->app->url('/' . $file), 'secret' => $secret];
    }

    /** @param array<string,mixed> $s */
    private function removeRescue(array $s): void
    {
        $file = (string)($s['rescue'] ?? '');
        if (preg_match('/^aktora-rescue-[a-f0-9]{32}\.php$/', $file) === 1) {
            @unlink($this->root . '/public/' . $file);
        }
    }
}
