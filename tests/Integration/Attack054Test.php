<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Giro d'attacco 0.54 (prefisso aeg_): un plugin con il permesso "database" cerca di uscire dalle sue tabelle. */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class Attack054Test extends AppTestCase
{
    /** @return array<string,mixed> */
    private function attack(): array
    {
        $dst = $this->tmp . '/storage/plugins';
        mkdir($dst, 0750, true);
        exec('cp -R ' . escapeshellarg(dirname(__DIR__) . '/fixtures/plugins/attack054') . ' ' . escapeshellarg("$dst/attack054"));
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '[attack054]', 'css' => '', 'js' => '', 'head' => ''], null);
        $this->loginAs($admin);
        $this->post('/admin/plugins/attack054/scan');
        $this->post('/admin/plugins/attack054/enable', ['acknowledge' => '1']);
        $this->logout();
        $this->assertSame(1, preg_match('#<pre class="a54">(.*?)</pre>#s', $this->get('/')->body(), $m));
        return (array)json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
    }

    /** @return list<string> */
    private function tables(): array
    {
        $db = $this->app->db();
        return $db->driver() === 'sqlite'
            ? array_map('strval', array_column($db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table'"), 'name'))
            : array_map(static fn(array $r): string => (string)array_values($r)[0], $db->fetchAll('SHOW TABLES'));
    }

    /** VULN (alta, c'era già prima della 0.54), corretta: "schema.tabella" non veniva controllato e gli hash delle password erano leggibili. */
    public function testSchemaQualifiedCoreTablesAreRefused(): void
    {
        $out = $this->attack();
        $this->assertNull($out['schema-users'], 'hash delle password letto con schema.users');
        $this->assertNull($out['schema-users-bt'], 'hash delle password letto con `schema`.`users`');
        $this->assertFalse($out['schema-pages'], 'pagine riscritte con schema.pages');
        $this->assertNull($out['schema-temp']);
        $this->assertNull($out['schema-spaced']);
        $this->assertNull($out['alias-as-schema'], 'alias chiamato come il database');
        $this->assertSame('Home', $this->app->db()->value("SELECT title FROM {pages} WHERE slug = 'home'"));
    }

    /** VULN (bassa, solo MariaDB), corretta: RENAME attaccato a un backtick porta una tabella fuori da aeg_ (niente backup, niente pulizia). */
    public function testRenameGluedToBacktickIsRefused(): void
    {
        $out = $this->attack();
        $this->assertFalse($out['rename-glued']);
        $this->assertNotContains('a54_escaped', $this->tables());
    }

    /** VULN (bassa), corretta: dbDelta() non passava da allowed(): struttura di users copiata, tabella legata a users. */
    public function testDbDeltaCannotReferenceCoreTables(): void
    {
        $this->attack();
        $this->assertNotContains('aktora_wp_a54_like', $this->tables());
        $this->assertNotContains('aktora_wp_a54_fk', $this->tables());
    }

    /**
     * Difesa (attesa, nota): chi crea per primo una tabella ne diventa il proprietario; con il permesso "database" un
     * plugin può comunque già cancellare le tabelle degli altri, quindi non è un permesso in più.
     */
    public function testFirstCreatorOwnsTheTable(): void
    {
        $this->attack();
        $this->assertContains('aktora_wp_victim_items', json_decode((string)$this->app->db()->value("SELECT data_tables FROM {plugins} WHERE slug = 'attack054'"), true));
    }
}
