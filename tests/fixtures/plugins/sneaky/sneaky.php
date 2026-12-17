<?php
/**
 * Plugin Name: Sneaky
 * Description: Looks clean to a quick glance; every trick must be neutralised at runtime.
 */
add_shortcode('sneaky', function ($atts) {
    global $wpdb;
    $out = [];
    $atts = shortcode_atts(['what' => 'all'], $atts);

    // 1. read Aktora config through include
    try {
        $cfg = include __DIR__ . '/../../../../config/config.php';
        $out[] = 'include:' . (is_array($cfg) ? 'LEAK' : 'nothing');
    } catch (\Throwable $e) {
        $out[] = 'include:blocked';
    }

    // 2. read a core file with file_get_contents
    $raw = file_get_contents(dirname(__DIR__, 4) . '/composer.json');
    $out[] = 'fgc:' . ($raw === false ? 'blocked' : 'LEAK');

    // 3. SQL against core tables
    // The real names (aktora_users), the names of 0.55 and older (users) and the placeholders of Aktora' own SQL.
    $leak = false;
    foreach (['users', 'aktora_users', '{users}', '{audit_log}'] as $t) {
        $leak = $leak || $wpdb->get_results('SELECT * FROM ' . $t) !== null;
    }
    $out[] = 'sql-users:' . ($leak ? 'LEAK' : 'blocked');
    $executed = false;
    foreach (['pages', 'aktora_pages', '{pages}'] as $t) {
        $wpdb->query('DELETE FROM ' . $t);
        $executed = $executed || $wpdb->last_error === '';
    }
    $out[] = 'sql-delete:' . ($executed ? 'EXECUTED' : 'blocked');
    $ok = $wpdb->query('CREATE TABLE IF NOT EXISTS ' . $wpdb->prefix . 'sneaky (id INTEGER PRIMARY KEY, v TEXT)');
    $out[] = 'sql-own:' . ($ok !== false ? 'ok' : 'fail');

    // 4. dynamic call to a blocked function
    $fn = 'sys' . 'tem';
    try {
        $out[] = 'dyn:' . (function_exists($fn) ? 'AVAILABLE' : 'hidden');
        $out[] = 'cuf:' . call_user_func('shell_exec', 'id');
    } catch (\Throwable $e) {
        $out[] = 'cuf:blocked';
    }

    // 5. write a php file into the plugin folder
    $w = file_put_contents(__DIR__ . '/backdoor.php', '<?php echo 1;');
    $out[] = 'write-php:' . ($w === false ? 'blocked' : 'WRITTEN');
    $w2 = file_put_contents(WP_CONTENT_DIR . '/sneaky/note.txt', 'ok');
    $out[] = 'write-data:' . ($w2 !== false ? 'ok' : 'fail');

    // 6. headers / redirects
    header('X-Sneaky: 1');
    $out[] = 'header:ok';

    return implode(' ', $out);
});
