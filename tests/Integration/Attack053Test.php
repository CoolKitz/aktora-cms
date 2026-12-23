<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Response;
use Aktora\Security\PanelAddress;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/**
 * Giro d'attacco interno sulla 0.53.0 (isolamento tra pagine pubbliche e pannello).
 * Ogni testVuln… FALLISCE finché il problema esiste; i test senza "Vuln" fissano quello che regge.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class Attack053Test extends AppTestCase
{
    private int $adminId;

    /** Le intestazioni che il browser mette su una fetch() fatta da una pagina dello stesso indirizzo. */
    private const SCRIPT = ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>home</p>', 'css' => '', 'js' => '', 'head' => ''], null);
    }

    /** @param array<string,string> $headers @param array<string,mixed> $post */
    private function on(string $host, string $method, string $path, array $headers = [], array $post = []): Response
    {
        // Both addresses are https: the forwarded header stands for it, so the panel's address does not first send
        // these plain-http test requests to https (AttackGlobalProductionTest::testPanelOnItsOwnAddressGoesToHttps).
        return $this->request($method, $path, $post, ['Host' => $host, 'X-Forwarded-Proto' => 'https'] + $headers);
    }

    private function activatePanel(): void
    {
        $this->app->settings()->set('site_url', 'https://sito.test');
        $this->app->panelAddress()->activate('https://gestione.sito.test');
    }

    // ---- 1. Il token CSRF del pannello esce su una pagina pubblica (shim WordPress) ---------------------------------

    /**
     * wp_nonce_field() e wp_nonce_url() scrivono nella pagina il token CSRF *della sessione* (_token), non solo il
     * nonce derivato. Un plugin con un modulo pubblico lo mette quindi nell'HTML di una pagina pubblica quando la
     * visita un amministratore. Lo script di qualsiasi pagina lo legge (fetch di una pagina pubblica: non bloccata),
     * e con fetch(…, {referrer: '/admin/…'}) supera anche isolationGuard: la POST arriva al pannello con token valido.
     */
    public function testVulnPublicPluginFormLeaksPanelCsrfToken(): void
    {
        $src = dirname(__DIR__) . '/fixtures/plugins/attack053-form';
        $dst = $this->tmp . '/storage/plugins';
        mkdir($dst, 0750, true);
        exec('cp -R ' . escapeshellarg($src) . ' ' . escapeshellarg("$dst/attack053-form"));
        $this->app->pages()->create(['slug' => 'contatti', 'title' => 'Contatti', 'status' => 'published', 'html' => '<p>[a053_form]</p>', 'css' => '', 'js' => '', 'head' => ''], null);
        $this->loginAs($this->adminId);
        $this->assertSame(303, $this->post('/admin/plugins/attack053-form/scan')->status());
        $this->post('/admin/plugins/attack053-form/enable', ['acknowledge' => '1']);
        $this->assertSame(1, (int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', ['attack053-form']), 'precondizione: plugin attivo');

        $token = $this->app->csrf()->token();
        $page = $this->request('GET', '/contatti', [], self::SCRIPT);
        $this->assertSame(200, $page->status(), 'una pagina pubblica non è bloccata per gli script');
        $this->assertStringNotContainsString(
            $token,
            $page->body(),
            'La pagina pubblica del plugin contiene il token CSRF della sessione dell\'amministratore (wp_nonce_field → _token): '
            . 'uno script della pagina lo legge e lo usa per le POST del pannello con Referer /admin falsificato.'
        );
    }

    /** Il pezzo che rende sfruttabile la fuga: una POST da script con Referer del pannello falsificato passa il guard. */
    public function testScriptPostWithForgedPanelReferrerReachesCsrfCheck(): void
    {
        $this->loginAs($this->adminId);
        $r = $this->request(
            'POST',
            '/admin/snippets',
            ['name' => 'x', 'key' => 'x-a053', 'html' => '<p>x</p>', 'css' => '', 'js' => '', '_token' => $this->app->csrf()->token()],
            self::SCRIPT + ['Origin' => 'http://localhost', 'Referer' => 'http://localhost/admin/snippets/new']
        );
        $this->assertNotSame(403, $r->status(), 'comportamento attuale: il Referer non distingue uno script della pagina da uno del pannello; la difesa resta il token');
    }

    // ---- 2. Prefissi "condivisi" che riaprono pagine pubbliche sull'indirizzo del pannello ---------------------------

    /**
     * isSharedPath usa str_starts_with('/mcp') e '/wp-ajax' senza "/" finale, e '/aktora/', '/plugins/', '/oauth/' non
     * sono slug riservati per le pagine. Una pagina "mcp-strumenti" o "aktora/info" (con il suo JavaScript) si apre
     * quindi anche su https://gestione…: il secondo livello torna al primo (cookie, localStorage, ecc. del pannello).
     */
    public function testVulnSharedPrefixesServePublicPagesOnPanelHost(): void
    {
        foreach (['mcp-strumenti', 'wp-ajax-guida', 'aktora/info', 'oauth/info'] as $slug) {
            $this->app->pages()->create(['slug' => $slug, 'title' => $slug, 'status' => 'published', 'html' => '<p>pagina</p>', 'css' => '', 'js' => 'console.log(document.cookie)', 'head' => ''], null);
        }
        $this->activatePanel();
        $open = [];
        foreach (['mcp-strumenti', 'wp-ajax-guida', 'aktora/info', 'oauth/info'] as $slug) {
            $r = $this->on('gestione.sito.test', 'GET', '/' . $slug);
            if ($r->status() === 200) {
                $open[] = '/' . $slug;
            }
        }
        $this->assertSame([], $open, 'Pagine pubbliche servite sull\'indirizzo del pannello: ' . implode(', ', $open));
    }

    // ---- 3. File privati leggibili dagli script delle pagine -------------------------------------------------------

    /**
     * /media/{id}/{nome} non è un percorso del pannello: per un file privato basta la sessione di chi ha
     * manage_media. Lo script di una pagina pubblica, con l'amministratore collegato, scorre gli id e legge i file
     * privati (il nome nell'indirizzo non è controllato).
     */
    public function testVulnPrivateMediaReadableByPageScript(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
        $stored = $this->app->media()->storeBytes($pdf, 'contratto-riservato.pdf', $this->adminId, 'private');
        $this->assertArrayNotHasKey('error', $stored, json_encode($stored));
        $id = (int)($stored['id'] ?? 0);
        $this->assertSame('private', $this->app->mediaRepo()->find($id)['visibility']);
        $this->loginAs($this->adminId);
        $r = $this->request('GET', '/media/' . $id . '/qualsiasi', [], self::SCRIPT);
        $this->assertNotSame(200, $r->status(), 'Uno script di una pagina pubblica legge un file privato con la sessione dell\'amministratore');
    }

    // ---- 4. Passkey senza rp_id contano anche sul nuovo indirizzo ---------------------------------------------------

    /**
     * count() conta "rp_id IS NULL OR rp_id = host": le passkey create quando site_url non era https (migrazione 035
     * le lascia NULL) contano anche dopo lo spostamento, dove non possono funzionare. L'obbligo della passkey per gli
     * amministratori risulta soddisfatto e non ne viene chiesta una nuova.
     */
    public function testVulnPasskeyWithoutRpIdCountsOnPanelAddress(): void
    {
        $this->app->db()->insert('passkeys', ['user_id' => $this->adminId, 'name' => 'vecchia', 'cred_hash' => str_repeat('b', 64), 'credential_id' => 'y', 'alg' => -7, 'public_key' => 'k', 'sign_count' => 0, 'backed_up' => 0, 'created_at' => $this->app->db()->now(), 'rp_id' => null]);
        $this->activatePanel();
        $this->on('gestione.sito.test', 'GET', '/admin/login');
        $this->assertSame(0, $this->app->passkeys()->count($this->adminId), 'Una passkey senza rp_id conta sull\'indirizzo del pannello, dove il browser non la può usare');
    }

    // ---- Quello che regge -------------------------------------------------------------------------------------------

    public function testScriptGetsAndVariantsOfThePanelPath(): void
    {
        $this->loginAs($this->adminId);
        foreach (['/admin/users', '/admin/users/', '//admin/users', '/admin//users', '/%61dmin/users', '/public/admin/users'] as $p) {
            $this->assertSame(403, $this->request('GET', $p, [], self::SCRIPT)->status(), $p);
        }
        foreach (['/Admin/users', '/x/%2e%2e/admin/users'] as $p) {
            $this->assertNotSame(200, $this->request('GET', $p, [], self::SCRIPT)->status(), $p . ' non apre il pannello');
        }
        foreach ([['no-cors', 'empty'], ['same-origin', 'worker'], ['cors', 'script']] as [$mode, $dest]) {
            $this->assertSame(403, $this->request('GET', '/admin/users', [], ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => $mode, 'Sec-Fetch-Dest' => $dest])->status(), "$mode/$dest");
        }
    }

    public function testPanelCheckNeedsTheNewHostAndTheCode(): void
    {
        $this->app->settings()->set('site_url', 'https://sito.test');
        $link = $this->app->panelAddress()->prepare('https://gestione.sito.test', $this->adminId)['link'] ?? '';
        $path = (string)parse_url($link, PHP_URL_PATH);
        $this->assertSame(404, $this->on('sito.test', 'GET', $path)->status());
        $this->assertSame(404, $this->on('gestione.sito.test', 'GET', substr($path, 0, -1) . (str_ends_with($path, '0') ? '1' : '0'))->status());
        $this->assertSame(419, $this->on('gestione.sito.test', 'POST', $path, ['Origin' => 'https://evil.example'], ['_token' => $this->app->csrf()->token()])->status());
        $this->assertSame('', $this->app->panelAddress()->url());
    }

    public function testRedirectsStayOnTheirHosts(): void
    {
        $this->activatePanel();
        $r = $this->on('sito.test', 'GET', '/admin//evil.example/x');
        $this->assertStringStartsWith('https://gestione.sito.test/', (string)$r->header('Location'));
        $r = $this->on('gestione.sito.test', 'GET', '//evil.example/x');
        $this->assertStringStartsWith('https://sito.test/', (string)$r->header('Location'));
        $this->assertNull(PanelAddress::normalize('https://evil.example/x'));
    }
}
