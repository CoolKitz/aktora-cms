<?php
/**
 * Plugin Name: Hello Aktora
 * Description: Test plugin: shortcode, option, settings page, assets, $wpdb table.
 * Version: 1.2.3
 * Author: Aktora Tests
 */

if (!defined('ABSPATH')) {
    exit;
}

define('HELLO_AKTORA_VERSION', '1.2.3');
require_once __DIR__ . '/includes/helpers.php';

register_activation_hook(__FILE__, 'hello_aktora_activate');
function hello_aktora_activate()
{
    global $wpdb;
    $table = $wpdb->prefix . 'hello_log';
    $wpdb->query("CREATE TABLE IF NOT EXISTS $table (id INTEGER PRIMARY KEY AUTOINCREMENT, msg TEXT NOT NULL)");
    add_option('hello_aktora_greeting', 'Ciao');
}

add_shortcode('hello', function ($atts, $content = null) {
    $atts = shortcode_atts(['name' => 'mondo'], $atts, 'hello');
    return '<span class="hello">' . esc_html(get_option('hello_aktora_greeting', 'Ciao') . ' ' . $atts['name']) . '</span>' . ($content !== null ? '<em>' . esc_html($content) . '</em>' : '');
});

add_filter('the_content', function ($html) {
    return $html . "\n<!-- hello-aktora " . HELLO_AKTORA_VERSION . ' ' . hello_aktora_helper() . ' -->';
}, 20);

add_action('wp_enqueue_scripts', function () {
    wp_enqueue_style('hello-aktora', plugins_url('assets/hello.css', __FILE__), [], HELLO_AKTORA_VERSION);
    wp_enqueue_script('hello-aktora', plugins_url('assets/hello.js', __FILE__), [], HELLO_AKTORA_VERSION, true);
    wp_localize_script('hello-aktora', 'helloAktora', ['ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('hello')]);
});

add_action('wp_head', function () {
    echo '<meta name="generator" content="hello-aktora">';
});

add_action('admin_menu', function () {
    add_options_page('Hello Aktora', 'Hello Aktora', 'manage_options', 'hello-aktora', 'hello_aktora_page');
});

add_action('admin_init', function () {
    register_setting('hello_aktora', 'hello_aktora_greeting', ['sanitize_callback' => 'sanitize_text_field', 'default' => 'Ciao']);
    add_settings_section('main', 'Saluto', null, 'hello-aktora');
    add_settings_field('hello_aktora_greeting', 'Testo del saluto', function () {
        echo '<input type="text" name="hello_aktora_greeting" value="' . esc_attr(get_option('hello_aktora_greeting', 'Ciao')) . '">';
    }, 'hello-aktora', 'main');
});

function hello_aktora_page()
{
    if (!current_user_can('manage_options')) {
        wp_die('Non autorizzato', 'Errore', ['response' => 403]);
    }
    echo '<div class="wrap"><h1>Hello Aktora</h1>';
    settings_errors();
    echo '<form method="post" action="' . esc_url(admin_url('options.php')) . '">';
    settings_fields('hello_aktora');
    do_settings_sections('hello-aktora');
    submit_button();
    echo '</form></div>';
}

add_action('wp_ajax_hello_ping', function () {
    check_ajax_referer('hello', 'nonce');
    wp_send_json_success(['pong' => get_option('hello_aktora_greeting')]);
});
add_action('wp_ajax_nopriv_hello_ping', function () {
    wp_send_json_success(['pong' => 'anon']);
});
