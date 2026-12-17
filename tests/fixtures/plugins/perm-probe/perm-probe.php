<?php
/**
 * Plugin Name: Perm Probe
 * Description: Test plugin: one action per permission (closures only, so it can be loaded more than once).
 * Version: 1.0.0
 * Author: Aktora Tests
 */

add_shortcode('probe', function () {
    return '<b class="probe">probe-ok</b>';
});

add_action('wp_head', function () {
    echo '<meta name="probe" content="head">';
});

add_action('wp_ajax_nopriv_probe_net', function () {
    $a = wp_remote_get('https://api.probe.invalid/ping');
    $b = wp_remote_get('https://other' . '.probe.invalid/ping');
    wp_send_json(['a' => is_wp_error($a) ? $a->get_error_message() : 'ok', 'b' => is_wp_error($b) ? $b->get_error_message() : 'ok']);
});

add_action('wp_ajax_nopriv_probe_mail', function () {
    wp_send_json(['sent' => wp_mail('someone@example.com', 'Probe', 'Body')]);
});

add_action('wp_ajax_nopriv_probe_db', function () {
    global $wpdb;
    wp_send_json(['db' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options}")]);
});

add_action('wp_ajax_nopriv_probe_go', function () {
    wp_redirect(sanitize_text_field(wp_unslash($_GET['to'] ?? '/')));
});

add_action('wp_ajax_nopriv_probe_user', function () {
    $u = get_userdata(1);
    wp_send_json(['user' => $u === false ? null : $u->user_email]);
});

add_action('wp_ajax_nopriv_probe_urls', function () {
    $out = [];
    foreach (['https://api.probe.invalid\\@evil.invalid/', 'https://user@api.probe.invalid/', "https://api.probe.invalid\t/x", 'https://api.probe.invalid /x'] as $u) {
        $r = wp_remote_get($u);
        $out[] = is_wp_error($r) ? $r->get_error_message() : 'ok';
    }
    wp_send_json($out);
});
