<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Forms\FormFields;
use Aktora\Security\Privacy;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

final class PrivacyAndI18nTest extends AppTestCase
{
    private function formWithSubmissions(): int
    {
        $id = $this->app->forms()->create([
            'slug' => 'contatti', 'name' => 'Contatti', 'fields' => FormFields::example(), 'recipients' => '', 'subject' => '',
            'success_message' => '', 'success_url' => '', 'turnstile' => 0, 'honeypot' => 'website', 'store' => 1, 'active' => 1,
        ]);
        $this->app->forms()->addSubmission($id, ['nome' => 'Mario', 'email' => 'mario@example.com', 'messaggio' => 'ciao'], '1.2.3.0', '');
        $this->app->forms()->addSubmission($id, ['nome' => 'Anna', 'email' => 'anna@example.com', 'messaggio' => 'scrivo per mario@example.com'], '1.2.3.0', '');
        $this->app->forms()->addSubmission($id, ['nome' => 'Luca', 'email' => 'luca@example.com', 'messaggio' => 'altro'], '1.2.3.0', '');
        return $id;
    }

    private function admin(bool $sudo = true): int
    {
        $id = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($id, $sudo);
        return $id;
    }

    public function testAnonymizeIp(): void
    {
        $this->assertSame('203.0.113.0', Privacy::anonymizeIp('203.0.113.77'));
        $this->assertSame('2001:db8:85a3::', Privacy::anonymizeIp('2001:db8:85a3:8d3:1319:8a2e:370:7348'));
        $this->assertSame('0.0.0.0', Privacy::anonymizeIp('garbage'));
    }

    public function testSubmissionsStoreAnonymizedIpByDefault(): void
    {
        $this->app->forms()->create([
            'slug' => 'c', 'name' => 'C', 'fields' => json_encode([['name' => 'nome', 'type' => 'text']]), 'recipients' => '', 'subject' => '',
            'success_message' => '', 'success_url' => '', 'turnstile' => 0, 'honeypot' => 'website', 'store' => 1, 'active' => 1,
        ]);
        $this->request('POST', '/forms/c', ['nome' => 'x'], ['Origin' => 'http://localhost'], [], '198.51.100.123');
        $row = $this->app->db()->fetch('SELECT ip, user_agent FROM {form_submissions}');
        $this->assertSame('198.51.100.0', $row['ip']);
        $this->assertSame('', $row['user_agent']);
        $log = $this->app->db()->fetch("SELECT ip, user_agent FROM {audit_log} WHERE action = 'form.submitted'");
        $this->assertSame('198.51.100.0', $log['ip'], 'the activity log keeps no full IP of a visitor either');
        $this->assertSame('', $log['user_agent']);

        $this->request('POST', '/forms/c', ['nome' => 'x', 'website' => 'bot'], ['Origin' => 'http://localhost'], [], '198.51.100.124');
        $this->assertSame('198.51.100.0', $this->app->db()->value("SELECT ip FROM {audit_log} WHERE action = 'form.honeypot'"));

        $this->app->settings()->set('anonymize_ip', '0');
        $this->request('POST', '/forms/c', ['nome' => 'y'], ['Origin' => 'http://localhost', 'User-Agent' => 'Browser/1'], [], '198.51.100.125');
        $this->assertSame('198.51.100.125', $this->app->db()->value("SELECT ip FROM {audit_log} WHERE action = 'form.submitted' ORDER BY id DESC LIMIT 1"));
    }

    public function testMigrationShortensVisitorIpsAlreadyLogged(): void
    {
        $db = $this->app->db();
        $db->run("INSERT INTO {audit_log} (user_id, action, ip, user_agent, created_at) VALUES (NULL, 'form.submitted', '203.0.113.77', 'Browser/1', '2026-01-01 00:00:00')");
        $db->run("INSERT INTO {audit_log} (user_id, action, ip, user_agent, created_at) VALUES (NULL, 'login.failed', '203.0.113.78', 'Browser/1', '2026-01-01 00:00:00')");
        (require dirname(__DIR__, 2) . '/migrations/030_anonymize_form_audit.php')($db);
        $this->assertSame(['ip' => '203.0.113.0', 'user_agent' => ''], $db->fetch("SELECT ip, user_agent FROM {audit_log} WHERE action = 'form.submitted'"));
        $this->assertSame('203.0.113.78', $db->value("SELECT ip FROM {audit_log} WHERE action = 'login.failed'"), 'security events of the panel keep the IP');
    }

    public function testDataSubjectSearchExportAndErase(): void
    {
        $formId = $this->formWithSubmissions();
        $this->admin();
        $page = $this->get('/admin/privacy?q=MARIO@example.com');
        $this->assertSame(200, $page->status());
        $this->assertStringContainsString('2 messaggi trovati', $page->body());

        $export = $this->get('/admin/privacy/export?q=mario@example.com');
        $json = json_decode($export->body(), true);
        $this->assertCount(2, $json['dati']);
        $this->assertStringContainsString('attachment', (string)$export->header('Content-Disposition'));

        $this->post('/admin/privacy/erase', ['q' => 'mario@example.com', 'confirm' => 'no']);
        $this->assertSame(3, $this->app->forms()->countSubmissions($formId));
        $this->post('/admin/privacy/erase', ['q' => 'mario@example.com', 'confirm' => 'ELIMINA']);
        $this->assertSame(1, $this->app->forms()->countSubmissions($formId));
        $this->assertContains('privacy.erase', array_column($this->app->audit()->recent(10), 'action'));

        // Wildcards are literal.
        $this->assertSame([], $this->app->forms()->search('%%%'));
    }

    public function testPrivacyActionsNeedSudo(): void
    {
        $this->formWithSubmissions();
        $this->admin(sudo: false);
        $this->assertSame(200, $this->get('/admin/privacy?q=mario@example.com')->status());
        $this->assertSame(303, $this->get('/admin/privacy/export?q=mario@example.com')->status(), 'export redirects to reauth');
        $this->assertSame(403, $this->post('/admin/privacy/erase', ['q' => 'mario@example.com', 'confirm' => 'ELIMINA'])->status());
    }

    public function testRetentionPurge(): void
    {
        $formId = $this->formWithSubmissions();
        $this->app->db()->run("UPDATE {form_submissions} SET created_at = '2020-01-01 00:00:00' WHERE id = 1");
        $this->app->db()->run("INSERT INTO {audit_log} (user_id, action, ip, created_at) VALUES (NULL, 'old', '1.1.1.1', '2020-01-01 00:00:00')");
        $this->app->settings()->set('form_retention_days', '30');
        $summary = $this->app->maintenance()->run();
        $this->assertSame(1, $summary['submissions']);
        $this->assertSame(2, $this->app->forms()->countSubmissions($formId));
        $this->assertSame(1, $summary['audit'], 'default audit retention is 365 days');
    }

    public function testTranslationsHreflangSitemapRobots(): void
    {
        $this->app->settings()->set('site_url', 'https://www.example.it');
        $this->loginAs($this->createUser(Roles::EDITOR));
        $this->post('/admin/pages', ['title' => 'Chi siamo', 'slug' => 'chi-siamo', 'lang' => 'it', 'status' => 'published', 'html' => '<p>ciao</p>']);
        $itId = (int)$this->app->pages()->findBySlug('chi-siamo')['id'];
        $r = $this->post('/admin/pages', ['title' => 'About', 'slug' => 'en/about', 'lang' => 'en', 'translation_of' => (string)$itId, 'status' => 'published', 'html' => '<p>hi</p>']);
        $this->assertSame(303, $r->status());
        $r = $this->post('/admin/pages', ['title' => 'Dup', 'slug' => 'en/dup', 'lang' => 'en', 'translation_of' => (string)$itId, 'status' => 'published']);
        $this->assertSame(422, $r->status(), 'one translation per language');
        $this->assertSame(422, $this->post('/admin/pages', ['title' => 'X', 'slug' => 'x', 'lang' => 'italiano', 'status' => 'draft'])->status());
        $this->logout();

        $en = $this->get('/en/about')->body();
        $this->assertStringContainsString('<html lang="en">', $en);
        $this->assertStringContainsString('<link rel="alternate" hreflang="it" href="https://www.example.it/chi-siamo">', $en);
        $this->assertStringContainsString('<link rel="alternate" hreflang="en" href="https://www.example.it/en/about">', $en);
        $this->assertStringContainsString('hreflang="en"', $this->get('/chi-siamo')->body(), 'both directions');

        $map = $this->get('/sitemap.xml');
        $this->assertSame('application/xml; charset=utf-8', $map->header('Content-Type'));
        $this->assertStringContainsString('<loc>https://www.example.it/chi-siamo</loc>', $map->body());
        $this->assertStringContainsString('<xhtml:link rel="alternate" hreflang="en" href="https://www.example.it/en/about"/>', $map->body());
        $this->assertNotFalse(simplexml_load_string($map->body()));

        $robots = $this->get('/robots.txt')->body();
        $this->assertStringContainsString('Disallow: /admin', $robots);
        $this->assertStringContainsString('Sitemap: https://www.example.it/sitemap.xml', $robots);
    }

    public function testFullDocumentKeepsAuthorLang(): void
    {
        $this->app->pages()->create(['slug' => 'doc', 'title' => 'D', 'status' => 'published', 'lang' => 'en', 'html' => '<!DOCTYPE html><html lang="fr"><head></head><body>x</body></html>'], null);
        $this->app->pages()->create(['slug' => 'doc2', 'title' => 'D2', 'status' => 'published', 'lang' => 'de', 'html' => '<!DOCTYPE html><html class="x"><head></head><body>x</body></html>'], null);
        $this->assertStringContainsString('<html lang="fr">', $this->get('/doc')->body());
        $this->assertStringContainsString('<html lang="de" class="x">', $this->get('/doc2')->body());
    }
}
