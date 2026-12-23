<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/**
 * Giro d'attacco interno sulla 0.51.0 (pagine dei plugin su indirizzi propri, exit/die riscritti, ritorno dopo
 * l'accesso). Ogni testVuln… FALLISCE finché il problema esiste e passa quando Aktora lo blocca.
 *
 * I plugin dichiarano closure globali: serve un processo PHP fresco per ogni test.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class Attack051Test extends AppTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->tmp . '/storage/plugins', 0750, true);
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>home</p>', 'css' => '', 'js' => '', 'head' => ''], null);
    }

    /**
     * Copia un plugin di prova e lo segna già attivo con esattamente i permessi indicati (come approvato da un
     * amministratore). Nessuna scansione: qui conta il confine a runtime.
     * @param list<string> $permissions
     */
    private function installPlugin(string $slug, array $permissions): void
    {
        $src = dirname(__DIR__) . '/fixtures/plugins/' . $slug;
        exec('cp -R ' . escapeshellarg($src) . ' ' . escapeshellarg($this->tmp . '/storage/plugins/' . $slug));
        $this->app->db()->insert('plugins', [
            'slug' => $slug,
            'name' => $slug,
            'version' => '1.0.0',
            'enabled' => 1,
            'acknowledged' => 1,
            'granted' => json_encode(['permissions' => $permissions, 'hosts' => []]),
            'updated_at' => $this->app->db()->now(),
        ]);
    }

    /**
     * Esegue una richiesta e restituisce anche quello che è uscito FUORI dalla risposta di Aktora (stampato
     * direttamente, cioè al browser prima delle intestazioni e della pagina di Aktora).
     * @return array{0:\Aktora\Core\Response, 1:string}
     */
    private function getWithStrayOutput(string $path): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $r = $this->get($path);
        } finally {
            $stray = '';
            while (ob_get_level() > $level) {
                $stray = (string)ob_get_clean() . $stray;
            }
        }
        return [$r, $stray];
    }

    /**
     * VULN (ALTA): un plugin SENZA permessi stampa fuori dalla risposta di Aktora, nel pannello e nel sito.
     *
     * Gli hook "init", "plugins_loaded", "admin_init", "admin_menu" (e il caricamento del file del plugin) non
     * chiedono permessi (Permissions::forHook → null) e non girano dentro Runtime::capture(): Runtime::boot()
     * (src/Wp/Runtime.php:121-143) chiama \aktora_include_plugin() e action() senza buffer. Le funzioni ob_end_*,
     * ob_get_*, ob_flush e flush sono permesse (Policy::PREFIXES/NAMES), quindi il plugin chiude anche il buffer
     * del php.ini. Quello che stampa arriva al browser PRIMA delle intestazioni di Aktora: niente CSP, niente
     * X-Frame-Options, e il suo HTML/JS in testa a qualunque pagina del pannello che avvia i plugin (/admin/plugins,
     * pagine dei plugin, salvataggi) e a ogni pagina pubblica. Con la 0.51.0 "exit" non chiude più la richiesta,
     * ma l'output stampato prima dell'exit (o senza exit) resta fuori dal controllo di Aktora.
     *
     * Cosa ottiene l'attaccante: un plugin approvato con ZERO permessi esegue JavaScript nel pannello con la
     * sessione dell'amministratore (fetch delle pagine del pannello con il token CSRF → nuovi utenti, permessi
     * ai plugin, ecc.) e aggiunge script a tutte le pagine pubbliche senza il permesso "public".
     *
     * Correzione: avviare i plugin (boot, init, admin_init…) dentro un ob_start() di Aktora che scarta (o tiene e
     * registra) l'output, e togliere ob_end_*, ob_get_flush/ob_get_clean, ob_flush, flush, ob_clean dalle funzioni
     * permesse (sostituirle con versioni che agiscono solo sui buffer aperti dal plugin).
     */
    public function testVulnPluginWithoutPermissionsPrintsOutsideAktoraResponse(): void
    {
        $this->installPlugin('attack051-leak', []);
        $this->loginAs($this->adminId);
        [$r, $stray] = $this->getWithStrayOutput('/admin/plugins');
        $this->assertSame(200, $r->status());
        $this->assertStringNotContainsString(
            'a51-admin-xss',
            $stray,
            'Un plugin senza permessi ha stampato uno <script> fuori dalla risposta di Aktora su /admin/plugins (arriva al browser prima di CSP e pagina).'
        );
        $this->logout();
        [, $stray] = $this->getWithStrayOutput('/');
        $this->assertStringNotContainsString(
            'a51-public-xss',
            $stray,
            'Un plugin senza il permesso "public" ha stampato uno <script> sulla home, fuori dalla risposta di Aktora.'
        );
    }

    /**
     * VULN (ALTA): dalla pagina di un plugin si esce dal buffer di Runtime::route() con ob_end_flush().
     *
     * Runtime::route() (src/Wp/Runtime.php:324-338) apre un ob_start() e poi raccoglie solo i livelli sopra
     * $level: se il plugin chiude quel buffer (ob_end_flush, permessa), il testo va al browser direttamente,
     * prima delle intestazioni che PublicController::pluginRoute() aggiunge (no-store, noindex, SAMEORIGIN, CSP).
     *
     * Correzione: come sopra (niente ob_end_… e flush per i plugin, o versioni che non scendono sotto il livello di
     * Aktora), e in route()/capture() rifiutare la risposta se ob_get_level() < $level dopo il plugin.
     */
    public function testVulnRouteOutputEscapesAktoraBuffer(): void
    {
        $this->installPlugin('attack051-router', ['routes', 'public']);
        [$r, $stray] = $this->getWithStrayOutput('/a51/x?m=escape');
        $this->assertStringNotContainsString(
            'a51-route-escape',
            $stray,
            'La pagina del plugin ha chiuso il buffer di Aktora: il suo <script> è uscito prima delle intestazioni (no-store, CSP, noindex). Stato ' . $r->status()
        );
    }

    /**
     * VULN (MEDIA): un plugin SENZA il permesso "routes" risponde sugli indirizzi di un altro plugin.
     *
     * Runtime::route() (src/Wp/Runtime.php:303) controlla "routes" solo per il plugin che ha registrato la regola;
     * poi esegue "wp" e "template_redirect" di TUTTI i plugin (Hooks::doAction controlla solo "public",
     * Permissions::PUBLIC_HOOKS). Un plugin con il solo "public" che aggancia template_redirect con priorità
     * bassa si prende ogni pagina di un altro plugin (es. /converto/) con la CSP permissiva PLUGIN_ROUTE_CSP
     * ('unsafe-inline', wasm, blob:) al posto di quella pubblica, e senza che la scheda lo dica.
     *
     * Correzione: in route() eseguire template_redirect/wp solo per i callback del plugin proprietario della
     * regola (o richiedere ROUTES nel permitsHook di template_redirect quando gira in route()).
     */
    public function testVulnTemplateRedirectAnswersWithoutRoutesPermission(): void
    {
        $this->installPlugin('attack051-router', ['routes', 'public']);
        $this->installPlugin('attack051-hijack', ['public']); // niente "routes"
        $r = $this->get('/a51/pagina');
        $this->assertStringNotContainsString(
            'HIJACKED-BY-PUBLIC-ONLY',
            $r->body(),
            'Il plugin attack051-hijack (senza "routes") ha risposto sulla pagina di un altro plugin.'
        );
    }

    /**
     * VULN (MEDIA): un plugin con "routes" risponde su indirizzi del pannello (/admin/…).
     *
     * Ogni /admin/<qualcosa> che non è una rotta del pannello cade nel catch-all pubblico /{slug:.+}
     * (src/Core/App.php), PublicController::page → missing() → pluginRoute(): la regola "^admin/…" del plugin
     * vince. La risposta esce con le intestazioni del pannello ma con la CSP del plugin (applyAdmin non la
     * sostituisce, src/Security/SecurityHeaders.php:46) e X-Frame-Options SAMEORIGIN. Il plugin può mostrare una
     * finta pagina di accesso su https://sito/admin/accedi e raccogliere password; routesByPlugin non segnala
     * /admin come occupato perché il controllo usa "admin" senza la barra.
     *
     * Correzione: in pluginRoute() (o in Runtime::route) rifiutare i percorsi che iniziano con /admin, /install,
     * /oauth, /plugins, /media, /aktora, /mcp (gli stessi prefissi riservati di routesByPlugin).
     */
    public function testVulnPluginRouteInsideAdminPath(): void
    {
        $this->installPlugin('attack051-router', ['routes', 'public']);
        $r = $this->get('/admin/a51-phish');
        $this->assertStringNotContainsString(
            '<input name="password"',
            $r->body(),
            'Il plugin ha risposto su /admin/a51-phish (stato ' . $r->status() . ') con una finta pagina di accesso.'
        );
    }

    /**
     * VULN (BASSA): lo stato HTTP di una pagina di plugin esce dall'intervallo 200–599.
     *
     * status_header() accetta solo 200–599, ma wp_die() (src/Wp/functions.php:1862-1865) e wp_send_json() usano
     * lo stato che il plugin passa; Runtime::route() restituisce $exit->response così com'è. Un 101 o un 1xx
     * senza Upgrade confonde proxy e CDN (corpo dopo un 1xx: risposta letta come la successiva).
     *
     * Correzione: in wp_die()/wp_send_json() (o in route()) riportare gli stati fuori 200–599 a 500/200.
     */
    public function testVulnRouteStatusOutsideRange(): void
    {
        $this->installPlugin('attack051-router', ['routes', 'public']);
        $die = $this->get('/a51/x?m=die101')->status();
        $json = $this->get('/a51/x?m=json100')->status();
        $this->assertTrue(
            $die >= 200 && $die < 600 && $json >= 200 && $json < 600,
            "Stato della pagina del plugin: wp_die → $die, wp_send_json → $json (dovrebbero restare tra 200 e 599)."
        );
    }

    /**
     * VULN (BASSA): il link "Indirizzo del plugin" nella scheda porta a un altro sito.
     *
     * PluginsController::routesByPlugin (src/Http/Controllers/PluginsController.php:307-308) toglie gli escape
     * della regex ("\\\\" → "\") e mette "/" davanti: la regola "^\\\\evil\.example" diventa l'indirizzo
     * "/\evil.example", che il browser legge come //evil.example. L'amministratore clicca "Indirizzo del plugin"
     * e finisce su un sito esterno (phishing), dal pannello.
     *
     * Correzione: mostrare il link solo se l'indirizzo passa App::publicReturnPath() (altrimenti solo testo).
     */
    public function testVulnRouteAddressLinkLeavesTheSite(): void
    {
        $this->installPlugin('attack051-router', ['routes', 'public']);
        $this->loginAs($this->adminId);
        $this->post('/admin/plugins/attack051-router/scan');
        $page = $this->get('/admin/plugins')->body();
        $this->assertStringContainsString('Indirizzo del plugin', $page, 'la scheda mostra gli indirizzi del plugin');
        $this->assertDoesNotMatchRegularExpression(
            '#href="/\\\\#',
            $page,
            'Nella scheda c\'è un link "Indirizzo del plugin" che inizia con "/\\" (per il browser: un altro sito).'
        );
    }
}
