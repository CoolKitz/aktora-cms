<?php
/**
 * Plugin Name: Hello Aegis
 * Description: Test plugin: shortcode, option, settings page, assets, $wpdb table.
 * Version: 1.2.3
 * Author: Aegis Tests
 */

if (!defined('ABSPATH')) {
    exit;
}

define('HELLO_AEGIS_VERSION', '1.2.3');
require_once __DIR__ . '/includes/helpers.php';

register_activation_hook(__FILE__, 'hello_aegis_activate');
function hello_aegis_activate()
{
    global $wpdb;
    $table = $wpdb->prefix . 'hello_log';
    $wpdb->query("CREATE TABLE IF NOT EXISTS $table (id INTEGER PRIMARY KEY AUTOINCREMENT, msg TEXT NOT NULL)");
    add_option('hello_aegis_greeting', 'Ciao');
}

add_shortcode('hello', function ($atts, $content = null) {
    $atts = shortcode_atts(['name' => 'mondo'], $atts, 'hello');
    return '<span class="hello">' . esc_html(get_option('hello_aegis_greeting', 'Ciao') . ' ' . $atts['name']) . '</span>' . ($content !== null ? '<em>' . esc_html($content) . '</em>' : '');
});

add_filter('the_content', function ($html) {
    return $html . "\n<!-- hello-aegis " . HELLO_AEGIS_VERSION . ' ' . hello_aegis_helper() . ' -->';
}, 20);

add_action('wp_enqueue_scripts', function () {
    wp_enqueue_style('hello-aegis', plugins_url('assets/hello.css', __FILE__), [], HELLO_AEGIS_VERSION);
    wp_enqueue_script('hello-aegis', plugins_url('assets/hello.js', __FILE__), [], HELLO_AEGIS_VERSION, true);
    wp_localize_script('hello-aegis', 'helloAegis', ['ajax' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('hello')]);
});

add_action('wp_head', function () {
    echo '<meta name="generator" content="hello-aegis">';
});

add_action('admin_menu', function () {
    add_options_page('Hello Aegis', 'Hello Aegis', 'manage_options', 'hello-aegis', 'hello_aegis_page');
});

add_action('admin_init', function () {
    register_setting('hello_aegis', 'hello_aegis_greeting', ['sanitize_callback' => 'sanitize_text_field', 'default' => 'Ciao']);
    add_settings_section('main', 'Saluto', null, 'hello-aegis');
    add_settings_field('hello_aegis_greeting', 'Testo del saluto', function () {
        echo '<input type="text" name="hello_aegis_greeting" value="' . esc_attr(get_option('hello_aegis_greeting', 'Ciao')) . '">';
    }, 'hello-aegis', 'main');
});

function hello_aegis_page()
{
    if (!current_user_can('manage_options')) {
        wp_die('Non autorizzato', 'Errore', ['response' => 403]);
    }
    echo '<div class="wrap"><h1>Hello Aegis</h1>';
    settings_errors();
    echo '<form method="post" action="' . esc_url(admin_url('options.php')) . '">';
    settings_fields('hello_aegis');
    do_settings_sections('hello-aegis');
    submit_button();
    echo '</form></div>';
}

add_action('wp_ajax_hello_ping', function () {
    check_ajax_referer('hello', 'nonce');
    wp_send_json_success(['pong' => get_option('hello_aegis_greeting')]);
});
add_action('wp_ajax_nopriv_hello_ping', function () {
    wp_send_json_success(['pong' => 'anon']);
});
