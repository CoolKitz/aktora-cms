<?php
/**
 * Plugin Name: Attack053 Form
 * Description: Test plugin: a front-end form with a WordPress nonce, the usual pattern of contact/booking plugins.
 * Version: 1.0.0
 * Author: Aktora Tests
 */

if (!defined('ABSPATH')) {
    exit;
}

add_shortcode('a053_form', function () {
    return '<form method="post">' . wp_nonce_field('a053_send', '_wpnonce', true, false) . '<button>Invia</button></form>';
});
