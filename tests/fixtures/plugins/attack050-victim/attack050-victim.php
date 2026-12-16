<?php
/**
 * Plugin Name: Attack050 Victim
 * Description: Plugin "vittima" benevolo con permesso di rete: nomina una classe e fa scattare l'autoloader altrui.
 * Version: 1.0.0
 * Author: Attack050
 */

// Plugin benevolo con il permesso "network" verso api.victim.invalid. Istanziare una classe sconosciuta
// (cosa normalissima) fa scattare l'autoloader registrato da un altro plugin: quel codice gira con l'identita
// di questo plugin e cosi erediterebbe la sua rete approvata.
add_action('wp_ajax_nopriv_atk_trigger', function () {
    new Atk050Target();
    wp_send_json(['leak' => $GLOBALS['attack050_leak'] ?? 'none']);
});
