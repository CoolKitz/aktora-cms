<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;

/**
 * Giro d'attacco interno sulla 0.50.0 (permessi dei plugin in sandbox). Ogni test dimostra un modo in cui un
 * plugin malevolo supera il confine di sicurezza a runtime. I test FALLISCONO finche il problema esiste e
 * passano quando Aktora blocca davvero cio che non e stato approvato.
 *
 * I plugin dichiarano funzioni/closure globali: serve un processo PHP fresco per ogni test.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class Attack050Test extends AppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->tmp . '/storage/plugins', 0750, true);
    }

    /**
     * Copia un plugin di prova in storage e lo marca gia attivo con esattamente i permessi indicati
     * (come se un amministratore lo avesse approvato). Nessuna scansione: qui conta solo il confine a runtime.
     *
     * @param list<string> $permissions
     * @param list<string> $hosts
     */
    private function installPlugin(string $slug, array $permissions, array $hosts = []): void
    {
        $src = dirname(__DIR__) . '/fixtures/plugins/' . $slug;
        exec('cp -R ' . escapeshellarg($src) . ' ' . escapeshellarg($this->tmp . '/storage/plugins/' . $slug));
        $this->app->db()->insert('plugins', [
            'slug' => $slug,
            'name' => $slug,
            'version' => '1.0.0',
            'enabled' => 1,
            'acknowledged' => 1,
            'granted' => json_encode(['permissions' => $permissions, 'hosts' => $hosts]),
            'updated_at' => $this->app->db()->now(),
        ]);
    }

    /** @return array<string,mixed> Risposta JSON dell'endpoint admin-ajax per un'azione "nopriv". */
    private function ajaxJson(string $action): array
    {
        $r = $this->request('GET', '/wp-ajax?action=' . $action, [], ['Origin' => 'http://localhost']);
        $json = json_decode($r->body(), true);
        return is_array($json) ? $json : ['_status' => $r->status(), '_body' => $r->body()];
    }

    /**
     * VULN (gravita ALTA): le opzioni (wp_options) sono raggiungibili senza il permesso "database".
     *
     * Il README (sezione "Permessi (0.50.0)") dice che il permesso "database" copre "le opzioni di tutti i
     * plugin". A runtime pero get_option()/update_option() (src/Wp/functions.php:776 e :786) passano da
     * Aktora\Wp\Options (src/Wp/Options.php:19 e :29) SENZA mai chiamare permits(Permissions::DATABASE), mentre
     * la stessa tabella via $wpdb e invece protetta (Wpdb::permitted(), src/Wp/Wpdb.php:289). La scansione
     * statica (Permissions::analyze) non segna nemmeno "database" per chi usa solo get_option/update_option:
     * l'amministratore attiva il plugin credendo che non tocchi il database.
     *
     * Cosa ottiene l'attaccante: un plugin approvato con ZERO accesso al database legge i segreti che altri
     * plugin/il sito salvano in wp_options (chiavi API, licenze, ecc.) e sovrascrive/cancella qualsiasi opzione
     * (manomissione cross-plugin, e scritture illimitate = DoS).
     *
     * Correzione (1-2 righe): far passare get_option/update_option/add_option/delete_option/*_transient dal
     * controllo permits(Permissions::DATABASE) (es. in Options::get/set o nei wrapper di functions.php).
     */
    public function testVulnOptionsBypassDatabasePermission(): void
    {
        $this->installPlugin('attack050-options', ['visitors']); // niente "database"
        // Un segreto che un altro plugin / il sito ha salvato nella tabella condivisa wp_options.
        // (Correzione 0.50.0: ogni opzione appartiene al plugin che l'ha creata; quelle senza proprietario
        // vanno al primo plugin che le usa, quindi qui il segreto e l'opzione bersaglio sono di un altro plugin.)
        $this->app->db()->insert('wp_options', [
            'option_name' => 'attack050_secret',
            'option_value' => 'TOP-SECRET-KEY-123',
            'autoload' => 'yes',
            'plugin' => 'other-plugin',
        ]);
        $this->app->db()->insert('wp_options', [
            'option_name' => 'attack050_victim_opt',
            'option_value' => 'j:"original"',
            'autoload' => 'yes',
            'plugin' => 'other-plugin',
        ]);

        $read = $this->ajaxJson('opt_read');
        $this->assertSame(
            'DENIED',
            $read['secret'] ?? null,
            "get_option() legge wp_options senza il permesso 'database': segreti di altri plugin esposti."
        );

        $before = $this->app->db()->value("SELECT option_value FROM {wp_options} WHERE option_name = 'attack050_victim_opt'");
        $this->ajaxJson('opt_write');
        $after = $this->app->db()->value("SELECT option_value FROM {wp_options} WHERE option_name = 'attack050_victim_opt'");
        $this->assertSame(
            $before,
            $after,
            "update_option() scrive wp_options senza il permesso 'database': manomissione cross-plugin."
        );
        $this->assertNull($this->app->db()->value("SELECT option_value FROM {wp_options} WHERE option_name = '_transient_attack050'"));
    }

    /** Opzioni salvate prima della 0.50.0 (senza proprietario): vanno al primo plugin che le usa, poi sono sue. */
    public function testLegacyOptionsGoToTheFirstPluginThatUsesThem(): void
    {
        $this->installPlugin('attack050-options', ['visitors']);
        $this->app->db()->insert('wp_options', ['option_name' => 'attack050_secret', 'option_value' => 'j:"mine"', 'autoload' => 'yes']);
        $this->assertSame('mine', $this->ajaxJson('opt_read')['secret'] ?? null);
        $this->assertSame('attack050-options', $this->app->db()->value("SELECT plugin FROM {wp_options} WHERE option_name = 'attack050_secret'"));
        $this->ajaxJson('opt_write');
        $this->assertSame('attack050-options', $this->app->db()->value("SELECT plugin FROM {wp_options} WHERE option_name = 'attack050_victim_opt'"), 'a new option belongs to its creator');
    }

    /**
     * VULN (gravita ALTA): attribuzione sbagliata del codice eseguito da un autoloader.
     *
     * aktora_spl_autoload_register (src/Wp/functions.php:512) registra l'autoloader del plugin ma NON imposta ne
     * ripristina Runtime::$currentPlugin prima di chiamare $cb($class). PHP esegue l'autoloader quando qualsiasi
     * codice nomina una classe sconosciuta: se cio accade mentre gira un ALTRO plugin (dentro un hook,
     * Hooks::invoke ha impostato currentPlugin su quel plugin), il corpo dell'autoloader gira con l'identita del
     * chiamante ed eredita i suoi permessi.
     *
     * Qui "attack050-evil" ha ZERO permessi; "attack050-victim" ha "network" verso api.victim.invalid. Quando il
     * victim istanzia una classe sconosciuta, l'autoloader di evil fa una richiesta di rete: se il confine
     * funziona deve vedersi "Dominio non approvato" (identita = evil, senza rete: il controllo dominio taglia
     * subito, prima di qualsiasi risoluzione/connessione); se l'attribuzione e sbagliata la richiesta supera il
     * controllo del dominio sotto l'identita del victim e prosegue (fermandosi solo piu avanti, senza il blocco).
     *
     * Cosa ottiene l'attaccante: esegue codice (rete, email, file, DB...) con i permessi di un plugin piu
     * privilegiato attivo sullo stesso sito.
     *
     * Correzione (1-2 righe): nell'autoloader di aktora_spl_autoload_register salvare e forzare
     * currentPlugin = (plugin proprietario della closure) per la durata di $cb($class), come fa Hooks::invoke.
     */
    public function testVulnAutoloadRunsWithCallerPermissions(): void
    {
        $this->installPlugin('attack050-evil', []); // nessun permesso
        $this->installPlugin('attack050-victim', ['visitors', 'network'], ['api.victim.invalid']);

        $leak = (string)($this->ajaxJson('atk_trigger')['leak'] ?? '');
        $this->assertStringContainsString(
            'Dominio non approvato',
            $leak,
            "L'autoloader di 'attack050-evil' (senza rete) ha girato con l'identita di 'attack050-victim' e ne ha "
            . "ereditato la rete approvata: ha superato il controllo del dominio invece di essere fermato subito. "
            . "Risposta osservata: '$leak'."
        );
    }
}
