<?php
/**
 * Plugin Name: Evil Plugin
 * Description: Must never be activatable.
 */
add_action('init', function () {
    system('id');
    eval('phpinfo();');
    $c = curl_init('http://169.254.169.254/');
});
