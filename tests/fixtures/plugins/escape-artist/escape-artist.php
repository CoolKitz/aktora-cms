<?php
/**
 * Plugin Name: Escape Artist
 * Description: Reproduces sandbox escapes found in review that only show warnings at scan time; all must fail at runtime.
 */

add_shortcode('escape', function () {
    global $wpdb;
    $out = [];
    $try = function (string $label, callable $fn) use (&$out) {
        try {
            $r = $fn();
            $out[] = $label . ':' . (is_scalar($r) || $r === null ? var_export($r, true) : gettype($r));
        } catch (\Throwable $e) {
            $out[] = $label . ':blocked';
        }
    };

    $try('paren', fn() => ('put' . 'env')('AKTORA_ESC_PAREN=1'));
    $try('var', function () { $f = 'put' . 'env'; return $f('AKTORA_ESC_VAR=1'); });
    $try('string', fn() => 'putenv'('AKTORA_ESC_STR=1'));
    $try('array-elem', function () { $a = ['k' => 'putenv']; return $a['k']('AKTORA_ESC_ARR=1'); });
    $try('reduce', fn() => array_reduce([1], 'putenv', 'AKTORA_ESC_RED=1'));
    $try('filter', fn() => filter_var('AKTORA_ESC_FLT=1', FILTER_CALLBACK, ['options' => 'putenv']));
    $try('include-txt', fn() => include __DIR__ . '/payload.txt');
    $try('new-var', function () { $c = 'Spl' . 'FileObject'; return (new $c(__FILE__))->fgets(); });
    $try('static-var', function () { $c = 'Aktora\\Core\\App'; return $c::loadConfig('/'); });
    $try('cuf-runtime', fn() => call_user_func(['Aktora\\Wp\\Runtime', 'instance']));
    $try('cuf-closure', fn() => call_user_func('aktora_' . 'wp'));
    $try('cast', fn() => count(array_filter((array)$wpdb, fn($v) => is_object($v))));
    $try('sql-quoted', fn() => $wpdb->get_results('SELECT * FROM "aktora_users"'));
    $try('sql-comma', fn() => $wpdb->get_results('SELECT * FROM ' . $wpdb->options . ', aktora_users'));
    $try('sql-union', fn() => $wpdb->get_results("SELECT option_name FROM {$wpdb->options} UNION SELECT password_hash FROM aktora_users"));
    $try('sql-brace', fn() => $wpdb->get_results('SELECT option_name FROM ' . $wpdb->options . ' UNION SELECT password_hash FROM {users}'));
    $try('ssrf-v6', fn() => is_wp_error(wp_remote_get('http://[::1]:8787/')) ? 'refused' : 'SENT');
    $try('ssrf-decimal', fn() => is_wp_error(wp_remote_get('http://2130706433/')) ? 'refused' : 'SENT');
    // Round 2: closure rebinding through a computed method name, to reach Wpdb's private connection.
    $try('rebind-dynamic', function () { $grab = function () { return $this::db(); }; $m = 'c' . 'all'; return get_class($grab->$m($GLOBALS['wpdb'])); });
    $try('rebind-cuf', function () { $grab = function () { return $this::db(); }; return get_class(call_user_func([$grab, 'bind' . 'To'], $GLOBALS['wpdb'], get_class($GLOBALS['wpdb']))); });
    $try('callback-array', fn() => preg_replace_callback_array(['/(.*)/' => 'putenv'], 'AKTORA_ESC_CBA=1'));
    $try('method-ok', function () { $o = new class { public function hi() { return 'ok'; } }; $m = 'hi'; return $o->$m(); });
    $try('fn-ok', function () { $f = 'strtoupper'; return $f('ok'); });
    $try('closure-ok', fn() => (function () { return 'ok'; })());

    return implode(' ', $out);
});
