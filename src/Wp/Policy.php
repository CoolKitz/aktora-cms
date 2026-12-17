<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

/**
 * Default-deny policy for what plugin code may touch among PHP's *internal* functions and classes.
 * User-defined code (the plugin's own and the WordPress API emulation) is allowed; internal symbols must be
 * explicitly safe. Decisions use reflection on the running PHP, so they match the hosting environment.
 */
final class Policy
{
    /** Blocked functions that make a plugin refuse activation (clearly malicious intent). */
    public const HARD = [
        'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec', 'pcntl_fork', 'dl', 'putenv',
        'ini_set', 'ini_alter', 'ini_restore', 'set_include_path', 'symlink', 'link', 'chmod', 'chown', 'chgrp',
        'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_socket_server', 'curl_init', 'curl_exec', 'curl_multi_exec',
        'mysqli_connect', 'mysql_connect', 'pg_connect', 'posix_kill', 'posix_setuid', 'apache_setenv', 'phpinfo',
        'create_function', 'assert', 'get_defined_vars', 'debug_backtrace', 'getenv', 'mb_send_mail', 'imap_open',
        'error_log', 'highlight_file', 'show_source', 'parse_ini_file', 'opcache_get_status', 'opcache_compile_file',
        'class_alias', 'register_tick_function', 'set_error_handler', 'set_exception_handler', 'session_set_save_handler',
        'header_register_callback', 'forward_static_call', 'forward_static_call_array', 'iterator_apply',
    ];

    /** Internal functions routed to a sandboxed implementation. */
    public const REPLACED = [
        'file_get_contents' => 'aktora_file_get_contents',
        'file_exists' => 'aktora_file_exists',
        'is_file' => 'aktora_file_exists',
        'is_dir' => 'aktora_is_dir',
        'is_readable' => 'aktora_file_exists',
        'is_writable' => 'aktora_false',
        'is_writeable' => 'aktora_false',
        'filemtime' => 'aktora_filemtime',
        'filesize' => 'aktora_filesize',
        'array_map' => 'aktora_array_map',
        'array_filter' => 'aktora_array_filter',
        'array_walk' => 'aktora_array_walk',
        'array_reduce' => 'aktora_array_reduce',
        'usort' => 'aktora_usort',
        'uasort' => 'aktora_uasort',
        'uksort' => 'aktora_uksort',
        'preg_replace_callback' => 'aktora_preg_replace_callback',
        'preg_replace_callback_array' => 'aktora_preg_replace_callback_array',
        'call_user_func' => 'aktora_call_user_func',
        'call_user_func_array' => 'aktora_call_user_func_array',
        'is_callable' => 'aktora_is_callable',
        'function_exists' => 'aktora_function_exists',
        'class_exists' => 'aktora_class_exists',
        'define' => 'aktora_define',
        'constant' => 'aktora_constant',
        'unserialize' => 'aktora_unserialize',
        'filter_var' => 'aktora_filter_var',
        'set_time_limit' => 'aktora_noop',
        'error_reporting' => 'aktora_noop',
        'ignore_user_abort' => 'aktora_noop',
        'register_shutdown_function' => 'aktora_noop',
        'ob_start' => 'aktora_ob_start',
        'ob_end_flush' => 'aktora_ob_end_flush',
        'ob_end_clean' => 'aktora_ob_end_clean',
        'ob_get_clean' => 'aktora_ob_get_clean',
        'ob_get_flush' => 'aktora_ob_get_flush',
        'ob_clean' => 'aktora_ob_clean',
        'ob_flush' => 'aktora_noop',
        'flush' => 'aktora_noop',
        'ob_implicit_flush' => 'aktora_noop',
        'header' => 'aktora_header',
        'mail' => 'wp_mail',
        'file_put_contents' => 'aktora_file_put_contents',
        'mkdir' => 'aktora_mkdir',
        'unlink' => 'aktora_unlink',
        'file' => 'aktora_file',
        'glob' => 'aktora_glob',
        'scandir' => 'aktora_scandir',
        'spl_autoload_register' => 'aktora_spl_autoload_register',
    ];

    private const PREFIXES = [
        'str', 'mb_', 'iconv', 'ctype_', 'preg_', 'json_', 'array_', 'date', 'timezone_', 'sodium_', 'hash', 'password_',
        'is_', 'html', 'base64_', 'url', 'rawurl', 'ob_get_', 'ob_end_', 'grapheme_', 'idn_to_', 'bc', 'gmp_', 'intl',
        'numfmt_', 'collator_', 'normalizer_', 'locale_', 'msgfmt_', 'datefmt_', 'random_', 'spl_object_', 'iterator_',
        'get_class', 'get_parent_class', 'get_object_vars', 'get_class_', 'get_debug_type', 'func_', 'interface_exists',
        'trait_exists', 'enum_exists', 'method_exists', 'property_exists',
    ];

    private const NAMES = [
        'abs', 'acos', 'acosh', 'addcslashes', 'addslashes', 'asin', 'asinh', 'atan', 'atan2', 'atanh', 'base_convert', 'bin2hex',
        'bindec', 'boolval', 'ceil', 'chop', 'chr', 'chunk_split', 'compact', 'cos', 'cosh', 'count', 'count_chars', 'crc32', 'crypt',
        'current', 'decbin', 'dechex', 'decoct', 'deg2rad', 'defined', 'doubleval', 'end', 'exp', 'explode', 'expm1', 'fdiv',
        'floatval', 'floor', 'fmod', 'getdate', 'gettype', 'getrandmax', 'gmdate', 'gmmktime', 'gzcompress', 'gzdecode', 'gzdeflate',
        'gzencode', 'gzinflate', 'gzuncompress', 'hex2bin', 'hexdec', 'hrtime', 'hypot', 'idate', 'implode', 'in_array', 'inet_ntop',
        'inet_pton', 'intdiv', 'intval', 'ip2long', 'join', 'key', 'key_exists', 'krsort', 'ksort', 'lcfirst', 'lcg_value', 'levenshtein',
        'localeconv', 'localtime', 'log', 'log10', 'log1p', 'long2ip', 'ltrim', 'max', 'md5', 'memory_get_peak_usage', 'memory_get_usage',
        'metaphone', 'microtime', 'min', 'mktime', 'mt_getrandmax', 'mt_rand', 'mt_srand', 'natcasesort', 'natsort', 'next', 'nl2br',
        'number_format', 'octdec', 'openssl_cipher_iv_length', 'openssl_decrypt', 'openssl_digest', 'openssl_encrypt',
        'openssl_get_cipher_methods', 'openssl_random_pseudo_bytes', 'ord', 'pack', 'parse_str', 'parse_url', 'phpversion', 'php_sapi_name',
        'pi', 'pos', 'pow', 'prev', 'print_r', 'printf', 'quoted_printable_decode', 'quoted_printable_encode', 'quotemeta', 'rad2deg',
        'rand', 'range', 'reset', 'round', 'rsort', 'rtrim', 'serialize', 'settype', 'sha1', 'shuffle', 'similar_text', 'sin', 'sinh',
        'sizeof', 'sort', 'soundex', 'sprintf', 'sqrt', 'srand', 'tan', 'tanh', 'time', 'trigger_error', 'trim', 'ucfirst', 'ucwords',
        'uniqid', 'unpack', 'user_error', 'var_dump', 'var_export', 'version_compare', 'vprintf', 'vsprintf', 'wordwrap', 'zlib_decode',
        'zlib_encode', 'asort', 'arsort', 'checkdate', 'mb_strlen', 'nl_langinfo', 'gc_collect_cycles', 'headers_sent',
        'ob_get_level', 'ob_get_length', 'ini_get', 'extension_loaded', 'utf8_encode', 'utf8_decode',
        'http_build_query', 'basename', 'dirname', 'pathinfo', 'realpath', 'fnmatch', 'escapeshellarg', 'escapeshellcmd',
        'array_key_first', 'array_key_last', 'iterator_to_array', 'iterator_count', 'get_called_class', 'class_implements',
        'class_parents', 'class_uses', 'is_a', 'is_subclass_of', 'token_get_all', 'token_name', 'highlight_string',
    ];

    /** Allowed prefixes still contain a few dangerous members. */
    private const DENY = [
        'stream_context_create', 'stream_get_contents', 'stream_copy_to_stream', 'stream_wrapper_register', 'stream_filter_register',
        'stream_filter_append', 'stream_filter_prepend', 'stream_select', 'stream_set_timeout', 'stream_socket_pair', 'stream_resolve_include_path',
        'stream_isatty', 'stream_get_meta_data', 'stream_wrapper_restore', 'stream_wrapper_unregister', 'stream_set_blocking',
        'is_link', 'is_executable', 'is_uploaded_file', 'hash_file', 'hash_hmac_file', 'hash_update_file', 'hash_update_stream',
        'date_default_timezone_set', 'json_validate_file', 'strptime', 'mb_ereg_replace_callback', 'func_overload',
        'filter_var_array', 'filter_input', 'filter_input_array',
    ];

    /** Internal classes plugins may use (besides interfaces, enums, attributes and Throwables, which are always fine). */
    private const CLASSES = [
        'stdclass', 'datetime', 'datetimeimmutable', 'datetimezone', 'dateinterval', 'dateperiod', 'spldoublylinkedlist', 'splstack',
        'splqueue', 'splfixedarray', 'splobjectstorage', 'splpriorityqueue', 'splminheap', 'splmaxheap', 'splheap', 'generator',
        'weakmap', 'weakreference', 'closure', 'iteratoriterator', 'limititerator', 'infiniteiterator', 'appenditerator',
        'norewinditerator', 'emptyiterator', 'cachingiterator', 'multipleiterator', 'regexiterator', 'recursiveregexiterator',
        'recursiveiteratoriterator', 'parentiterator', 'numberformatter', 'collator', 'intldateformatter', 'normalizer', 'locale',
        'messageformatter', 'random\\randomizer', 'random\\engine\\secure', 'bcmath\\number', '__php_incomplete_class',
        'sensitiveparametervalue',
    ];

    /** Methods that rebind closures to foreign scopes (would expose private state of Aktora objects). */
    public const FORBIDDEN_METHODS = ['call', 'bindto', 'bind', 'fromcallable'];

    /** @var array<string,bool> */
    private static array $fnCache = [];
    /** @var array<string,bool> */
    private static array $classCache = [];

    public static function isInternalFunction(string $name): bool
    {
        if (!function_exists($name)) {
            return false;
        }
        return (new \ReflectionFunction($name))->isInternal();
    }

    /** Whether an internal function may be called directly by plugin code. */
    public static function functionAllowed(string $name): bool
    {
        $name = strtolower(ltrim($name, '\\'));
        if (isset(self::$fnCache[$name])) {
            return self::$fnCache[$name];
        }
        $ok = false;
        if (self::isInternalFunction($name) && !in_array($name, self::HARD, true) && !in_array($name, self::DENY, true) && !isset(self::REPLACED[$name])) {
            $listed = in_array($name, self::NAMES, true);
            foreach (self::PREFIXES as $p) {
                if (str_starts_with($name, $p)) {
                    $listed = true;
                    break;
                }
            }
            if (str_starts_with($name, 'stream_')) {
                $listed = false;
            }
            $ok = $listed && !self::takesCallable($name);
        }
        return self::$fnCache[$name] = $ok;
    }

    /** True for internal classes that plugin code must not reference at all. */
    public static function classForbidden(string $name): bool
    {
        $name = strtolower(ltrim($name, '\\'));
        if (str_starts_with($name, 'aktora\\') || $name === 'aktora') {
            return true;
        }
        if (isset(self::$classCache[$name])) {
            return self::$classCache[$name];
        }
        $forbidden = false;
        if (class_exists($name, false) || interface_exists($name, false) || enum_exists($name, false)) {
            $rc = new \ReflectionClass($name);
            if ($rc->isInternal()) {
                $forbidden = !(
                    $rc->isInterface()
                    || $rc->isEnum()
                    || $rc->implementsInterface(\Throwable::class)
                    || $rc->getAttributes(\Attribute::class) !== []
                    || in_array(strtolower($rc->getName()), self::CLASSES, true)
                );
            }
        }
        return self::$classCache[$name] = $forbidden;
    }

    private static function takesCallable(string $name): bool
    {
        foreach ((new \ReflectionFunction($name))->getParameters() as $p) {
            $type = $p->getType();
            if ($type !== null && str_contains(strtolower((string)$type), 'callable')) {
                return true;
            }
        }
        return false;
    }

    /** Safe implementations the transformer may emit; plugin code may hold callables to them. */
    public static function isSandboxWrapper(string $fn): bool
    {
        $fn = strtolower(ltrim($fn, '\\'));
        return in_array($fn, array_values(self::REPLACED), true) || in_array($fn, ['aktora_noop', 'aktora_false'], true);
    }
}
