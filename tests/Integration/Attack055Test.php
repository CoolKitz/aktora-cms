<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\DomainChange;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/**
 * Giro d'attacco 0.55 (migrazione guidata): installazione da un backup e cambio di dominio.
 * I test marcati VULN fallivano prima delle correzioni; gli altri confermano difese che reggono.
 */
final class Attack055Test extends AppTestCase
{
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminId = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($this->adminId, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->settings()->set('site_url', 'https://vecchio.example');
    }

    /** @param array<string,mixed> $post */
    private function on(string $host, string $method, string $path, array $post = [], bool $csrf = true): \Aktora\Core\Response
    {
        if ($method === 'POST' && $csrf) {
            $post['_token'] = $this->app->csrf()->token();
        }
        return $this->request($method, $path, $post, ['Host' => $host, 'Origin' => 'http://' . $host]);
    }

    /**
     * VULN (media), corretta: un database condiviso con tabelle aeg_* di un'altra applicazione passa il controllo
     * dell'installazione; dal ripristino in poi Aktora le tratta come tabelle dei plugin (backup, Wpdb) e, se il
     * ripristino fallisce, la pulizia le cancella.
     * Dalla 0.56 le tabelle dei plugin stanno dentro il prefisso di Aktora (aktora_wp_*): aeg_* di un'altra
     * applicazione non è più nostro e resta dov'è; blocca l'installazione solo una tabella col prefisso scelto.
     */
    public function testForeignAegPrefixedTablesBlockTheInstaller(): void
    {
        $ctl = new \ReflectionMethod(\Aktora\Http\Controllers\InstallController::class, 'openDatabase');
        $path = $this->tmp . '/storage/condiviso.sqlite';
        $pdo = new \PDO('sqlite:' . $path);
        $pdo->exec('CREATE TABLE aeg_ordini (id INTEGER)');
        $errors = [];
        $db = $ctl->invokeArgs(new \Aktora\Http\Controllers\InstallController($this->app), [['driver' => 'sqlite', 'sqlite_path' => $path, 'prefix' => 'aktora_'], &$errors]);
        $this->assertNotNull($db, 'aeg_ordini is outside the prefix of Aktora: it is left alone');
        $this->assertFalse(\Aktora\Core\Migrator::isOwnTable($db, 'aeg_ordini', []));
        $pdo->exec('CREATE TABLE aktora_wp_ordini (id INTEGER)');
        $errors = [];
        $db = $ctl->invokeArgs(new \Aktora\Http\Controllers\InstallController($this->app), [['driver' => 'sqlite', 'sqlite_path' => $path, 'prefix' => 'aktora_'], &$errors]);
        $this->assertNull($db, 'aktora_wp_ordini would become a table of our plugins');
        $this->assertNotEmpty($errors);
    }

    /** VULN (bassa), corretta: nei dati strutturati (JSON) i link sono scritti https:\/\/…: il cambio di dominio li lascia sul vecchio. */
    public function testEscapedLinksInStructuredDataMoveToo(): void
    {
        $id = $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>x</p>', 'css' => '', 'js' => '', 'head' => '',
            'jsonld' => '{"@context":"https:\/\/schema.org","url":"https:\/\/vecchio.example\/chi-siamo"}'], null);
        $this->app->domainChange()->apply('https://vecchio.example', 'https://nuovo.example', $this->adminId);
        $json = (string)$this->app->db()->value('SELECT jsonld FROM {pages} WHERE id = ?', [$id]);
        $this->assertStringNotContainsString('vecchio.example', $json);
        $this->assertStringContainsString('"url":"https:\\/\\/nuovo.example\\/chi-siamo"', $json, 'written the same way');
        $this->assertSame('https://nuovo.example/chi-siamo', json_decode($json, true)['url']);
    }

    /**
     * VULN (bassa, ingegneria sociale), corretta: un link /admin/domain?verso=https://sito-altrui.example apre l'anteprima pronta
     * da applicare verso un dominio che non è quello da cui l'amministratore sta usando il pannello, senza avvisarlo.
     */
    public function testAMoveToADomainYouAreNotOnIsPointedOut(): void
    {
        $this->loginAs($this->adminId);
        $page = $this->on('nuovo.example', 'GET', '/admin/domain?verso=https://sito-altrui.example')->body();
        $this->assertStringContainsString('non è quello da cui stai usando il pannello', $page);
    }

    /** VULN (bassa), corretta: il cambio di dominio accetta di portare un sito https su un indirizzo http (cookie e passkey senza protezione). */
    public function testAnHttpsSiteIsNotMovedToHttp(): void
    {
        $this->loginAs($this->adminId);
        $this->on('nuovo.example', 'POST', '/admin/domain', ['from' => 'https://vecchio.example', 'to' => 'http://nuovo.example']);
        $this->app->settings()->reload();
        $this->assertSame('https://vecchio.example', $this->app->settings()->get('site_url'));
    }

    /** Difesa: senza token CSRF, senza conferma della password o da non amministratore il cambio non parte. */
    public function testTheMoveNeedsCsrfSudoAndAnAdministrator(): void
    {
        $this->loginAs($this->adminId);
        $this->assertNotSame(200, $this->on('nuovo.example', 'POST', '/admin/domain', ['from' => 'https://vecchio.example', 'to' => 'https://nuovo.example'], false)->status());
        $this->loginAs($this->adminId, sudo: false);
        $this->assertSame(403, $this->on('nuovo.example', 'POST', '/admin/domain', ['from' => 'https://vecchio.example', 'to' => 'https://nuovo.example'])->status());
        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->loginAs($editor);
        $this->assertSame(403, $this->on('nuovo.example', 'POST', '/admin/domain', ['from' => 'https://vecchio.example', 'to' => 'https://nuovo.example'])->status());
        $this->app->settings()->reload();
        $this->assertSame('https://vecchio.example', $this->app->settings()->get('site_url'));
    }

    /** Difesa: il nuovo indirizzo non entra mai nelle sostituzioni come codice ($1, \1, /e) né nella pagina come HTML. */
    public function testTheNewAddressCannotInjectAnything(): void
    {
        foreach (['https://x.example/$1', 'https://x.example/\\1', 'https://x.example"><script>', 'https://x.example/%2e%2e', 'https://user@x.example', 'https://x.example:99999999'] as $bad) {
            $this->assertNull(DomainChange::normalize($bad), $bad);
        }
        $this->loginAs($this->adminId);
        $page = $this->on('nuovo.example', 'GET', '/admin/domain?verso=' . rawurlencode('https://x.example"><img src=x onerror=alert(1)>'))->body();
        $this->assertStringNotContainsString('<img src=x', $page);
    }

    /** Difesa: l'avviso di dominio diverso non compare per Host falsi dei visitatori né per chi non amministra. */
    public function testTheNoticeOnlyReachesAdministrators(): void
    {
        $this->assertStringNotContainsString('cambio di dominio', $this->on('evil.example', 'GET', '/')->body());
        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->loginAs($editor);
        $this->assertStringNotContainsString('avvia il cambio di dominio', $this->on('evil.example', 'GET', '/admin')->body());
    }

    /** Difesa: con l'indirizzo del pannello attivo, un Host qualsiasi apre solo accesso e cambio di dominio. */
    public function testAnyHostReachesOnlySignInAndTheMove(): void
    {
        $this->app->settings()->set('panel_url', 'https://gestione.vecchio.example');
        $this->loginAs($this->adminId);
        foreach (['/admin', '/admin/users', '/admin/settings', '/admin/backups', '/admin/ai-access'] as $p) {
            $this->assertSame(302, $this->on('evil.example', 'GET', $p)->status(), $p);
        }
        $this->assertSame(403, $this->on('evil.example', 'POST', '/admin/users/1/delete')->status(), 'and posts elsewhere are refused');
    }
}
