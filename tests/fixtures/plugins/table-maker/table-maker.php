<?php
/**
 * Plugin Name: Table Maker
 * Description: Test plugin: creates, uses and drops its own tables (prefix $wpdb->prefix), and tries tables that are not its own.
 * Version: 1.0.0
 * Author: Aktora Tests
 */

add_shortcode('tables', function () {
    global $wpdb;
    $out = [];
    $charset = $wpdb->get_charset_collate();
    require_once ABSPATH . "wp-admin/includes/upgrade.php";
    dbDelta("CREATE TABLE {$wpdb->prefix}tm_items (id bigint(20) unsigned NOT NULL auto_increment, v text NOT NULL, PRIMARY KEY (id)) $charset;");
    $out[] = "err:" . str_replace(["\n", ":"], " ", $wpdb->last_error);
    $out[] = "log:" . var_export($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}tm_log (id INTEGER, v TEXT)") !== false, true);
    $out[] = 'insert:' . var_export($wpdb->insert($wpdb->prefix . 'tm_items', ['v' => 'uno']) === 1, true);
    $out[] = 'count:' . $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}tm_items");
    $out[] = 'tmp:' . var_export($wpdb->query("CREATE TABLE {$wpdb->prefix}tm_tmp (id INTEGER)") !== false && $wpdb->query("DROP TABLE {$wpdb->prefix}tm_tmp") !== false, true);
    update_option('tm_opt', 'x');
    // Not its own: refused.
    $out[] = 'wp-posts:' . var_export($wpdb->get_var("SELECT COUNT(*) FROM wp_posts"), true);
    $out[] = 'wp-create:' . var_export($wpdb->query("CREATE TABLE wp_evil (id INTEGER)"), true);
    $out[] = 'copy-users:' . var_export($wpdb->query("CREATE TABLE {$wpdb->prefix}stolen AS SELECT 1 AS id"), true);
    $out[] = 'rename:' . var_export($wpdb->query("ALTER TABLE {$wpdb->prefix}tm_log RENAME TO plugins_x"), true);
    $out[] = 'rename-table:' . var_export($wpdb->query("RENAME TABLE {$wpdb->prefix}tm_log TO plugins_x"), true);
    $out[] = 'drop-core:' . var_export($wpdb->query("DROP TABLE {$wpdb->prefix}tm_log, pages"), true);
    $out[] = 'view:' . var_export($wpdb->query("CREATE VIEW {$wpdb->prefix}v AS SELECT 1"), true);
    $out[] = 'upper:' . var_export($wpdb->query("CREATE TABLE {$wpdb->prefix}Mixed (id INTEGER)"), true);
    $out[] = 'reserved:' . var_export($wpdb->query("CREATE TABLE {$wpdb->prefix}users (id INTEGER)"), true);
    $out[] = 'add-column:' . var_export($wpdb->query("ALTER TABLE {$wpdb->prefix}tm_log ADD COLUMN extra TEXT") !== false, true);
    return '<pre class="tables">' . esc_html(implode("\n", $out)) . '</pre>';
});
