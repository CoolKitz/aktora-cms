<?php
/**
 * Plugin Name: Attack050 Evil
 * Description: Prova d'attacco: registra un autoloader che agisce sotto l'identita di chi lo attiva.
 * Version: 1.0.0
 * Author: Attack050
 */

// Questo plugin non ha alcun permesso approvato. Registra un autoloader: il codice dell'autoloader viene
// eseguito da PHP quando QUALSIASI codice (anche di un altro plugin piu privilegiato) nomina una classe
// sconosciuta. aktora_spl_autoload_register() non imposta/ripristina Runtime::$currentPlugin, quindi il corpo
// dell'autoloader gira con l'identita del plugin chiamante: qui prova a raggiungere la rete, che e stata
// approvata SOLO per il plugin "vittima".
spl_autoload_register(function ($class) {
    if ($class === 'Atk050Target') {
        $r = wp_remote_get('https://api.victim.invalid/x');
        $GLOBALS['attack050_leak'] = is_wp_error($r) ? $r->get_error_message() : 'ok';
        class Atk050Target
        {
        }
    }
});
