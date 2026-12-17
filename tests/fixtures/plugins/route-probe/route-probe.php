<?php
/**
 * Plugin Name: Route Probe
 * Description: Test plugin: a full page on its own address, like Converto's /converto/ (closures only).
 * Version: 1.0.0
 * Author: Aktora Tests
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('init', function () {
    add_rewrite_rule('^probe-app/?$', 'index.php?probe_app=1', 'top');
    add_rewrite_rule('^chi-siamo/?$', 'index.php?probe_app=1', 'top');
    add_rewrite_rule('^probe-item/([0-9]+)/?$', 'index.php?probe_item=$matches[1]', 'top');
    add_rewrite_rule('^(a|aa)+$', 'index.php?probe_app=1'); // catastrophic backtracking on "aaaa…b"

});

add_filter('query_vars', function ($vars) {
    $vars[] = 'probe_app';
    $vars[] = 'probe_item';
    return $vars;
});

add_action('template_redirect', function () {
    if (get_query_var('probe_item')) {
        echo 'item ' . esc_html(get_query_var('probe_item'));
        exit;
    }
    if (!get_query_var('probe_app')) {
        return;
    }
    nocache_headers();
    if (!is_user_logged_in()) {
        wp_safe_redirect(wp_login_url(home_url('/probe-app/')));
        exit;
    }
    status_header(200);
    echo '<!DOCTYPE html><html ';
    language_attributes();
    echo '><body ';
    body_class('probe');
    echo '>probe-app-ok</body></html>';
    die();
});
