<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Backup\ArchiveReader;
use Aktora\Backup\ArchiveWriter;
use Aktora\Backup\BackupException;
use Aktora\Core\App;
use Aktora\Core\DomainChange;
use Aktora\Core\Database;
use Aktora\Core\Migrator;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Security\Crypto;
use Aktora\Users\Roles;
use Aktora\Users\UserRepository;

final class InstallController extends BaseController
{
    private const PREFIX_ERROR = 'Prefisso delle tabelle non valido: una parola di 2–16 lettere minuscole o cifre che inizia con una lettera, seguita da «_» (per esempio aktora_). wp_ e aeg_ non sono ammessi.';

    /** @param array<string,string> $params */
    public function show(Request $request, array $params): Response
    {
        $this->installKey();
        return $this->page([]);
    }

    /**
     * @param array<string,mixed> $values
     * @param list<string> $errors
     */
    private function page(array $values, array $errors = [], int $status = 200): Response
    {
        return $this->render('admin/install', ['checks' => $this->checks(), 'values' => $values, 'errors' => $errors, 'keyFile' => $this->installKeyPath(),
            'backups' => $this->app->backups()->list(), 'backupDir' => $this->app->backups()->dir()], $status);
    }

    private function installKeyPath(): string
    {
        return $this->app->storageDir() . '/install.key';
    }

    /**
     * A one-time key stored on disk (readable via FTP) proves the person running the installer owns the hosting
     * account, so a stranger who finds the site between upload and setup cannot install it with their own admin.
     */
    private function installKey(): ?string
    {
        $file = $this->installKeyPath();
        if (!is_file($file)) {
            $key = strtoupper(bin2hex(random_bytes(8)));
            if (@file_put_contents($file, $key . "\n", LOCK_EX) === false) {
                return null;
            }
            @chmod($file, 0600);
        }
        $key = trim((string)@file_get_contents($file));
        return $key !== '' ? $key : null;
    }

    /** @param array<string,string> $params */
    public function run(Request $request, array $params): Response
    {
        if ($request->postString('mode') === 'restore') {
            return $this->restore($request);
        }
        $v = [
            'driver' => $request->postString('driver', 'mysql') === 'sqlite' ? 'sqlite' : 'mysql',
            'db_host' => mb_substr($request->postString('db_host', 'localhost'), 0, 255),
            'db_port' => (int)($request->postString('db_port', '3306') ?: 3306),
            'db_name' => mb_substr($request->postString('db_name'), 0, 64),
            'db_user' => mb_substr($request->postString('db_user'), 0, 64),
            'db_pass' => $request->postString('db_pass'),
            'db_prefix' => self::prefixFrom($request),
            'site_name' => mb_substr(trim($request->postString('site_name', 'Il mio sito')), 0, 100),
            'email' => trim($request->postString('email')),
            'username' => trim($request->postString('username')),
            'password' => $request->postString('password'),
        ];
        $errors = [];
        $key = $this->installKey();
        $given = strtoupper(trim($request->postString('install_key')));
        if ($key === null || !hash_equals($key, $given)) {
            $errors[] = 'Codice di installazione mancante o errato: lo trovi via FTP nel file storage/install.key.';
        }
        foreach ($this->checks() as $check) {
            if (!$check['ok'] && $check['required']) {
                $errors[] = $check['label'] . ': ' . $check['detail'];
            }
        }
        $errors = array_merge($errors, UserRepository::validateEmail($v['email']), UserRepository::validateUsername($v['username']));
        $errors = array_merge($errors, $this->app->hasher()->validatePolicy($v['password'], $v['username'], $v['email']));
        if ($v['site_name'] === '') {
            $errors[] = 'Inserisci il nome del sito.';
        }
        if (!Database::validPrefix($v['db_prefix'])) {
            $errors[] = self::PREFIX_ERROR;
        }

        $dbConfig = $v['driver'] === 'sqlite'
            ? ['driver' => 'sqlite', 'sqlite_path' => $this->app->storageDir() . '/aktora.sqlite', 'prefix' => $v['db_prefix']]
            : ['driver' => 'mysql', 'host' => $v['db_host'], 'port' => $v['db_port'], 'name' => $v['db_name'], 'user' => $v['db_user'], 'pass' => $v['db_pass'], 'prefix' => $v['db_prefix']];

        $db = $errors ? null : $this->openDatabase($dbConfig, $errors);

        if ($errors || $db === null) {
            unset($v['password'], $v['db_pass']);
            return $this->page($v, $errors, 422);
        }

        $appKey = Crypto::generateKey();
        (new Migrator($db, $this->app->rootDir() . '/migrations'))->migrate();
        $users = new UserRepository($db);
        $adminId = $users->create($v['email'], $v['username'], $this->app->hasher()->hash($v['password']), Roles::ADMIN);
        $k = $db->quoteIdent('key');
        $db->run("INSERT INTO {settings} ($k, value) VALUES (?, ?)", ['site_name', $v['site_name']]);
        // New sites install fix releases by themselves and send update notices to whoever installed them.
        foreach (['update_auto' => '1', 'update_notify' => 'address', 'update_notify_email' => mb_strtolower($v['email'])] as $key => $value) {
            $db->run("INSERT INTO {settings} ($k, value) VALUES (?, ?)", [$key, $value]);
        }
        // The address the owner is installing from: canonical links, sitemap and sharing tags need it.
        $host = $request->header('host') ?? $request->host;
        $siteUrl = ($request->secure ? 'https' : 'http') . '://' . $host . rtrim($request->basePath, '/');
        if (preg_match('#^https?://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~\-/]*)?$#', $siteUrl) === 1) {
            $db->run("INSERT INTO {settings} ($k, value) VALUES (?, ?)", ['site_url', $siteUrl]);
        }
        $db->insert('audit_log', [
            'user_id' => $adminId, 'action' => 'install', 'target_type' => null, 'target_id' => null,
            'ip' => $request->ip, 'user_agent' => $request->userAgent(), 'details' => null, 'created_at' => $db->now(),
        ]);

        $config = self::config($appKey, $dbConfig);
        if (!$this->writeConfig($config)) {
            return $this->page($v, ['Impossibile scrivere config/config.php. Rendi scrivibile la cartella config/.'], 500);
        }
        $this->finish();

        return $this->done(false, null);
    }

    /**
     * @param array<string,mixed> $dbConfig
     * @return array<string,mixed>
     */
    private static function config(string $appKey, array $dbConfig): array
    {
        return [
            'app_key' => $appKey,
            'debug' => false,
            'db' => $dbConfig,
            'session' => ['name' => 'aktora_' . substr(bin2hex(random_bytes(4)), 0, 6), 'idle_timeout' => 1800, 'absolute_timeout' => 43200],
            'security' => [
                'require_2fa_roles' => ['admin'],
                'login_max_attempts' => 5,
                'login_window' => 900,
                'login_lockout' => 900,
                'trusted_proxies' => [],
                'trusted_proxy_header' => null,
                'public_csp' => '',
            ],
            'media' => ['max_upload_bytes' => 20 * 1024 * 1024],
            // Daily limits per AI access token (MCP). Missing keys use these same defaults.
            'mcp' => ['pages_per_day' => 50, 'upload_mb_per_day' => 200],
            // OAuth for remote MCP clients: exact HTTPS callbacks allowed, plus loopback for Claude Code.
            'oauth' => [
                'enabled' => true,
                'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'],
                'allow_loopback' => true,
            ],
        ];
    }

    /** @param array<string,mixed> $config */
    private function writeConfig(array $config): bool
    {
        $php = ("<?php\n// Generated by " . \Aktora\Core\Brand::NAME . " installer on ") . gmdate('c') . "\nreturn " . var_export($config, true) . ";\n";
        $file = $this->app->rootDir() . '/config/config.php';
        if (@file_put_contents($file, $php, LOCK_EX) === false) {
            return false;
        }
        @chmod($file, 0640);
        return true;
    }

    private function finish(): void
    {
        @unlink($this->installKeyPath());
        $lock = $this->app->rootDir() . '/storage/.htaccess';
        if (!is_file($lock)) {
            @file_put_contents($lock, "Require all denied\n");
        }
    }

    /** @param array{from:string,to:string}|null $moved */
    private function done(bool $restored, ?array $moved): Response
    {
        return Response::html($this->app->view()->render('admin/install_done', [
            'nonce' => $this->app->nonce(),
            'url' => fn(string $p = '/') => $this->app->url($p),
            'version' => App::VERSION,
            'restored' => $restored,
            'moved' => $moved,
        ]));
    }

    /** The prefix asked for (aktora_ when left empty; the final underscore is added when missing). */
    private static function prefixFrom(Request $request): string
    {
        $prefix = mb_substr(strtolower(trim($request->postString('db_prefix'))), 0, 20);
        if ($prefix === '') {
            return Database::DEFAULT_PREFIX;
        }
        return str_ends_with($prefix, '_') ? $prefix : $prefix . '_';
    }

    /**
     * A connection to a database with no table carrying the chosen prefix: such tables mean another installation
     * of Aktora, or another application using the same names, and nothing is written over them. Tables of other
     * applications (another prefix, or none) stay as they are.
     * @param array<string,mixed> $dbConfig
     * @param list<string> $errors
     */
    private function openDatabase(array $dbConfig, array &$errors): ?Database
    {
        try {
            $db = new Database($dbConfig);
        } catch (\Throwable $e) {
            $this->app->logger()->warning('Installer DB connection failed: ' . $e->getMessage());
            $errors[] = 'Connessione al database fallita: controlla host, nome database, utente e password (dettagli in storage/logs).';
            return null;
        }
        // Any table with the prefix would become ours: backups, updates, plugins, cleanup.
        $taken = array_values(array_filter(array_map('strtolower', $db->allTables()), static fn(string $t): bool => str_starts_with($t, $db->prefix())));
        if ($taken !== []) {
            $errors[] = in_array($db->table('users'), $taken, true) && in_array($db->table('pages'), $taken, true)
                ? ('Il database contiene già un\'installazione di ' . \Aktora\Core\Brand::NAME . ' con il prefisso ') . $db->prefix() . ': scegli un altro prefisso per le tabelle.'
                : 'Il database contiene già tabelle che iniziano con ' . $db->prefix() . ' (' . implode(', ', array_slice($taken, 0, 8)) . '): scegli un altro prefisso per le tabelle.';
            return null;
        }
        // An Aktora older than 0.56 in this database takes the prefix aktora_ when it updates (Migrator::adoptLegacy).
        if ($db->prefix() === Database::DEFAULT_PREFIX && in_array('migrations', $db->allTables(), true)) {
            try {
                $legacy = in_array('001_initial', array_column($db->raw()->fetchAll('SELECT name FROM migrations'), 'name'), true);
            } catch (\Throwable) {
                $legacy = false;
            }
            if ($legacy) {
                $errors[] = ('Nel database c\'è un sito ' . \Aktora\Core\Brand::NAME . ' di una versione precedente alla 0.56: quando si aggiornerà userà il prefisso aktora_. Scegli un altro prefisso per le tabelle.');
                return null;
            }
        }
        return $db;
    }

    /**
     * Installation from a backup made with a password (the site moving to another hosting): the archive is read
     * and checked before anything is written; then the configuration, the tables and the backup's content. People
     * come from the backup (no new administrator). On any failure nothing is left behind.
     */
    private function restore(Request $request): Response
    {
        $v = [
            'mode' => 'restore',
            'driver' => $request->postString('driver', 'mysql') === 'sqlite' ? 'sqlite' : 'mysql',
            'db_host' => mb_substr($request->postString('db_host', 'localhost'), 0, 255),
            'db_port' => (int)($request->postString('db_port', '3306') ?: 3306),
            'db_name' => mb_substr($request->postString('db_name'), 0, 64),
            'db_user' => mb_substr($request->postString('db_user'), 0, 64),
            'db_pass' => $request->postString('db_pass'),
            'db_prefix' => self::prefixFrom($request),
            'backup_name' => $request->postString('backup_name'),
        ];
        $password = $request->postString('backup_password');
        $errors = [];
        $key = $this->installKey();
        if ($key === null || !hash_equals($key, strtoupper(trim($request->postString('install_key'))))) {
            $errors[] = 'Codice di installazione mancante o errato: lo trovi via FTP nel file storage/install.key.';
        }
        foreach ($this->checks() as $check) {
            if (!$check['ok'] && $check['required']) {
                $errors[] = $check['label'] . ': ' . $check['detail'];
            }
        }
        if ($password === '') {
            $errors[] = 'Scrivi la password del backup.';
        }
        if (!Database::validPrefix($v['db_prefix'])) {
            $errors[] = self::PREFIX_ERROR;
        }
        $backups = $this->app->backups();
        $name = null;
        $file = $request->files['backup'] ?? null;
        $uploaded = is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if (!$errors) {
            if ($uploaded) {
                if ((int)$file['error'] !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)) {
                    $errors[] = 'Il file non è arrivato (forse è più grande del limite del server): mettilo via FTP nella cartella ' . $backups->dir() . ' e sceglilo dall\'elenco.';
                } else {
                    try {
                        $name = $backups->import($file['tmp_name'], (string)($file['name'] ?? 'backup'));
                    } catch (BackupException $e) {
                        $errors[] = $e->getMessage();
                    }
                }
            } else {
                // Only a name read from the backups folder goes on: the one in the form just picks it.
                $picked = null;
                foreach ($backups->list() as $b) {
                    if ($b['name'] === $v['backup_name']) {
                        $picked = $b['name'];
                    }
                }
                if ($picked === null) {
                    $errors[] = 'Scegli il backup dall\'elenco oppure caricalo.';
                }
                $name = $picked;
            }
        }
        $path = $errors ? null : $backups->path($name);
        if ($path !== null) {
            $errors = array_merge($errors, $this->checkBackup($path, $password));
        }
        $dbConfig = $v['driver'] === 'sqlite'
            ? ['driver' => 'sqlite', 'sqlite_path' => $this->app->storageDir() . '/aktora.sqlite', 'prefix' => $v['db_prefix']]
            : ['driver' => 'mysql', 'host' => $v['db_host'], 'port' => $v['db_port'], 'name' => $v['db_name'], 'user' => $v['db_user'], 'pass' => $v['db_pass'], 'prefix' => $v['db_prefix']];
        $db = $errors ? null : $this->openDatabase($dbConfig, $errors);
        if ($errors || $db === null || $path === null) {
            unset($v['db_pass']);
            return $this->page($v, $errors, 422);
        }

        $config = self::config(Crypto::generateKey(), $dbConfig);
        if (!$this->writeConfig($config)) {
            return $this->page($v, ['Impossibile scrivere config/config.php. Rendi scrivibile la cartella config/.'], 500);
        }
        $config['storage_dir'] = $this->app->storageDir();
        $moved = null;
        try {
            $site = new App($config, $this->app->rootDir());
            $site->migrator()->migrate();
            $site->backups()->restore($name, $password);
            $site->settings()->reload();
            // The panel's own address points to the old hosting: the panel would send everyone there.
            $panel = $site->panelAddress();
            if ($panel->active() && $panel->host() !== \Aktora\Security\PanelAddress::requestHost($request)) {
                $panel->disable();
            }
            $here = DomainChange::requestBase($request);
            if (DomainChange::normalize($site->settings()->get('site_url', '')) === null && $here !== null) {
                $site->settings()->set('site_url', $here);
            }
            $moved = $site->domainChange()->mismatch($request);
            $site->audit()->record(null, 'install.restore', 'backup', $name, $request->ip, $request->userAgent(), ['moved' => $moved]);
        } catch (\Throwable $e) {
            $this->app->logger()->error('Installer restore failed: ' . $e->getMessage());
            $this->undo($db, $dbConfig);
            unset($v['db_pass']);
            return $this->page($v, [$e instanceof BackupException ? $e->getMessage() : 'Ripristino non riuscito: niente è stato lasciato a metà, puoi riprovare (dettagli in storage/logs).'], 500);
        }
        $this->finish();
        return $this->done(true, $moved);
    }

    /**
     * The archive is authentic, made with a password, and from this version of Aktora or an older one.
     * @return list<string>
     */
    private function checkBackup(string $path, string $password): array
    {
        if (ArchiveReader::mode($path) !== ArchiveWriter::MODE_PASSWORD) {
            return ['Questo backup è legato al sito da cui è stato fatto e si ripristina solo lì: sul vecchio sito creane uno con una password (Sistema → Backup → "Scaricabile, con password").'];
        }
        $staging = $this->app->storageDir() . '/.restore-check-' . bin2hex(random_bytes(6));
        @mkdir($staging, 0700, true);
        try {
            $manifest = ArchiveReader::extract($path, $staging, $password, null);
            $known = array_map(static fn(string $f): string => basename($f, '.php'), glob($this->app->rootDir() . '/migrations/*.php') ?: []);
            if (array_diff((array)($manifest['migrations'] ?? []), $known) !== []) {
                return [('Il backup viene da una versione più recente di ' . \Aktora\Core\Brand::NAME . ': carica prima i file di quella versione.')];
            }
            return [];
        } catch (BackupException $e) {
            return [$e->getMessage()];
        } finally {
            self::rrmdir($staging);
        }
    }

    /**
     * After a failed restore: no configuration, no tables with the prefix (the database had none before).
     * @param array<string,mixed> $dbConfig
     */
    private function undo(Database $db, array $dbConfig): void
    {
        @unlink($this->app->rootDir() . '/config/config.php');
        try {
            if ($dbConfig['driver'] === 'sqlite') {
                @unlink((string)$dbConfig['sqlite_path']);
                return;
            }
            // The database had no table with the prefix before (openDatabase): every one there now is ours.
            foreach ($db->allTables() as $t) {
                if (str_starts_with($t, $db->prefix())) {
                    $db->exec('DROP TABLE ' . $db->quoteIdent($t));
                }
            }
        } catch (\Throwable $e) {
            $this->app->logger()->error('Installer cleanup failed: ' . $e->getMessage());
        }
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /** @return list<array{label:string, ok:bool, required:bool, detail:string}> */
    private function checks(): array
    {
        $root = $this->app->rootDir();
        $checks = [];
        $checks[] = ['label' => 'PHP >= 8.2', 'ok' => version_compare(PHP_VERSION, '8.2.0', '>='), 'required' => true, 'detail' => 'Versione attuale: ' . PHP_VERSION];
        foreach (['pdo', 'mbstring', 'fileinfo', 'gd', 'sodium', 'json'] as $ext) {
            $checks[] = ['label' => 'Estensione ' . $ext, 'ok' => extension_loaded($ext), 'required' => true, 'detail' => extension_loaded($ext) ? 'ok' : 'mancante'];
        }
        $checks[] = ['label' => 'Argon2id', 'ok' => defined('PASSWORD_ARGON2ID'), 'required' => true, 'detail' => defined('PASSWORD_ARGON2ID') ? 'ok' : 'PHP compilato senza Argon2'];
        $checks[] = ['label' => 'Cartella config/ scrivibile', 'ok' => is_writable($root . '/config'), 'required' => true, 'detail' => $root . '/config'];
        $checks[] = ['label' => 'Cartella storage/ scrivibile', 'ok' => is_writable($this->app->storageDir()), 'required' => true, 'detail' => $this->app->storageDir()];
        $checks[] = ['label' => 'HTTPS attivo', 'ok' => (bool)$this->app->request()?->secure, 'required' => false, 'detail' => 'Consigliato: attiva un certificato SSL sul dominio'];
        return $checks;
    }
}
