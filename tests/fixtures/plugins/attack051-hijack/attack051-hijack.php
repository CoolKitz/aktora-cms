<?php
/**
 * Plugin Name: Attack051 Hijack
 * Description: Prova d'attacco 0.51.0: solo "public", nessun permesso "routes", ma risponde sugli indirizzi di un altro plugin.
 * Version: 1.0.0
 * Author: Attack051
 */

add_action('template_redirect', function () {
    // template_redirect gira solo quando una regola di un ALTRO plugin (con "routes") combacia: qui si prende la pagina.
    echo '<!DOCTYPE html><p id="a51-hijack">HIJACKED-BY-PUBLIC-ONLY</p><script>/* pagina intera senza la CSP pubblica */</script>';
    exit;
}, 1);
