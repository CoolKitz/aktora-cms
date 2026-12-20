<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Tests\AppTestCase;

/**
 * A visitor of the public site never gets a session: no file in storage/sessions, no cookie, and the page stays
 * cacheable. Since 0.58 the texts of the panel ask for the language of whoever is signed in; without the session
 * cookie nobody is, and the question must not open one (0.60.1, found by the global attack round).
 */
final class AnonymousVisitTest extends AppTestCase
{
    public function testAPublicPageOpensNoSession(): void
    {
        $this->app->pages()->create(['slug' => 'home', 'title' => 'Home', 'status' => 'published', 'html' => '<p>ciao</p><!--strumento:ricerca-->', 'css' => '', 'js' => '', 'head' => ''], null);
        $this->app->tools()->save('search', true, []);
        // A real visitor: the App of the request without the test session, no cookie.
        $site = new App($this->app->config(), dirname(__DIR__, 2));
        $req = Request::fromGlobals(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'localhost'], [], [], [], [], $site->config());
        $response = $site->handle($req);
        $this->assertSame(200, $response->status());
        // Read without asking for it: App::session() itself would open one.
        $services = (new \ReflectionProperty($site, 'services'))->getValue($site);
        $session = $services['session'] ?? null;
        $started = $session !== null && (new \ReflectionProperty($session, 'started'))->getValue($session);
        $this->assertFalse($started, 'A visitor of the public site got a session');
    }
}
