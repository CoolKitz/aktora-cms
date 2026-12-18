<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

use Aktora\Core\App;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;

/**
 * Holds the state of the WordPress compatibility layer for one request and loads the enabled plugins.
 * Nothing here is instantiated unless at least one plugin is enabled.
 */
final class Runtime
{
    private static ?Runtime $instance = null;

    public Hooks $hooks;
    public Shortcodes $shortcodes;
    public Assets $assets;
    public Options $options;
    public Wpdb $wpdb;
    public AdminMenu $menu;
    public string $context = 'public';
    public ?string $currentPlugin = null;
    /** @var list<array{slug:string, dir:string, file:string, name:string}> */
    public array $plugins = [];
    /** @var array<string, array{permissions:list<string>, hosts:list<string>}> approved permissions per plugin */
    private array $grants = [];
    /** @var list<array{regex:string, query:string, plugin:?string}> add_rewrite_rule() */
    public array $rewrites = [];
    /** @var array<string,mixed> query variables of a plugin route (get_query_var) */
    public array $queryVars = [];
    public int $status = 200;
    /** @var list<int> output-buffer levels opened by plugin code (aktora_ob_start) */
    public array $pluginBuffers = [];
    /** @var array<string,bool> refusals already logged in this request */
    private array $refused = [];
    /** @var array<string,mixed>|null */
    public ?array $currentPage = null;
    /** @var array<string,string> */
    public array $headers = [];
    /** @var array<string, string> */
    public array $cache = [];
    /** @var list<string> */
    public array $loadErrors = [];
    private bool $booted = false;

    public function __construct(public readonly App $app, public readonly PluginManager $manager)
    {
        $this->hooks = new Hooks($this);
        $this->shortcodes = new Shortcodes($this);
        $this->assets = new Assets();
        $this->options = new Options($app->db());
        $this->wpdb = new Wpdb($app->db());
        $this->menu = new AdminMenu();
        self::$instance = $this;
    }

    public static function instance(): ?self
    {
        return self::$instance;
    }

    public static function require(): self
    {
        if (self::$instance === null) {
            throw new \LogicException('WordPress compatibility layer not booted');
        }
        return self::$instance;
    }

    public function absPath(): string
    {
        return dirname(__DIR__, 2) . '/src/Wp/stubs/';
    }

    public function dataDir(string $slug): string
    {
        return $this->app->storageDir() . '/plugins-data/' . $slug;
    }

    /** @param list<array{slug:string, dir:string, file:string, name:string, granted?:array{permissions:list<string>, hosts:list<string>}, denied?:array{permissions:list<string>, hosts:list<string>}}> $plugins */
    public function boot(array $plugins, string $context): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;
        $this->context = $context;
        $this->plugins = array_map(fn($p) => ['slug' => $p['slug'], 'dir' => $p['dir'], 'file' => $p['file'], 'name' => $p['name']], $plugins);
        foreach ($plugins as $p) {
            $this->grants[$p['slug']] = $p['granted'] ?? ['permissions' => [], 'hosts' => []];
        }
        ini_set('zend.exception_ignore_args', '1');
        $this->hideSessionCookie();
        self::scrubGlobals();
        require_once __DIR__ . '/functions.php';
        if (!defined('ABSPATH')) {
            define('ABSPATH', $this->absPath());
            define('WPINC', 'wp-includes');
            define('WP_CONTENT_DIR', $this->app->storageDir() . '/plugins-data');
            define('WP_PLUGIN_DIR', $this->manager->pluginsDir());
            define('WP_CONTENT_URL', $this->app->url('/plugins'));
            define('WP_PLUGIN_URL', $this->app->url('/plugins'));
            define('WP_DEBUG', false);
            define('DAY_IN_SECONDS', 86400);
            define('HOUR_IN_SECONDS', 3600);
            define('MINUTE_IN_SECONDS', 60);
            define('WEEK_IN_SECONDS', 604800);
            define('MONTH_IN_SECONDS', 2592000);
            define('YEAR_IN_SECONDS', 31536000);
            define('OBJECT', 'OBJECT');
            define('ARRAY_A', 'ARRAY_A');
            define('ARRAY_N', 'ARRAY_N');
            define('COOKIEPATH', '/');
            define('COOKIE_DOMAIN', '');
        }
        $GLOBALS['wpdb'] = $this->wpdb;
        $GLOBALS['wp_version'] = '6.5.0-aktora';

        $this->hooks->add('the_content', [$this->shortcodes, 'render'], 11);

        foreach ($plugins as $plugin) {
            $this->currentPlugin = $plugin['slug'];
            try {
                $file = $this->manager->preparedFile($plugin['slug'], $plugin['file']);
                if ($file === null) {
                    $this->loadErrors[] = PanelText::t('{slug}: file principale non trovato', ['slug' => $plugin['slug']]);
                    continue;
                }
                \aktora_include_plugin($file);
            } catch (WpExit $e) {
                // plugin called exit during load: ignore
            } catch (\Throwable $e) {
                $this->loadErrors[] = $plugin['slug'] . ': ' . $e->getMessage();
                $this->app->logger()->warning('Plugin load failed', ['plugin' => $plugin['slug'], 'error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            }
        }
        $this->currentPlugin = null;
        $this->action('plugins_loaded');
        $this->action('init');
        if ($context === 'admin') {
            $this->action('admin_menu');
            $this->action('admin_init');
        }
    }

    /**
     * Plugin code runs server-side and can make outbound requests: it must never see the admin session id.
     * The session (if any) is opened first, then the cookie is removed from what plugins can read.
     */
    private function hideSessionCookie(): void
    {
        $name = $this->app->sessionCookieName();
        if (isset($_COOKIE[$name])) {
            $this->app->session();
            unset($_COOKIE[$name]);
        }
        if (isset($_SERVER['HTTP_COOKIE'])) {
            $parts = array_filter(array_map('trim', explode(';', $_SERVER['HTTP_COOKIE'])), fn($c) => !str_starts_with($c, $name . '='));
            $_SERVER['HTTP_COOKIE'] = implode('; ', $parts);
        }
    }

    /**
     * Plugin code can read every global ($GLOBALS['x'] is not a name token the scanner can vet), so no Aktora object
     * may live there while plugins run, whatever entry point booted the request.
     */
    private static function scrubGlobals(): void
    {
        foreach (array_keys($GLOBALS) as $key) {
            if ($key === 'GLOBALS' || $key === 'wpdb') {
                continue;
            }
            if (self::holdsAktoraObject($GLOBALS[$key], 0)) {
                unset($GLOBALS[$key]);
            }
        }
    }

    private static function holdsAktoraObject(mixed $value, int $depth): bool
    {
        if (is_object($value)) {
            return str_starts_with(strtolower(get_class($value)), 'aktora\\') || $value instanceof \Closure;
        }
        if (is_array($value) && $depth < 3) {
            foreach ($value as $v) {
                if (self::holdsAktoraObject($v, $depth + 1)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether the plugin whose code is running may use a permission. Code that cannot be attributed to a plugin
     * gets nothing. A refusal is logged once per request and remembered for the panel.
     */
    public function permits(string $permission, ?string $host = null): bool
    {
        $slug = $this->currentPlugin;
        $grant = $slug !== null ? ($this->grants[$slug] ?? null) : null;
        $ok = $grant !== null && in_array($permission, $grant['permissions'], true)
            && ($host === null || Permissions::hostAllowed($host, $grant['hosts']));
        if (!$ok) {
            $this->refuse($slug, $permission, $host);
        }
        return $ok;
    }

    /**
     * Wraps a plugin callback that Aktora (or PHP, like an autoloader) will call later, so it always runs as the
     * plugin that registered it, never with the permissions of whatever code happens to be running then.
     */
    public function owned(callable $cb): \Closure
    {
        $owner = $this->currentPlugin;
        return function (mixed ...$args) use ($cb, $owner): mixed {
            $previous = $this->currentPlugin;
            $this->currentPlugin = $owner;
            try {
                return $cb(...$args);
            } finally {
                $this->currentPlugin = $previous;
            }
        };
    }

    /**
     * Options belong to the plugin that created them (or, for older ones, to the first plugin that uses them):
     * another plugin's options need the "database" permission.
     */
    public function optionAllowed(string $name): bool
    {
        $slug = $this->currentPlugin;
        if ($slug === null) {
            return $this->permits(Permissions::DATABASE);
        }
        $owner = $this->options->ownerOf($name);
        if ($owner === false || $owner === $slug) {
            return true;
        }
        if ($owner === null) {
            $this->options->claim($name, $slug);
            return true;
        }
        return $this->permits(Permissions::DATABASE);
    }

    /** Whether callbacks a plugin added to this hook may run. */
    public function permitsHook(?string $plugin, string $tag): bool
    {
        $permission = Permissions::forHook($tag);
        if ($permission === null || $plugin === null) {
            return true; // hooks of Aktora itself, or hooks that need nothing
        }
        if (in_array($permission, $this->grants[$plugin]['permissions'] ?? [], true)) {
            return true;
        }
        $this->refuse($plugin, $permission, null);
        return false;
    }

    private function refuse(?string $slug, string $permission, ?string $host): void
    {
        $key = ($slug ?? '-') . '|' . $permission . '|' . ($host ?? '');
        if (isset($this->refused[$key])) {
            return;
        }
        $this->refused[$key] = true;
        $this->app->logger()->warning('Plugin permission refused', ['plugin' => $slug ?? '(sconosciuto)', 'permission' => $permission, 'host' => $host]);
        if ($slug !== null) {
            $this->manager->recordDenied($slug, $permission, $host);
        }
    }

    /** Whether at least one callback on the hook belongs to a plugin allowed to answer it. */
    private function anyPermitted(string $tag): bool
    {
        foreach ($this->hooks->owners($tag) as $plugin) {
            if ($this->permitsHook($plugin, $tag)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A plugin page on an address Aktora does not use (add_rewrite_rule + template_redirect, as in WordPress).
     * Called only where Aktora would answer "page not found". null: no rule matches, or nobody answered.
     */
    public function route(string $path): ?Response
    {
        $path = trim($path, '/');
        if ($path === '' || strlen($path) > 500) {
            return null;
        }
        // A plugin's pattern runs on every "page not found": a small backtracking budget, so a pathological
        // pattern fails fast instead of holding the request.
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '20000');
        $matched = null;
        $m = [];
        foreach ($this->rewrites as $rule) {
            if (@preg_match('#^' . $rule['regex'] . '#', $path, $m) === 1) {
                $matched = $rule;
                break;
            }
        }
        ini_set('pcre.backtrack_limit', $limit === false ? '1000000' : $limit);
        foreach ($matched === null ? [] : [$matched] as $rule) {
            $previous = $this->currentPlugin;
            $this->currentPlugin = $rule['plugin'];
            $allowed = $this->permits(Permissions::ROUTES);
            $this->currentPlugin = $previous;
            if (!$allowed) {
                continue;
            }
            $query = (string)preg_replace_callback('/\$matches\[(\d+)\]/', fn($x) => rawurlencode($m[(int)$x[1]] ?? ''), $rule['query']);
            $query = str_contains($query, '?') ? substr($query, strpos($query, '?') + 1) : $query;
            parse_str($query, $vars);
            $public = $this->hooks->apply('query_vars', []);
            $public = is_array($public) ? array_values(array_filter($public, 'is_string')) : [];
            $request = $this->app->request();
            $get = $request !== null ? $request->query : [];
            $this->queryVars = [];
            foreach ($public as $name) {
                if (array_key_exists($name, $vars)) {
                    $this->queryVars[$name] = is_scalar($vars[$name]) ? (string)$vars[$name] : '';
                } elseif (isset($get[$name]) && is_scalar($get[$name])) {
                    $this->queryVars[$name] = (string)$get[$name];
                }
            }
            $this->status = 200;
            $level = ob_get_level();
            ob_start();
            $exit = null;
            try {
                // Only the plugin that registered the address answers there (it has "routes").
                $this->hooks->doActionFor('wp', $rule['plugin']);
                $this->hooks->doActionFor('template_redirect', $rule['plugin']);
            } catch (WpExit $e) {
                $exit = $e;
            } catch (\Throwable $e) {
                $this->app->logger()->warning('Plugin route failed', ['path' => mb_substr($path, 0, 191), 'error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            }
            $out = '';
            $intact = ob_get_level() > $level;
            while (ob_get_level() > $level) {
                $out = (string)ob_get_clean() . $out;
            }
            $this->queryVars = [];
            if (!$intact) {
                $this->app->logger()->warning(('Plugin route closed ' . \Aktora\Core\Brand::NAME . ' output buffer'), ['path' => mb_substr($path, 0, 191)]);
                return null;
            }
            if ($exit?->response !== null) {
                return $exit->response;
            }
            $out = ($exit !== null ? $exit->output : '') . $out;
            if ($exit === null && $out === '') {
                return null; // the rule matched but no plugin answered: "page not found"
            }
            // status_header() accepts 200–599 only.
            return Response::html($out, $this->status)->withHeader('Content-Type', $this->headers['content-type'] ?? 'text/html; charset=utf-8');
        }
        return null;
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    /** @param list<mixed> $args */
    public function action(string $tag, array $args = []): void
    {
        try {
            $this->hooks->doAction($tag, $args);
        } catch (WpExit) {
        } catch (\Throwable $e) {
            $this->app->logger()->warning("Plugin hook '$tag' failed", ['error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
        }
    }

    /**
     * Applies plugin filters/shortcodes to a published page and collects head/footer output.
     * @param array<string,mixed> $page
     * @return array{html:string, head:string, footer:string}
     */
    public function renderPublic(string $html, array $page): array
    {
        $this->currentPage = $page;
        $this->action('wp');
        $this->action('wp_enqueue_scripts');
        try {
            $html = (string)$this->hooks->apply('the_content', $html);
        } catch (WpExit) {
        } catch (\Throwable $e) {
            $this->app->logger()->warning('the_content filter failed', ['error' => $e->getMessage()]);
        }
        $head = $this->capture(fn() => $this->action('wp_head')) . $this->assets->printStyles() . $this->assets->printScripts(false);
        $footer = $this->assets->printScripts(true) . $this->capture(fn() => $this->action('wp_footer'));
        return ['html' => $html, 'head' => $head, 'footer' => $footer];
    }

    /** Renders a plugin admin page registered through add_menu_page(). */
    public function renderAdminPage(string $slug): ?string
    {
        $page = $this->menu->page($slug);
        if ($page === null) {
            return null;
        }
        if (!current_user_can($page['capability'])) {
            return null;
        }
        $this->currentPlugin = $page['plugin'];
        // Plugins load their CSS/JS only on their own screen, recognised by the name WordPress gives it.
        $hook = $this->menu->hookName($slug);
        $GLOBALS['hook_suffix'] = $hook;
        $GLOBALS['plugin_page'] = $slug;
        $GLOBALS['pagenow'] = 'admin.php';
        $this->action('load-' . $hook);
        $this->action('admin_enqueue_scripts', [$hook]);
        $body = $this->capture(function () use ($page): void {
            if ($page['callback'] !== null) {
                ($page['callback'])();
            }
        });
        $head = $this->capture(fn() => $this->action('admin_head')) . $this->assets->printStyles() . $this->assets->printScripts(false);
        $footer = $this->assets->printScripts(true) . $this->capture(fn() => $this->action('admin_footer'));
        return $head . $body . $footer;
    }

    /**
     * Settings API: saves options posted to options.php for the given option group.
     * @param array<array-key,mixed> $post
     * @return list<string> error messages
     */
    public function saveSettings(string $group, array $post): array
    {
        $settings = $this->menu->settingsInGroup($group);
        if ($settings === []) {
            return [PanelText::t('Gruppo di impostazioni sconosciuto.')];
        }
        foreach ($settings as $name => $def) {
            $value = $post[$name] ?? null;
            if ($value === null) {
                $value = $def['default'] ?? '';
            }
            if ($def['sanitize'] !== null) {
                $previous = $this->currentPlugin;
                $this->currentPlugin = $def['plugin'];
                try {
                    $value = ($def['sanitize'])($value);
                } catch (\Throwable $e) {
                    $this->menu->addError($name, 'sanitize', $e->getMessage());
                    continue;
                } finally {
                    $this->currentPlugin = $previous;
                }
            }
            $value = $this->hooks->apply('sanitize_option_' . $name, $value, [$name]);
            $previous = $this->currentPlugin;
            $this->currentPlugin = $def['plugin'];
            try {
                if (!$this->optionAllowed($name)) {
                    $this->menu->addError($name, 'permission', 'Il plugin non ha il permesso di cambiare questa impostazione.');
                    continue;
                }
                $this->options->set($name, $value, true, $def['plugin']);
            } finally {
                $this->currentPlugin = $previous;
            }
        }
        return array_map(fn($e) => $e['message'], array_filter($this->menu->errors(), fn($e) => $e['type'] === 'error'));
    }

    /** Runs a wp_ajax_{action} / wp_ajax_nopriv_{action} handler and returns its response. */
    public function ajax(string $action, bool $loggedIn): ?Response
    {
        $tag = ($loggedIn ? 'wp_ajax_' : 'wp_ajax_nopriv_') . $action;
        if (!$this->hooks->has($tag) || !$this->anyPermitted($tag)) {
            return null;
        }
        try {
            $out = $this->capture(fn() => $this->hooks->doAction($tag, []));
            return Response::text($out)->withHeader('Content-Type', $this->headers['content-type'] ?? 'text/html; charset=utf-8');
        } catch (WpExit $e) {
            return $e->response ?? Response::text($e->output)->withHeader('Content-Type', $this->headers['content-type'] ?? 'text/html; charset=utf-8');
        }
    }

    /** Runs admin_post_{action} handlers. */
    public function adminPost(string $action, bool $loggedIn): ?Response
    {
        $tag = ($loggedIn ? 'admin_post_' : 'admin_post_nopriv_') . $action;
        if (!$this->hooks->has($tag) || !$this->anyPermitted($tag)) {
            return null;
        }
        try {
            $out = $this->capture(fn() => $this->hooks->doAction($tag, []));
            return Response::html($out);
        } catch (WpExit $e) {
            return $e->response ?? Response::html($e->output);
        }
    }

    public function capture(callable $fn): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            $fn();
        } catch (WpExit $e) {
            $out = '';
            while (ob_get_level() > $level) {
                $out = (string)ob_get_clean() . $out;
            }
            throw $e->response === null && $out !== '' ? new WpExit(null, 'exit', $e->output . $out) : $e;
        } catch (\Throwable $e) {
            $this->app->logger()->warning('Plugin output failed', ['error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
        }
        $out = '';
        while (ob_get_level() > $level) {
            $out = (string)ob_get_clean() . $out;
        }
        return $out;
    }

}
