<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
/**
 * WordPress-compatible global functions for the Aktora plugin shim, plus the aktora_* sandbox replacements
 * that the transformer substitutes for dangerous calls. Loaded only when at least one plugin is enabled.
 */
declare(strict_types=1);

use Aktora\Core\Response;
use Aktora\Wp\BlockedCall;
use Aktora\Wp\Permissions;
use Aktora\Wp\Policy;
use Aktora\Wp\Runtime;
use Aktora\Wp\WpExit;

if (!function_exists('aktora_wp')) {
    function aktora_wp(): Runtime
    {
        return Runtime::require();
    }
}

// ---------------------------------------------------------------- sandbox replacements

/**
 * Includes a plugin main file outside of any class scope (an include inherits the scope of the calling method,
 * which would expose that class' private members) while emulating WordPress' global-scope include: existing
 * globals are visible by reference and new top-level variables become globals.
 */
function aktora_include_plugin(string $__aktora_file): void
{
    $__aktora_skip = ['GLOBALS', '_GET', '_POST', '_COOKIE', '_FILES', '_SERVER', '_ENV', '_REQUEST', '_SESSION', '__aktora_file', '__aktora_skip', '__aktora_k', '__aktora_v'];
    foreach (array_keys($GLOBALS) as $__aktora_k) {
        if (is_string($__aktora_k) && !in_array($__aktora_k, $__aktora_skip, true) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $__aktora_k) === 1) {
            $$__aktora_k = &$GLOBALS[$__aktora_k];
        }
    }
    unset($__aktora_k);
    require_once $__aktora_file;
    foreach (get_defined_vars() as $__aktora_k => $__aktora_v) {
        if (!in_array($__aktora_k, $__aktora_skip, true) && !array_key_exists($__aktora_k, $GLOBALS)) {
            $GLOBALS[$__aktora_k] = $__aktora_v;
        }
    }
}

function aktora_blocked(string $name): never
{
    throw new BlockedCall("$name() non è disponibile ai plugin in " . \Aktora\Core\Brand::NAME);
}

function aktora_noop(mixed ...$args): bool
{
    return true;
}

function aktora_false(mixed ...$args): bool
{
    return false;
}

/**
 * Resolves and vets a callable whose target is only known at runtime (dynamic calls, callbacks).
 * Returns the callable to invoke (internal functions with a sandboxed equivalent are swapped) or throws.
 * @psalm-suppress InvalidReturnType, InvalidReturnStatement function names are callables once vetted
 */
function aktora_callable(mixed $cb): callable
{
    $deny = static function (string $what): never {
        throw new BlockedCall("callback non consentito: $what");
    };
    if ($cb instanceof Closure) {
        $rf = new ReflectionFunction($cb);
        $name = strtolower($rf->getName());
        if ($rf->isInternal() && !Policy::functionAllowed($name)) {
            $deny($name);
        }
        if (!$rf->isInternal() && str_starts_with($name, 'aktora_') && !Policy::isSandboxWrapper($name)) {
            $deny($name);
        }
        $scope = $rf->getClosureScopeClass();
        if ($scope !== null && Policy::classForbidden($scope->getName())) {
            $deny('closure');
        }
        return $cb;
    }
    if (is_string($cb)) {
        $name = strtolower(ltrim(trim($cb), '\\'));
        if (str_contains($name, '::')) {
            [$cls, $method] = explode('::', $name, 2);
            aktora_class($cls);
            if (in_array($method, Policy::FORBIDDEN_METHODS, true) || str_contains($method, '::')) {
                $deny($name);
            }
            return $cb;
        }
        if (str_starts_with($name, 'aktora_')) {
            if (Policy::isSandboxWrapper($name) && function_exists($name)) {
                return $name;
            }
            $deny($name);
        }
        if (isset(Policy::REPLACED[$name])) {
            return Policy::REPLACED[$name];
        }
        if (!function_exists($name)) {
            $deny($name);
        }
        if (Policy::isInternalFunction($name) && !Policy::functionAllowed($name)) {
            $deny($name);
        }
        return $name;
    }
    if (is_array($cb) && count($cb) === 2 && isset($cb[0], $cb[1]) && is_string($cb[1])) {
        $method = strtolower($cb[1]);
        if (in_array($method, Policy::FORBIDDEN_METHODS, true) || str_contains($method, '::')) {
            $deny($method);
        }
        if (is_object($cb[0])) {
            $cls = get_class($cb[0]);
            if (Policy::classForbidden($cls) && !($cb[0] instanceof Aktora\Wp\Wpdb)) {
                $deny($cls);
            }
        } else {
            aktora_class((string)$cb[0]);
        }
        if (!is_callable($cb)) {
            $deny($method);
        }
        return $cb;
    }
    if (is_object($cb) && method_exists($cb, '__invoke')) {
        if (Policy::classForbidden(get_class($cb))) {
            $deny(get_class($cb));
        }
        return $cb;
    }
    $deny(get_debug_type($cb));
}

/** Vets a class name (or object) used in `new $c`, `$c::x` or a callable. */
function aktora_class(mixed $c): object|string
{
    if (is_object($c)) {
        if (Policy::classForbidden(get_class($c))) {
            throw new BlockedCall('classe non consentita: ' . get_class($c));
        }
        return $c;
    }
    if (!is_string($c) || $c === '' || preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*$/', $c) !== 1) {
        throw new BlockedCall('nome di classe non valido');
    }
    if (Policy::classForbidden($c)) {
        throw new BlockedCall("classe non consentita: $c");
    }
    return $c;
}

/** Vets a computed method name in `$obj->$name(...)`. */
function aktora_method_name(mixed $name): string
{
    if (!is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1 || in_array(strtolower($name), Policy::FORBIDDEN_METHODS, true)) {
        throw new BlockedCall('metodo non consentito: ' . (is_string($name) ? $name : get_debug_type($name)));
    }
    return $name;
}

/**
 * @param array<string,mixed> $map
 * @param string|array<array-key,string> $subject
 * @param int|null $count
 * @return string|array<array-key,string>|null
 */
function aktora_preg_replace_callback_array(array $map, string|array $subject, int $limit = -1, &$count = null, int $flags = 0): string|array|null
{
    $vetted = [];
    foreach ($map as $pattern => $cb) {
        $vetted[(string)$pattern] = aktora_callable($cb);
    }
    return preg_replace_callback_array($vetted, $subject, $limit, $count, $flags);
}

function aktora_safe_callable(mixed $cb): bool
{
    try {
        aktora_callable($cb);
        return true;
    } catch (BlockedCall) {
        return false;
    }
}

function aktora_check_callable(mixed $cb): callable
{
    return aktora_callable($cb);
}

function aktora_call_user_func(mixed $cb, mixed ...$args): mixed
{
    return aktora_callable($cb)(...$args);
}

/** @param array<array-key,mixed> $args */
function aktora_call_user_func_array(mixed $cb, array $args): mixed
{
    return aktora_callable($cb)(...array_values($args));
}

/**
 * @param array<array-key,mixed> $array
 * @param array<array-key,mixed> ...$arrays
 * @return array<array-key,mixed>
 */
function aktora_array_map(mixed $cb, array $array, array ...$arrays): array
{
    return array_map($cb === null ? null : aktora_callable($cb), $array, ...$arrays);
}

/**
 * @param array<array-key,mixed> $array
 * @return array<array-key,mixed>
 */
function aktora_array_filter(array $array, mixed $cb = null, int $mode = 0): array
{
    return $cb === null ? array_filter($array) : array_filter($array, aktora_callable($cb), $mode);
}

/** @param array<array-key,mixed> $array */
function aktora_array_reduce(array $array, mixed $cb, mixed $initial = null): mixed
{
    return array_reduce($array, aktora_callable($cb), $initial);
}

/** @param array<array-key,mixed>|object $array */
function aktora_array_walk(array|object &$array, mixed $cb, mixed $arg = null): bool
{
    $fn = aktora_callable($cb);
    return func_num_args() > 2 ? array_walk($array, $fn, $arg) : array_walk($array, $fn);
}

/** @param array<array-key,mixed> $array */
function aktora_usort(array &$array, mixed $cb): bool
{
    return usort($array, aktora_callable($cb));
}

/** @param array<array-key,mixed> $array */
function aktora_uasort(array &$array, mixed $cb): bool
{
    return uasort($array, aktora_callable($cb));
}

/** @param array<array-key,mixed> $array */
function aktora_uksort(array &$array, mixed $cb): bool
{
    return uksort($array, aktora_callable($cb));
}

/**
 * @param string|list<string> $pattern
 * @param string|array<array-key,string> $subject
 * @param int|null $count
 * @return string|array<array-key,string>|null
 */
function aktora_preg_replace_callback(string|array $pattern, mixed $cb, string|array $subject, int $limit = -1, &$count = null, int $flags = 0): string|array|null
{
    return preg_replace_callback($pattern, aktora_callable($cb), $subject, $limit, $count, $flags);
}

/** @param string|null $name */
function aktora_is_callable(mixed $cb, bool $syntaxOnly = false, &$name = null): bool
{
    return is_callable($cb, $syntaxOnly, $name) && aktora_safe_callable($cb);
}

function aktora_function_exists(string $fn): bool
{
    $name = strtolower(ltrim($fn, '\\'));
    if (str_starts_with($name, 'aktora_') || !function_exists($name)) {
        return false;
    }
    return isset(Policy::REPLACED[$name]) || !Policy::isInternalFunction($name) || Policy::functionAllowed($name);
}

function aktora_class_exists(string $cls, bool $autoload = true): bool
{
    return !Policy::classForbidden($cls) && class_exists($cls, $autoload);
}

function aktora_filter_var(mixed $value, int $filter = FILTER_DEFAULT, array|int $options = 0): mixed
{
    if ($filter === FILTER_CALLBACK) {
        throw new BlockedCall('FILTER_CALLBACK non è disponibile ai plugin');
    }
    return filter_var($value, $filter, $options);
}

function aktora_filemtime(string $path): int|false
{
    try {
        return @filemtime(aktora_path_allowed($path, false));
    } catch (BlockedCall) {
        return false;
    }
}

function aktora_filesize(string $path): int|false
{
    try {
        return @filesize(aktora_path_allowed($path, false));
    } catch (BlockedCall) {
        return false;
    }
}

function aktora_define(string $name, mixed $value): bool
{
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $name) !== 1 || defined($name)) {
        return false;
    }
    $upper = strtoupper($name);
    foreach (['ABSPATH', 'AKTORA', 'WP_PLUGIN_DIR', 'WP_CONTENT_DIR', 'WPINC', 'DB_', 'AUTH_', 'SECURE_AUTH', 'NONCE_'] as $reserved) {
        if (str_starts_with($upper, $reserved)) {
            return false;
        }
    }
    return define($name, $value);
}

function aktora_constant(string $name): mixed
{
    return defined($name) ? constant($name) : null;
}

/** @param array<string,mixed> $options */
function aktora_unserialize(string $data, array $options = []): mixed
{
    return unserialize($data, ['allowed_classes' => false]);
}

function aktora_ob_start(mixed $cb = null, int $chunk = 0, int $flags = PHP_OUTPUT_HANDLER_STDFLAGS): bool
{
    $ok = ob_start();
    if ($ok) {
        aktora_wp()->pluginBuffers[] = ob_get_level();
    }
    return $ok;
}

/** Whether the innermost buffer is one the plugin opened: plugins never close or read Aktora' buffers. */
function aktora_own_buffer(): bool
{
    $rt = aktora_wp();
    while ($rt->pluginBuffers !== [] && end($rt->pluginBuffers) > ob_get_level()) {
        array_pop($rt->pluginBuffers); // closed by Aktora meanwhile
    }
    return $rt->pluginBuffers !== [] && end($rt->pluginBuffers) === ob_get_level();
}

function aktora_ob_end_clean(): bool
{
    if (!aktora_own_buffer()) {
        return false;
    }
    array_pop(aktora_wp()->pluginBuffers);
    return ob_end_clean();
}

/** "Flushing" a plugin buffer hands its text to the buffer below, which Aktora still holds. */
function aktora_ob_end_flush(): bool
{
    if (!aktora_own_buffer()) {
        return false;
    }
    array_pop(aktora_wp()->pluginBuffers);
    return ob_end_flush();
}

function aktora_ob_get_clean(): string|false
{
    if (!aktora_own_buffer()) {
        return false;
    }
    array_pop(aktora_wp()->pluginBuffers);
    return ob_get_clean();
}

function aktora_ob_get_flush(): string|false
{
    if (!aktora_own_buffer()) {
        return false;
    }
    array_pop(aktora_wp()->pluginBuffers);
    return ob_get_flush();
}

function aktora_ob_clean(): bool
{
    return aktora_own_buffer() && ob_clean();
}

function aktora_header(string $header, bool $replace = true, int $code = 0): void
{
    $rt = aktora_wp();
    [$name, $value] = array_map('trim', explode(':', $header, 2) + [1 => '']);
    $lc = strtolower($name);
    if ($lc === 'location') {
        wp_redirect($value, $code ?: 302);
    }
    if (!$rt->permits(Permissions::HEADERS)) {
        return;
    }
    if (in_array($lc, ['content-type', 'cache-control', 'content-disposition', 'x-robots-tag', 'expires', 'pragma'], true)) {
        $rt->headers[$lc] = str_replace(["\r", "\n"], '', $value);
    }
}

function aktora_path_allowed(string $path, bool $write): string
{
    $rt = aktora_wp();
    $slug = $rt->currentPlugin ?? '';
    $roots = [];
    if ($slug !== '') {
        $roots[] = $rt->manager->pluginsDir() . '/' . $slug;
        $roots[] = $rt->dataDir($slug);
    }
    if (!$write) {
        $roots[] = $rt->absPath();
        $roots[] = $rt->manager->pluginsDir();
    }
    $real = realpath($path);
    $probe = $real !== false ? $real : realpath(dirname($path));
    if ($probe === false) {
        throw new BlockedCall("percorso non consentito: $path");
    }
    foreach ($roots as $root) {
        $r = realpath($root);
        if ($r !== false && ($probe === $r || str_starts_with($probe, $r . DIRECTORY_SEPARATOR))) {
            if ($write && $r !== realpath($rt->dataDir($slug))) {
                continue; // writes only inside the data dir
            }
            return $real !== false ? $real : $path;
        }
    }
    throw new BlockedCall("percorso non consentito: $path");
}

/** Used by the transformer around include/require expressions. */
function aktora_path(mixed $path): string
{
    $rt = aktora_wp();
    return $rt->manager->resolveInclude((string)$path, $rt->currentPlugin ?? '', $rt->absPath(), $rt->dataDir($rt->currentPlugin ?? '_'));
}

function aktora_file_get_contents(string $path, bool $useInclude = false, mixed $ctx = null, int $offset = 0, ?int $length = null): string|false
{
    if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $path) === 1) {
        $r = wp_remote_get($path);
        return $r instanceof WP_Error ? false : (string)$r['body'];
    }
    try {
        $real = aktora_path_allowed($path, false);
    } catch (BlockedCall) {
        return false;
    }
    return $length === null ? file_get_contents($real, false, null, $offset) : file_get_contents($real, false, null, $offset, $length);
}

function aktora_file_exists(string $path): bool
{
    try {
        return is_file(aktora_path_allowed($path, false));
    } catch (BlockedCall) {
        return false;
    }
}

function aktora_is_dir(string $path): bool
{
    try {
        return is_dir(aktora_path_allowed($path, false));
    } catch (BlockedCall) {
        return false;
    }
}

function aktora_file_put_contents(string $path, mixed $data, int $flags = 0): int|false
{
    $rt = aktora_wp();
    if (!$rt->permits(Permissions::FILES)) {
        return false;
    }
    $dir = $rt->dataDir($rt->currentPlugin ?? '_');
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    if (preg_match('/\.(php|phtml|inc|htaccess)$/i', $path) === 1) {
        return false;
    }
    try {
        $real = aktora_path_allowed($path, true);
    } catch (BlockedCall) {
        return false;
    }
    return file_put_contents($real, is_scalar($data) ? (string)$data : '', $flags & (FILE_APPEND | LOCK_EX));
}

function aktora_mkdir(string $path, int $mode = 0750, bool $recursive = false): bool
{
    $rt = aktora_wp();
    if (!$rt->permits(Permissions::FILES)) {
        return false;
    }
    $dir = $rt->dataDir($rt->currentPlugin ?? '_');
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $parent = realpath(dirname($path));
    $data = realpath($dir);
    if ($parent === false || $data === false || !($parent === $data || str_starts_with($parent, $data . DIRECTORY_SEPARATOR))) {
        return false;
    }
    return @mkdir($path, 0750, $recursive);
}

function aktora_unlink(string $path): bool
{
    if (!aktora_wp()->permits(Permissions::FILES)) {
        return false;
    }
    try {
        return @unlink(aktora_path_allowed($path, true));
    } catch (BlockedCall) {
        return false;
    }
}

/** @return list<string>|false */
function aktora_file(string $path, int $flags = 0): array|false
{
    try {
        return file(aktora_path_allowed($path, false), $flags & (FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    } catch (BlockedCall) {
        return false;
    }
}

/** @return list<string>|false */
function aktora_glob(string $pattern, int $flags = 0): array|false
{
    try {
        aktora_path_allowed(dirname($pattern), false);
    } catch (BlockedCall) {
        return [];
    }
    return glob($pattern, $flags);
}

/** @return list<string>|false */
function aktora_scandir(string $dir, int $order = 0): array|false
{
    try {
        return scandir(aktora_path_allowed($dir, false), $order === 1 ? SCANDIR_SORT_DESCENDING : SCANDIR_SORT_ASCENDING);
    } catch (BlockedCall) {
        return false;
    }
}

function aktora_spl_autoload_register(mixed $cb = null, bool $throw = true, bool $prepend = false): bool
{
    if ($cb === null) {
        return true;
    }
    $cb = aktora_wp()->owned(aktora_check_callable($cb)); // runs as its plugin, whoever names the class
    return spl_autoload_register(static function (string $class) use ($cb): void {
        if (str_starts_with(strtolower($class), 'aktora\\')) {
            return;
        }
        $cb($class);
    }, $throw, $prepend);
}

// ---------------------------------------------------------------- hooks

function add_filter(string $tag, callable $cb, int $priority = 10, int $accepted_args = 1): bool
{
    $cb = aktora_check_callable($cb);
    return aktora_wp()->hooks->add($tag, $cb, $priority, $accepted_args);
}

function add_action(string $tag, callable $cb, int $priority = 10, int $accepted_args = 1): bool
{
    return add_filter($tag, $cb, $priority, $accepted_args);
}

function remove_filter(string $tag, callable $cb, int $priority = 10): bool
{
    return aktora_wp()->hooks->remove($tag, $cb, $priority);
}

function remove_action(string $tag, callable $cb, int $priority = 10): bool
{
    return remove_filter($tag, $cb, $priority);
}

function remove_all_filters(string $tag, int|false $priority = false): bool
{
    aktora_wp()->hooks->removeAll($tag, $priority);
    return true;
}

function remove_all_actions(string $tag, int|false $priority = false): bool
{
    return remove_all_filters($tag, $priority);
}

function has_filter(string $tag, ?callable $cb = null): bool|int
{
    return aktora_wp()->hooks->has($tag, $cb);
}

function has_action(string $tag, ?callable $cb = null): bool|int
{
    return has_filter($tag, $cb);
}

function apply_filters(string $tag, mixed $value, mixed ...$args): mixed
{
    return aktora_wp()->hooks->apply($tag, $value, $args);
}

function apply_filters_ref_array(string $tag, array $args): mixed
{
    return aktora_wp()->hooks->apply($tag, $args[0] ?? null, array_slice($args, 1));
}

function do_action(string $tag, mixed ...$args): void
{
    aktora_wp()->hooks->doAction($tag, $args);
}

function do_action_ref_array(string $tag, array $args): void
{
    aktora_wp()->hooks->doAction($tag, $args);
}

function did_action(string $tag): int
{
    return aktora_wp()->hooks->did($tag);
}

function doing_action(?string $tag = null): bool
{
    return aktora_wp()->hooks->doing($tag);
}

function doing_filter(?string $tag = null): bool
{
    return doing_action($tag);
}

function current_filter(): string
{
    return aktora_wp()->hooks->current() ?? '';
}

function current_action(): string
{
    return current_filter();
}

function register_activation_hook(string $file, callable $cb): void
{
    add_action('aktora_activate_' . plugin_basename($file), $cb);
}

function register_deactivation_hook(string $file, callable $cb): void
{
    add_action('aktora_deactivate_' . plugin_basename($file), $cb);
}

function register_uninstall_hook(string $file, callable $cb): void
{
}

// ---------------------------------------------------------------- shortcodes

function add_shortcode(string $tag, callable $cb): void
{
    $cb = aktora_check_callable($cb);
    aktora_wp()->shortcodes->add($tag, $cb);
}

function remove_shortcode(string $tag): void
{
    aktora_wp()->shortcodes->remove($tag);
}

function shortcode_exists(string $tag): bool
{
    return aktora_wp()->shortcodes->exists($tag);
}

function has_shortcode(string $content, string $tag): bool
{
    return aktora_wp()->shortcodes->has($content, $tag);
}

function do_shortcode(string $content, bool $ignore_html = false): string
{
    return aktora_wp()->shortcodes->render($content);
}

function shortcode_atts(array $pairs, mixed $atts, string $shortcode = ''): array
{
    $atts = is_array($atts) ? $atts : [];
    $out = [];
    foreach ($pairs as $name => $default) {
        $out[$name] = array_key_exists($name, $atts) ? $atts[$name] : $default;
    }
    if ($shortcode !== '') {
        $out = apply_filters("shortcode_atts_$shortcode", $out, $pairs, $atts, $shortcode);
    }
    return $out;
}

function shortcode_parse_atts(string $text): array
{
    return \Aktora\Wp\Shortcodes::parseAtts($text);
}

function strip_shortcodes(string $content): string
{
    return preg_replace('/\[\/?[a-zA-Z0-9_\-]+[^\]]*\]/', '', $content) ?? $content;
}

// ---------------------------------------------------------------- assets

/** Scripts and styles end up on public pages only with the "public" permission (admin pages need none). */
function aktora_public_output_allowed(): bool
{
    $rt = aktora_wp();
    return $rt->context !== 'public' || $rt->permits(Permissions::PUBLIC);
}

function wp_register_script(string $handle, string|false $src, array $deps = [], mixed $ver = false, mixed $args = false): bool
{
    aktora_wp()->assets->register('script', $handle, (string)$src, $deps, is_string($ver) ? $ver : '', is_array($args) ? !empty($args['in_footer']) : (bool)$args);
    return true;
}

function wp_enqueue_script(string $handle, string $src = '', array $deps = [], mixed $ver = false, mixed $args = false): void
{
    if (!aktora_public_output_allowed()) {
        return;
    }
    aktora_wp()->assets->enqueue('script', $handle, $src, $deps, is_string($ver) ? $ver : '', is_array($args) ? !empty($args['in_footer']) : (bool)$args);
}

function wp_register_style(string $handle, string|false $src, array $deps = [], mixed $ver = false, string $media = 'all'): bool
{
    aktora_wp()->assets->register('style', $handle, (string)$src, $deps, is_string($ver) ? $ver : '');
    return true;
}

function wp_enqueue_style(string $handle, string $src = '', array $deps = [], mixed $ver = false, string $media = 'all'): void
{
    if (!aktora_public_output_allowed()) {
        return;
    }
    aktora_wp()->assets->enqueue('style', $handle, $src, $deps, is_string($ver) ? $ver : '');
}

function wp_dequeue_script(string $handle): void
{
    aktora_wp()->assets->dequeue('script', $handle);
}

function wp_dequeue_style(string $handle): void
{
    aktora_wp()->assets->dequeue('style', $handle);
}

function wp_script_is(string $handle, string $status = 'enqueued'): bool
{
    return aktora_wp()->assets->isEnqueued('script', $handle);
}

function wp_style_is(string $handle, string $status = 'enqueued'): bool
{
    return aktora_wp()->assets->isEnqueued('style', $handle);
}

function wp_add_inline_script(string $handle, string $data, string $position = 'after'): bool
{
    if (!aktora_public_output_allowed()) {
        return false;
    }
    aktora_wp()->assets->addInline('script', $handle, $data, $position === 'before');
    return true;
}

function wp_add_inline_style(string $handle, string $data): bool
{
    if (!aktora_public_output_allowed()) {
        return false;
    }
    aktora_wp()->assets->addInline('style', $handle, $data);
    return true;
}

function wp_localize_script(string $handle, string $object_name, array $l10n): bool
{
    if (!aktora_public_output_allowed()) {
        return false;
    }
    aktora_wp()->assets->localize($handle, $object_name, $l10n);
    return true;
}

/** Called by a plugin's own full page (template): also prints what was enqueued, as in WordPress. */
function wp_head(): void
{
    $rt = aktora_wp();
    do_action('wp_head');
    echo $rt->assets->printStyles() . $rt->assets->printScripts(false);
}

function wp_footer(): void
{
    $rt = aktora_wp();
    echo $rt->assets->printScripts(true);
    do_action('wp_footer');
}

// ---------------------------------------------------------------- options & transients

function get_option(string $option, mixed $default = false): mixed
{
    $pre = apply_filters("pre_option_$option", false, $option, $default);
    if ($pre !== false) {
        return $pre;
    }
    $rt = aktora_wp();
    if (!$rt->optionAllowed($option)) {
        return $default;
    }
    $value = $rt->options->get($option, $default);
    return apply_filters("option_$option", $value, $option);
}

/**
 * wp-admin/includes/upgrade.php: creates the plugin's tables ($wpdb->prefix*) that do not exist yet. Existing tables are not
 * altered.
 * @param string|list<string> $queries
 * @return array<string,string>
 */
function dbDelta(string|array $queries = '', bool $execute = true): array
{
    if ($execute) {
        aktora_wp()->wpdb->dbDelta(is_array($queries) ? implode(';', array_filter($queries, 'is_string')) : $queries);
    }
    return [];
}

function update_option(string $option, mixed $value, mixed $autoload = null): bool
{
    $rt = aktora_wp();
    if (!$rt->optionAllowed($option)) {
        return false;
    }
    $old = $rt->options->get($option, null);
    $value = apply_filters("pre_update_option_$option", $value, $old, $option);
    $ok = $rt->options->set($option, $value, $autoload !== false && $autoload !== 'no', $rt->currentPlugin);
    if ($ok) {
        do_action("update_option_$option", $old, $value, $option);
        do_action('updated_option', $option, $old, $value);
    }
    return $ok;
}

function add_option(string $option, mixed $value = '', string $deprecated = '', mixed $autoload = 'yes'): bool
{
    $rt = aktora_wp();
    return $rt->optionAllowed($option) && $rt->options->add($option, $value, $autoload !== false && $autoload !== 'no', $rt->currentPlugin);
}

function delete_option(string $option): bool
{
    $rt = aktora_wp();
    return $rt->optionAllowed($option) && $rt->options->delete($option);
}

function get_site_option(string $option, mixed $default = false): mixed
{
    return get_option($option, $default);
}

function update_site_option(string $option, mixed $value): bool
{
    return update_option($option, $value);
}

function get_transient(string $key): mixed
{
    $rt = aktora_wp();
    if (!$rt->optionAllowed('_transient_' . $key)) {
        return false;
    }
    $row = $rt->options->get('_transient_' . $key, null);
    if (!is_array($row) || !array_key_exists('v', $row)) {
        return false;
    }
    if (($row['e'] ?? 0) > 0 && $row['e'] < time()) {
        $rt->options->delete('_transient_' . $key);
        return false;
    }
    return $row['v'];
}

function set_transient(string $key, mixed $value, int $expiration = 0): bool
{
    $rt = aktora_wp();
    return $rt->optionAllowed('_transient_' . $key)
        && $rt->options->set('_transient_' . $key, ['v' => $value, 'e' => $expiration > 0 ? time() + $expiration : 0], false, $rt->currentPlugin);
}

function delete_transient(string $key): bool
{
    $rt = aktora_wp();
    return $rt->optionAllowed('_transient_' . $key) && $rt->options->delete('_transient_' . $key);
}

function wp_cache_get(string|int $key, string $group = '', bool $force = false, &$found = null): mixed
{
    $k = $group . ':' . $key;
    $found = array_key_exists($k, aktora_wp()->cache);
    return $found ? unserialize(aktora_wp()->cache[$k], ['allowed_classes' => false]) : false;
}

function wp_cache_set(string|int $key, mixed $data, string $group = '', int $expire = 0): bool
{
    aktora_wp()->cache[$group . ':' . $key] = serialize($data);
    return true;
}

function wp_cache_add(string|int $key, mixed $data, string $group = '', int $expire = 0): bool
{
    if (array_key_exists($group . ':' . $key, aktora_wp()->cache)) {
        return false;
    }
    return wp_cache_set($key, $data, $group, $expire);
}

function wp_cache_delete(string|int $key, string $group = ''): bool
{
    unset(aktora_wp()->cache[$group . ':' . $key]);
    return true;
}

function wp_cache_flush(): bool
{
    aktora_wp()->cache = [];
    return true;
}

// ---------------------------------------------------------------- escaping & sanitising

function esc_html(mixed $text): string
{
    return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
}

function esc_attr(mixed $text): string
{
    return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
}

function esc_textarea(mixed $text): string
{
    return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function esc_js(mixed $text): string
{
    $s = (string)$text;
    $s = htmlspecialchars($s, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8', false);
    $s = preg_replace('/&#(x)?0*(?(1)27|39);?/i', "'", $s) ?? $s;
    $s = str_replace(["\r", "\n", '"', "'", '\\', '</'], ['', '\\n', '\\"', "\\'", '\\\\', '<\\/'], $s);
    return $s;
}

function esc_url(mixed $url, ?array $protocols = null, string $context = 'display'): string
{
    $url = trim((string)$url);
    if ($url === '') {
        return '';
    }
    $url = str_replace(["\n", "\r", "\t", "\0"], '', $url);
    if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url) === 1) {
        $scheme = strtolower(explode(':', $url, 2)[0]);
        $allowed = $protocols ?? ['http', 'https', 'mailto', 'tel', 'ftp', 'ftps', 'sms'];
        if (!in_array($scheme, $allowed, true)) {
            return '';
        }
    }
    return htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
}

function esc_url_raw(mixed $url, ?array $protocols = null): string
{
    $out = esc_url($url, $protocols, 'db');
    return html_entity_decode($out, ENT_QUOTES, 'UTF-8');
}

function sanitize_url(mixed $url, ?array $protocols = null): string
{
    return esc_url_raw($url, $protocols);
}

function wp_strip_all_tags(mixed $text, bool $remove_breaks = false): string
{
    $s = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string)$text) ?? '';
    $s = strip_tags($s);
    return trim($remove_breaks ? (preg_replace('/[\r\n\t ]+/', ' ', $s) ?? $s) : $s);
}

function sanitize_text_field(mixed $str): string
{
    $s = (string)$str;
    $s = wp_strip_all_tags($s, true);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s) ?? $s;
    return trim($s);
}

function sanitize_textarea_field(mixed $str): string
{
    $s = wp_strip_all_tags((string)$str, false);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s) ?? $s;
    return trim($s);
}

function sanitize_key(mixed $key): string
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$key)) ?? '';
}

function sanitize_title(mixed $title, string $fallback = ''): string
{
    $s = strtolower(wp_strip_all_tags((string)$title));
    $s = preg_replace('/[^a-z0-9\s\-_]/', '', $s) ?? $s;
    $s = preg_replace('/[\s_]+/', '-', trim($s)) ?? $s;
    $s = trim(preg_replace('/-+/', '-', $s) ?? $s, '-');
    return $s !== '' ? $s : $fallback;
}

function sanitize_title_with_dashes(mixed $title): string
{
    return sanitize_title($title);
}

function sanitize_file_name(mixed $name): string
{
    return preg_replace('/[^A-Za-z0-9._\-]/', '-', (string)$name) ?? '';
}

function sanitize_email(mixed $email): string
{
    $e = trim((string)$email);
    return filter_var($e, FILTER_VALIDATE_EMAIL) !== false ? $e : '';
}

function is_email(mixed $email): string|false
{
    $e = (string)$email;
    return filter_var($e, FILTER_VALIDATE_EMAIL) !== false ? $e : false;
}

function sanitize_html_class(mixed $class, string $fallback = ''): string
{
    $s = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$class) ?? '';
    return $s !== '' ? $s : $fallback;
}

function sanitize_hex_color(mixed $color): ?string
{
    $c = (string)$color;
    return $c === '' ? '' : (preg_match('/^#([A-Fa-f0-9]{3}){1,2}$/', $c) === 1 ? $c : null);
}

function absint(mixed $n): int
{
    return abs((int)$n);
}

function wp_kses_post(mixed $content): string
{
    return wp_kses((string)$content, 'post');
}

function wp_kses(mixed $content, mixed $allowed_html = [], array $allowed_protocols = []): string
{
    $html = (string)$content;
    $html = preg_replace('@<(script|style|iframe|object|embed|form|meta|link|base|applet)[^>]*?>.*?</\\1>@si', '', $html) ?? $html;
    $html = preg_replace('@<(script|style|iframe|object|embed|form|meta|link|base|applet)[^>]*?/?>@si', '', $html) ?? $html;
    $html = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;
    $html = preg_replace('/(href|src|action|formaction|xlink:href)\s*=\s*(["\']?)\s*(javascript|vbscript|data):/i', '$1=$2about:blank#', $html) ?? $html;
    if (is_array($allowed_html) && $allowed_html !== []) {
        $tags = '<' . implode('><', array_keys($allowed_html)) . '>';
        $html = strip_tags($html, $tags);
    }
    return $html;
}

function wp_kses_data(mixed $content): string
{
    return wp_kses((string)$content, ['a' => [], 'b' => [], 'strong' => [], 'em' => [], 'i' => [], 'code' => [], 'br' => [], 'span' => []]);
}

function wp_kses_allowed_html(string $context = ''): array
{
    return ['a' => ['href' => true, 'title' => true], 'b' => [], 'strong' => [], 'em' => [], 'i' => [], 'p' => [], 'br' => [], 'ul' => [], 'ol' => [], 'li' => [], 'span' => ['class' => true], 'div' => ['class' => true], 'img' => ['src' => true, 'alt' => true]];
}

function wp_slash(mixed $value): mixed
{
    return $value;
}

function wp_unslash(mixed $value): mixed
{
    return $value;
}

function stripslashes_deep(mixed $value): mixed
{
    return $value;
}

function wp_json_encode(mixed $data, int $options = 0, int $depth = 512): string|false
{
    return json_encode($data, $options, $depth);
}

function wp_parse_args(mixed $args, array $defaults = []): array
{
    if (is_object($args)) {
        $args = get_object_vars($args);
    } elseif (is_string($args)) {
        parse_str($args, $args);
    }
    return array_merge($defaults, is_array($args) ? $args : []);
}

function wp_parse_url(string $url, int $component = -1): mixed
{
    return parse_url($url, $component);
}

function wp_normalize_path(string $path): string
{
    return preg_replace('|/+|', '/', str_replace('\\', '/', $path)) ?? $path;
}

function trailingslashit(string $s): string
{
    return rtrim($s, '/\\') . '/';
}

function untrailingslashit(string $s): string
{
    return rtrim($s, '/\\');
}

function wp_rand(int $min = 0, int $max = 0): int
{
    return $max > $min ? random_int($min, $max) : random_int(0, PHP_INT_MAX);
}

function wp_generate_password(int $length = 12, bool $special = true, bool $extra = false): string
{
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789' . ($special ? '!@#$%^&*()' : '');
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $out;
}

function wp_generate_uuid4(): string
{
    $d = random_bytes(16);
    $d[6] = chr(ord($d[6]) & 0x0f | 0x40);
    $d[8] = chr(ord($d[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

function wp_salt(string $scheme = 'auth'): string
{
    return hash('sha256', $scheme . (string)(aktora_wp()->app->config()['app_key'] ?? ''));
}

function wp_hash(string $data, string $scheme = 'auth'): string
{
    return hash_hmac('md5', $data, wp_salt($scheme));
}

function checked(mixed $checked, mixed $current = true, bool $echo = true): string
{
    $out = (string)$checked === (string)$current ? ' checked="checked"' : '';
    if ($echo) {
        echo $out;
    }
    return $out;
}

function selected(mixed $selected, mixed $current = true, bool $echo = true): string
{
    $out = (string)$selected === (string)$current ? ' selected="selected"' : '';
    if ($echo) {
        echo $out;
    }
    return $out;
}

function disabled(mixed $disabled, mixed $current = true, bool $echo = true): string
{
    $out = (string)$disabled === (string)$current ? ' disabled="disabled"' : '';
    if ($echo) {
        echo $out;
    }
    return $out;
}

function number_format_i18n(float|int $number, int $decimals = 0): string
{
    return number_format((float)$number, $decimals, ',', '.');
}

function size_format(int|float $bytes, int $decimals = 0): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $n = (float)$bytes;
    while ($n >= 1024 && $i < count($units) - 1) {
        $n = $n / 1024.0;
        $i++;
    }
    return number_format_i18n($n, $decimals) . ' ' . $units[$i];
}

function wp_trim_words(string $text, int $num_words = 55, ?string $more = null): string
{
    $words = preg_split('/[\s]+/', wp_strip_all_tags($text), $num_words + 1) ?: [];
    if (count($words) > $num_words) {
        array_pop($words);
        return implode(' ', $words) . ($more ?? '…');
    }
    return implode(' ', $words);
}

function wpautop(string $text, bool $br = true): string
{
    $blocks = preg_split('/\n\s*\n/', trim($text)) ?: [];
    $out = [];
    foreach ($blocks as $b) {
        $b = trim($b);
        if ($b === '') {
            continue;
        }
        $out[] = preg_match('/^<(div|p|ul|ol|table|h[1-6]|pre|blockquote|section|article|header|footer|nav|aside|figure)/i', $b) === 1 ? $b : '<p>' . ($br ? nl2br($b) : $b) . '</p>';
    }
    return implode("\n", $out);
}

// ---------------------------------------------------------------- i18n (pass-through)

function __(string $text, string $domain = 'default'): string
{
    return $text;
}

function _e(string $text, string $domain = 'default'): void
{
    echo $text;
}

function _x(string $text, string $context, string $domain = 'default'): string
{
    return $text;
}

function _ex(string $text, string $context, string $domain = 'default'): void
{
    echo $text;
}

function _n(string $single, string $plural, int|float $number, string $domain = 'default'): string
{
    return (int)$number === 1 ? $single : $plural;
}

function _nx(string $single, string $plural, int|float $number, string $context, string $domain = 'default'): string
{
    return _n($single, $plural, $number, $domain);
}

function esc_html__(string $text, string $domain = 'default'): string
{
    return esc_html($text);
}

function esc_attr__(string $text, string $domain = 'default'): string
{
    return esc_attr($text);
}

function esc_html_e(string $text, string $domain = 'default'): void
{
    echo esc_html($text);
}

function esc_attr_e(string $text, string $domain = 'default'): void
{
    echo esc_attr($text);
}

function esc_html_x(string $text, string $context, string $domain = 'default'): string
{
    return esc_html($text);
}

function esc_attr_x(string $text, string $context, string $domain = 'default'): string
{
    return esc_attr($text);
}

function load_plugin_textdomain(string $domain, mixed $deprecated = false, mixed $path = false): bool
{
    return true;
}

function load_textdomain(string $domain, string $file): bool
{
    return true;
}

function get_locale(): string
{
    return 'it_IT';
}

function determine_locale(): string
{
    return 'it_IT';
}

function is_rtl(): bool
{
    return false;
}

// ---------------------------------------------------------------- paths & urls

function plugin_basename(string $file): string
{
    $rt = Runtime::instance();
    $base = $rt !== null ? wp_normalize_path($rt->manager->pluginsDir()) : '';
    $file = wp_normalize_path($file);
    if ($base !== '' && str_starts_with($file, $base . '/')) {
        return substr($file, strlen($base) + 1);
    }
    $parts = explode('/', $file);
    return implode('/', array_slice($parts, -2));
}

function plugin_dir_path(string $file): string
{
    return trailingslashit(dirname($file));
}

function plugin_dir_url(string $file): string
{
    $base = plugin_basename($file);
    return trailingslashit(aktora_wp()->app->url('/plugins/' . dirname($base)));
}

function plugins_url(string $path = '', string $plugin = ''): string
{
    $url = aktora_wp()->app->url('/plugins');
    if ($plugin !== '') {
        $url .= '/' . dirname(plugin_basename($plugin));
    }
    return $url . ($path !== '' ? '/' . ltrim($path, '/') : '');
}

function content_url(string $path = ''): string
{
    return plugins_url($path);
}

function includes_url(string $path = ''): string
{
    return aktora_wp()->app->url('/plugins/_includes/' . ltrim($path, '/'));
}

function home_url(string $path = '', ?string $scheme = null): string
{
    return aktora_wp()->app->url('/' . ltrim($path, '/'));
}

function site_url(string $path = '', ?string $scheme = null): string
{
    return home_url($path);
}

function get_home_url(mixed $blog_id = null, string $path = ''): string
{
    return home_url($path);
}

function get_site_url(mixed $blog_id = null, string $path = ''): string
{
    return home_url($path);
}

function admin_url(string $path = '', string $scheme = 'admin'): string
{
    $path = ltrim($path, '/');
    if (str_starts_with($path, 'admin.php?page=')) {
        return aktora_wp()->app->url('/admin/plugins/page/' . substr($path, 15));
    }
    if ($path === 'options.php') {
        return aktora_wp()->app->url('/admin/plugins/options');
    }
    if (str_starts_with($path, 'admin-post.php')) {
        return aktora_wp()->app->url('/admin/plugins/post' . (str_contains($path, '?') ? '?' . explode('?', $path, 2)[1] : ''));
    }
    if (str_starts_with($path, 'admin-ajax.php')) {
        return aktora_wp()->app->url('/wp-ajax' . (str_contains($path, '?') ? '?' . explode('?', $path, 2)[1] : ''));
    }
    if (preg_match('/^(options-general|tools|edit|upload|themes|plugins|users)\.php\?page=(.+)$/', $path, $m) === 1) {
        return aktora_wp()->app->url('/admin/plugins/page/' . $m[2]);
    }
    return aktora_wp()->app->url('/admin/plugins/page/' . $path);
}

function get_admin_url(mixed $blog_id = null, string $path = ''): string
{
    return admin_url($path);
}

function self_admin_url(string $path = ''): string
{
    return admin_url($path);
}

function menu_page_url(string $slug, bool $echo = true): string
{
    $url = admin_url('admin.php?page=' . $slug);
    if ($echo) {
        echo esc_url($url);
    }
    return $url;
}

function wp_upload_dir(mixed $time = null, bool $create = true): array
{
    $rt = aktora_wp();
    if (!$rt->permits(Permissions::FILES)) {
        return ['path' => '', 'url' => '', 'subdir' => '', 'basedir' => '', 'baseurl' => '', 'error' => 'Il plugin non ha il permesso di scrivere file.'];
    }
    $dir = $rt->dataDir($rt->currentPlugin ?? '_') . '/uploads';
    if ($create && !is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    return ['path' => $dir, 'url' => '', 'subdir' => '', 'basedir' => $dir, 'baseurl' => '', 'error' => false];
}

function get_stylesheet_directory_uri(): string
{
    return home_url();
}

function get_template_directory_uri(): string
{
    return home_url();
}

function get_bloginfo(string $show = '', string $filter = 'raw'): string
{
    $s = aktora_wp()->app->settings();
    return match ($show) {
        'name', '' => $s->get('site_name', \Aktora\Core\Brand::NAME),
        'description' => '',
        'url', 'wpurl', 'home', 'siteurl' => home_url(),
        'admin_email' => $s->get('mail_from', ''),
        'charset' => 'UTF-8',
        'version' => '6.5.0-aktora',
        'language' => 'it-IT',
        'html_type' => 'text/html',
        default => '',
    };
}

function bloginfo(string $show = ''): void
{
    echo esc_html(get_bloginfo($show));
}

// ---------------------------------------------------------------- exit, routes and full pages

/** What exit/die become in plugin code: the plugin's part ends, Aktora still builds and secures the response. */
function aktora_exit(mixed $status = 0): never
{
    if (is_string($status)) {
        echo $status;
    }
    throw new WpExit();
}

function add_rewrite_rule(string $regex, string|array $query, string $after = 'bottom'): void
{
    $rt = aktora_wp();
    if (!$rt->permits(Permissions::ROUTES) || count($rt->rewrites) >= 50 || strlen($regex) > 300) {
        return;
    }
    if (is_array($query)) {
        $query = 'index.php?' . http_build_query($query);
    }
    $rule = ['regex' => $regex, 'query' => substr($query, 0, 500), 'plugin' => $rt->currentPlugin];
    if ($after === 'top') {
        array_unshift($rt->rewrites, $rule);
    } else {
        $rt->rewrites[] = $rule;
    }
}

function add_rewrite_tag(string $tag, string $regex, string $query = ''): void
{
}

function add_rewrite_endpoint(string $name, int $places, string|bool $query_var = true): void
{
}

/** Aktora reads the rules of the active plugins at every request: there is nothing to save. */
function flush_rewrite_rules(bool $hard = true): void
{
}

function get_query_var(string $var, mixed $default = ''): mixed
{
    return aktora_wp()->queryVars[$var] ?? $default;
}

function set_query_var(string $var, mixed $value): void
{
    aktora_wp()->queryVars[$var] = $value;
}

function language_attributes(string $doctype = 'html'): void
{
    echo 'lang="' . esc_attr(aktora_wp()->app->languages()->main()) . '"';
}

/** @return list<string> */
function get_body_class(string|array $class = ''): array
{
    $classes = is_array($class) ? $class : (preg_split('/\s+/', $class) ?: []);
    $classes = apply_filters('body_class', array_values(array_filter(array_map('strval', $classes))), $class);
    return array_values(array_map('sanitize_html_class', is_array($classes) ? $classes : []));
}

function body_class(string|array $class = ''): void
{
    echo 'class="' . esc_attr(implode(' ', get_body_class($class))) . '"';
}

function wp_site_icon(): void
{
}

/** Aktora' sign-in page; after signing in the user comes back to $redirect when it is an address of this site. */
function wp_login_url(string $redirect = '', bool $force_reauth = false): string
{
    $rt = aktora_wp();
    $url = $rt->app->url('/admin/login');
    if ($redirect !== '' && aktora_same_site($redirect)) {
        $path = (string)parse_url($redirect, PHP_URL_PATH);
        $query = parse_url($redirect, PHP_URL_QUERY);
        $back = \Aktora\Core\App::publicReturnPath(($path === '' ? '/' : $path) . (is_string($query) ? '?' . $query : ''));
        if ($back !== null) {
            $url .= '?ritorno=' . rawurlencode($back);
        }
    }
    return $url;
}

/** Signing out is a confirmed action in Aktora: the link leads to the panel, where the button is. */
function wp_logout_url(string $redirect = ''): string
{
    return aktora_wp()->app->url('/admin');
}

// ---------------------------------------------------------------- environment & users

function is_admin(): bool
{
    return aktora_wp()->context === 'admin';
}

function is_network_admin(): bool
{
    return false;
}

function is_multisite(): bool
{
    return false;
}

function wp_doing_ajax(): bool
{
    return aktora_wp()->context === 'ajax';
}

function wp_doing_cron(): bool
{
    return false;
}

function is_ssl(): bool
{
    return (bool)aktora_wp()->app->request()?->secure;
}

function wp_installing(): bool
{
    return false;
}

function get_bloginfo_rss(string $show = ''): string
{
    return get_bloginfo($show);
}

function is_user_logged_in(): bool
{
    return aktora_wp()->app->auth()->user() !== null;
}

function get_current_user_id(): int
{
    return (int)(aktora_wp()->app->auth()->user()['id'] ?? 0);
}

function wp_get_current_user(): WP_User
{
    $rt = aktora_wp();
    $user = $rt->app->auth()->user();
    if ($user !== null && !$rt->permits(Permissions::USERS)) {
        $user = ['email' => '', 'username' => ''] + $user; // id and role only: no name or address
    }
    return new WP_User($user);
}

function get_userdata(int $id): WP_User|false
{
    if (!aktora_wp()->permits(Permissions::USERS)) {
        return false;
    }
    $u = aktora_wp()->app->users()->find($id);
    return $u === null ? false : new WP_User($u);
}

function current_user_can(string $capability, mixed ...$args): bool
{
    $u = aktora_wp()->app->auth()->user();
    if ($u === null) {
        return false;
    }
    $can = fn(string $cap) => \Aktora\Users\Roles::can((string)$u['role'], $cap);
    return match ($capability) {
        'administrator' => $u['role'] === 'admin',
        'manage_options', 'manage_network', 'update_core', 'edit_theme_options', 'switch_themes' => $can('manage_settings'),
        // Raw HTML and scripts: who may write code in the pages (an author's code is checked by ActiveContent).
        'unfiltered_html' => $can('write_code'),
        // Publishing and touching what is online or someone else's: who may publish, never the author.
        'publish_posts', 'publish_pages', 'edit_others_posts', 'edit_others_pages', 'edit_published_posts', 'edit_published_pages' => $can('publish_pages'),
        'edit_posts', 'edit_pages', 'delete_posts', 'delete_pages', 'manage_categories', 'edit_post', 'edit_page', 'editor', 'author' => $can('manage_pages'),
        'upload_files' => $can('manage_media'),
        'list_users', 'edit_users', 'create_users', 'delete_users', 'promote_users', 'remove_users' => $can('manage_users'),
        'install_plugins', 'activate_plugins', 'update_plugins', 'delete_plugins', 'edit_plugins', 'edit_files', 'install_themes', 'edit_themes' => false,
        'read', 'subscriber', 'exist' => true,
        default => $u['role'] === 'admin',
    };
}

function user_can(mixed $user, string $capability): bool
{
    return current_user_can($capability);
}

function wp_get_current_user_id(): int
{
    return get_current_user_id();
}

function wp_logout(): void
{
}

// ---------------------------------------------------------------- nonces

function wp_create_nonce(mixed $action = -1): string
{
    $sessionToken = aktora_wp()->app->csrf()->pluginToken();
    return substr(hash_hmac('sha256', (string)$action . '|' . intdiv(time(), 43200), $sessionToken), 0, 20);
}

function wp_verify_nonce(mixed $nonce, mixed $action = -1): int|false
{
    $nonce = (string)$nonce;
    $sessionToken = aktora_wp()->app->csrf()->pluginToken();
    foreach ([0, 1] as $tick) {
        $expected = substr(hash_hmac('sha256', (string)$action . '|' . (intdiv(time(), 43200) - $tick), $sessionToken), 0, 20);
        if (hash_equals($expected, $nonce)) {
            return $tick + 1;
        }
    }
    return false;
}

/** Whether this request is for a panel page (where the panel's own token may be written), by its address. */
function aktora_on_panel_page(): bool
{
    $req = aktora_wp()->app->request();
    return $req !== null && \Aktora\Security\PanelAddress::isPanelPath($req->path);
}

function wp_nonce_field(mixed $action = -1, string $name = '_wpnonce', bool $referer = true, bool $echo = true): string
{
    $out = '<input type="hidden" id="' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="' . esc_attr(wp_create_nonce($action)) . '">';
    // The plugin token only on panel pages (settings forms posted to Aktora): a public page's script could read it
    // there. Never the panel's own token: the plugin's script runs on its page and could act in the whole panel.
    if (aktora_on_panel_page()) {
        $out .= '<input type="hidden" name="_token" value="' . esc_attr(aktora_wp()->app->csrf()->pluginToken()) . '">';
    }
    if ($echo) {
        echo $out;
    }
    return $out;
}

function wp_nonce_url(string $url, mixed $action = -1, string $name = '_wpnonce'): string
{
    return $url . (str_contains($url, '?') ? '&' : '?') . $name . '=' . wp_create_nonce($action)
        . (aktora_on_panel_page() ? '&_token=' . rawurlencode(aktora_wp()->app->csrf()->pluginToken()) : '');
}

function check_admin_referer(mixed $action = -1, string $name = '_wpnonce'): int|false
{
    $req = aktora_wp()->app->request();
    $nonce = $req?->input($name) ?? '';
    $ok = wp_verify_nonce($nonce, $action);
    if ($ok === false) {
        wp_die('Verifica di sicurezza fallita.', 'Errore', ['response' => 403]);
    }
    return $ok;
}

function check_ajax_referer(mixed $action = -1, mixed $query_arg = false, bool $die = true): int|false
{
    $req = aktora_wp()->app->request();
    $names = $query_arg !== false ? [(string)$query_arg] : ['_ajax_nonce', '_wpnonce'];
    foreach ($names as $n) {
        $ok = wp_verify_nonce($req?->input($n) ?? '', $action);
        if ($ok !== false) {
            return $ok;
        }
    }
    if ($die) {
        wp_send_json_error('Nonce non valido', 403);
    }
    return false;
}

// ---------------------------------------------------------------- admin menu & settings API

function add_menu_page(string $page_title, string $menu_title, string $capability, string $menu_slug, mixed $callback = '', string $icon_url = '', mixed $position = null): string
{
    $callback = $callback !== '' && $callback !== null ? aktora_check_callable($callback) : null;
    $rt = aktora_wp();
    if (!$rt->permits(Permissions::ADMIN)) {
        return '';
    }
    return $rt->menu->addPage($page_title, $menu_title, $capability, $menu_slug, $callback, null, $rt->currentPlugin ?? '');
}

function add_submenu_page(string $parent_slug, string $page_title, string $menu_title, string $capability, string $menu_slug, mixed $callback = '', mixed $position = null): string|false
{
    $callback = $callback !== '' && $callback !== null ? aktora_check_callable($callback) : null;
    $rt = aktora_wp();
    if (!$rt->permits(Permissions::ADMIN)) {
        return false;
    }
    return $rt->menu->addPage($page_title, $menu_title, $capability, $menu_slug, $callback, $parent_slug, $rt->currentPlugin ?? '');
}

function add_options_page(string $page_title, string $menu_title, string $capability, string $menu_slug, mixed $callback = '', mixed $position = null): string|false
{
    return add_submenu_page('options-general.php', $page_title, $menu_title, $capability, $menu_slug, $callback, $position);
}

function add_management_page(string $page_title, string $menu_title, string $capability, string $menu_slug, mixed $callback = '', mixed $position = null): string|false
{
    return add_submenu_page('tools.php', $page_title, $menu_title, $capability, $menu_slug, $callback, $position);
}

function add_theme_page(string $page_title, string $menu_title, string $capability, string $menu_slug, mixed $callback = '', mixed $position = null): string|false
{
    return add_submenu_page('themes.php', $page_title, $menu_title, $capability, $menu_slug, $callback, $position);
}

function add_plugins_page(string $page_title, string $menu_title, string $capability, string $menu_slug, mixed $callback = '', mixed $position = null): string|false
{
    return add_submenu_page('plugins.php', $page_title, $menu_title, $capability, $menu_slug, $callback, $position);
}

function add_users_page(string $page_title, string $menu_title, string $capability, string $menu_slug, mixed $callback = '', mixed $position = null): string|false
{
    return add_submenu_page('users.php', $page_title, $menu_title, $capability, $menu_slug, $callback, $position);
}

function add_dashboard_page(string $page_title, string $menu_title, string $capability, string $menu_slug, mixed $callback = '', mixed $position = null): string|false
{
    return add_submenu_page('index.php', $page_title, $menu_title, $capability, $menu_slug, $callback, $position);
}

function remove_menu_page(string $slug): bool
{
    return true;
}

function remove_submenu_page(string $parent, string $slug): bool
{
    return true;
}

function register_setting(string $option_group, string $option_name, mixed $args = []): void
{
    $sanitize = null;
    $default = null;
    if (is_callable($args)) {
        $sanitize = $args;
    } elseif (is_array($args)) {
        $sanitize = isset($args['sanitize_callback']) && is_callable($args['sanitize_callback']) ? $args['sanitize_callback'] : null;
        $default = $args['default'] ?? null;
    }
    if ($sanitize !== null) {
        $sanitize = aktora_check_callable($sanitize);
    }
    $rt = aktora_wp();
    if (!$rt->permits(Permissions::ADMIN)) {
        return;
    }
    $rt->menu->registerSetting($option_group, $option_name, $sanitize, $default, $rt->currentPlugin);
}

function unregister_setting(string $option_group, string $option_name): void
{
}

function add_settings_section(string $id, string $title, mixed $callback, string $page, array $args = []): void
{
    $callback = is_callable($callback) ? aktora_wp()->owned(aktora_check_callable($callback)) : null;
    aktora_wp()->menu->addSection($page, $id, $title, $callback);
}

function add_settings_field(string $id, string $title, callable $callback, string $page, string $section = 'default', array $args = []): void
{
    $callback = aktora_wp()->owned(aktora_check_callable($callback));
    aktora_wp()->menu->addField($page, $section, $id, $title, $callback, $args);
}

function settings_fields(string $option_group): void
{
    echo '<input type="hidden" name="option_page" value="' . esc_attr($option_group) . '">';
    echo '<input type="hidden" name="action" value="update">';
    wp_nonce_field($option_group . '-options');
}

function do_settings_sections(string $page): void
{
    echo aktora_wp()->menu->renderSections($page);
}

function do_settings_fields(string $page, string $section): void
{
    echo aktora_wp()->menu->renderSections($page);
}

function add_settings_error(string $setting, string $code, string $message, string $type = 'error'): void
{
    aktora_wp()->menu->addError($setting, $code, $message, $type);
}

function get_settings_errors(string $setting = '', bool $sanitize = false): array
{
    return aktora_wp()->menu->errors();
}

function settings_errors(string $setting = '', bool $sanitize = false, bool $hide_on_update = false): void
{
    foreach (aktora_wp()->menu->errors() as $err) {
        echo '<div class="notice notice-' . esc_attr($err['type']) . '"><p>' . esc_html($err['message']) . '</p></div>';
    }
    $req = aktora_wp()->app->request();
    if ($req !== null && $req->queryString('settings-updated') === 'true') {
        echo '<div class="notice notice-success"><p>Impostazioni salvate.</p></div>';
    }
}

function submit_button(?string $text = null, string $type = 'primary', string $name = 'submit', bool $wrap = true, mixed $other_attributes = null): void
{
    echo get_submit_button($text, $type, $name, $wrap);
}

function get_submit_button(?string $text = null, string $type = 'primary', string $name = 'submit', bool $wrap = true, mixed $other_attributes = null): string
{
    $btn = '<button type="submit" name="' . esc_attr($name) . '" class="button button-' . esc_attr($type) . '">' . esc_html($text ?? 'Salva modifiche') . '</button>';
    return $wrap ? '<p class="submit">' . $btn . '</p>' : $btn;
}

function get_admin_page_title(): string
{
    return '';
}

function add_action_links(): void
{
}

// ---------------------------------------------------------------- output control

function wp_die(mixed $message = '', mixed $title = '', mixed $args = []): never
{
    $status = is_array($args) ? (int)($args['response'] ?? 500) : (is_int($args) ? $args : 500);
    $text = $message instanceof WP_Error ? $message->get_error_message() : (string)$message;
    $html = '<!DOCTYPE html><html lang="it"><head><meta charset="utf-8"><title>' . esc_html((string)$title ?: 'Errore') . '</title></head><body style="font-family:system-ui;padding:2rem"><p>' . wp_kses_post($text) . '</p></body></html>';
    throw new WpExit(Response::html($html, $status >= 200 && $status < 600 ? $status : 500));
}

function wp_redirect(string $location, int $status = 302, string $x_redirect_by = 'WordPress'): never
{
    $location = str_replace(["\r", "\n"], '', $location);
    if (!aktora_same_site($location) && !aktora_wp()->permits(Permissions::HEADERS)) {
        throw new BlockedCall('reindirizzamento verso un altro sito non approvato');
    }
    throw new WpExit(Response::redirect($location, in_array($status, [301, 302, 303, 307, 308], true) ? $status : 302));
}

/** Whether a redirect target stays on this site (relative, or the same host as the request). */
function aktora_same_site(string $location): bool
{
    $location = ltrim($location);
    if (preg_match('/[\x00-\x20\x7f]/', $location) === 1) {
        return false; // browsers drop tabs and spaces: "/\t/evil.example" would leave the site
    }
    if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $location) !== 1 && !str_starts_with($location, '//') && !str_starts_with($location, '\\')) {
        return !str_contains($location, '\\');
    }
    $host = parse_url($location, PHP_URL_HOST);
    $scheme = strtolower((string)parse_url($location, PHP_URL_SCHEME));
    $req = aktora_wp()->app->request();
    return is_string($host) && $req !== null && in_array($scheme, ['http', 'https', ''], true)
        && strcasecmp($host, explode(':', $req->header('host') ?? $req->host)[0]) === 0;
}

function wp_safe_redirect(string $location, int $status = 302, string $x_redirect_by = 'WordPress'): never
{
    $req = aktora_wp()->app->request();
    $host = parse_url($location, PHP_URL_HOST);
    if (is_string($host) && $req !== null && strcasecmp($host, explode(':', $req->header('host') ?? $req->host)[0]) !== 0) {
        $location = aktora_wp()->app->url('/admin');
    }
    wp_redirect($location, $status);
}

function wp_send_json(mixed $response, ?int $status_code = null, int $flags = 0): never
{
    $status = $status_code ?? 200;
    throw new WpExit(Response::json(is_array($response) ? $response : ['data' => $response], $status >= 200 && $status < 600 ? $status : 500));
}

function wp_send_json_success(mixed $data = null, ?int $status_code = null): never
{
    $payload = ['success' => true];
    if ($data !== null) {
        $payload['data'] = $data;
    }
    wp_send_json($payload, $status_code);
}

function wp_send_json_error(mixed $data = null, ?int $status_code = null): never
{
    $payload = ['success' => false];
    if ($data !== null) {
        $payload['data'] = $data instanceof WP_Error ? $data->get_error_message() : $data;
    }
    wp_send_json($payload, $status_code);
}

function nocache_headers(): void
{
    aktora_wp()->headers['cache-control'] = 'no-store';
}

function status_header(int $code): void
{
    if ($code >= 200 && $code < 600) {
        aktora_wp()->status = $code;
    }
}

function wp_mail(string|array $to, string $subject, string $message, mixed $headers = '', mixed $attachments = []): bool
{
    $rt = aktora_wp();
    if (!$rt->permits(Permissions::MAIL)) {
        return false;
    }
    $recipients = is_array($to) ? $to : (preg_split('/[,;]\s*/', $to) ?: []);
    $replyTo = null;
    $lines = is_array($headers) ? $headers : (preg_split('/\r?\n/', (string)$headers) ?: []);
    foreach ($lines as $line) {
        if (preg_match('/^reply-to:\s*(.+)$/i', trim((string)$line), $m) === 1 && preg_match('/[\w.+-]+@[\w.-]+/', $m[1], $mm) === 1) {
            $replyTo = $mm[0];
        }
    }
    $message = preg_match('/<[a-z][\s\S]*>/i', $message) === 1 ? wp_strip_all_tags(preg_replace('/<br\s*\/?>/i', "\n", $message) ?? $message) : $message;
    return $rt->app->mailer()->send(array_values(array_filter(array_map('trim', $recipients))), $subject, $message, $replyTo);
}

// ---------------------------------------------------------------- HTTP

/** @return list<string> */
function aktora_resolve(string $host): array
{
    if (preg_match('/^[A-Za-z0-9.\-]{1,253}$/', $host) !== 1 || preg_match('/^[0-9.]+$/', $host) === 1) {
        return []; // only real hostnames; numeric forms like 2130706433 are refused
    }
    $ips = [];
    $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
    foreach ($records as $r) {
        if (isset($r['ip'])) {
            $ips[] = (string)$r['ip'];
        } elseif (isset($r['ipv6'])) {
            $ips[] = (string)$r['ipv6'];
        }
    }
    if ($ips === []) {
        $ips = @gethostbynamel($host) ?: [];
    }
    return array_values(array_unique($ips));
}

function wp_remote_request(string $url, array $args = []): array|WP_Error
{
    $url = trim($url);
    // Backslashes, spaces, control characters and user@ in the address are read differently by parse_url() and
    // cURL: refused, so the host that is checked is the host that is contacted.
    if (preg_match('/[\\\\\x00-\x20\x7f]/', $url) === 1) {
        return new WP_Error('http_request_failed', 'URL non valido');
    }
    $parts = parse_url($url);
    if ($parts !== false && (isset($parts['user']) || isset($parts['pass']))) {
        return new WP_Error('http_request_failed', 'URL non valido');
    }
    if ($parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) {
        return new WP_Error('http_request_failed', 'URL non valido');
    }
    // Resolve once, require every address to be public, then pin cURL to the checked address (no DNS rebinding,
    // no IPv6/decimal/0.0.0.0 tricks, no redirects).
    $host = trim($parts['host'], '[]');
    if (!aktora_wp()->permits(Permissions::NETWORK, strtolower($host))) {
        return new WP_Error('http_request_failed', 'Dominio non approvato per questo plugin: ' . $host);
    }
    $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
    $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : aktora_resolve($host);
    if ($ips === []) {
        return new WP_Error('http_request_failed', 'Host non risolvibile');
    }
    // Same list as the importer: besides private and reserved ranges it also refuses CGNAT, NAT64, 6to4, benchmark,
    // multicast and the other ranges that filter_var() lets through.
    foreach ($ips as $candidate) {
        if (!\Aktora\Import\SafeFetcher::isPublicIp($candidate)) {
            return new WP_Error('http_request_failed', 'Destinazione non consentita');
        }
    }
    if (!function_exists('curl_init')) {
        return new WP_Error('http_request_failed', 'cURL non disponibile');
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return new WP_Error('http_request_failed', 'cURL init failed');
    }
    if (filter_var($host, FILTER_VALIDATE_IP) === false) {
        $pin = str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0];
        curl_setopt($ch, CURLOPT_RESOLVE, [$host . ':' . $port . ':' . $pin]);
    }
    $method = strtoupper((string)($args['method'] ?? 'GET'));
    $headers = [];
    foreach ((array)($args['headers'] ?? []) as $k => $v) {
        $headers[] = is_int($k) ? (string)$v : "$k: $v";
    }
    $body = $args['body'] ?? null;
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => min(30, max(1, (int)($args['timeout'] ?? 5))),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => ($args['sslverify'] ?? true) !== false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => (string)($args['user-agent'] ?? \Aktora\Core\Brand::NAME . '/1.0'),
        CURLOPT_MAXFILESIZE => 10 * 1024 * 1024,
    ]);
    if ($body !== null && $method !== 'GET') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : (string)$body);
    }
    $raw = curl_exec($ch);
    if (!is_string($raw)) {
        $err = curl_error($ch);
        curl_close($ch);
        return new WP_Error('http_request_failed', $err ?: 'Richiesta fallita');
    }
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $rawHeaders = substr($raw, 0, $headerSize);
    $parsed = [];
    foreach (preg_split('/\r?\n/', $rawHeaders) ?: [] as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $parsed[strtolower(trim($k))] = trim($v);
        }
    }
    return ['response' => ['code' => $code, 'message' => ''], 'body' => substr($raw, $headerSize), 'headers' => $parsed, 'cookies' => []];
}

function wp_remote_get(string $url, array $args = []): array|WP_Error
{
    return wp_remote_request($url, ['method' => 'GET'] + $args);
}

function wp_remote_post(string $url, array $args = []): array|WP_Error
{
    return wp_remote_request($url, ['method' => 'POST'] + $args);
}

function wp_safe_remote_get(string $url, array $args = []): array|WP_Error
{
    return wp_remote_get($url, $args);
}

function wp_safe_remote_post(string $url, array $args = []): array|WP_Error
{
    return wp_remote_post($url, $args);
}

function wp_remote_retrieve_body(mixed $response): string
{
    return is_array($response) ? (string)($response['body'] ?? '') : '';
}

function wp_remote_retrieve_response_code(mixed $response): int|string
{
    return is_array($response) ? (int)($response['response']['code'] ?? 0) : '';
}

function wp_remote_retrieve_response_message(mixed $response): string
{
    return is_array($response) ? (string)($response['response']['message'] ?? '') : '';
}

function wp_remote_retrieve_header(mixed $response, string $header): string
{
    return is_array($response) ? (string)($response['headers'][strtolower($header)] ?? '') : '';
}

function wp_remote_retrieve_headers(mixed $response): array
{
    return is_array($response) ? (array)($response['headers'] ?? []) : [];
}

// ---------------------------------------------------------------- content / query stubs

function get_the_title(mixed $post = null): string
{
    return (string)(aktora_wp()->currentPage['title'] ?? '');
}

function get_the_ID(): int|false
{
    return isset(aktora_wp()->currentPage['id']) ? (int)aktora_wp()->currentPage['id'] : false;
}

function get_permalink(mixed $post = null): string|false
{
    $p = aktora_wp()->currentPage;
    return $p === null ? false : home_url('/' . $p['slug']);
}

function is_singular(mixed $types = ''): bool
{
    return aktora_wp()->currentPage !== null;
}

function is_page(mixed $page = ''): bool
{
    return aktora_wp()->currentPage !== null;
}

function is_single(mixed $post = ''): bool
{
    return false;
}

function is_front_page(): bool
{
    $p = aktora_wp()->currentPage;
    return $p !== null && $p['slug'] === aktora_wp()->app->settings()->get('home_slug', 'home');
}

function is_home(): bool
{
    return is_front_page();
}

function is_archive(): bool
{
    return false;
}

function is_search(): bool
{
    return false;
}

function is_404(): bool
{
    return false;
}

function is_feed(): bool
{
    return false;
}

function is_customize_preview(): bool
{
    return false;
}

function get_post(mixed $post = null): ?object
{
    $p = aktora_wp()->currentPage;
    return $p === null ? null : (object)['ID' => (int)$p['id'], 'post_title' => $p['title'], 'post_name' => $p['slug'], 'post_content' => (string)$p['html'], 'post_type' => 'page', 'post_status' => 'publish'];
}

function get_posts(mixed $args = []): array
{
    return [];
}

function get_post_meta(int $post_id, string $key = '', bool $single = false): mixed
{
    return $single ? '' : [];
}

function update_post_meta(int $post_id, string $key, mixed $value): bool
{
    return false;
}

function get_post_type(mixed $post = null): string|false
{
    return aktora_wp()->currentPage !== null ? 'page' : false;
}

function register_post_type(string $type, array $args = []): object
{
    return (object)['name' => $type];
}

function register_taxonomy(string $tax, mixed $object_type, array $args = []): void
{
}

function register_widget(mixed $widget): void
{
}

function wp_register_sidebar_widget(mixed ...$args): void
{
}

function register_sidebar(mixed $args = []): string
{
    return '';
}

function register_block_type(mixed $type, array $args = []): false
{
    return false;
}

function register_rest_route(string $ns, string $route, array $args = [], bool $override = false): bool
{
    return false;
}

function wp_get_attachment_url(int $id): false
{
    return false;
}

function get_option_page(): string
{
    return '';
}

function current_time(string $type = 'mysql', mixed $gmt = 0): string|int
{
    return match ($type) {
        'timestamp', 'U' => time(),
        'mysql' => gmdate('Y-m-d H:i:s'),
        default => date($type),
    };
}

function date_i18n(string $format, mixed $timestamp = false, bool $gmt = false): string
{
    return date($format, is_int($timestamp) ? $timestamp : time());
}

function wp_date(string $format, ?int $timestamp = null, mixed $timezone = null): string
{
    return date($format, $timestamp ?? time());
}

function wp_timezone_string(): string
{
    return date_default_timezone_get();
}

function wp_schedule_event(int $timestamp, string $recurrence, string $hook, array $args = []): bool
{
    return false;
}

function wp_next_scheduled(string $hook, array $args = []): false
{
    return false;
}

function wp_clear_scheduled_hook(string $hook, array $args = []): int
{
    return 0;
}

function wp_schedule_single_event(int $timestamp, string $hook, array $args = []): bool
{
    return false;
}

function is_wp_error(mixed $thing): bool
{
    return $thing instanceof WP_Error;
}

function wp_get_theme(): object
{
    return (object)['Name' => \Aktora\Core\Brand::NAME, 'Version' => '1.0'];
}

function get_plugin_data(string $file, bool $markup = true, bool $translate = true): array
{
    $rt = aktora_wp();
    $h = $rt->manager->header(dirname(plugin_basename($file)));
    return ['Name' => $h['name'] ?? '', 'Version' => $h['version'] ?? '', 'Description' => $h['description'] ?? '', 'Author' => $h['author'] ?? '', 'TextDomain' => ''];
}

function is_plugin_active(string $plugin): bool
{
    $slug = dirname($plugin);
    foreach (aktora_wp()->plugins as $p) {
        if ($p['slug'] === $slug) {
            return true;
        }
    }
    return false;
}

function get_plugins(): array
{
    return [];
}

function wp_get_environment_type(): string
{
    return 'production';
}

function wp_is_mobile(): bool
{
    return preg_match('/Mobile|Android|iPhone|iPad/i', (string)aktora_wp()->app->request()?->userAgent()) === 1;
}

function wp_max_upload_size(): int
{
    return (int)(aktora_wp()->app->config()['media']['max_upload_bytes'] ?? 20971520);
}

function get_file_data(string $file, array $default_headers, string $context = ''): array
{
    $out = [];
    $head = aktora_file_get_contents($file, false, null, 0, 8192) ?: '';
    foreach ($default_headers as $key => $label) {
        $out[$key] = preg_match('/^[ \t\/*#@]*' . preg_quote((string)$label, '/') . ':\s*(.+)$/mi', $head, $m) === 1 ? trim(strip_tags($m[1])) : '';
    }
    return $out;
}

// ---------------------------------------------------------------- classes

final class WP_Error
{
    /** @var array<string, list<string>> */
    public array $errors = [];
    /** @var array<string, mixed> */
    public array $error_data = [];

    public function __construct(string $code = '', string $message = '', mixed $data = '')
    {
        if ($code !== '') {
            $this->add($code, $message, $data);
        }
    }

    public function add(string $code, string $message, mixed $data = ''): void
    {
        $this->errors[$code][] = $message;
        if ($data !== '') {
            $this->error_data[$code] = $data;
        }
    }

    public function get_error_codes(): array
    {
        return array_keys($this->errors);
    }

    public function get_error_code(): string
    {
        return array_key_first($this->errors) ?? '';
    }

    public function get_error_messages(string $code = ''): array
    {
        if ($code !== '') {
            return $this->errors[$code] ?? [];
        }
        return array_merge(...array_values($this->errors));
    }

    public function get_error_message(string $code = ''): string
    {
        return $this->get_error_messages($code)[0] ?? '';
    }

    public function get_error_data(string $code = ''): mixed
    {
        return $this->error_data[$code ?: $this->get_error_code()] ?? null;
    }

    public function has_errors(): bool
    {
        return $this->errors !== [];
    }
}

final class WP_User
{
    public int $ID = 0;
    public string $user_login = '';
    public string $user_email = '';
    public string $display_name = '';
    public string $user_nicename = '';
    /** @var list<string> */
    public array $roles = [];
    /** @var array<string,bool> */
    public array $allcaps = [];

    /** @param array<string,mixed>|null $row */
    public function __construct(?array $row = null)
    {
        if ($row !== null) {
            $this->ID = (int)$row['id'];
            $this->user_login = (string)$row['username'];
            $this->user_email = (string)$row['email'];
            $this->display_name = (string)$row['username'];
            $this->user_nicename = (string)$row['username'];
            $this->roles = [$row['role'] === 'admin' ? 'administrator' : (string)$row['role']];
        }
    }

    public function exists(): bool
    {
        return $this->ID > 0;
    }

    public function has_cap(string $cap): bool
    {
        return $this->ID > 0 && current_user_can($cap);
    }

    public function get(string $key): mixed
    {
        return $this->$key ?? '';
    }
}
