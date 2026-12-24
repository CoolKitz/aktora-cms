<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

use Aktora\Audit\AuditLog;
use Aktora\Backup\BackupService;
use Aktora\Http\Controllers\LoginLinkController;
use Aktora\Http\Controllers\BackupsController;
use Aktora\Http\Controllers\HubController;
use Aktora\Http\Controllers\UpdatesController;
use Aktora\Http\Controllers\CronController;
use Aktora\Http\Controllers\PrivacyController;
use Aktora\Auth\AuthService;
use Aktora\Http\Controllers\AiAccessController;
use Aktora\Http\Controllers\AiGuideController;
use Aktora\Http\Controllers\AuditController;
use Aktora\Http\Controllers\DomainController;
use Aktora\Http\Controllers\AuthController;
use Aktora\Forms\FormRepository;
use Aktora\Forms\Mailer;
use Aktora\Forms\Turnstile;
use Aktora\Http\Controllers\DashboardController;
use Aktora\Http\Controllers\FormsController;
use Aktora\Http\Controllers\FormSubmitController;
use Aktora\Http\Controllers\InstallController;
use Aktora\Http\Controllers\McpController;
use Aktora\Http\Controllers\OAuthController;
use Aktora\Http\Controllers\MediaController;
use Aktora\Http\Controllers\PagesController;
use Aktora\Http\Controllers\PanelAddressController;
use Aktora\Http\Controllers\PasskeyController;
use Aktora\Http\Controllers\PluginsController;
use Aktora\Http\Controllers\SnippetsController;
use Aktora\Wp\PluginManager;
use Aktora\Wp\Runtime;
use Aktora\Http\Controllers\ProfileController;
use Aktora\Http\Controllers\PublicController;
use Aktora\Http\Controllers\CacheController;
use Aktora\Http\Controllers\RedirectsController;
use Aktora\Http\Controllers\CrawlersController;
use Aktora\Http\Controllers\ImportController;
use Aktora\Http\Controllers\SeoController;
use Aktora\Http\Controllers\SettingsController;
use Aktora\Http\Controllers\StyleController;
use Aktora\Http\Controllers\GoogleController;
use Aktora\Http\Controllers\InviteController;
use Aktora\Http\Controllers\TrackingController;
use Aktora\Http\Controllers\ToolsController;
use Aktora\Http\Controllers\StatsController;
use Aktora\Http\Controllers\SecurityController;
use Aktora\Http\Controllers\LinksController;
use Aktora\Http\Controllers\UsersController;
use Aktora\Mcp\TokenRepository;
use Aktora\Auth\Passkeys;
use Aktora\Http\LivePreview;
use Aktora\Media\MediaFolders;
use Aktora\Media\MediaRepository;
use Aktora\Notify\ProposalNotifier;
use Aktora\OAuth\OAuthServer;
use Aktora\Media\MediaService;
use Aktora\Media\MediaUsage;
use Aktora\Pages\Composer;
use Aktora\Pages\PageCache;
use Aktora\Pages\PageRenderer;
use Aktora\Pages\PageRepository;
use Aktora\Pages\PageValidator;
use Aktora\Pages\Scheduler;
use Aktora\Import\WordPressImport;
use Aktora\Seo\Crawlers;
use Aktora\Seo\IndexNow;
use Aktora\Seo\LlmsText;
use Aktora\Seo\Seo;
use Aktora\Auth\PasswordReset;
use Aktora\Auth\GoogleLogin;
use Aktora\Redirects\NotFoundLog;
use Aktora\Redirects\Redirects;
use Aktora\Snippets\SnippetRepository;
use Aktora\Snippets\SnippetValidator;
use Aktora\Security\Crypto;
use Aktora\Security\Csrf;
use Aktora\Security\PasswordHasher;
use Aktora\Security\RateLimiter;
use Aktora\Security\RecoveryCodes;
use Aktora\Security\PanelAddress;
use Aktora\Security\SecurityHeaders;
use Aktora\Security\SessionManager;
use Aktora\Security\Totp;
use Aktora\Update\AutoUpdater;
use Aktora\Update\Updater;
use Aktora\Users\UserRepository;

final class App
{
    public const VERSION = '0.64.2';

    /** What a user who must add a passkey may still reach: the page that adds it, the password confirmation, exit. */
    private const PASSKEY_FREE_PATHS = ['/admin/passkey/setup', '/admin/passkey/options', '/admin/passkey', '/admin/logout',
        '/admin/reauth', '/admin/reauth/code', '/admin/reauth/google', '/admin/reauth/passkey/options', '/admin/reauth/passkey',
        // The site's public address alone, when the passkeys are bound to a wrong one (only https; saving needs sudo).
        '/admin/passkey/site-url'];

    /** Panel pages reachable on a domain the site was moved to while its panel address is still the old one. */
    private const MOVED_SITE_PATHS = ['/admin/login', '/admin/login/2fa', '/admin/logout', '/admin/reauth', '/admin/reauth/code', '/admin/domain'];

    /** @var array<string,object> */
    private array $services = [];
    private Router $router;
    private string $basePath = '';
    private string $nonce = '';
    private ?Request $request = null;
    private bool $testSession = false;
    /** @var list<callable():void> */
    private array $deferred = [];

    /** @param array<string,mixed> $config */
    public function __construct(private array $config, private string $rootDir)
    {
        $this->router = new Router();
        $this->registerRoutes();
    }

    /**
     * The language of the panel for this request: the signed-in user's choice, otherwise the site's (Impostazioni).
     * Before installation: ?lang= of the installer, otherwise the browser's.
     */
    private function panelLanguage(): string
    {
        if (!$this->isInstalled()) {
            $asked = (string)($this->request?->query['lang'] ?? '');
            if (\Aktora\I18n\PanelText::isLanguage($asked)) {
                return $asked;
            }
            // English only for a browser that asks for another language first; Italian when it says nothing.
            $browser = strtolower(trim((string)$this->request?->header('accept-language', '')));
            return $browser === '' || str_starts_with($browser, 'it') ? 'it' : 'en';
        }
        try {
            // The AI assistant (MCP) speaks the site's language, whoever's token it uses. Without the session cookie
            // nobody is signed in: asking auth() would open a session for every visitor of the public site.
            $request = $this->request;
            if ($request === null || $request->path === '/mcp' || (!$this->testSession && !isset($request->cookies[$this->sessionCookieName()]))) {
                return self::panelLanguageOf(null, $this->settings());
            }
            return self::panelLanguageOf($this->auth()->user(), $this->settings());
        } catch (\Throwable) {
            return \Aktora\I18n\PanelText::DEFAULT;
        }
    }

    /**
     * The panel language of a user (also for what is sent to them: emails, PDFs): their choice or the site's.
     * @param array<string,mixed>|null $user
     */
    public static function panelLanguageOf(?array $user, Settings $settings): string
    {
        $mine = (string)($user['lang'] ?? '');
        return \Aktora\I18n\PanelText::isLanguage($mine) ? $mine : $settings->get('panel_lang', \Aktora\I18n\PanelText::DEFAULT);
    }

    /** @return array<string,mixed>|null */
    public static function loadConfig(string $rootDir): ?array
    {
        $file = $rootDir . '/config/config.php';
        if (!is_file($file)) {
            return null;
        }
        $cfg = require $file;
        return is_array($cfg) ? $cfg : null;
    }

    public function isInstalled(): bool
    {
        return !empty($this->config['app_key']) && !empty($this->config['db']);
    }

    public function useTestSession(): void
    {
        $this->testSession = true;
    }

    /**
     * Whether whoever asks for a public page is signed in to the panel. A session is opened only when the browser
     * already carries Aktora's session cookie: ordinary visitors never get one.
     */
    public function visitorSignedIn(Request $request): bool
    {
        $name = $this->sessionCookieName();
        if (!$this->testSession && !isset($request->cookies[$name])) {
            return false;
        }
        return $this->auth()->user() !== null;
    }

    // ---- service accessors -------------------------------------------------

    /** @return array<string,mixed> */
    public function config(): array
    {
        return $this->config;
    }

    /**
     * The cache-busting token of the panel's own files (?v=…): it changes with every version, so a new release is
     * downloaded at once, without telling the version to whoever opens the sign-in page. Keyed with app_key (the
     * folder before installation), so it cannot be matched against the list of releases.
     */
    public function assetVersion(): string
    {
        $key = (string)($this->config['app_key'] ?? '');
        return substr(hash_hmac('sha256', 'assets|' . self::VERSION, $key !== '' ? $key : $this->rootDir()), 0, 12);
    }

    public function rootDir(): string
    {
        return $this->rootDir;
    }

    public function storageDir(): string
    {
        return (string)($this->config['storage_dir'] ?? ($this->rootDir . '/storage'));
    }

    public function db(): Database
    {
        return $this->services['db'] ??= new Database((array)($this->config['db'] ?? []));
    }

    public function logger(): Logger
    {
        return $this->services['logger'] ??= new Logger($this->storageDir() . '/logs');
    }

    public function session(): SessionManager
    {
        if (!isset($this->services['session'])) {
            $s = (array)($this->config['session'] ?? []);
            $sm = new SessionManager(
                $this->sessionCookieName(),
                $this->storageDir() . '/sessions',
                $this->request !== null && $this->request->secure,
                (int)($s['idle_timeout'] ?? 1800),
                (int)($s['absolute_timeout'] ?? 43200),
            );
            if ($this->testSession) {
                $sm->enableTestMode();
            } else {
                $sm->start();
            }
            $this->services['session'] = $sm;
        }
        return $this->services['session'];
    }

    public function csrf(): Csrf
    {
        return $this->services['csrf'] ??= new Csrf($this->session());
    }

    public function crypto(): Crypto
    {
        return $this->services['crypto'] ??= new Crypto((string)($this->config['app_key'] ?? ''));
    }

    public function hasher(): PasswordHasher
    {
        return $this->services['hasher'] ??= new PasswordHasher();
    }

    public function totp(): Totp
    {
        return $this->services['totp'] ??= new Totp();
    }

    public function users(): UserRepository
    {
        return $this->services['users'] ??= new UserRepository($this->db());
    }

    public function audit(): AuditLog
    {
        return $this->services['audit'] ??= new AuditLog($this->db());
    }

    public function limiter(): RateLimiter
    {
        return $this->services['limiter'] ??= new RateLimiter($this->db(), (string)($this->config['app_key'] ?? ''));
    }

    public function passkeys(): Passkeys
    {
        return $this->services['passkeys'] ??= new Passkeys($this);
    }

    public function auth(): AuthService
    {
        if (isset($this->services['auth']) && $this->services['auth'] instanceof AuthService) {
            return $this->services['auth'];
        }
        $auth = new AuthService(
            $this->users(),
            $this->hasher(),
            $this->totp(),
            new RecoveryCodes(),
            $this->crypto(),
            $this->session(),
            $this->limiter(),
            $this->audit(),
            (array)($this->config['security'] ?? []),
        );
        // After a password change, a 2FA reset, a Google unlink…: the user is told which passkeys still sign in.
        $auth->onCredentialsChanged(fn(int $userId) => $this->passkeys()->remind($userId));
        return $this->services['auth'] = $auth;
    }

    public function pages(): PageRepository
    {
        if (!isset($this->services['pages'])) {
            $pages = new PageRepository($this->db());
            $pages->setSnippetFingerprint(fn(string $html): string => $this->snippets()->fingerprintFor($html));
            // The home is chosen by address: when the home page gets a new one, the setting follows it, so the
            // site's root never silently turns into a 404.
            $pages->onSlugChange(function (string $old, string $new): void {
                $settings = $this->settings();
                if ($settings->get('home_slug', 'home') === $old) {
                    $settings->set('home_slug', $new);
                    $this->audit()->record(null, 'settings.home_slug_followed', null, null, 'system', 'aktora', ['from' => $old, 'to' => $new]);
                }
                // A protected page at a new address: the cache must keep skipping it.
                $this->pageAccess()->refresh();
            });
            $this->services['pages'] = $pages;
        }
        return $this->services['pages'];
    }

    public function pageValidator(): PageValidator
    {
        return $this->services['pageValidator'] ??= new PageValidator($this->pages(), $this->db(), fn(int $id): bool => Seo::isShareableImage($this, $id));
    }

    public function snippets(): SnippetRepository
    {
        if (!isset($this->services['snippets'])) {
            $snippets = new SnippetRepository($this->db());
            // Pages in a language the site does not have follow the main language, for fragments as for texts.
            $snippets->setLanguageResolver(fn(string $lang): string => $this->languages()->forPage($lang));
            $this->services['snippets'] = $snippets;
        }
        return $this->services['snippets'];
    }

    public function snippetValidator(): SnippetValidator
    {
        return $this->services['snippetValidator'] ??= new SnippetValidator($this->snippets());
    }

    public function tokens(): TokenRepository
    {
        return $this->services['tokens'] ??= new TokenRepository($this->db());
    }

    public function oauth(): OAuthServer
    {
        $cfg = (array)($this->config['oauth'] ?? []);
        $uris = array_values(array_filter(
            (array)($cfg['redirect_uris'] ?? ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback']),
            static fn($u) => is_string($u) && str_starts_with($u, 'https://')
        ));
        return $this->services['oauth'] ??= new OAuthServer($this->db(), $this->tokens(), $uris, (bool)($cfg['allow_loopback'] ?? true));
    }

    public function pageCache(): PageCache
    {
        return $this->services['pageCache'] ??= new PageCache($this->storageDir() . '/cache/pages');
    }

    public function renderer(): PageRenderer
    {
        return $this->services['renderer'] ??= new PageRenderer();
    }

    public function mediaRepo(): MediaRepository
    {
        return $this->services['mediaRepo'] ??= new MediaRepository($this->db());
    }

    public function mediaUsage(): MediaUsage
    {
        return $this->services['mediaUsage'] ??= new MediaUsage($this);
    }

    public function mediaFolders(): MediaFolders
    {
        return $this->services['mediaFolders'] ??= new MediaFolders($this);
    }

    public function media(): MediaService
    {
        return $this->services['media'] ??= new MediaService(
            $this->mediaRepo(),
            $this->storageDir() . '/media',
            (int)($this->config['media']['max_upload_bytes'] ?? 20 * 1024 * 1024),
            $this->isInstalled() ? max(0, (int)$this->settings()->get('media_max_dimension', (string)MediaService::DEFAULT_MAX_DIMENSION)) : MediaService::DEFAULT_MAX_DIMENSION,
            $this->mediaQuality(),
            $this->storageDir() . '/cache/media',
        );
    }

    public function mediaVariants(): \Aktora\Media\MediaVariants
    {
        return $this->services['mediaVariants'] ??= new \Aktora\Media\MediaVariants($this->media(), $this->storageDir() . '/cache/media', $this->mediaQuality(), fn() => $this->pageCache()->clear());
    }

    public function mediaMarkup(): \Aktora\Media\MediaMarkup
    {
        return $this->services['mediaMarkup'] ??= new \Aktora\Media\MediaMarkup($this);
    }

    private function mediaQuality(): int
    {
        return $this->isInstalled() ? min(95, max(50, (int)$this->settings()->get('media_quality', (string)MediaService::DEFAULT_QUALITY))) : MediaService::DEFAULT_QUALITY;
    }

    public function settings(): Settings
    {
        return $this->services['settings'] ??= new Settings($this->db());
    }

    public function forms(): FormRepository
    {
        return $this->services['forms'] ??= new FormRepository($this->db());
    }

    public function turnstile(): Turnstile
    {
        return $this->services['turnstile'] ??= new Turnstile();
    }

    public function turnstileSecret(): string
    {
        $enc = $this->settings()->get('turnstile_secret', '');
        if ($enc === '') {
            return '';
        }
        try {
            return $this->crypto()->decrypt($enc);
        } catch (\Throwable) {
            return '';
        }
    }

    public function turnstileOnLogin(): bool
    {
        return $this->settings()->get('turnstile_on_login', '0') === '1'
            && $this->settings()->get('turnstile_site_key', '') !== ''
            && $this->turnstileSecret() !== '';
    }

    /** Built from the current settings on each call (cheap); a mailer injected with setService() wins. */
    public function mailer(): Mailer
    {
        if (isset($this->services['mailer']) && $this->services['mailer'] instanceof Mailer) {
            return $this->services['mailer'];
        }
        $s = $this->settings();
        $from = $s->get('mail_from', '');
        if ($from === '') {
            // From the configured address of the site, never from the request (its Host header is the client's).
            $host = preg_replace('/^www\./', '', strtolower((string)parse_url($s->get('site_url', ''), PHP_URL_HOST))) ?? '';
            $from = 'noreply@' . ($host !== '' && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && str_contains($host, '.') ? $host : 'localhost.invalid');
        }
        $smtp = null;
        if ($s->get('smtp_enabled', '0') === '1' && $s->get('smtp_host', '') !== '') {
            $smtp = [
                'host' => $s->get('smtp_host', ''),
                'port' => (int)$s->get('smtp_port', '587'),
                'encryption' => $s->get('smtp_encryption', 'tls'),
                'username' => $s->get('smtp_username', ''),
                'password' => $this->decryptSetting('smtp_password'),
            ];
        }
        $name = $s->get('mail_from_name', '') !== '' ? $s->get('mail_from_name', '') : $s->get('site_name', \Aktora\Core\Brand::NAME);
        // The mark beside the sender in HTML emails: only from a public https address (a mail client would refuse
        // or warn about anything else), never from the request's Host header.
        $siteUrl = rtrim($s->get('site_url', ''), '/');
        $logo = str_starts_with($siteUrl, 'https://') ? $siteUrl . '/' . Brand::ASSETS . '/aktora-mail.png' : '';
        return new Mailer($from, $name, null, $smtp, $logo);
    }

    public function decryptSetting(string $key): string
    {
        $enc = $this->settings()->get($key, '');
        if ($enc === '') {
            return '';
        }
        try {
            return $this->crypto()->decrypt($enc);
        } catch (\Throwable) {
            return '';
        }
    }

    public function backups(): BackupService
    {
        return $this->services['backups'] ??= new BackupService($this);
    }

    public function updater(): Updater
    {
        return $this->services['updater'] ??= new Updater($this);
    }

    public function autoUpdater(): AutoUpdater
    {
        return $this->services['autoUpdater'] ??= new AutoUpdater($this, $this->updater());
    }

    public function hub(): \Aktora\Update\Hub
    {
        return $this->services['hub'] ??= new \Aktora\Update\Hub($this);
    }

    public function maintenance(): Maintenance
    {
        return $this->services['maintenance'] ??= new Maintenance($this);
    }

    /** Marks a response built by a plugin route: it carries its own Content-Security-Policy. */
    public const PLUGIN_PAGE_HEADER = 'X-Aktora-Plugin-Page';

    public function plugins(): PluginManager
    {
        return $this->services['plugins'] ??= new PluginManager($this->db(), $this->storageDir() . '/plugins', $this->storageDir() . '/cache/plugins');
    }

    /**
     * Boots the WordPress compatibility layer for the given context if any plugin is enabled.
     * Returns null when no plugin is enabled, so the rest of the request pays nothing.
     */
    public function wp(string $context = 'public'): ?Runtime
    {
        if (!isset($this->services['wp'])) {
            $enabled = $this->plugins()->enabled();
            if ($enabled === []) {
                return null;
            }
            $rt = new Runtime($this, $this->plugins());
            $this->services['wp'] = $rt;
            $rt->boot($enabled, $context);
        }
        return $this->services['wp'];
    }

    public function composer(): Composer
    {
        return $this->services['composer'] ??= new Composer($this);
    }

    public function notifier(): ProposalNotifier
    {
        return $this->services['notifier'] ??= new ProposalNotifier($this);
    }

    public function passwordReset(): PasswordReset
    {
        return $this->services['passwordReset'] ??= new PasswordReset($this);
    }

    public function googleLogin(): \Aktora\Auth\GoogleLogin
    {
        return $this->services['googleLogin'] ??= new \Aktora\Auth\GoogleLogin($this);
    }

    public function loginLink(): \Aktora\Auth\LoginLink
    {
        return $this->services['loginLink'] ??= new \Aktora\Auth\LoginLink($this);
    }

    public function invitations(): \Aktora\Auth\Invitation
    {
        return $this->services['invitations'] ??= new \Aktora\Auth\Invitation($this);
    }

    public function redirects(): Redirects
    {
        return $this->services['redirects'] ??= new Redirects($this);
    }

    public function notFoundLog(): NotFoundLog
    {
        return $this->services['notFoundLog'] ??= new NotFoundLog($this);
    }

    public function seo(): Seo
    {
        return $this->services['seo'] ??= new Seo($this);
    }

    public function siteIcon(): \Aktora\Seo\SiteIcon
    {
        return $this->services['siteIcon'] ??= new \Aktora\Seo\SiteIcon($this);
    }

    public function tools(): \Aktora\Tools\Tools
    {
        return $this->services['tools'] ??= new \Aktora\Tools\Tools($this);
    }

    /** Texts for visitors in the language of the page being rendered (I18n\SiteText). */
    public function text(): \Aktora\I18n\SiteText
    {
        return $this->services['text'] ??= new \Aktora\I18n\SiteText($this);
    }

    public function languages(): \Aktora\I18n\Languages
    {
        return $this->services['languages'] ??= new \Aktora\I18n\Languages($this);
    }

    public function search(): \Aktora\Tools\Search
    {
        return $this->services['search'] ??= new \Aktora\Tools\Search($this);
    }

    public function pageAccess(): \Aktora\Tools\PageAccess
    {
        return $this->services['pageAccess'] ??= new \Aktora\Tools\PageAccess($this);
    }

    public function linkChecker(): \Aktora\Tools\LinkChecker
    {
        return $this->services['linkChecker'] ??= new \Aktora\Tools\LinkChecker($this);
    }

    public function reviews(): \Aktora\Tools\Reviews
    {
        return $this->services['reviews'] ??= new \Aktora\Tools\Reviews($this);
    }

    public function statsExport(): \Aktora\Tools\StatsExport
    {
        return $this->services['statsExport'] ??= new \Aktora\Tools\StatsExport($this);
    }

    public function stats(): \Aktora\Tools\Stats
    {
        return $this->services['stats'] ??= new \Aktora\Tools\Stats($this);
    }

    public function tracking(): \Aktora\Tracking\Tracking
    {
        return $this->services['tracking'] ??= new \Aktora\Tracking\Tracking($this);
    }

    public function publicCsp(): \Aktora\Security\PublicCsp
    {
        return $this->services['publicCsp'] ??= new \Aktora\Security\PublicCsp($this);
    }

    public function siteStyle(): \Aktora\Style\SiteStyle
    {
        return $this->services['siteStyle'] ??= new \Aktora\Style\SiteStyle($this);
    }

    public function pageList(): \Aktora\Pages\PageList
    {
        return $this->services['pageList'] ??= new \Aktora\Pages\PageList($this);
    }

    public function searchIndex(): \Aktora\Tools\SearchIndex
    {
        return $this->services['searchIndex'] ??= new \Aktora\Tools\SearchIndex($this);
    }

    public function wpImport(): WordPressImport
    {
        return $this->services['wpImport'] ??= new WordPressImport($this);
    }

    public function crawlers(): Crawlers
    {
        return $this->services['crawlers'] ??= new Crawlers($this);
    }

    public function llms(): LlmsText
    {
        return $this->services['llms'] ??= new LlmsText($this);
    }

    public function indexNow(): IndexNow
    {
        return $this->services['indexNow'] ??= new IndexNow($this);
    }

    public function scheduler(): Scheduler
    {
        return $this->services['scheduler'] ??= new Scheduler($this);
    }

    /** The site's time zone, for showing and reading dates (stored in UTC). */
    public function time(): SiteTime
    {
        return $this->services['time'] ??= new SiteTime($this->isInstalled() ? $this->settings()->get('timezone', SiteTime::DEFAULT_ZONE) : SiteTime::DEFAULT_ZONE);
    }

    /** Queues work to run after the response has been sent (e.g. emails), so the client is not kept waiting. */
    public function defer(callable $task): void
    {
        $this->deferred[] = $task;
    }

    /** Runs the queued work; a failing task is logged and does not stop the others. */
    public function runDeferred(): void
    {
        $tasks = $this->deferred;
        $this->deferred = [];
        foreach ($tasks as $task) {
            try {
                $task();
            } catch (\Throwable $e) {
                $this->logger()->error('Deferred task failed: ' . $e->getMessage());
            }
        }
    }

    /** Replace a service instance (tests). */
    public function setService(string $name, object $service): void
    {
        $this->services[$name] = $service;
    }

    public function view(): View
    {
        if (!isset($this->services['view'])) {
            $view = new View($this->rootDir . '/templates');
            // Texts of the panel in its language: $e($t('Salva')), $th('… {a}link{/a}', ['a' => '<a …>', '/a' => '</a>']).
            $view->share('t', \Closure::fromCallable([\Aktora\I18n\PanelText::class, 't']));
            $view->share('th', \Closure::fromCallable([\Aktora\I18n\PanelText::class, 'html']));
            $this->services['view'] = $view;
        }
        /** @var View */
        return $this->services['view'];
    }

    public function migrator(): Migrator
    {
        return new Migrator($this->db(), $this->rootDir . '/migrations');
    }

    public function nonce(): string
    {
        return $this->nonce;
    }

    public function url(string $path = '/'): string
    {
        return $this->basePath . '/' . ltrim($path, '/');
    }

    public function request(): ?Request
    {
        return $this->request;
    }

    // ---- routing -----------------------------------------------------------

    private function registerRoutes(): void
    {
        $r = $this->router;

        $r->get('/install', [InstallController::class, 'show']);
        $r->post('/install', [InstallController::class, 'run'], ['csrf' => false]);

        $r->get('/admin/login', [AuthController::class, 'showLogin']);
        $r->post('/admin/login', [AuthController::class, 'login']);
        $r->get('/admin/forgot', [AuthController::class, 'showForgot']);
        $r->post('/admin/forgot', [AuthController::class, 'forgot']);
        $r->get('/admin/reset/{token:[A-Za-z0-9_-]+}', [AuthController::class, 'openReset']);
        $r->get('/admin/reset', [AuthController::class, 'showReset']);
        $r->post('/admin/reset', [AuthController::class, 'reset']);
        // Sign-in with Google and invitations. The callback stays outside /admin: no session there (GoogleLogin).
        $r->get('/admin/login/google', [GoogleController::class, 'login']);
        $r->get('/oauth/google/callback', [GoogleController::class, 'callback']);
        $r->get('/admin/login/google/finish', [GoogleController::class, 'finish']);
        $r->post('/admin/profile/google', [GoogleController::class, 'link'], ['auth' => true, 'sudo' => true]);
        $r->post('/admin/profile/google/unlink', [GoogleController::class, 'unlink'], ['auth' => true, 'sudo' => true]);
        $r->post('/admin/reauth/google', [GoogleController::class, 'reauth'], ['auth' => true]);
        $r->post('/admin/reauth/code', [AuthController::class, 'reauthCode'], ['auth' => true]);
        $r->get('/admin/invito/{token:[A-Za-z0-9_-]+}', [InviteController::class, 'open']);
        $r->get('/admin/invito', [InviteController::class, 'show']);
        $r->post('/admin/invito', [InviteController::class, 'password']);
        $r->post('/admin/invito/google', [InviteController::class, 'google']);
        // Sign-in link by email: the first address is opened from a webmail (another site), where the session cookie
        // (SameSite=Strict) does not come along; it only hops to the second, on this site, without a session.
        $r->get('/admin/login/link', [LoginLinkController::class, 'show']);
        $r->post('/admin/login/link', [LoginLinkController::class, 'send']);
        $r->post('/admin/login/link/codice', [LoginLinkController::class, 'code']);
        $r->get('/admin/login/link/conferma', [LoginLinkController::class, 'showConfirm']);
        $r->post('/admin/login/link/conferma', [LoginLinkController::class, 'confirm']);
        $r->get('/admin/login/link/{token:[A-Za-z0-9_-]+}', [LoginLinkController::class, 'open'], ['session' => false]);
        $r->get('/admin/login/link/{token:[A-Za-z0-9_-]+}/apri', [LoginLinkController::class, 'keep']);
        $r->get('/admin/login/2fa', [AuthController::class, 'showTwoFactor']);
        $r->post('/admin/login/2fa', [AuthController::class, 'verifyTwoFactor']);
        $r->get('/admin/2fa/setup', [AuthController::class, 'showSetup']);
        $r->post('/admin/2fa/setup', [AuthController::class, 'completeSetup']);
        $r->post('/admin/logout', [AuthController::class, 'logout']);
        $r->get('/admin/reauth', [AuthController::class, 'showReauth'], ['auth' => true]);
        // Passkeys: sign-in, password confirmation, adding (fresh password), removing.
        $r->post('/admin/login/passkey/options', [PasskeyController::class, 'loginOptions']);
        $r->post('/admin/login/passkey', [PasskeyController::class, 'login']);
        $r->post('/admin/reauth/passkey/options', [PasskeyController::class, 'confirmOptions'], ['auth' => true]);
        $r->post('/admin/reauth/passkey', [PasskeyController::class, 'confirm'], ['auth' => true]);
        $r->get('/admin/passkey/setup', [PasskeyController::class, 'setup'], ['auth' => true]);
        $r->get('/admin/passkey/site-url', [PasskeyController::class, 'siteUrl'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/passkey/site-url', [PasskeyController::class, 'saveSiteUrl'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/passkey/options', [PasskeyController::class, 'createOptions'], ['auth' => true, 'sudo' => true]);
        $r->post('/admin/passkey', [PasskeyController::class, 'create'], ['auth' => true, 'sudo' => true]);
        $r->post('/admin/passkey/{id:\d+}/delete', [PasskeyController::class, 'destroy'], ['auth' => true, 'sudo' => true]);
        $r->post('/admin/users/{id:\d+}/passkeys/delete', [PasskeyController::class, 'destroyForUser'], ['auth' => true, 'capability' => 'manage_users', 'sudo' => true]);
        $r->post('/admin/reauth', [AuthController::class, 'reauth'], ['auth' => true]);

        $r->get('/admin', [DashboardController::class, 'index'], ['auth' => true]);

        $r->get('/admin/pages', [PagesController::class, 'index'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/pages/new', [PagesController::class, 'create'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/pages', [PagesController::class, 'store'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/pages/{id:\d+}/edit', [PagesController::class, 'edit'], ['auth' => true, 'capability' => 'manage_pages']);
        // Live preview in the editor (0: a page not created yet); renders, saves nothing.
        $r->post('/admin/pages/{id:\d+}/live', [PagesController::class, 'live'], ['auth' => true, 'capability' => 'manage_pages', 'live' => true]);
        $r->get('/admin/live-window', [PagesController::class, 'liveWindow'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/pages/{id:\d+}', [PagesController::class, 'update'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/pages/{id:\d+}/delete', [PagesController::class, 'destroy'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/pages/{id:\d+}/duplicate', [PagesController::class, 'duplicate'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/pages/{id:\d+}/revisions', [PagesController::class, 'revisions'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/pages/{id:\d+}/revisions/{rid:\d+}/restore', [PagesController::class, 'restore'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/pages/{id:\d+}/revisions/{rid:\d+}/diff', [PagesController::class, 'diff'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/pages/{id:\d+}/revisions/{rid:\d+}/discard', [PagesController::class, 'discard'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/pages/{id:\d+}/revisions/{rid:\d+}/schedule', [PagesController::class, 'scheduleProposal'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/preview/{id:\d+}', [PagesController::class, 'preview'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/preview/{id:\d+}/revisions/{rid:\d+}', [PagesController::class, 'previewRevision'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/preview/{id:\d+}/pagina', [PagesController::class, 'previewPage'], ['auth' => true, 'capability' => 'manage_pages', 'live' => true]);
        $r->get('/admin/preview/{id:\d+}/revisions/{rid:\d+}/pagina', [PagesController::class, 'previewRevisionPage'], ['auth' => true, 'capability' => 'manage_pages', 'live' => true]);

        $pg = ['auth' => true, 'capability' => 'manage_pages'];
        $r->get('/admin/redirects', [RedirectsController::class, 'index'], $pg);
        $r->get('/admin/redirects/new', [RedirectsController::class, 'create'], $pg);
        $r->get('/admin/redirects/export', [RedirectsController::class, 'export'], $pg);
        $r->post('/admin/redirects', [RedirectsController::class, 'store'], $pg);
        $r->post('/admin/redirects/import', [RedirectsController::class, 'import'], $pg);
        $r->post('/admin/redirects/not-found/clear', [RedirectsController::class, 'clearNotFound'], $pg);
        $r->post('/admin/redirects/not-found/{id:\d+}/delete', [RedirectsController::class, 'forgetNotFound'], $pg);
        $r->get('/admin/redirects/{id:\d+}/edit', [RedirectsController::class, 'edit'], $pg);
        $r->post('/admin/redirects/{id:\d+}', [RedirectsController::class, 'update'], $pg);
        $r->post('/admin/redirects/{id:\d+}/delete', [RedirectsController::class, 'destroy'], $pg);

        $cs = ['auth' => true, 'capability' => 'manage_settings'];
        $r->get('/admin/cache', [CacheController::class, 'index'], $cs);
        $r->post('/admin/cache', [CacheController::class, 'save'], $cs);
        $r->post('/admin/cache/clear', [CacheController::class, 'clear'], $cs);
        $r->post('/admin/cache/pages/{id:\d+}/forget', [CacheController::class, 'forgetPage'], $cs);

        $r->get('/admin/snippets', [SnippetsController::class, 'index'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/snippets/new', [SnippetsController::class, 'create'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/snippets', [SnippetsController::class, 'store'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/snippets/{id:\d+}/edit', [SnippetsController::class, 'edit'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/snippets/{id:\d+}', [SnippetsController::class, 'update'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/snippets/{id:\d+}/delete', [SnippetsController::class, 'destroy'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/snippets/{id:\d+}/revisions', [SnippetsController::class, 'revisions'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/snippets/{id:\d+}/revisions/{rid:\d+}/restore', [SnippetsController::class, 'restore'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/snippets/{id:\d+}/revisions/{rid:\d+}/diff', [SnippetsController::class, 'diff'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/snippets/{id:\d+}/revisions/{rid:\d+}/discard', [SnippetsController::class, 'discard'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/snippets/{id:\d+}/preview', [SnippetsController::class, 'preview'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/snippets/live', [SnippetsController::class, 'live'], ['auth' => true, 'capability' => 'manage_pages', 'live' => true]);
        $r->get('/admin/snippets/{id:\d+}/revisions/{rid:\d+}/preview', [SnippetsController::class, 'previewRevision'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/snippets/{id:\d+}/preview/pagina', [SnippetsController::class, 'previewPage'], ['auth' => true, 'capability' => 'manage_pages', 'live' => true]);
        $r->get('/admin/snippets/{id:\d+}/revisions/{rid:\d+}/preview/pagina', [SnippetsController::class, 'previewRevisionPage'], ['auth' => true, 'capability' => 'manage_pages', 'live' => true]);

        $r->get('/admin/media', [MediaController::class, 'index'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/upload', [MediaController::class, 'upload'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/{id:\d+}/delete', [MediaController::class, 'destroy'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/{id:\d+}/visibility', [MediaController::class, 'visibility'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/move', [MediaController::class, 'move'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/delete-unused', [MediaController::class, 'destroyUnused'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/delete-selected', [MediaController::class, 'destroySelected'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/{id:\d+}/replace', [MediaController::class, 'replace'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/{id:\d+}/restore', [MediaController::class, 'restorePrevious'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/folders', [MediaController::class, 'folderCreate'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/folders/{id:\d+}/rename', [MediaController::class, 'folderRename'], ['auth' => true, 'capability' => 'manage_media']);
        $r->post('/admin/media/folders/{id:\d+}/delete', [MediaController::class, 'folderDelete'], ['auth' => true, 'capability' => 'manage_media']);

        $r->get('/admin/users', [UsersController::class, 'index'], ['auth' => true, 'capability' => 'manage_users']);
        $r->get('/admin/users/new', [UsersController::class, 'create'], ['auth' => true, 'capability' => 'manage_users']);
        // Mutations that change who can log in require a recent password confirmation ("sudo"): a script injected
        // into a public page by an editor runs on the same origin as the admin and must not be able to perform them.
        $sudo = ['auth' => true, 'capability' => 'manage_users', 'sudo' => true];
        $r->post('/admin/users', [UsersController::class, 'store'], $sudo);
        $r->get('/admin/users/{id:\d+}/edit', [UsersController::class, 'edit'], ['auth' => true, 'capability' => 'manage_users']);
        $r->post('/admin/users/{id:\d+}', [UsersController::class, 'update'], $sudo);
        $r->post('/admin/users/{id:\d+}/delete', [UsersController::class, 'destroy'], $sudo);
        $r->post('/admin/users/{id:\d+}/reset-2fa', [UsersController::class, 'resetTwoFactor'], $sudo);
        $r->post('/admin/users/{id:\d+}/send-invite', [UsersController::class, 'sendInvite'], $sudo);
        $r->post('/admin/users/{id:\d+}/google-unlink', [UsersController::class, 'unlinkGoogle'], $sudo);
        $r->post('/admin/users/{id:\d+}/send-reset', [UsersController::class, 'sendReset'], $sudo);

        $f = ['auth' => true, 'capability' => 'manage_forms'];
        $r->get('/admin/forms', [FormsController::class, 'index'], $f);
        $r->get('/admin/forms/new', [FormsController::class, 'create'], $f);
        $r->post('/admin/forms', [FormsController::class, 'store'], $f);
        $r->get('/admin/forms/{id:\d+}/edit', [FormsController::class, 'edit'], $f);
        $r->post('/admin/forms/{id:\d+}', [FormsController::class, 'update'], $f);
        $r->post('/admin/forms/{id:\d+}/delete', [FormsController::class, 'destroy'], $f);
        $r->get('/admin/forms/{id:\d+}/submissions', [FormsController::class, 'submissions'], $f);
        $r->get('/admin/forms/{id:\d+}/preview', [FormsController::class, 'preview'], $f);
        $r->post('/admin/forms/preview', [FormsController::class, 'previewDraft'], $f);
        $r->get('/admin/forms/{id:\d+}/export', [FormsController::class, 'export'], $f);
        $r->post('/admin/forms/{id:\d+}/submissions/{sid:\d+}/delete', [FormsController::class, 'destroySubmission'], $f);
        $r->post('/forms/{slug:[a-z0-9-]+}', [FormSubmitController::class, 'submit'], ['csrf' => false]);

        $p = ['auth' => true, 'capability' => 'manage_settings'];
        $ps = $p + ['sudo' => true];

        $name = '{name:[A-Za-z0-9._\-]+}';
        // Updates: the page and its steps stay reachable while the site is locked for the swap (public/index.php).
        $r->get('/admin/updates', [UpdatesController::class, 'index'], $p);
        $r->post('/admin/updates/settings', [UpdatesController::class, 'settings'], $ps);
        $r->post('/admin/updates/check', [UpdatesController::class, 'check'], $p);
        $r->post('/admin/updates/auto', [UpdatesController::class, 'auto'], $ps);
        $r->post('/admin/updates/cron-key', [UpdatesController::class, 'cronKey'], $ps);
        $r->post('/admin/updates/start', [UpdatesController::class, 'start'], $ps);
        $r->post('/admin/updates/step', [UpdatesController::class, 'step'], $ps);
        $r->post('/admin/updates/rollback', [UpdatesController::class, 'rollback'], $ps);
        $r->post('/admin/updates/dismiss', [UpdatesController::class, 'dismiss'], $ps);

        // Modalità Hub (only where config.php has the hub secret; elsewhere the pages answer 404).
        $r->get('/admin/hub', [HubController::class, 'index'], $p);
        $r->post('/admin/hub/refresh', [HubController::class, 'refresh'], $p);
        $r->post('/admin/hub/keys', [HubController::class, 'createKey'], $ps);
        $r->post('/admin/hub/update-all', [HubController::class, 'updateAll'], $ps);
        $hubSite = '/admin/hub/{id:[a-z0-9-]+}';
        $r->post("$hubSite/edit", [HubController::class, 'editKey'], $ps);
        $r->post("$hubSite/hold", [HubController::class, 'hold'], $ps);
        $r->post("$hubSite/active", [HubController::class, 'active'], $ps);
        $r->post("$hubSite/update", [HubController::class, 'updateOne'], $ps);
        $r->post("$hubSite/cancel", [HubController::class, 'cancel'], $ps);

        $r->get('/admin/backups', [BackupsController::class, 'index'], $p);
        $r->post('/admin/backups', [BackupsController::class, 'create'], $ps);
        $r->post('/admin/backups/settings', [BackupsController::class, 'settings'], $ps);
        $r->post('/admin/backups/upload', [BackupsController::class, 'upload'], $ps);
        $r->get("/admin/backups/$name/download", [BackupsController::class, 'download'], $ps);
        $r->post("/admin/backups/$name/delete", [BackupsController::class, 'destroy'], $ps);
        $r->post("/admin/backups/$name/restore", [BackupsController::class, 'restore'], $ps);

        $r->get('/admin/privacy', [PrivacyController::class, 'index'], $p);
        $r->get('/admin/privacy/export', [PrivacyController::class, 'export'], $ps);
        $r->post('/admin/privacy/erase', [PrivacyController::class, 'erase'], $ps);
        $r->post('/admin/privacy/settings', [PrivacyController::class, 'save'], $ps);
        $r->get('/admin/plugins', [PluginsController::class, 'index'], $p);
        $r->post('/admin/plugins/upload', [PluginsController::class, 'upload'], $ps);
        $r->post('/admin/plugins/legacy-tables', [PluginsController::class, 'dismissLegacyTables'], $ps);
        $r->post('/admin/plugins/{slug:[A-Za-z0-9_\-]+}/scan', [PluginsController::class, 'scan'], $p);
        $r->post('/admin/plugins/{slug:[A-Za-z0-9_\-]+}/enable', [PluginsController::class, 'enable'], $ps);
        $r->post('/admin/plugins/{slug:[A-Za-z0-9_\-]+}/disable', [PluginsController::class, 'disable'], $ps);
        $r->post('/admin/plugins/{slug:[A-Za-z0-9_\-]+}/revoke', [PluginsController::class, 'revoke'], $ps);
        $r->post('/admin/plugins/{slug:[A-Za-z0-9_\-]+}/delete', [PluginsController::class, 'destroy'], $ps);
        $r->get('/admin/plugins/page/{page:[A-Za-z0-9_\-.]+}', [PluginsController::class, 'page'], ['auth' => true]);
        $r->post('/admin/plugins/page/{page:[A-Za-z0-9_\-.]+}', [PluginsController::class, 'page'], ['auth' => true]);
        $r->post('/admin/plugins/options', [PluginsController::class, 'saveOptions'], ['auth' => true]);
        $r->get('/admin/plugins/post', [PluginsController::class, 'adminPost'], ['auth' => true]);
        $r->post('/admin/plugins/post', [PluginsController::class, 'adminPost'], ['auth' => true]);
        $r->get('/wp-ajax', [PluginsController::class, 'ajax']);
        $r->post('/wp-ajax', [PluginsController::class, 'ajax'], ['csrf' => false]);
        $r->get('/plugins/{slug:[A-Za-z0-9_\-]+}/{path:.+}', [PluginsController::class, 'asset']);

        // Creating a token hands out lasting access: it needs a fresh password confirmation. Revoking never does.
        $r->get('/admin/ai-access', [AiAccessController::class, 'index'], ['auth' => true]);
        $r->get('/admin/ai-guide', [AiGuideController::class, 'show'], ['auth' => true, 'capability' => 'write_code']);
        $r->get('/admin/ai-guide\\.md', [AiGuideController::class, 'download'], ['auth' => true, 'capability' => 'write_code']);
        $r->post('/admin/ai-guide', [AiGuideController::class, 'saveRules'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/ai-access', [AiAccessController::class, 'store'], ['auth' => true, 'sudo' => true]);
        $r->post('/admin/ai-access/{id:\d+}/revoke', [AiAccessController::class, 'revoke'], ['auth' => true]);
        // Removing permissions never needs a password confirmation; adding them does (checked in the controller).
        $r->post('/admin/ai-access/{id:\d+}/scopes', [AiAccessController::class, 'updateScopes'], ['auth' => true]);
        $r->post('/admin/ai-access/grants/{id:\d+}/revoke', [AiAccessController::class, 'revokeGrant'], ['auth' => true]);
        $r->post('/admin/ai-access/grants/{id:\d+}/scopes', [AiAccessController::class, 'updateGrantScopes'], ['auth' => true]);
        // OAuth 2.1 for remote MCP clients. Consent lives under /admin: login, 2FA and password confirmation apply.
        $r->get('/.well-known/oauth-protected-resource', [OAuthController::class, 'protectedResource']);
        $r->get('/.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'protectedResource']);
        $r->get('/.well-known/oauth-authorization-server', [OAuthController::class, 'serverMetadata']);
        // Clients look here (issuer + /.well-known/openid-configuration) when Aktora lives in a subfolder.
        $r->get('/.well-known/openid-configuration', [OAuthController::class, 'serverMetadata']);
        $r->post('/oauth/register', [OAuthController::class, 'register'], ['csrf' => false]);
        $r->get('/oauth/authorize', [OAuthController::class, 'authorize']);
        $r->post('/oauth/token', [OAuthController::class, 'token'], ['csrf' => false]);
        $r->post('/oauth/revoke', [OAuthController::class, 'revoke'], ['csrf' => false]);
        $r->get('/admin/oauth/consent/{id:[a-f0-9]+}', [OAuthController::class, 'consent'], ['auth' => true, 'sudo' => true]);
        $r->post('/admin/oauth/consent/{id:[a-f0-9]+}', [OAuthController::class, 'decide'], ['auth' => true, 'sudo' => true]);
        // MCP endpoint: bearer token only, no session, hence no CSRF.
        $r->post('/mcp', [McpController::class, 'handle'], ['csrf' => false]);
        $r->get('/mcp', [McpController::class, 'methodNotAllowed']);

        $r->get('/admin/audit', [AuditController::class, 'index'], ['auth' => true, 'capability' => 'view_audit']);
        $r->get('/admin/domain', [DomainController::class, 'index'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/domain', [DomainController::class, 'apply'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->get('/admin/seo', [SeoController::class, 'show'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/seo', [SeoController::class, 'save'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->get('/admin/seo/check', [SeoController::class, 'check'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/seo/indexnow-key', [SeoController::class, 'rotateIndexNowKey'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        // WordPress import: creating pages, files and redirects in bulk is an administrator's job, behind a fresh
        // password for the two steps that start work (upload, start); the steps themselves only need the session.
        $r->get('/admin/import', [ImportController::class, 'index'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/import', [ImportController::class, 'upload'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/import/connect', [ImportController::class, 'connect'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->get('/admin/import/{id:\d+}/report.pdf', [ImportController::class, 'report'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->get('/admin/import/{id:\d+}', [ImportController::class, 'show'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/import/{id:\d+}/start', [ImportController::class, 'start'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/import/{id:\d+}/step', [ImportController::class, 'step'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/import/{id:\d+}/delete', [ImportController::class, 'destroy'], ['auth' => true, 'capability' => 'manage_settings']);
        // Site style: global look and code for every page. Saving and restoring change the whole site at once
        // (global JS included): fresh password. The preview changes nothing.
        $r->get('/admin/style', [StyleController::class, 'show'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/style', [StyleController::class, 'save'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/style/preview', [StyleController::class, 'preview'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/style/{id:\d+}/restore', [StyleController::class, 'restore'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        // Strumenti: features that change what every visitor sees (maintenance hides the whole site): fresh password.
        $r->get('/admin/security', [SecurityController::class, 'index'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/security', [SecurityController::class, 'save'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/security/allow', [SecurityController::class, 'allow'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/security/clear', [SecurityController::class, 'clear'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->get('/admin/tools', [ToolsController::class, 'index'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->get('/admin/tools/{key:[a-z_]+}', [ToolsController::class, 'show'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/tools/{key:[a-z_]+}', [ToolsController::class, 'save'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/tools/{key:[a-z_]+}/toggle', [ToolsController::class, 'toggle'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/tools/{key:[a-z_]+}/preview', [ToolsController::class, 'preview'], ['auth' => true, 'capability' => 'manage_settings']);
        // Statistics: reading them is for whoever manages pages; wiping them needs a fresh password.
        $r->get('/admin/stats', [StatsController::class, 'index'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->get('/admin/stats/export\.{format:csv|pdf}', [StatsController::class, 'export'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/stats/clear', [StatsController::class, 'clear'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        // Broken links: whoever manages pages runs the check and marks links as ignored.
        $lk = ['auth' => true, 'capability' => 'manage_pages'];
        $r->get('/admin/links', [LinksController::class, 'index'], $lk);
        $r->post('/admin/links/start', [LinksController::class, 'start'], $lk);
        $r->post('/admin/links/step', [LinksController::class, 'step'], $lk);
        $r->post('/admin/links/{id:\d+}/ignore', [LinksController::class, 'ignore'], $lk);
        // Google reviews: looking a place up and updating now use the site's key, administrators only.
        // The visitor texts of one language ("Multilingua"): one form per language, so no request carries more fields
        // than PHP's max_input_vars lets through.
        $r->post('/admin/tools/languages/texts/{lang:[a-z]+}', [ToolsController::class, 'saveTexts'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/tools/reviews/search', [ToolsController::class, 'reviewsSearch'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/tools/search/reindex', [ToolsController::class, 'searchReindex'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/tools/reviews/refresh', [ToolsController::class, 'reviewsRefresh'], ['auth' => true, 'capability' => 'manage_settings']);
        // Monitoring and pixels: code that runs for every visitor, so saving asks for a fresh password.
        $r->get('/admin/tracking', [TrackingController::class, 'show'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/tracking', [TrackingController::class, 'save'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->get('/admin/crawlers', [CrawlersController::class, 'show'], ['auth' => true, 'capability' => 'manage_pages']);
        $r->post('/admin/crawlers', [CrawlersController::class, 'save'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/crawlers/clear-log', [CrawlersController::class, 'clearLog'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->get('/admin/settings', [SettingsController::class, 'show'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->post('/admin/settings/panel-address', [PanelAddressController::class, 'prepare'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/settings/panel-address/off', [PanelAddressController::class, 'disable'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->get('/aktora/panel-check/{token:[0-9a-f]+}', [PanelAddressController::class, 'check']);
        $r->post('/aktora/panel-check/{token:[0-9a-f]+}', [PanelAddressController::class, 'confirm']);
        $r->post('/admin/settings', [SettingsController::class, 'save'], ['auth' => true, 'capability' => 'manage_settings', 'sudo' => true]);
        $r->post('/admin/settings/test-email', [SettingsController::class, 'testEmail'], ['auth' => true, 'capability' => 'manage_settings']);
        $r->get('/admin/profile', [ProfileController::class, 'show'], ['auth' => true]);
        $r->post('/admin/profile/password', [ProfileController::class, 'changePassword'], ['auth' => true]);
        $r->post('/admin/profile/appearance', [ProfileController::class, 'appearance'], ['auth' => true]);
        $r->post('/admin/profile/language', [ProfileController::class, 'language'], ['auth' => true]);

        $r->get('/media/{id:\d+}/{name:[^/]+}', [MediaController::class, 'serve']);
        $r->get('/sitemap.xml', [PublicController::class, 'sitemap']);
        $r->get('/robots.txt', [PublicController::class, 'robots']);
        $r->get('/favicon\.ico', [PublicController::class, 'icon']);
        $r->get('/favicon-32\.png', [PublicController::class, 'icon']);
        $r->get('/apple-touch-icon\.png', [PublicController::class, 'icon']);
        $r->get('/icon-192\.png', [PublicController::class, 'icon']);
        $r->get('/llms.txt', [PublicController::class, 'llms']);
        // A section's RSS feed (pages listed with <!--elenco:…-->): a page slug never contains a dot.
        $r->get('/{prefix:[a-z0-9][a-z0-9\-/]*}/feed\.xml', [PublicController::class, 'feed']);
        $r->get('/llms-full.txt', [PublicController::class, 'llmsFull']);
        // IndexNow's own key-file convention. Registered before the catch-all page route so it is never
        // mistaken for (or shadows) a page slug: the literal ".txt" is enough to tell them apart, since a page
        // slug can never contain a dot (PageRepository::isValidSlug) — the handler itself checks the exact key.
        // Router::add greedily matches "{...}" up to the first "}", so a quantifier like "{32}" inside the
        // sub-pattern would be parsed as the placeholder's own closing brace: "+" avoids that trap.
        $r->get('/{key:[0-9a-f]+}\.txt', [PublicController::class, 'indexNowKeyFile']);
        // The web cron (Aktora → Aggiornamenti): the secret is the last segment ("+", not "{32}": see above).
        $r->get('/aktora/cron/{key:[0-9a-f]+}', [CronController::class, 'run']);
        // Site search (Strumenti): when the tool is off these answer like any other address.
        $r->get('/cerca', [PublicController::class, 'search']);
        $r->get('/cerca\.json', [PublicController::class, 'searchJson']);
        // The counting script of the statistics: no session, no CSRF token (the visitor has neither).
        $r->post(\Aktora\Tools\Stats::ENDPOINT, [StatsController::class, 'record'], ['csrf' => false]);
        $r->post(\Aktora\Security\PublicCsp::REPORT_PATH, [SecurityController::class, 'report'], ['csrf' => false]);
        $r->get('/', [PublicController::class, 'home']);
        $r->get('/{slug:.+}', [PublicController::class, 'page']);
        // The password of a protected page, sent to the page's own address. Visitors have no session to carry a
        // CSRF token: the attempt is limited per address and the Origin, when sent, must be this site.
        $r->post('/', [PublicController::class, 'unlockHome'], ['csrf' => false]);
        $r->post('/{slug:.+}', [PublicController::class, 'unlock'], ['csrf' => false]);
    }

    // ---- request handling --------------------------------------------------

    public function handle(Request $request): Response
    {
        $this->request = $request;
        $this->basePath = $request->basePath;
        $this->nonce = SecurityHeaders::nonce();
        if (isset($this->services['auth'])) {
            $this->auth()->refresh();
        }
        // The App that answers the request says the language (not one built along the way, as by the restore).
        \Aktora\I18n\PanelText::setResolver(fn(): string => $this->panelLanguage());
        $isAdmin = str_starts_with($request->path, '/admin') || str_starts_with($request->path, '/install') || str_starts_with($request->path, '/oauth/');

        // Everything the response says is in $response: anything printed along the way (a plugin echoing while it
        // loads, at "init"…) is dropped here, so it can never come before Aktora' headers or page.
        $level = ob_get_level();
        ob_start();
        try {
            $response = $this->dispatch($request);
        } catch (\Throwable $e) {
            $this->logger()->error(get_class($e) . ': ' . $e->getMessage(), [
                // The secret of the web cron never goes into the log.
                'file' => $e->getFile(), 'line' => $e->getLine(), 'path' => (string)preg_replace('#^/aktora/cron/.*#', '/aktora/cron/…', $request->path),
            ]);
            $response = $this->errorResponse(500, \Aktora\I18n\PanelText::t('Errore interno.'), $e);
            $isAdmin = true;
        } finally {
            $stray = '';
            while (ob_get_level() > $level) {
                $stray = (string)ob_get_clean() . $stray;
            }
            if ($stray !== '') {
                $this->logger()->warning('Output outside the response dropped', ['path' => mb_substr($request->path, 0, 191), 'bytes' => strlen($stray)]);
            }
        }

        if ($isAdmin) {
            $extra = $this->isInstalled() && $this->turnstileOnLogin() ? ['https://challenges.cloudflare.com'] : [];
            // "Collega Google", "Conferma con Google" and the invitation's button are forms answered with a redirect
            // to Google: form-action also governs that redirect, so Google's sign-in page must be allowed there.
            $forms = $this->isInstalled() && $this->googleLogin()->configured() ? [GoogleLogin::ORIGIN] : [];
            return SecurityHeaders::applyAdmin($response, $this->nonce, $request->secure, $extra, $forms);
        }
        $publicCsp = $this->isInstalled() ? $this->settings()->get('public_csp', (string)($this->config['security']['public_csp'] ?? '')) : '';
        if ($response->header(self::PLUGIN_PAGE_HEADER) !== null) {
            // A plugin's own page already carries its policy (PublicController::pluginRoute).
            $response->withoutHeader(self::PLUGIN_PAGE_HEADER);
            $publicCsp = '';
        }
        // A policy written by hand (Impostazioni or config.php) wins; otherwise the one of "Sicurezza del sito".
        if ($publicCsp === '' && $this->isInstalled()) {
            try {
                $this->publicCsp()->apply($response, $request);
            } catch (\Throwable $e) {
                $this->logger()->error('Public CSP not applied: ' . $e->getMessage());
            }
        }
        return SecurityHeaders::applyPublic($response, $publicCsp, $request->secure);
    }

    /**
     * Keeps the code of the public pages away from the panel, which shares the site's address unless it has its own:
     * - no service workers on the site (they could sit between the browser and the panel);
     * - a page's script cannot read a panel page: panel GETs never come from fetch()/XHR, and script POSTs must come
     *   from a panel page (Sec-Fetch-* and Referer, sent by the browser; old browsers without them pass);
     * - with its own address, the panel answers only there and the site's address sends panel paths over.
     */
    private function isolationGuard(Request $request): ?Response
    {
        if ($request->header('service-worker') !== null) {
            $this->logger()->warning('Service worker refused', ['path' => mb_substr($request->path, 0, 191)]);
            return Response::text('Service worker non consentiti.', 403);
        }
        $panel = $this->panelAddress();
        $isPanel = PanelAddress::isPanelPath($request->path);
        // A script's request: fetch()/XHR in any mode (even "no-cors": same-origin answers stay readable) has
        // destination "empty"; cors/same-origin modes come only from scripts too.
        if ($isPanel && self::scriptRequest($request)) {
            // The referrer's path carries the folder of a site installed in a subfolder ("/sito/admin/…"): the panel's
            // own scripts are recognised after it, and a page outside the folder (another application on the same
            // host) never counts as the panel.
            $refPath = (string)parse_url((string)$request->header('referer'), PHP_URL_PATH);
            $base = $request->basePath;
            $refPanelPath = $base === '' ? $refPath : substr($refPath, strlen($base));
            $fromPanel = ($base === '' || str_starts_with($refPath, $base . '/'))
                && PanelAddress::isPanelPath($refPanelPath)
                // A plugin's page runs the plugin's script: from there only the plugins' own actions.
                && (!PanelAddress::isPluginPage($refPanelPath) || PanelAddress::isPluginAction($request->path));
            if ($request->isMethodSafe() || !$fromPanel) {
                $this->logger()->warning('Panel request from a script refused', ['path' => mb_substr($request->path, 0, 191), 'method' => $request->method]);
                return Response::text('Richiesta al pannello non consentita da uno script.', 403);
            }
        }
        if (!$panel->active()) {
            return null;
        }
        $query = $request->query !== [] ? '?' . http_build_query($request->query, '', '&', PHP_QUERY_RFC3986) : '';
        if ($panel->onPanelHost($request)) {
            // The panel's own address is https (only a local one may be http): a plain http request is sent there,
            // so the sign-in form and the session never travel in clear. A proxy that already speaks https to the
            // browser (X-Forwarded-Proto, CF-Visitor) without being declared in config.php is left alone: the
            // redirect would come back to it as http again, forever.
            if (
                !$request->secure && str_starts_with($panel->url(), 'https://')
                && strtolower((string)$request->header('x-forwarded-proto')) !== 'https'
                && !str_contains((string)$request->header('cf-visitor'), 'https')
            ) {
                return $request->isMethodSafe()
                    ? Response::redirect($panel->url() . $request->path . $query, 301)
                    : $this->errorResponse(403, \Aktora\I18n\PanelText::t('Il pannello è su {url}.', ['url' => $panel->url()]));
            }
            if ($isPanel || PanelAddress::isSharedPath($request->path)) {
                return null;
            }
            // The panel's address shows no public pages: they live on the site's address.
            $site = rtrim($this->settings()->get('site_url', ''), '/');
            return $site !== '' && $request->isMethodSafe() ? Response::redirect($site . $request->path . $query, 302) : $this->errorResponse(404, \Aktora\I18n\PanelText::t('Pagina non trovata.'));
        }
        // A domain that is neither the site's nor the panel's: the site was moved with its files and database, and
        // the panel address still lives on the old domain. Signing in and the change of domain stay reachable here,
        // so the owner can move the site; every other panel page keeps going to the panel's address.
        if (
            $isPanel && in_array($request->path, self::MOVED_SITE_PATHS, true)
            && PanelAddress::requestHost($request) !== PanelAddress::hostOf($this->settings()->get('site_url', ''))
        ) {
            return null;
        }
        if ($isPanel) {
            if ($request->isMethodSafe()) {
                return Response::redirect($panel->url() . $request->path . $query, 302);
            }
            return $this->errorResponse(403, \Aktora\I18n\PanelText::t('Il pannello è su {url}.', ['url' => $panel->url()]));
        }
        return null;
    }

    /**
     * A request a script of this same site makes and can read: fetch()/XHR in any mode (destination "empty"; even
     * "no-cors" answers are readable on the same origin) or cors/same-origin modes. Browsers send Sec-Fetch-* only
     * on https (and localhost): on plain http nothing tells a script from a page.
     */
    public static function scriptRequest(Request $request): bool
    {
        return $request->header('sec-fetch-site') === 'same-origin'
            && ($request->header('sec-fetch-dest') === 'empty' || in_array($request->header('sec-fetch-mode'), ['cors', 'same-origin'], true));
    }

    /**
     * The session cookie's name: on https with the "__Host-" prefix, which the browser accepts only from this very
     * host, with Secure and Path=/ — a page's script cannot plant one with Path=/admin to shadow the real one.
     */
    public function sessionCookieName(): string
    {
        $name = (string)(((array)($this->config['session'] ?? []))['name'] ?? 'aktora_sid');
        if ($this->request === null || !$this->request->secure || str_starts_with($name, '__Host-')) {
            return $name;
        }
        // A session opened before 0.53.0 (or by the code an update is replacing) keeps its cookie: switching name in
        // the middle of it would sign the user out, also between two steps of the update that brings the new name.
        // With both cookies (a "__Host-" one left by an earlier attempt, e.g. an update undone), the one whose
        // session still exists wins: never a dead session in place of the living one (incident of 14/12/2026).
        $cookies = $this->request->cookies;
        $legacy = isset($cookies[$name]) && is_string($cookies[$name]);
        $current = isset($cookies['__Host-' . $name]) && is_string($cookies['__Host-' . $name]);
        if ($legacy && (!$current || ($this->sessionExists($cookies[$name]) && !$this->sessionExists($cookies['__Host-' . $name])))) {
            return $name;
        }
        return '__Host-' . $name;
    }

    /** Whether a session id still has its data on this server (PHP's file handler, in storage/sessions). */
    private function sessionExists(string $id): bool
    {
        if (preg_match('/^[A-Za-z0-9,-]{20,256}$/', $id) !== 1) {
            return false;
        }
        $file = $this->storageDir() . '/sessions/sess_' . $id;
        return is_file($file) && (int)@filesize($file) > 0;
    }

    public function panelAddress(): PanelAddress
    {
        return $this->services['panelAddress'] ??= new PanelAddress($this);
    }

    public function domainChange(): DomainChange
    {
        return $this->services['domainChange'] ??= new DomainChange($this);
    }

    /**
     * Right after a change of domain the passkeys of administrators belong to the old one: for a few days they use
     * the panel with password and two-step verification, and are asked to add a passkey for the new domain.
     */
    public function passkeyGrace(): bool
    {
        return time() < $this->domainChange()->graceUntil();
    }

    /** Absolute link to a panel page (emails, assistants): on the panel's own address when it has one. */
    public function panelLink(string $path): string
    {
        return $this->panelAddress()->link($path);
    }

    private function dispatch(Request $request): Response
    {
        if (!$this->isInstalled()) {
            if ($request->path !== '/install') {
                return Response::redirect($this->url('/install'));
            }
        } elseif ($request->path === '/install') {
            return $this->errorResponse(404, \Aktora\I18n\PanelText::t('Pagina non trovata.'));
        } else {
            $conflict = $this->ensureSchema();
            if ($conflict !== null) {
                return $conflict;
            }
            $guard = $this->isolationGuard($request);
            if ($guard !== null) {
                return $guard;
            }
            try {
                $this->scheduler()->runIfDue();
            } catch (\Throwable $e) {
                $this->logger()->error('Scheduled publication failed: ' . $e->getMessage());
            }
        }

        if (strlen($request->path) > 2048) {
            return $this->errorResponse(414, \Aktora\I18n\PanelText::t('URI troppo lungo.'));
        }

        if ($this->isInstalled()) {
            // Known crawlers: counted, and turned away here when blocked (before the page cache answers).
            $refused = $this->crawlers()->screen($request);
            if ($refused !== null) {
                return $refused;
            }
        }

        $match = $this->router->match($request->method, $request->path);
        if ($match === null) {
            if (in_array($request->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                return $this->errorResponse(405, \Aktora\I18n\PanelText::t('Metodo non consentito.'));
            }
            return $this->errorResponse(404, \Aktora\I18n\PanelText::t('Pagina non trovata.'));
        }
        $route = $match['route'];
        $needsSession = $route['auth'] || $route['csrf'] || ($route['session'] && str_starts_with($request->path, '/admin'));

        if ($needsSession) {
            $this->session();
        }

        if ($route['csrf'] && !$request->isMethodSafe() && !$this->csrf()->validate($request, PanelAddress::isPluginAction($request->path))) {
            $this->audit()->record($this->auth()->user()['id'] ?? null, 'csrf.rejected', null, $request->path, $request->ip, $request->userAgent());
            if ($request->header('x-aktora-step') === '1') {
                return Response::json(['status' => 'login', 'message' => \Aktora\I18n\PanelText::t('La sessione è scaduta: ricarica la pagina e accedi di nuovo.')], 419);
            }
            if ($route['live']) {
                return LivePreview::notice(\Aktora\I18n\PanelText::t('Anteprima non aggiornata: la sessione è scaduta o la pagina è stata aperta altrove. Salva il lavoro copiandolo, ricarica la pagina e riprova.'), 419);
            }
            return $this->errorResponse(419, \Aktora\I18n\PanelText::t('Sessione scaduta o richiesta non valida. Ricarica la pagina e riprova.'));
        }

        if ($route['auth']) {
            $user = $this->auth()->user();
            if ($user === null) {
                if ($this->auth()->pendingUser('enroll') !== null) {
                    return Response::redirect($this->url('/admin/2fa/setup'));
                }
                if ($request->header('x-aktora-step') === '1') {
                    return Response::json(['status' => 'login', 'message' => \Aktora\I18n\PanelText::t('La sessione è scaduta: ricarica la pagina e accedi di nuovo.')], 401);
                }
                if ($route['live']) {
                    return LivePreview::notice(\Aktora\I18n\PanelText::t('Anteprima non aggiornata: la sessione è scaduta. Accedi di nuovo in un\'altra scheda e premi "Aggiorna".'), 401);
                }
                $this->session()->set('intended', $request->path);
                return Response::redirect($this->url('/admin/login'));
            }
            // A role that requires a passkey (administrators by default) has one before anything else.
            // Decided on what the server knows, never on what the request declares: the requirement holds with the
            // site's public address in https, on any connection the server itself sees as https, and wherever
            // passkeys can be made (the address alone stays open to correct it, /admin/passkey/site-url). Elsewhere
            // (plain http on a real host) a warning (BaseController::render).
            // The update pages are always reachable: during an update the site answers only them (public/index.php),
            // and an administrator sent elsewhere could never finish it.
            if (
                $this->auth()->requiresPasskey((string)$user['role']) && !in_array($request->path, self::PASSKEY_FREE_PATHS, true)
                && $request->path !== '/admin/updates' && !str_starts_with($request->path, '/admin/updates/')
                && $this->passkeys()->count((int)$user['id']) === 0 && !$this->passkeyGrace()
                && ($this->passkeys()->pinned() || $request->secure || $this->passkeys()->unavailable($request) === null)
            ) {
                if ($request->header('x-aktora-step') === '1') {
                    return Response::json(['status' => 'passkey', 'message' => \Aktora\I18n\PanelText::t('Prima aggiungi una passkey: ricarica la pagina.')], 403);
                }
                return Response::redirect($this->url('/admin/passkey/setup'));
            }
            if ($route['capability'] !== null && !$this->auth()->can($route['capability'])) {
                $this->audit()->record((int)$user['id'], 'authz.denied', null, $request->path, $request->ip, $request->userAgent(), ['capability' => $route['capability']]);
                if ($route['live']) {
                    return LivePreview::notice(\Aktora\I18n\PanelText::t('Non hai i permessi per questa anteprima.'), 403);
                }
                return $this->errorResponse(403, \Aktora\I18n\PanelText::t('Non hai i permessi per questa operazione.'));
            }
            if ($route['sudo'] && !$this->auth()->hasSudo()) {
                $this->audit()->record((int)$user['id'], 'sudo.required', null, $request->path, $request->ip, $request->userAgent());
                // Steps run by a page script (update, import) get a plain answer instead of a page.
                if ($request->header('x-aktora-step') === '1') {
                    return Response::json(['status' => 'reauth', 'message' => \Aktora\I18n\PanelText::t('Per continuare conferma la password: ricarica la pagina.')], 403);
                }
                if (!$request->isMethodSafe()) {
                    // A form was sent: after the password, back to the page that held it (the form's own page),
                    // where the form is filled again and sent again by itself (unless it held a secret or a file,
                    // which are never kept: then the user completes it).
                    $back = $this->formPagePath($request);
                    $this->session()->set('intended', $back);
                    $kept = $this->keepPendingForm($request, $back);
                    return $this->errorResponse(
                        403,
                        match ($kept) {
                            'auto' => \Aktora\I18n\PanelText::t('Per questa operazione devi confermare la password. Dopo la conferma tornerai alla pagina in cui eri e l\'operazione verrà completata da sola, con i dati che avevi inviato.'),
                            'fill' => \Aktora\I18n\PanelText::t('Per questa operazione devi confermare la password. Dopo la conferma tornerai alla pagina in cui eri, con i dati che avevi scritto: completa i campi riservati (password, file) e salva di nuovo.'),
                            default => \Aktora\I18n\PanelText::t('Per questa operazione devi confermare la password. Dopo la conferma tornerai alla pagina in cui eri: ripeti l\'azione.'),
                        },
                        null,
                        ['url' => $this->url('/admin/reauth'), 'label' => \Aktora\I18n\PanelText::t('Conferma la password')]
                    );
                }
                $this->session()->set('intended', self::adminReturnPath($request->path . ($request->query !== [] ? '?' . http_build_query($request->query, '', '&', PHP_QUERY_RFC3986) : '')) ?? '/admin');
                return Response::redirect($this->url('/admin/reauth'));
            }
        }

        [$class, $method] = $route['handler'];
        $controller = new $class($this);
        return $controller->$method($request, $match['params']);
    }

    /**
     * Applies pending migrations after an FTP update (no command line on shared hosting). A marker file holding
     * the newest migration name keeps the cost to one glob and one small read per request. Returns a page only
     * when the site must not run (its tables could not take their names, see LegacyTablesConflict).
     */
    private function ensureSchema(): ?Response
    {
        $files = glob($this->rootDir . '/migrations/*.php') ?: [];
        if ($files === []) {
            return null;
        }
        sort($files);
        $latest = basename((string)end($files), '.php');
        $dir = $this->storageDir() . '/cache';
        $marker = $dir . '/schema';
        if (is_file($marker) && @file_get_contents($marker) === $latest) {
            return null;
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $lock = @fopen($marker . '.lock', 'c');
        if ($lock === false) {
            return null;
        }
        try {
            flock($lock, LOCK_EX);
            // After a failure, retry at most every 5 minutes instead of on every request; pages keep being served.
            $failed = $marker . '.failed';
            if (is_file($failed) && time() - (int)@filemtime($failed) < 300) {
                return null;
            }
            if (!is_file($marker) || @file_get_contents($marker) !== $latest) {
                $done = $this->migrator()->migrate();
                if ($done !== []) {
                    $this->logger()->info('Migrations applied: ' . implode(', ', $done));
                    $this->audit()->record(null, 'system.migrate', null, null, 'system', 'aktora', ['migrations' => $done]);
                }
                @file_put_contents($marker, $latest, LOCK_EX);
                @unlink($failed);
            }
        } catch (LegacyTablesConflict $e) {
            // Tried again at every request (one look at the tables), never served on the other site's tables.
            $this->logger()->error('Automatic migration stopped: ' . $e->getMessage());
            return $this->errorResponse(503, \Aktora\I18n\PanelText::t('Il sito non può partire: nel database ci sono tabelle aktora_* di un altro sito. Ricarica la versione precedente di {name} via FTP (i dati di questo sito non sono stati toccati) e scrivi all\'assistenza.', ['name' => \Aktora\Core\Brand::NAME]));
        } catch (\Throwable $e) {
            $this->logger()->error('Automatic migration failed: ' . $e->getMessage());
            @touch($marker . '.failed');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        return null;
    }

    /**
     * Where a sent form came from: the referring page when it is a page of this panel (same host), otherwise the
     * address the form was sent to if that is also a page, otherwise the dashboard.
     */
    private function formPagePath(Request $request): string
    {
        $referer = $request->header('referer') ?? '';
        $parts = $referer !== '' ? parse_url($referer) : false;
        if (is_array($parts) && isset($parts['path']) && (!isset($parts['host']) || strcasecmp($parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''), $request->header('host') ?? $request->host) === 0)) {
            $path = $parts['path'];
            if ($request->basePath !== '' && str_starts_with($path, $request->basePath . '/')) {
                $path = substr($path, strlen($request->basePath));
            }
            $back = self::adminReturnPath($path . (isset($parts['query']) ? '?' . $parts['query'] : ''));
            if ($back !== null) {
                return $back;
            }
        }
        $page = $this->router->match('GET', $request->path);
        if ($page !== null && $page['route']['auth']) {
            return self::adminReturnPath($request->path) ?? '/admin';
        }
        return '/admin';
    }

    /** How long a form refused for lack of a password confirmation is kept to be put back. */
    public const PENDING_FORM_TTL = 900;
    private const PENDING_FORM_MAX_BYTES = 4_000_000;
    /** Never kept: the CSRF token (the page gets a fresh one) and anything that looks like a secret. */
    private const PENDING_FORM_SKIP = '/^_token$|pass|secret|token|totp|key|^code$/i';

    /**
     * Keeps the refused form's fields (no files, no secrets) in the session: 'auto' when it can be sent again as it
     * was, 'fill' when a secret or a file has to be given again, '' when nothing could be kept.
     */
    private function keepPendingForm(Request $request, string $back): string
    {
        $fields = array_filter($request->post, static fn($key): bool => preg_match(self::PENDING_FORM_SKIP, (string)$key) !== 1, ARRAY_FILTER_USE_KEY);
        $json = json_encode($fields, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($fields === [] || $json === false || strlen($json) > self::PENDING_FORM_MAX_BYTES) {
            $this->session()->remove('pending_form');
            return '';
        }
        // Sent again by itself only when nothing that was typed is missing: no secret left out, no chosen file.
        $secrets = array_filter($request->post, static fn($v, $key): bool => $key !== '_token' && preg_match(self::PENDING_FORM_SKIP, (string)$key) === 1 && $v !== '' && $v !== [], ARRAY_FILTER_USE_BOTH);
        $auto = $secrets === [] && !self::hasUploads($request->files);
        $this->session()->set('pending_form', [
            'page' => $back,
            'action' => $request->path,
            'fields' => $json,
            'files' => self::hasUploads($request->files),
            'auto' => $auto,
            'at' => time(),
        ]);
        return $auto ? 'auto' : 'fill';
    }

    /** @param array<mixed> $files whether a file was actually chosen (an empty file field arrives too) */
    private static function hasUploads(array $files): bool
    {
        $found = false;
        array_walk_recursive($files, static function (mixed $v, int|string $k) use (&$found): void {
            if ($k === 'error' && (int)$v !== UPLOAD_ERR_NO_FILE) {
                $found = true;
            }
        });
        return $found;
    }

    /**
     * The kept form, once, on the page it belongs to (same path and query): null elsewhere, and dropped when
     * expired.
     * @return array{action: string, fields: string, files: bool, auto: bool}|null
     */
    public function takePendingForm(Request $request): ?array
    {
        $pending = $this->session()->get('pending_form');
        if (!is_array($pending)) {
            return null;
        }
        if (time() - (int)($pending['at'] ?? 0) > self::PENDING_FORM_TTL) {
            $this->session()->remove('pending_form');
            return null;
        }
        $here = $request->path . ($request->query !== [] ? '?' . http_build_query($request->query, '', '&', PHP_QUERY_RFC3986) : '');
        $page = (string)($pending['page'] ?? '');
        if ($page !== $here && rawurldecode($page) !== rawurldecode($here)) {
            return null;
        }
        $this->session()->remove('pending_form');
        return ['action' => $this->url((string)$pending['action']), 'fields' => (string)$pending['fields'], 'files' => (bool)($pending['files'] ?? false), 'auto' => (bool)($pending['auto'] ?? false)];
    }

    /**
     * A panel address safe to send the user back to after a login or a password confirmation: a local /admin
     * path (never another site, never the login or confirmation pages themselves), or null.
     */
    /**
     * Where to go back after signing in from a plugin's own page (wp_login_url): an address of the public site,
     * never the panel's sign-in pages, never another site.
     */
    public static function publicReturnPath(string $path): ?string
    {
        if (
            strlen($path) > 500 || preg_match('#^/(?!/)[A-Za-z0-9._~\-/]*(\?[A-Za-z0-9._~\-=&%+]*)?$#D', $path) !== 1
            || str_contains($path, '//') || str_contains($path, '/.') || $path === '/admin' || str_starts_with($path, '/admin/') || str_starts_with($path, '/admin?')
        ) {
            return null;
        }
        return $path;
    }

    /** Whether an update is swapping the code: only sign-in and the update page answer (public/index.php). */
    public function updateInProgress(): bool
    {
        return is_file($this->rootDir . '/public/.aktora-updating');
    }

    /** After signing in: the panel page the user was on, the plugin page they came from, or the dashboard. */
    public function afterLoginPath(): string
    {
        if ($this->updateInProgress()) {
            // The dashboard is closed until the update ends: straight to where it can be completed or undone.
            $this->session()->remove('intended');
            $this->session()->remove('intended_public');
            return '/admin/updates';
        }
        $request = $this->request();
        if (
            $request !== null && $this->panelAddress()->active() && !$this->panelAddress()->onPanelHost($request)
            && PanelAddress::requestHost($request) !== PanelAddress::hostOf($this->settings()->get('site_url', ''))
        ) {
            // Moved with its panel address on the old domain: the rest of the panel is out of reach from here.
            $this->session()->remove('intended');
            $this->session()->remove('intended_public');
            return '/admin/domain';
        }
        $intended = $this->session()->get('intended');
        $public = $this->session()->get('intended_public');
        $this->session()->remove('intended');
        $this->session()->remove('intended_public');
        return (is_string($intended) ? self::adminReturnPath($intended) : null)
            ?? (is_string($public) ? self::publicReturnPath($public) : null)
            ?? '/admin';
    }

    public static function adminReturnPath(string $path): ?string
    {
        if (
            strlen($path) > 1000 || !mb_check_encoding($path, 'UTF-8') || preg_match('/[\x00-\x20\x7F\\\\]/', $path) === 1
            || str_contains($path, '//') || ($path !== '/admin' && !str_starts_with($path, '/admin/') && !str_starts_with($path, '/admin?'))
        ) {
            return null;
        }
        $route = (string)strtok($path, '?');
        if (in_array($route, ['/admin/login', '/admin/logout', '/admin/reauth', '/admin/2fa/verify', '/admin/login/google', '/admin/login/google/finish', '/admin/invito'], true) || str_starts_with($route, '/admin/invito/') || str_starts_with($route, '/admin/login/')) {
            return null;
        }
        return $path;
    }

    /** @param array{url: string, label: string}|null $action a link shown under the message */
    public function errorResponse(int $status, string $message, ?\Throwable $e = null, ?array $action = null): Response
    {
        $debug = (bool)($this->config['debug'] ?? false);
        $detail = $debug && $e !== null ? $e::class . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() : '';
        try {
            $body = $this->view()->render('admin/error', [
                'status' => $status,
                'message' => $message,
                'detail' => $detail,
                'action' => $action,
                'nonce' => $this->nonce,
                'url' => fn(string $p = '/') => $this->url($p),
            ]);
        } catch (\Throwable) {
            $body = '<!DOCTYPE html><title>' . $status . '</title><h1>' . $status . '</h1><p>' . View::e($message) . '</p>';
        }
        return Response::html($body, $status);
    }

    /** Whether the automatic updates want a moment after this response (decided before sending it). */
    private bool $updateDue = false;

    public function run(): void
    {
        $request = Request::fromGlobals($_SERVER, $_GET, $_POST, $_COOKIE, $_FILES, $this->config);
        register_shutdown_function(fn() => $this->afterFatal($request));
        $response = $this->handle($request);
        if (($this->services['session'] ?? null) instanceof SessionManager) {
            $this->services['session']->commit();
        }
        // Known before answering, so that the visitor never waits for it (see mustCloseConnection).
        try {
            $this->updateDue = $this->isInstalled() && $this->autoUpdater()->due();
        } catch (\Throwable) {
            $this->updateDue = false;
        }
        if (($this->deferred !== [] || $this->updateDue) && self::mustCloseConnection($response)) {
            // Without FastCGI the connection stays open until the script ends: a fixed length and
            // "Connection: close" let the client stop reading at the end of the body, so it never waits for
            // the deferred work (an unresponsive mail server).
            $response = $response
                ->withHeader('Content-Length', (string)strlen($response->body()))
                ->withHeader('Connection', 'close');
            ignore_user_abort(true);
        }
        $response->send();
        $this->afterResponse($request);
    }

    /**
     * A PHP fatal error (memory or time exhausted, often while working on a large photo) ends the script without
     * passing through handle(): it is written to Aktora' own log (the hosting's log may be out of reach), and a
     * request of the panel that waits for JSON (an upload) gets the reason in words instead of a bare 500.
     */
    private function afterFatal(Request $request): void
    {
        $e = error_get_last();
        if ($e === null || !in_array($e['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE, E_USER_ERROR], true)) {
            return;
        }
        $kind = str_contains($e['message'], 'Allowed memory size') ? 'memory' : (str_contains($e['message'], 'Maximum execution time') ? 'time' : 'other');
        try {
            $this->logger()->error('PHP fatal error: ' . $e['message'], ['file' => basename($e['file']), 'line' => $e['line'], 'path' => $request->path]);
        } catch (\Throwable) {
        }
        // Only while nothing has been sent yet (display_errors off, as in production): the reason, as JSON.
        if (headers_sent() || !$request->wantsJson() || !str_starts_with($request->path, '/admin/')) {
            return;
        }
        try {
            $message = match ($kind) {
                'memory' => \Aktora\I18n\PanelText::t('Il server ha esaurito la memoria lavorando questo file. Prova con un file più piccolo, oppure chiedi all\'hosting più memoria per PHP (memory_limit).'),
                'time' => \Aktora\I18n\PanelText::t('Il server ha impiegato troppo tempo con questo file e si è fermato (max_execution_time).'),
                default => \Aktora\I18n\PanelText::t('Errore del server su questo file: il dettaglio è nel registro di {name} (storage/logs).', ['name' => \Aktora\Core\Brand::NAME]),
            };
        } catch (\Throwable) {
            $message = 'Errore del server su questo file: il dettaglio è nel registro di ' . \Aktora\Core\Brand::NAME . ' (storage/logs).';
        }
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
    }

    /** Whether the client must be told where the body ends because the server cannot end the request early. */
    private static function mustCloseConnection(Response $response): bool
    {
        return !function_exists('fastcgi_finish_request')
            && !function_exists('litespeed_finish_request')
            // With transparent compression the length on the wire is not the body length.
            && !(bool)ini_get('zlib.output_compression')
            && $response->filePath() === null;
    }

    /**
     * After the response has been flushed: queued work (emails) for any request, a unit of work of the automatic
     * updates when one is due (any request: sites without a cron), daily housekeeping piggybacking on admin traffic.
     */
    private function afterResponse(Request $request): void
    {
        $admin = str_starts_with($request->path, '/admin');
        $tick = $this->updateDue;
        if (!$this->isInstalled() || (!$admin && $this->deferred === [] && !$tick)) {
            return;
        }
        if (($this->services['session'] ?? null) instanceof SessionManager) {
            $this->services['session']->commit();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();
        }
        $this->runDeferred();
        if ($tick) {
            try {
                $this->autoUpdater()->tick();
            } catch (\Throwable $e) {
                $this->logger()->error('Automatic update failed: ' . $e->getMessage());
            }
        }
        if (!$admin) {
            return;
        }
        try {
            $this->maintenance()->runIfDue();
        } catch (\Throwable $e) {
            $this->logger()->error('Maintenance failed: ' . $e->getMessage());
        }
        // The weekly link check, a step at a time (each step a few seconds, after the response).
        try {
            $this->linkChecker()->tickIfDue();
        } catch (\Throwable $e) {
            $this->logger()->error('Link check failed: ' . $e->getMessage());
        }
    }
}
