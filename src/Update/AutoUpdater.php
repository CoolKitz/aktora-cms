<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Update;

use Aktora\Core\App;
use Aktora\I18n\PanelText;
use Aktora\Notify\Email;
use Aktora\Users\Roles;

/**
 * Updates without anyone at the page: the periodic check, the email when a version comes out, and fix releases of
 * the installed line (0.33.2 → 0.33.x) installed by themselves in the night window, on the stable channel only
 * after STABLE_DELAY (time to withdraw a bad one). Driven by a cron ("php bin/aktora cron") where there is one, and
 * otherwise by the requests of the site: after a response, one unit of work at a time. The steps are those of the
 * update page, with the backup and the check; when the new code fails, the old one comes back by itself.
 */
final class AutoUpdater
{
    public const CHECK_EVERY = 43200;
    /** How often the site asks the Hub's server for commands ("Aggiorna ora", "Sospendi"), when a request comes. */
    public const COMMANDS_EVERY = 1800;
    /** Updates asked by the Hub carried out at most this many times a day (a compromised server cannot loop them). */
    public const COMMANDS_PER_DAY = 2;
    public const STABLE_DELAY = 172800;
    public const NOTIFY_MODES = ['admins' => 'Gli amministratori del sito', 'address' => 'Un indirizzo', 'both' => 'Entrambi'];

    /** @var \Closure(): int */
    private \Closure $now;
    /** This process moved the code (swap or way back): what it holds in memory is no longer what is on disk. */
    private bool $codeMoved = false;

    /** @param (\Closure(): int)|null $now for tests */
    /** The name of a way of sending the emails (NOTIFY_MODES) in the language of the panel. */
    public static function notifyLabel(string $mode): string
    {
        return match ($mode) {
            'admins' => \Aktora\I18n\PanelText::t('Gli amministratori del sito'),
            'address' => \Aktora\I18n\PanelText::t('Un indirizzo'),
            'both' => \Aktora\I18n\PanelText::t('Entrambi'),
            default => self::NOTIFY_MODES[$mode] ?? $mode,
        };
    }

    public function __construct(private App $app, private Updater $updater, ?\Closure $now = null)
    {
        $this->now = $now ?? static fn(): int => time();
    }

    // ---- settings -------------------------------------------------------------------------------------------

    public function enabled(): bool
    {
        return $this->app->settings()->get('update_auto', '0') === '1';
    }

    /** @return array{0:int, 1:int} hours of the night window, site time (from included, to excluded) */
    public function window(): array
    {
        $raw = explode('-', $this->app->settings()->get('update_window', '2-5'));
        $from = (int)$raw[0];
        $to = (int)($raw[1] ?? 5);
        return [max(0, min(23, $from)), max(0, min(23, $to))];
    }

    public function notifyMode(): string
    {
        $m = $this->app->settings()->get('update_notify', 'admins');
        return isset(self::NOTIFY_MODES[$m]) ? $m : 'admins';
    }

    public function saveSettings(bool $auto, int $from, int $to, string $mode, string $email): void
    {
        $s = $this->app->settings();
        $s->set('update_auto', $auto ? '1' : '0');
        $s->set('update_window', max(0, min(23, $from)) . '-' . max(0, min(23, $to)));
        $s->set('update_notify', isset(self::NOTIFY_MODES[$mode]) ? $mode : 'admins');
        $s->set('update_notify_email', filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_strtolower($email) : '');
        $s->set('update_next_tick', '0');
        // Turned off: an automatic update that has not touched the code yet stops here.
        $state = $this->updater->state();
        if (!$auto && $state !== null && !empty($state['auto']) && in_array($state['step'] ?? '', ['download', 'extract', 'backup'], true)) {
            try {
                $this->updater->dismiss();
            } catch (UpdateException) {
            }
        }
    }

    /** @return list<string> */
    public function recipients(): array
    {
        return array_keys($this->recipientLanguages());
    }

    /**
     * The recipients grouped by the language their email is written in: an administrator's own, the site's for
     * the address typed in Sistema → Aggiornamenti.
     * @return array<string, list<string>>
     */
    public function recipientsByLanguage(): array
    {
        $out = [];
        foreach ($this->recipientLanguages() as $email => $lang) {
            $out[$lang][] = $email;
        }
        return $out;
    }

    /** @return array<string, string> address => language, in the order of recipients() */
    private function recipientLanguages(): array
    {
        $mode = $this->notifyMode();
        $settings = $this->app->settings();
        $out = [];
        if ($mode !== 'admins') {
            $email = $settings->get('update_notify_email', '');
            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $out[$email] = App::panelLanguageOf(null, $settings);
            }
        }
        if ($mode !== 'address' || $out === []) {
            foreach ($this->app->users()->all() as $u) {
                if ($u['status'] === 'active' && $u['role'] === Roles::ADMIN && filter_var($u['email'], FILTER_VALIDATE_EMAIL) !== false) {
                    $out[mb_strtolower((string)$u['email'])] ??= App::panelLanguageOf($u, $settings);
                }
            }
        }
        return $out;
    }

    // ---- web cron (hosting that can only call an address, e.g. Ionos) ------------------------------------------

    /** The secret in the cron address, made on first use; stored encrypted. */
    public function cronKey(): string
    {
        $enc = $this->app->settings()->get('update_cron_key', '');
        if ($enc !== '') {
            try {
                $key = $this->app->crypto()->decrypt($enc);
                if (preg_match('/^[a-f0-9]{32}$/', $key) === 1) {
                    return $key;
                }
            } catch (\Throwable) {
            }
        }
        return $this->rotateCronKey();
    }

    public function rotateCronKey(): string
    {
        $key = bin2hex(random_bytes(16));
        $this->app->settings()->set('update_cron_key', $this->app->crypto()->encrypt($key));
        return $key;
    }

    /** Never makes or replaces the key (an anonymous request must not write anything). */
    public function cronKeyMatches(string $given): bool
    {
        $enc = $this->app->settings()->get('update_cron_key', '');
        if ($enc === '' || preg_match('/^[a-f0-9]{32}$/', $given) !== 1) {
            return false;
        }
        try {
            return hash_equals($this->app->crypto()->decrypt($enc), $given);
        } catch (\Throwable) {
            return false;
        }
    }

    public function cronPath(): string
    {
        return '/aktora/cron/' . $this->cronKey();
    }

    /**
     * Units of work one after another (a cron call, a visit while an automatic update holds the lock), until there
     * is nothing to do or the next unit needs a new request: after the swap the check must run on the new code,
     * after the old code came back the database must be restored by it.
     * @return list<string>
     */
    public function work(int $max = 20): array
    {
        $done = [];
        for ($i = 0; $i < $max; $i++) {
            $did = $this->tick();
            $done[] = $did;
            if ($did === 'swapped' || $did === 'rescue') {
                $this->codeMoved = true;
                $this->nudge();
                break;
            }
            if ($did === 'stale') {
                // Someone else moved the code under this process: hand over to a fresh request if work is left.
                if (!$this->codeMoved && $this->running()) {
                    $this->nudge();
                }
                break;
            }
            $more = str_starts_with($did, 'step:') && !str_ends_with($did, ':failed') && !str_ends_with($did, ':done')
                || $did === 'start' || ($did === 'check' && $this->running());
            if (!$more) {
                break;
            }
        }
        return $done;
    }

    /**
     * A request of the site to itself, so the next unit runs in a fresh process with the code now in place; it
     * answers at once and works after (see public/index.php). If the host blocks it, the next visit does it.
     */
    public function nudge(): void
    {
        $home = self::ownHome($this->app->settings()->get('site_url', ''));
        if ($home === '' || !function_exists('curl_init')) {
            return;
        }
        // The site's own address may redirect once or twice (http -> https, www): followed by hand and only towards
        // the same site, never to another host (a redirect rule on "/" could otherwise aim this request anywhere).
        $url = $home;
        for ($hop = 0; $hop <= 2; $hop++) {
            $ch = curl_init($url);
            if ($ch === false) {
                return;
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_NOSIGNAL => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => \Aktora\Core\Brand::USER_AGENT,
            ]);
            curl_exec($ch);
            $next = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            if (!is_string($next) || !self::sameSite($home, $next)) {
                return;
            }
            $url = $next;
        }
    }

    /**
     * Whether a redirect of the home page stays on this site: http(s), the same host or its www twin, the same port
     * (none, or the one in the site's address), no credentials, nothing cURL would read differently.
     */
    private static function sameSite(string $home, string $next): bool
    {
        if (preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[^\s\\\\]*)?$#D', $next) !== 1) {
            return false;
        }
        $a = parse_url($home);
        $b = parse_url($next);
        if (!is_array($a) || !is_array($b)) {
            return false;
        }
        $bare = static fn(string $host): string => (string)preg_replace('/^www\./', '', rtrim(strtolower($host), '.'));
        return $bare($a['host'] ?? '') === $bare($b['host'] ?? '') && ($a['port'] ?? null) === ($b['port'] ?? null);
    }

    /**
     * The home page of this site, from its own address (validated when saved, checked again here): plain http(s),
     * a host name, an optional port and path, nothing else. '' when it does not look like that.
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape file
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     */
    private static function ownHome(string $siteUrl): string
    {
        $url = rtrim($siteUrl, '/');
        return preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~\-/]*)?$#', $url) === 1 ? $url . '/' : '';
    }

    // ---- time -----------------------------------------------------------------------------------------------

    public function inWindow(int $at): bool
    {
        [$from, $to] = $this->window();
        $hour = (int)(new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone($this->app->time()->zoneName()))->format('G');
        return $from === $to || ($from < $to ? $hour >= $from && $hour < $to : $hour >= $from || $hour < $to);
    }

    /** The next moment the window opens (now if it is open). */
    public function windowOpens(int $at): int
    {
        for ($t = $at - $at % 3600, $i = 0; $i < 25; $t += 3600, $i++) {
            if ($this->inWindow($t)) {
                return max($at, $t);
            }
        }
        return $at;
    }

    /** Whether a request should give the updater a moment after its response (one setting, already loaded). */
    public function due(): bool
    {
        if ((int)$this->app->settings()->get('update_next_tick', '0') > ($this->now)()) {
            return false;
        }
        return $this->updater->hasKey() || $this->running();
    }

    /** An automatic update or a way back is in progress (work to do even without a key). */
    private function running(): bool
    {
        $s = $this->updater->state();
        $step = (string)($s['step'] ?? '');
        return $s !== null && ((!empty($s['auto']) && (isset(Updater::STEPS[$step]) || $step === 'rescue')) || $step === 'rescue-db');
    }

    // ---- the work -------------------------------------------------------------------------------------------

    /**
     * One unit of work; returns what was done ("step:<name>", "swapped", "rescue", "check", "start", "idle"...).
     * After "swapped" the next unit must run in a new process: this one still holds the old code.
     */
    public function tick(): string
    {
        // A process whose code in memory is not the code on disk (another request swapped it, or this one did)
        // does nothing: a fresh request will.
        $disk = $this->updater->versionOnDisk();
        if ($this->codeMoved || ($disk !== '' && $disk !== $this->updater->runningVersion())) {
            return 'stale';
        }
        $now = ($this->now)();
        $s = $this->updater->state();
        $step = (string)($s['step'] ?? '');
        try {
            if ($s !== null && !empty($s['auto']) && isset(Updater::STEPS[$step])) {
                return $this->advance($step);
            }
            if ($s !== null && !empty($s['auto']) && $step === 'rescue') {
                $done = $this->updater->autoRescueCode();
                $this->codeMoved = $done;
                $this->schedule($now);
                return $done ? 'rescue' : 'idle';
            }
            if ($s !== null && $step === 'rescue-db') {
                if ($this->updater->autoRescueDb()) {
                    $after = (array)$this->updater->state();
                    $auto = empty($after['command']);
                    $vars = ['version' => (string)($after['to'] ?? '')];
                    $message = (string)($after['message'] ?? '');
                    $this->tell(static fn(): array => self::notification(
                        $auto ? PanelText::t('Aggiornamento automatico annullato') : PanelText::t('Aggiornamento richiesto annullato'),
                        ($auto ? PanelText::t('L\'aggiornamento automatico alla versione {version} non ha superato la verifica ed è stato annullato da solo.', $vars)
                            : PanelText::t('L\'aggiornamento richiesto alla versione {version} non ha superato la verifica ed è stato annullato da solo.', $vars)) . "\n\n" . $message,
                        'err',
                        PanelText::t('Annullato, il sito è tornato com\'era')
                    ));
                    $this->app->settings()->set('update_auto_skip', (string)($after['to'] ?? ''));
                }
                $this->schedule($now);
                return 'rescued';
            }
        } catch (Busy) {
            return 'busy';
        }
        // Many visitors may arrive together: one of them checks, announces and starts; the others go on.
        $fh = @fopen($this->app->storageDir() . '/updates-auto.lock', 'c');
        if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
            return 'busy';
        }
        try {
            return $this->checkAndStart($now);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function checkAndStart(int $now): string
    {
        $did = 'idle';
        $s = $this->app->settings();
        $s->reload();
        if ((int)$s->get('update_next_check', '0') <= $now && $this->updater->hasKey()) {
            $s->set('update_next_check', (string)($now + self::CHECK_EVERY));
            $check = $this->updater->check();
            $this->announce($check);
            $did = 'check';
        }
        $retry = (int)$s->get('update_report_retry', '0');
        if ($retry > 0 && $retry <= $now) {
            $s->set('update_report_retry', '0');
            $this->updater->sendReport(false);
        }
        $commanded = $this->obeyCommands($now);
        if ($commanded !== null) {
            $this->schedule($now);
            return $commanded;
        }
        $candidate = $this->candidate($now);
        if ($candidate !== null && $this->enabled() && $this->inWindow($now) && !$this->updater->busy()) {
            try {
                $this->updater->start(null, $candidate, true, $now);
                $did = 'start';
            } catch (UpdateException $e) {
                $this->app->logger()->warning('Automatic update not started: ' . $e->getMessage());
                // Not again before the next check.
                $s->set('update_auto_skip', $candidate);
            } catch (Busy) {
                return 'busy';
            }
        }
        $this->schedule($now);
        return $did;
    }

    /**
     * At most every half hour: asks the server what the Hub wants. "Sospendi" is remembered (nothing starts while held);
     * "Aggiorna ora" starts at once, outside the window, unless the site turned commands off. A command is tried
     * once (its id is remembered): if it fails, the Hub sees it in the report and can ask again.
     */
    private function obeyCommands(int $now): ?string
    {
        $s = $this->app->settings();
        if ((int)$s->get('update_cmd_next', '0') > $now || !$this->updater->hasKey()) {
            return null;
        }
        $s->set('update_cmd_next', (string)($now + self::COMMANDS_EVERY));
        try {
            $c = $this->updater->commands();
        } catch (UpdateException $e) {
            return null;
        }
        $u = $c['update'];
        if (
            $u === null || !$this->updater->acceptsCommands() || $s->get('update_cmd_done', '') === $u['id'] || $this->updater->busy()
            || !version_compare($u['version'], $this->updater->runningVersion(), '>')
        ) {
            return null;
        }
        // Never again a version this site already went back from (it would go back again), and only a couple of
        // commanded updates a day: a server that keeps asking cannot make the site swap its code every hour.
        $day = (new \DateTimeImmutable('@' . $now))->format('Y-m-d');
        [$countDay, $count] = array_pad(explode(':', $s->get('update_cmd_count', '')), 2, '0');
        $count = $countDay === $day ? (int)$count : 0;
        if ($s->get('update_auto_skip', '') === $u['version'] || $count >= self::COMMANDS_PER_DAY) {
            $s->set('update_cmd_done', $u['id']);
            $full = $count >= self::COMMANDS_PER_DAY;
            $vars = ['version' => (string)$u['version']];
            $this->tellOnce('cmd-refused:' . $u['version'], static fn(): array => self::notification(
                PanelText::t('Aggiornamento richiesto non avviato'),
                $full
                ? PanelText::t('Chi gestisce gli aggiornamenti ha chiesto di aggiornare alla versione {version}, ma oggi il sito ha già fatto il numero massimo di aggiornamenti richiesti; ci riproverà se la richiesta viene rifatta domani.', $vars)
                : PanelText::t('Chi gestisce gli aggiornamenti ha chiesto di aggiornare alla versione {version}, ma il sito era già tornato indietro da questa versione: non la installa di nuovo da solo. Si può installare dalla pagina Aggiornamenti.', $vars),
                'warn',
                PanelText::t('Non avviato')
            ), $now);
            return null;
        }
        $s->set('update_cmd_done', $u['id']);
        $s->set('update_cmd_count', $day . ':' . ($count + 1));
        try {
            $this->updater->start(null, $u['version'], true, $now, true);
            return 'command';
        } catch (UpdateException $e) {
            $this->app->logger()->warning('Update asked by the Hub not started: ' . $e->getMessage());
            $version = (string)$u['version'];
            $reason = $e->getMessage();
            $this->tellOnce('cmd-failed:' . $reason, static fn(): array => self::notification(
                PanelText::t('Aggiornamento richiesto non avviato'),
                PanelText::t('Chi gestisce gli aggiornamenti ha chiesto di aggiornare alla versione {version}, ma l\'aggiornamento non è partito.', ['version' => $version]) . "\n\n"
                . PanelText::t('Motivo: {reason}', ['reason' => $reason]),
                'warn',
                PanelText::t('Non avviato')
            ), $now);
            return null;
        } catch (Busy) {
            $s->set('update_cmd_done', '');
            return 'busy';
        }
    }

    /** The fix release that may be installed by itself now (ignoring the window), or null. */
    public function candidate(int $now): ?string
    {
        if ($this->updater->held()) {
            return null;
        }
        $check = $this->updater->lastCheck();
        $patch = $check['patch'] ?? null;
        // Never a version that is not newer than the one in place (a check read before the last update).
        if (
            !is_array($patch) || $this->app->settings()->get('update_auto_skip', '') === $patch['version']
            || !version_compare($patch['version'], $this->updater->runningVersion(), '>')
        ) {
            return null;
        }
        if ($this->updater->channel() !== 'stable') {
            return $patch['version'];
        }
        // On the stable channel only with a known listing time, and only after the delay.
        return $patch['listed'] > 0 && $patch['listed'] + self::STABLE_DELAY <= $now ? $patch['version'] : null;
    }

    private function advance(string $step): string
    {
        $r = $this->updater->step();
        $now = ($this->now)();
        $state = (array)$this->updater->state();
        switch ($r['status']) {
            case 'done':
                $vars = ['from' => (string)($state['from'] ?? ''), 'to' => (string)($state['to'] ?? '')];
                $byItself = empty($state['command']);
                $this->tell(static fn(): array => self::notification(
                    PanelText::t('Aggiornato alla versione {to}', $vars),
                    ($byItself ? PanelText::t('Il sito è stato aggiornato da solo dalla versione {from} alla {to}.', $vars)
                        : PanelText::t('Il sito è stato aggiornato su richiesta di chi gestisce gli aggiornamenti dalla versione {from} alla {to}.', $vars)) . "\n"
                    . PanelText::t('Prima dell\'aggiornamento è stato fatto un backup; dalla pagina Aggiornamenti si può tornare alla versione precedente.'),
                    'ok',
                    PanelText::t('Completato')
                ));
                $this->app->settings()->set('update_check', '');
                $this->app->settings()->set('update_next_check', '0');
                break;
            case 'failed':
                $auto = empty($state['command']);
                $vars = ['version' => (string)($state['to'] ?? '')];
                $reason = (string)$r['message'];
                $this->tell(static fn(): array => self::notification(
                    $auto ? PanelText::t('Aggiornamento automatico non riuscito') : PanelText::t('Aggiornamento richiesto non riuscito'),
                    ($auto ? PanelText::t('L\'aggiornamento automatico alla versione {version} non è riuscito. Il codice del sito non è stato toccato.', $vars)
                        : PanelText::t('L\'aggiornamento richiesto alla versione {version} non è riuscito. Il codice del sito non è stato toccato.', $vars)) . "\n\n"
                    . PanelText::t('Motivo: {reason}', ['reason' => $reason]),
                    'err',
                    PanelText::t('Non riuscito')
                ));
                $this->app->settings()->set('update_auto_skip', (string)($state['to'] ?? ''));
                break;
        }
        $this->schedule($now);
        if ($step === 'swap' && $r['status'] === 'running') {
            $this->codeMoved = true;
            return 'swapped';
        }
        return 'step:' . $step . ':' . $r['status'];
    }

    /**
     * What the panel tells the people who can update (dashboard notice, dot in the menu), from the last check:
     * "todo" a newer version to install by hand, "failed" the automatic update to it went wrong, "auto" a fix
     * release that will install by itself (nothing to do: no dot), "held" the Hub holds the updates (no dot). Null
     * when the site is up to date.
     * @return array{kind:string, version:string, current:string, from:int, to:int, after:int}|null
     */
    public function notice(int $now): ?array
    {
        $newest = $this->updater->lastCheck()['newest'] ?? null;
        $current = $this->updater->runningVersion();
        if (!is_array($newest) || !version_compare($newest['version'], $current, '>') || $this->running()) {
            return null;
        }
        [$from, $to] = $this->window();
        if ($this->updater->held()) {
            return ['kind' => 'held', 'version' => $newest['version'], 'current' => $current, 'from' => $from, 'to' => $to, 'after' => 0];
        }
        $out = ['kind' => 'todo', 'version' => $newest['version'], 'current' => $current, 'from' => $from, 'to' => $to, 'after' => 0];
        if ($this->app->settings()->get('update_auto_skip', '') === $newest['version']) {
            $out['kind'] = 'failed';
        } elseif ($this->enabled() && Manifest::isPatch($current, $newest['version'])) {
            $stable = $this->updater->channel() === 'stable';
            if (!$stable || $newest['listed'] > 0) {
                $out['kind'] = 'auto';
                $ready = $stable ? $newest['listed'] + self::STABLE_DELAY : 0;
                $out['after'] = $ready > $now ? $ready : 0;
            }
        }
        return $out;
    }

    /** When the next unit of work is due: now while an automatic update runs, else the next check or window. */
    private function schedule(int $now): void
    {
        if ($this->running()) {
            $this->app->settings()->set('update_next_tick', (string)$now);
            return;
        }
        $next = (int)$this->app->settings()->get('update_next_check', '0');
        if ($this->updater->hasKey()) {
            $next = min($next, (int)$this->app->settings()->get('update_cmd_next', '0'));
            $retry = (int)$this->app->settings()->get('update_report_retry', '0');
            $next = $retry > 0 ? min($next, $retry) : $next;
        }
        if ($this->enabled() && $this->candidate($now) !== null) {
            $next = min($next, $this->windowOpens($now));
        } else {
            $patch = $this->updater->lastCheck()['patch'] ?? null;
            $ready = is_array($patch) ? $patch['listed'] + self::STABLE_DELAY : 0;
            if (
                $this->enabled() && is_array($patch) && $this->updater->channel() === 'stable' && $patch['listed'] > 0 && $ready > $now
                && $this->app->settings()->get('update_auto_skip', '') !== $patch['version']
            ) {
                $next = min($next, $ready);
            }
        }
        // Nothing in progress: never sooner than five minutes (a request must not do this work every time).
        $this->app->settings()->set('update_next_tick', (string)max($next, $now + 300));
    }

    /**
     * One email per new version (any version: only fix releases install by themselves).
     * @param array<string,mixed> $check
     */
    private function announce(array $check): void
    {
        $newest = $check['newest'] ?? null;
        if (!is_array($newest) || $this->app->settings()->get('update_notified', '') === $newest['version']) {
            return;
        }
        $this->app->settings()->set('update_notified', (string)$newest['version']);
        $current = $this->updater->runningVersion();
        $auto = $this->enabled() && Manifest::isPatch($current, (string)$newest['version']);
        [$from, $to] = $this->window();
        $items = [];
        foreach ((array)($check['notes'] ?? []) as $n) {
            if (is_array($n)) {
                $items[] = $n['version'] . ': ' . $n['notes'];
            }
        }
        $version = (string)$newest['version'];
        $patch = Manifest::isPatch($current, $version);
        $stable = $this->updater->channel() === 'stable';
        $this->tell(static function () use ($version, $current, $auto, $patch, $stable, $from, $to, $items): array {
            $vars = ['product' => \Aktora\Core\Brand::NAME, 'version' => $version];
            $hours = ['from' => sprintf('%02d:00', $from), 'to' => sprintf('%02d:00', $to)];
            $title = PanelText::t('È disponibile {product} {version}', $vars);
            $email = (new Email(PanelText::t('Aggiornamenti'), $title))
                ->status($auto ? 'ok' : 'info', $auto ? PanelText::t('Si installa da sola') : PanelText::t('Da installare'))
                ->facts([
                    [PanelText::t('Installata'), $current],
                    [PanelText::t('Nuova'), $version],
                    [PanelText::t('Tipo'), $patch ? PanelText::t('Correzione') : PanelText::t('Versione nuova')],
                    [PanelText::t('Quando'), $auto ? ($stable ? PanelText::t('{from}–{to}, dopo 48 ore', $hours) : PanelText::t('{from}–{to}', $hours)) : PanelText::t('Quando lo decidi tu')],
                ])
                ->items($items, PanelText::t('Novità'))
                ->para($auto
                    ? ($stable
                        ? PanelText::t('È una versione di correzione: verrà installata da sola tra le {from} e le {to}, non prima di 48 ore dalla sua uscita. Prima viene fatto un backup e, se qualcosa va storto, il sito torna alla versione precedente.', $hours)
                        : PanelText::t('È una versione di correzione: verrà installata da sola tra le {from} e le {to}. Prima viene fatto un backup e, se qualcosa va storto, il sito torna alla versione precedente.', $hours))
                    : PanelText::t('Per installarla apri Aggiornamenti nel pannello: prima viene fatto un backup e, se qualcosa va storto, il sito torna alla versione precedente.'));
            return [$title, $email];
        });
    }

    /**
     * At most one email a day for the same reason (a server asking again and again must not flood the inbox).
     * @param \Closure(): array{0: string, 1: Email} $write
     */
    private function tellOnce(string $reason, \Closure $write, int $now): void
    {
        $s = $this->app->settings();
        $key = hash('sha256', $reason);
        [$last, $at] = array_pad(explode(':', $s->get('update_cmd_mail', '')), 2, '0');
        if ($last === $key && $now - (int)$at < 86400) {
            return;
        }
        $s->set('update_cmd_mail', $key . ':' . $now);
        $this->tell($write);
    }

    /**
     * A short notice in the email layout (for tell(), in the language it is written in).
     * @return array{0: string, 1: Email}
     */
    private static function notification(string $subject, string $body, string $tone, string $label): array
    {
        return [$subject, Email::notice(PanelText::t('Aggiornamenti'), self::oneLine($subject), $tone, $label, $body)];
    }

    private static function oneLine(string $v): string
    {
        return trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v));
    }

    /**
     * The update recipients hear about something: $write gives the subject and the email, and runs once for each
     * language of the recipients, so everyone reads it in their own.
     * @param \Closure(): array{0: string, 1: Email} $write
     */
    private function tell(\Closure $write): void
    {
        $groups = $this->recipientsByLanguage();
        if ($groups === []) {
            return;
        }
        $site = self::oneLine($this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME));
        $url = $this->app->settings()->get('site_url', '');
        $mailer = $this->app->mailer()->withTimeout(10);
        $count = 0;
        $logged = '';
        foreach ($groups as $lang => $to) {
            [$subject, $body] = PanelText::inLanguage($lang, function () use ($write, $site, $url): array {
                [$subject, $body] = $write();
                $body->rows([[PanelText::t('Sito'), $site . ($url !== '' ? ' (' . $url . ')' : '')]])
                    ->button(PanelText::t('Apri Aggiornamenti'), $this->panelUrl())
                    ->footer(PanelText::t('Questi avvisi si gestiscono in Sistema → Aggiornamenti.'));
                return [$subject, $body];
            });
            $logged = $logged === '' || $lang === App::panelLanguageOf(null, $this->app->settings()) ? $subject : $logged;
            foreach ($to as $address) {
                if (!$mailer->send([$address], '[' . $site . '] ' . self::oneLine($subject), $body)) {
                    $this->app->logger()->warning('Update notification failed: ' . $mailer->lastError());
                }
            }
            $count += count($to);
        }
        $this->app->audit()->record(null, 'notify.update', 'aktora', null, 'system', 'aktora', ['subject' => $logged, 'to' => $count]);
    }

    private function panelUrl(): string
    {
        return $this->app->panelLink('/admin/updates');
    }
}
