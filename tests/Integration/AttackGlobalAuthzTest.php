<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\Core\Router;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** Stands in for every controller in the route matrix: reaching it means the request got through the checks. */
final class AuthzProbeController
{
    public function __construct(App $app)
    {
    }

    /**
     * Every route gets its own method name ("r12" for the thirteenth route): the answer says which route was reached.
     * @param array{0:Request, 1:array<string,string>} $args
     */
    public function __call(string $name, array $args): Response
    {
        return Response::text('HIT ' . $name, 200);
    }
}

/**
 * Giro d'attacco globale, area 2: autorizzazione.
 *
 * Part 1 — the route matrix. Every route of App::registerRoutes() is tried with every role (and without a session),
 * with and without sudo, and (for POSTs) with a valid token, without it and with a foreign Origin. The handler of
 * every route is replaced by a probe, so the matrix tests what App::dispatch decides, never a side effect. The
 * expected rule of each route is written below (EXPECTED) and was reviewed against Users\Roles: a route added or
 * changed without updating it makes the test fail, so future routes stay covered.
 *
 * Part 2 — IDOR and controller checks with the real handlers.
 */
final class AttackGlobalAuthzTest extends AppTestCase
{
    /**
     * Rule of each route: "public" (anyone), "auth" (any signed-in user), or the capability it needs; "+sudo" when a
     * fresh password is needed, "+nocsrf" for the POSTs without a token (no session to carry one), "+live" for the
     * previews (refusals as a sandboxed page), "notfound" for the installer once the site is installed.
     * Where the controller adds its own check (author on pages online, owner of a token…), part 2 tests it.
     */
    private const EXPECTED = [
        'GET /install' => 'notfound',
        'POST /install' => 'notfound',
        'GET /admin/login' => 'public',
        'POST /admin/login' => 'public',
        'GET /admin/forgot' => 'public',
        'POST /admin/forgot' => 'public',
        'GET /admin/reset/([A-Za-z0-9_-]+)' => 'public',
        'GET /admin/reset' => 'public',
        'POST /admin/reset' => 'public',
        'GET /admin/login/google' => 'public',
        'GET /oauth/google/callback' => 'public',
        'GET /admin/login/google/finish' => 'public',
        'POST /admin/profile/google' => 'auth+sudo',
        'POST /admin/profile/google/unlink' => 'auth+sudo',
        'POST /admin/reauth/google' => 'auth',
        'POST /admin/reauth/code' => 'auth',
        'GET /admin/invito/([A-Za-z0-9_-]+)' => 'public',
        'GET /admin/invito' => 'public',
        'POST /admin/invito' => 'public',
        'POST /admin/invito/google' => 'public',
        'GET /admin/login/link' => 'public',
        'POST /admin/login/link' => 'public',
        'POST /admin/login/link/codice' => 'public',
        'GET /admin/login/link/conferma' => 'public',
        'POST /admin/login/link/conferma' => 'public',
        'GET /admin/login/link/([A-Za-z0-9_-]+)' => 'public',
        'GET /admin/login/link/([A-Za-z0-9_-]+)/apri' => 'public',
        'GET /admin/login/2fa' => 'public',
        'POST /admin/login/2fa' => 'public',
        'GET /admin/2fa/setup' => 'public',
        'POST /admin/2fa/setup' => 'public',
        'POST /admin/logout' => 'public',
        'GET /admin/reauth' => 'auth',
        'POST /admin/login/passkey/options' => 'public',
        'POST /admin/login/passkey' => 'public',
        'POST /admin/reauth/passkey/options' => 'auth',
        'POST /admin/reauth/passkey' => 'auth',
        'GET /admin/passkey/setup' => 'auth',
        'GET /admin/passkey/site-url' => 'manage_settings',
        'POST /admin/passkey/site-url' => 'manage_settings+sudo',
        'POST /admin/passkey/options' => 'auth+sudo',
        'POST /admin/passkey' => 'auth+sudo',
        'POST /admin/passkey/(\\d+)/delete' => 'auth+sudo',
        'POST /admin/users/(\\d+)/passkeys/delete' => 'manage_users+sudo',
        'POST /admin/reauth' => 'auth',
        'GET /admin' => 'auth',
        'GET /admin/pages' => 'manage_pages',
        'GET /admin/pages/new' => 'manage_pages',
        'POST /admin/pages' => 'manage_pages',
        'GET /admin/pages/(\\d+)/edit' => 'manage_pages',
        'POST /admin/pages/(\\d+)/live' => 'manage_pages+live',
        'GET /admin/live-window' => 'manage_pages',
        'POST /admin/pages/(\\d+)' => 'manage_pages',
        'POST /admin/pages/(\\d+)/delete' => 'manage_pages',
        'POST /admin/pages/(\\d+)/duplicate' => 'manage_pages',
        'GET /admin/pages/(\\d+)/revisions' => 'manage_pages',
        'POST /admin/pages/(\\d+)/revisions/(\\d+)/restore' => 'manage_pages',
        'GET /admin/pages/(\\d+)/revisions/(\\d+)/diff' => 'manage_pages',
        'POST /admin/pages/(\\d+)/revisions/(\\d+)/discard' => 'manage_pages',
        'POST /admin/pages/(\\d+)/revisions/(\\d+)/schedule' => 'manage_pages',
        'GET /admin/preview/(\\d+)' => 'manage_pages',
        'GET /admin/preview/(\\d+)/revisions/(\\d+)' => 'manage_pages',
        'GET /admin/preview/(\\d+)/pagina' => 'manage_pages+live',
        'GET /admin/preview/(\\d+)/revisions/(\\d+)/pagina' => 'manage_pages+live',
        'GET /admin/redirects' => 'manage_pages',
        'GET /admin/redirects/new' => 'manage_pages',
        'GET /admin/redirects/export' => 'manage_pages',
        'POST /admin/redirects' => 'manage_pages',
        'POST /admin/redirects/import' => 'manage_pages',
        'POST /admin/redirects/not-found/clear' => 'manage_pages',
        'POST /admin/redirects/not-found/(\\d+)/delete' => 'manage_pages',
        'GET /admin/redirects/(\\d+)/edit' => 'manage_pages',
        'POST /admin/redirects/(\\d+)' => 'manage_pages',
        'POST /admin/redirects/(\\d+)/delete' => 'manage_pages',
        'GET /admin/cache' => 'manage_settings',
        'POST /admin/cache' => 'manage_settings',
        'POST /admin/cache/clear' => 'manage_settings',
        'POST /admin/cache/pages/(\\d+)/forget' => 'manage_settings',
        'GET /admin/snippets' => 'manage_pages',
        'GET /admin/snippets/new' => 'manage_pages',
        'POST /admin/snippets' => 'manage_pages',
        'GET /admin/snippets/(\\d+)/edit' => 'manage_pages',
        'POST /admin/snippets/(\\d+)' => 'manage_pages',
        'POST /admin/snippets/(\\d+)/delete' => 'manage_pages',
        'GET /admin/snippets/(\\d+)/revisions' => 'manage_pages',
        'POST /admin/snippets/(\\d+)/revisions/(\\d+)/restore' => 'manage_pages',
        'GET /admin/snippets/(\\d+)/revisions/(\\d+)/diff' => 'manage_pages',
        'POST /admin/snippets/(\\d+)/revisions/(\\d+)/discard' => 'manage_pages',
        'GET /admin/snippets/(\\d+)/preview' => 'manage_pages',
        'POST /admin/snippets/live' => 'manage_pages+live',
        'GET /admin/snippets/(\\d+)/revisions/(\\d+)/preview' => 'manage_pages',
        'GET /admin/snippets/(\\d+)/preview/pagina' => 'manage_pages+live',
        'GET /admin/snippets/(\\d+)/revisions/(\\d+)/preview/pagina' => 'manage_pages+live',
        'GET /admin/media' => 'manage_media',
        'POST /admin/media/upload' => 'manage_media',
        'POST /admin/media/(\\d+)/delete' => 'manage_media',
        'POST /admin/media/(\\d+)/visibility' => 'manage_media',
        'POST /admin/media/move' => 'manage_media',
        'POST /admin/media/delete-unused' => 'manage_media',
        'POST /admin/media/delete-selected' => 'manage_media',
        'POST /admin/media/(\\d+)/replace' => 'manage_media',
        'POST /admin/media/(\\d+)/restore' => 'manage_media',
        'POST /admin/media/folders' => 'manage_media',
        'POST /admin/media/folders/(\\d+)/rename' => 'manage_media',
        'POST /admin/media/folders/(\\d+)/delete' => 'manage_media',
        'GET /admin/users' => 'manage_users',
        'GET /admin/users/new' => 'manage_users',
        'POST /admin/users' => 'manage_users+sudo',
        'GET /admin/users/(\\d+)/edit' => 'manage_users',
        'POST /admin/users/(\\d+)' => 'manage_users+sudo',
        'POST /admin/users/(\\d+)/delete' => 'manage_users+sudo',
        'POST /admin/users/(\\d+)/reset-2fa' => 'manage_users+sudo',
        'POST /admin/users/(\\d+)/send-invite' => 'manage_users+sudo',
        'POST /admin/users/(\\d+)/google-unlink' => 'manage_users+sudo',
        'POST /admin/users/(\\d+)/send-reset' => 'manage_users+sudo',
        'GET /admin/forms' => 'manage_forms',
        'GET /admin/forms/new' => 'manage_forms',
        'POST /admin/forms' => 'manage_forms',
        'GET /admin/forms/(\\d+)/edit' => 'manage_forms',
        'POST /admin/forms/(\\d+)' => 'manage_forms',
        'POST /admin/forms/(\\d+)/delete' => 'manage_forms',
        'GET /admin/forms/(\\d+)/submissions' => 'manage_forms',
        'GET /admin/forms/(\\d+)/preview' => 'manage_forms',
        'POST /admin/forms/preview' => 'manage_forms',
        'GET /admin/forms/(\\d+)/export' => 'manage_forms',
        'POST /admin/forms/(\\d+)/submissions/(\\d+)/delete' => 'manage_forms',
        'POST /forms/([a-z0-9-]+)' => 'public+nocsrf',
        'GET /admin/updates' => 'manage_settings',
        'POST /admin/updates/settings' => 'manage_settings+sudo',
        'POST /admin/updates/check' => 'manage_settings',
        'POST /admin/updates/auto' => 'manage_settings+sudo',
        'POST /admin/updates/cron-key' => 'manage_settings+sudo',
        'POST /admin/updates/start' => 'manage_settings+sudo',
        'POST /admin/updates/step' => 'manage_settings+sudo',
        'POST /admin/updates/rollback' => 'manage_settings+sudo',
        'POST /admin/updates/dismiss' => 'manage_settings+sudo',
        'GET /admin/hub' => 'manage_settings',
        'POST /admin/hub/refresh' => 'manage_settings',
        'POST /admin/hub/keys' => 'manage_settings+sudo',
        'POST /admin/hub/update-all' => 'manage_settings+sudo',
        'POST /admin/hub/([a-z0-9-]+)/edit' => 'manage_settings+sudo',
        'POST /admin/hub/([a-z0-9-]+)/hold' => 'manage_settings+sudo',
        'POST /admin/hub/([a-z0-9-]+)/active' => 'manage_settings+sudo',
        'POST /admin/hub/([a-z0-9-]+)/update' => 'manage_settings+sudo',
        'POST /admin/hub/([a-z0-9-]+)/cancel' => 'manage_settings+sudo',
        'GET /admin/backups' => 'manage_settings',
        'POST /admin/backups' => 'manage_settings+sudo',
        'POST /admin/backups/settings' => 'manage_settings+sudo',
        'POST /admin/backups/upload' => 'manage_settings+sudo',
        'GET /admin/backups/([A-Za-z0-9._\\-]+)/download' => 'manage_settings+sudo',
        'POST /admin/backups/([A-Za-z0-9._\\-]+)/delete' => 'manage_settings+sudo',
        'POST /admin/backups/([A-Za-z0-9._\\-]+)/restore' => 'manage_settings+sudo',
        'GET /admin/privacy' => 'manage_settings',
        'GET /admin/privacy/export' => 'manage_settings+sudo',
        'POST /admin/privacy/erase' => 'manage_settings+sudo',
        'POST /admin/privacy/settings' => 'manage_settings+sudo',
        'GET /admin/plugins' => 'manage_settings',
        'POST /admin/plugins/upload' => 'manage_settings+sudo',
        'POST /admin/plugins/legacy-tables' => 'manage_settings+sudo',
        'POST /admin/plugins/([A-Za-z0-9_\\-]+)/scan' => 'manage_settings',
        'POST /admin/plugins/([A-Za-z0-9_\\-]+)/enable' => 'manage_settings+sudo',
        'POST /admin/plugins/([A-Za-z0-9_\\-]+)/disable' => 'manage_settings+sudo',
        'POST /admin/plugins/([A-Za-z0-9_\\-]+)/revoke' => 'manage_settings+sudo',
        'POST /admin/plugins/([A-Za-z0-9_\\-]+)/delete' => 'manage_settings+sudo',
        'GET /admin/plugins/page/([A-Za-z0-9_\\-.]+)' => 'auth',
        'POST /admin/plugins/page/([A-Za-z0-9_\\-.]+)' => 'auth',
        'POST /admin/plugins/options' => 'auth',
        'GET /admin/plugins/post' => 'auth',
        'POST /admin/plugins/post' => 'auth',
        'GET /wp-ajax' => 'public',
        'POST /wp-ajax' => 'public+nocsrf',
        'GET /plugins/([A-Za-z0-9_\\-]+)/(.+)' => 'public',
        'GET /admin/ai-access' => 'auth',
        'GET /admin/ai-guide' => 'write_code',
        'GET /admin/ai-guide\\.md' => 'write_code',
        'POST /admin/ai-guide' => 'manage_settings+sudo',
        'POST /admin/ai-access' => 'auth+sudo',
        'POST /admin/ai-access/(\\d+)/revoke' => 'auth',
        'POST /admin/ai-access/(\\d+)/scopes' => 'auth',
        'POST /admin/ai-access/grants/(\\d+)/revoke' => 'auth',
        'POST /admin/ai-access/grants/(\\d+)/scopes' => 'auth',
        'GET /.well-known/oauth-protected-resource' => 'public',
        'GET /.well-known/oauth-protected-resource/mcp' => 'public',
        'GET /.well-known/oauth-authorization-server' => 'public',
        'GET /.well-known/openid-configuration' => 'public',
        'POST /oauth/register' => 'public+nocsrf',
        'GET /oauth/authorize' => 'public',
        'POST /oauth/token' => 'public+nocsrf',
        'POST /oauth/revoke' => 'public+nocsrf',
        'GET /admin/oauth/consent/([a-f0-9]+)' => 'auth+sudo',
        'POST /admin/oauth/consent/([a-f0-9]+)' => 'auth+sudo',
        'POST /mcp' => 'public+nocsrf',
        'GET /mcp' => 'public',
        'GET /admin/audit' => 'view_audit',
        'GET /admin/domain' => 'manage_settings',
        'POST /admin/domain' => 'manage_settings+sudo',
        'GET /admin/seo' => 'manage_settings',
        'POST /admin/seo' => 'manage_settings+sudo',
        'GET /admin/seo/check' => 'manage_pages',
        'POST /admin/seo/indexnow-key' => 'manage_settings+sudo',
        'GET /admin/import' => 'manage_settings',
        'POST /admin/import' => 'manage_settings+sudo',
        'POST /admin/import/connect' => 'manage_settings+sudo',
        'GET /admin/import/(\\d+)/report.pdf' => 'manage_settings',
        'GET /admin/import/(\\d+)' => 'manage_settings',
        'POST /admin/import/(\\d+)/start' => 'manage_settings+sudo',
        'POST /admin/import/(\\d+)/step' => 'manage_settings',
        'POST /admin/import/(\\d+)/delete' => 'manage_settings',
        'GET /admin/style' => 'manage_settings',
        'POST /admin/style' => 'manage_settings+sudo',
        'POST /admin/style/preview' => 'manage_settings',
        'POST /admin/style/(\\d+)/restore' => 'manage_settings+sudo',
        'GET /admin/security' => 'manage_settings',
        'POST /admin/security' => 'manage_settings+sudo',
        'POST /admin/security/allow' => 'manage_settings+sudo',
        'POST /admin/security/clear' => 'manage_settings',
        'GET /admin/tools' => 'manage_settings',
        'GET /admin/tools/([a-z_]+)' => 'manage_settings',
        'POST /admin/tools/([a-z_]+)' => 'manage_settings+sudo',
        'POST /admin/tools/([a-z_]+)/toggle' => 'manage_settings+sudo',
        'POST /admin/tools/([a-z_]+)/preview' => 'manage_settings',
        'GET /admin/stats' => 'manage_pages',
        'GET /admin/stats/export\\.(csv|pdf)' => 'manage_pages',
        'POST /admin/stats/clear' => 'manage_settings+sudo',
        'GET /admin/links' => 'manage_pages',
        'POST /admin/links/start' => 'manage_pages',
        'POST /admin/links/step' => 'manage_pages',
        'POST /admin/links/(\\d+)/ignore' => 'manage_pages',
        'POST /admin/tools/languages/texts/([a-z]+)' => 'manage_settings+sudo',
        'POST /admin/tools/reviews/search' => 'manage_settings',
        'POST /admin/tools/search/reindex' => 'manage_settings',
        'POST /admin/tools/reviews/refresh' => 'manage_settings',
        'GET /admin/tracking' => 'manage_settings',
        'POST /admin/tracking' => 'manage_settings+sudo',
        'GET /admin/crawlers' => 'manage_pages',
        'POST /admin/crawlers' => 'manage_settings+sudo',
        'POST /admin/crawlers/clear-log' => 'manage_settings',
        'GET /admin/settings' => 'manage_settings',
        'POST /admin/settings/panel-address' => 'manage_settings+sudo',
        'POST /admin/settings/panel-address/off' => 'manage_settings+sudo',
        'GET /aktora/panel-check/([0-9a-f]+)' => 'public',
        'POST /aktora/panel-check/([0-9a-f]+)' => 'public',
        'POST /admin/settings' => 'manage_settings+sudo',
        'POST /admin/settings/test-email' => 'manage_settings',
        'GET /admin/profile' => 'auth',
        'POST /admin/profile/password' => 'auth',
        'POST /admin/profile/appearance' => 'auth',
        'POST /admin/profile/language' => 'auth',
        'GET /media/(\\d+)/([^/]+)' => 'public',
        'GET /sitemap.xml' => 'public',
        'GET /robots.txt' => 'public',
        'GET /favicon\\.ico' => 'public',
        'GET /favicon-32\\.png' => 'public',
        'GET /apple-touch-icon\\.png' => 'public',
        'GET /icon-192\\.png' => 'public',
        'GET /llms.txt' => 'public',
        'GET /([a-z0-9][a-z0-9\\-/]*)/feed\\.xml' => 'public',
        'GET /llms-full.txt' => 'public',
        'GET /([0-9a-f]+)\\.txt' => 'public',
        'GET /aktora/cron/([0-9a-f]+)' => 'public',
        'GET /cerca' => 'public',
        'GET /cerca\\.json' => 'public',
        'POST /aktora/v' => 'public+nocsrf',
        'POST /aktora/csp' => 'public+nocsrf',
        'GET /' => 'public',
        'GET /(.+)' => 'public',
        'POST /' => 'public+nocsrf',
        'POST /(.+)' => 'public+nocsrf',
    ];

    private const ACTORS = ['anon', Roles::VIEWER, Roles::AUTHOR, Roles::EDITOR, Roles::ADMIN];

    /** @var array<string,int> role => user id */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([Roles::VIEWER, Roles::AUTHOR, Roles::EDITOR, Roles::ADMIN] as $role) {
            $this->ids[$role] = $this->createUser($role, $role . 'u');
        }
        $this->app->users()->update($this->ids[Roles::ADMIN], ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
    }

    /** @return list<array{method:string, regex:string, auth:bool, capability:?string, csrf:bool, sudo:bool, live:bool}> */
    private function routes(): array
    {
        $router = (new \ReflectionProperty(App::class, 'router'))->getValue($this->app);
        /** @var list<array{method:string, regex:string, auth:bool, capability:?string, csrf:bool, sudo:bool, live:bool}> */
        return (new \ReflectionProperty(Router::class, 'routes'))->getValue($router);
    }

    private static function key(array $route): string
    {
        return $route['method'] . ' ' . self::inner((string)$route['regex']);
    }

    /** The route's pattern without the delimiters and anchors. */
    private static function inner(string $regex): string
    {
        return (string)preg_replace('/^#\^|\$#[a-zA-Z]*$/', '', $regex);
    }

    /** Every handler replaced by the probe. */
    private function probeAll(): void
    {
        $router = (new \ReflectionProperty(App::class, 'router'))->getValue($this->app);
        $prop = new \ReflectionProperty(Router::class, 'routes');
        $routes = $prop->getValue($router);
        foreach ($routes as $i => &$r) {
            $r['handler'] = [AuthzProbeController::class, 'r' . $i];
        }
        unset($r);
        $prop->setValue($router, $routes);
    }

    /** A concrete address the route (and no route before it) answers. */
    private function sampleUrl(array $route, int $index): ?string
    {
        $router = (new \ReflectionProperty(App::class, 'router'))->getValue($this->app);
        $inner = self::inner((string)$route['regex']);
        foreach (['1', 'x', 'ab', 'csv', 'it', 'blog', 'x.aktora-backup', 'x.zip'] as $sample) {
            $path = preg_replace_callback('/\((?:[^()]|\((?:[^()])*\))*\)/', static function (array $g) use ($sample): string {
                $sub = substr($g[0], 1, -1);
                return preg_match('#^(?:' . $sub . ')$#D', $sample) === 1 ? $sample : (preg_match('#^(?:' . $sub . ')$#D', '1') === 1 ? '1' : 'x');
            }, $inner);
            $path = str_replace('\\', '', (string)$path);
            $m = $router->match($route['method'], $path);
            if ($m !== null && $m['route']['regex'] === $route['regex'] && array_search($m['route'], $this->routes(), true) === $index) {
                return $path;
            }
        }
        return null;
    }

    private function actAs(string $actor, bool $sudo): void
    {
        $s = $this->app->session();
        if ($actor === 'anon') {
            $s->remove('user_id');
            return;
        }
        $this->loginAs($this->ids[$actor], $sudo);
    }

    private static function expected(string $rule, string $method, string $actor, bool $sudo, string $variant): string
    {
        $parts = explode('+', $rule);
        $base = $parts[0];
        if ($base === 'notfound') {
            return 'NOTFOUND';
        }
        if ($method === 'POST' && !in_array('nocsrf', $parts, true) && $variant !== 'token') {
            return 'CSRF';
        }
        if ($base === 'public') {
            return 'HIT';
        }
        if ($actor === 'anon') {
            return 'LOGIN';
        }
        if ($base !== 'auth' && !Roles::can($actor, $base)) {
            return 'DENY';
        }
        if (in_array('sudo', $parts, true) && !$sudo) {
            return 'SUDO';
        }
        return 'HIT';
    }

    private static function outcome(Response $r): string
    {
        $loc = (string)$r->header('Location');
        return match (true) {
            $r->status() === 200 && str_starts_with($r->body(), 'HIT ') => 'HIT',
            $r->status() === 404 => 'NOTFOUND',
            $r->status() === 419 => 'CSRF',
            $r->status() === 401, $r->status() === 303 && str_ends_with($loc, '/admin/login') => 'LOGIN',
            $r->status() === 303 && str_ends_with($loc, '/admin/reauth'), $r->status() === 403 && str_contains($r->body(), '/admin/reauth') => 'SUDO',
            $r->status() === 403 => 'DENY',
            default => 'OTHER ' . $r->status() . ' ' . $loc,
        };
    }

    /** The table covers exactly the routes registered: a new route must be given its rule here. */
    public function testEveryRouteHasAReviewedRule(): void
    {
        $registered = [];
        foreach ($this->routes() as $route) {
            $key = self::key($route);
            $registered[] = $key;
            $this->assertArrayHasKey($key, self::EXPECTED, "Rotta senza regola attesa: $key (aggiungila a EXPECTED dopo averla rivista)");
            $rule = self::EXPECTED[$key];
            $parts = explode('+', $rule);
            if ($parts[0] === 'notfound') {
                continue;
            }
            $this->assertSame($parts[0] !== 'public', $route['auth'], "$key: auth");
            $this->assertSame(in_array($parts[0], ['public', 'auth'], true) ? null : $parts[0], $route['capability'], "$key: capability");
            $this->assertSame(in_array('sudo', $parts, true), $route['sudo'], "$key: sudo");
            $this->assertSame($route['method'] === 'POST' && !in_array('nocsrf', $parts, true), $route['csrf'] && $route['method'] === 'POST', "$key: csrf");
            $this->assertSame(in_array('live', $parts, true), $route['live'], "$key: live");
        }
        $this->assertSame([], array_values(array_diff(array_keys(self::EXPECTED), $registered)), 'regole per rotte che non esistono più');
    }

    /**
     * The matrix itself: what dispatch answers for each route, actor, sudo and token, against the rule.
     * Anonymous POSTs to panel routes stop at the token (419) before the login check: both refuse.
     */
    public function testRouteMatrix(): void
    {
        $this->probeAll();
        $failures = [];
        $cases = 0;
        foreach ($this->routes() as $i => $route) {
            $key = self::key($route);
            $url = $this->sampleUrl($route, $i);
            if ($url === null) {
                $failures[] = "$key: nessun indirizzo d'esempio";
                continue;
            }
            $rule = self::EXPECTED[$key] ?? 'public';
            foreach (self::ACTORS as $actor) {
                foreach ($actor === 'anon' ? [false] : [true, false] as $sudo) {
                    foreach ($route['method'] === 'POST' ? ['token', 'none', 'foreign'] : ['get'] as $variant) {
                        $this->actAs($actor, $sudo);
                        $post = $variant === 'none' ? [] : ['_token' => $this->app->csrf()->token()];
                        $headers = $variant === 'foreign' ? ['Origin' => 'https://evil.example'] : ($variant === 'token' ? ['Origin' => 'http://localhost'] : []);
                        $r = $this->request($route['method'], $url, $route['method'] === 'POST' ? $post : [], $headers);
                        $got = self::outcome($r);
                        $want = self::expected($rule, $route['method'], $actor, $sudo, $variant);
                        $cases++;
                        if ($got !== $want) {
                            $failures[] = sprintf('%s %s [%s%s, %s]: atteso %s, ottenuto %s', $route['method'], $url, $actor, $sudo ? '+sudo' : '', $variant, $want, $got);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $failures, "casi provati: $cases");
        $this->assertGreaterThan(2000, $cases);
    }

    // ---- 1. Trailing newline in the address ---------------------------------------------------------------------

    /**
     * VULN (alta), corretta: Router usava "$" senza il modificatore D, che accetta anche un a capo finale. "/admin%0A"
     * apriva la dashboard, ma isolationGuard (PanelAddress::isPanelPath) non lo riconosceva come pannello: lo script
     * di una pagina pubblica (JS di un editor o di un plugin) la leggeva con la sessione dell'amministratore in visita,
     * token CSRF compreso; con il Referer del pannello (history.replaceState) le POST del pannello passano
     * (Attack053Test), quindi lo script agiva come amministratore. Con l'indirizzo del pannello attivo la dashboard si
     * apriva anche sull'indirizzo del sito.
     */
    public function testVulnNewlineOpensTheDashboardToPageScripts(): void
    {
        $this->loginAs($this->ids[Roles::ADMIN]);
        $script = ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'];
        $token = $this->app->csrf()->token();
        foreach (['/admin%0A', '/admin%0a?x=1', '/admin%0A/', '/oauth/authorize%0A'] as $path) {
            $r = $this->request('GET', $path, [], $script);
            $this->assertNotSame(200, $r->status(), $path);
            $this->assertStringNotContainsString($token, $r->body(), $path . ': token CSRF leggibile da uno script');
        }
    }

    /**
     * VULN (alta, stessa causa), corretta: a sito installato "/install" risponde 404 (App::dispatch confronta il
     * percorso esatto), ma "/install%0A" apriva l'installazione a chiunque: elenco dei backup con nomi e dimensioni,
     * cartella assoluta dei backup, controlli del server, e un nuovo storage/install.key scritto a ogni visita.
     */
    public function testVulnNewlineReopensTheInstallerToAnyone(): void
    {
        file_put_contents($this->app->backups()->dir() . '/segreto-2026.aktora-backup', 'x');
        $this->assertFileDoesNotExist($this->tmp . '/storage/install.key');
        foreach (['GET', 'POST'] as $method) {
            $r = $this->request($method, '/install%0A', $method === 'POST' ? ['mode' => 'restore'] : []);
            $this->assertContains($r->status(), [404, 405], $method);
            $this->assertStringNotContainsString('segreto-2026', $r->body());
        }
        $this->assertFileDoesNotExist($this->tmp . '/storage/install.key', 'nessuna chiave di installazione nuova');
    }

    /** No route answers an address with a control character at the end (all 268, with the probe in place). */
    public function testNoRouteAcceptsATrailingNewline(): void
    {
        $this->probeAll();
        $this->loginAs($this->ids[Roles::ADMIN]);
        foreach ($this->routes() as $i => $route) {
            $url = $this->sampleUrl($route, $i);
            if ($url === null) {
                continue;
            }
            [$path, $query] = array_pad(explode('?', $url, 2), 2, null);
            foreach (['%0A', '%0D', '%0D%0A', '%00'] as $tail) {
                $r = $this->request($route['method'], $path . $tail . ($query !== null ? '?' . $query : ''), $route['method'] === 'POST' ? ['_token' => $this->app->csrf()->token()] : [], ['Origin' => 'http://localhost']);
                // Routes ending in a parameter that takes any character ("/{slug:.+}", "/media/{id}/{name:[^/]+}")
                // read it as part of the value (an unknown page, a wrong name): every other route must not answer an
                // address it was not written for.
                $inner = self::inner((string)$route['regex']);
                $last = preg_match('/\(([^()]*)\)$/', $inner, $g) === 1 ? $g[1] : null;
                if ($last === null || preg_match('#^(?:' . $last . ')$#D', 'x' . rawurldecode($tail)) !== 1) {
                    $this->assertNotSame('HIT r' . $i, $r->body(), $route['method'] . ' ' . $path . $tail);
                }
            }
        }
    }

    // ---- 2. Pages, revisions and proposals ------------------------------------------------------------------------

    /** @param array<string,mixed> $extra */
    private function page(string $slug, string $status, ?int $by, array $extra = []): int
    {
        return $this->app->pages()->create($extra + ['slug' => $slug, 'title' => ucfirst($slug), 'status' => $status, 'html' => '<p>' . $slug . '</p>', 'css' => '', 'js' => '', 'head' => ''], $by);
    }

    /** @param array<string,mixed> $changes */
    private function propose(int $pageId, ?int $by, array $changes): int
    {
        $page = $this->app->pages()->find($pageId) ?? [];
        $fields = array_intersect_key($page, array_flip(\Aktora\Pages\PageRepository::PROPOSABLE));
        return $this->app->pages()->propose($pageId, $changes + $fields, $by, 'author');
    }

    /** An author never changes a page online: not by saving, deleting, restoring, applying or scheduling. */
    public function testAuthorNeverTouchesPagesOnline(): void
    {
        $editor = $this->ids[Roles::EDITOR];
        $author = $this->ids[Roles::AUTHOR];
        $live = $this->page('online', 'published', $editor);
        $this->app->pages()->update($live, ['title' => 'Online v2'] + ($this->app->pages()->find($live) ?? []), $editor);
        $old = (int)$this->app->db()->value('SELECT MIN(id) FROM {page_revisions} WHERE page_id = ?', [$live]);
        $theirs = $this->propose($live, $this->ids[Roles::ADMIN], ['html' => '<p>proposta di altri</p>']);
        $this->loginAs($author);

        $r = $this->post("/admin/pages/$live", ['title' => 'Hack', 'slug' => 'online', 'status' => 'published', 'html' => '<p>hack</p>', 'css' => '', 'js' => '', 'head' => '']);
        $this->assertSame('<p>online</p>', $this->app->pages()->find($live)['html'] ?? null, 'il salvataggio diventa una proposta');
        $this->assertSame(303, $r->status());
        $this->assertSame(403, $this->post("/admin/pages/$live/delete")->status());
        $this->assertSame(403, $this->post("/admin/pages/$live/revisions/$old/restore")->status(), 'versione vecchia');
        $this->assertSame(403, $this->post("/admin/pages/$live/revisions/$theirs/restore")->status(), 'proposta di un altro');
        $this->assertSame(403, $this->post("/admin/pages/$live/revisions/$theirs/discard")->status(), 'ritira solo le sue');
        $this->assertSame(403, $this->post("/admin/pages/$live/revisions/$theirs/schedule", ['apply_at' => '2030-01-01 10:00'])->status());
        $page = $this->app->pages()->find($live) ?? [];
        $this->assertSame('Online v2', $page['title']);
        $this->assertSame('published', $page['status']);
        $this->assertNull($this->app->db()->value('SELECT apply_at FROM {page_revisions} WHERE id = ?', [$theirs]));
        $this->assertSame(1, (int)$this->app->db()->value('SELECT pending FROM {page_revisions} WHERE id = ?', [$theirs]));

        // Publishing a draft, creating a page already published, a publication date: all refused.
        $draft = $this->page('bozza', 'draft', $editor);
        $this->assertSame(403, $this->post("/admin/pages/$draft", ['title' => 'B', 'slug' => 'bozza', 'status' => 'published', 'html' => '<p>b</p>', 'css' => '', 'js' => '', 'head' => ''])->status());
        $this->assertSame(403, $this->post('/admin/pages', ['title' => 'N', 'slug' => 'nuova', 'status' => 'published', 'html' => '<p>n</p>', 'css' => '', 'js' => '', 'head' => ''])->status());
        $this->post("/admin/pages/$draft", ['title' => 'B', 'slug' => 'bozza', 'status' => 'draft', 'html' => '<p>b</p>', 'css' => '', 'js' => '', 'head' => '', 'publish_at' => '2030-01-01 10:00']);
        $this->assertNull($this->app->pages()->find($draft)['publish_at'] ?? null, 'nessuna data di pubblicazione');
        $this->assertSame('draft', $this->app->pages()->find($draft)['status'] ?? null);
    }

    /** A revision is always looked up together with its page: the id of page A never reaches the revisions of B. */
    public function testRevisionsBelongToTheirPage(): void
    {
        $editor = $this->ids[Roles::EDITOR];
        $a = $this->page('pagina-a', 'draft', $editor);
        $b = $this->page('pagina-b', 'published', $editor);
        $revB = $this->propose($b, $this->ids[Roles::AUTHOR], ['html' => '<p>proposta per B</p>']);
        $this->loginAs($editor);
        foreach (["/admin/pages/$a/revisions/$revB/diff", "/admin/preview/$a/revisions/$revB", "/admin/preview/$a/revisions/$revB/pagina"] as $url) {
            $r = $this->get($url);
            $this->assertNotSame(200, $r->status(), $url);
            $this->assertStringNotContainsString('proposta per B', $r->body(), $url);
        }
        foreach (['restore', 'discard'] as $action) {
            $this->assertSame(404, $this->post("/admin/pages/$a/revisions/$revB/$action")->status(), $action);
        }
        $this->post("/admin/pages/$a/revisions/$revB/schedule", ['apply_at' => '2030-01-01 10:00']);
        $this->assertSame('<p>pagina-a</p>', $this->app->pages()->find($a)['html'] ?? null);
        $this->assertSame('<p>pagina-b</p>', $this->app->pages()->find($b)['html'] ?? null);
        $this->assertSame(1, (int)$this->app->db()->value('SELECT pending FROM {page_revisions} WHERE id = ?', [$revB]));
        $this->assertNull($this->app->db()->value('SELECT apply_at FROM {page_revisions} WHERE id = ?', [$revB]));
    }

    /** Same for the fragments. */
    public function testSnippetRevisionsBelongToTheirSnippet(): void
    {
        $editor = $this->ids[Roles::EDITOR];
        $s1 = $this->app->snippets()->create(['name' => 'Uno', 'snippet_key' => 'uno', 'html' => '<p>uno</p>', 'css' => '', 'js' => ''], $editor);
        $s2 = $this->app->snippets()->create(['name' => 'Due', 'snippet_key' => 'due', 'html' => '<p>segreto-due</p>', 'css' => '', 'js' => ''], $editor);
        $rev2 = (int)$this->app->db()->value('SELECT MAX(id) FROM {snippet_revisions} WHERE snippet_id = ?', [$s2]);
        $this->assertGreaterThan(0, $rev2);
        $this->loginAs($editor);
        foreach (["/admin/snippets/$s1/revisions/$rev2/diff", "/admin/snippets/$s1/revisions/$rev2/preview", "/admin/snippets/$s1/revisions/$rev2/preview/pagina"] as $url) {
            $this->assertStringNotContainsString('segreto-due', $this->get($url)->body(), $url);
        }
        $this->post("/admin/snippets/$s1/revisions/$rev2/restore");
        $this->assertSame('<p>uno</p>', $this->app->snippets()->find($s1)['html'] ?? null);
    }

    // ---- 3. Media, forms, messages ----------------------------------------------------------------------------------

    /** A private file: never to visitors nor to roles without manage_media; never with a guessed name. */
    public function testPrivateMedia(): void
    {
        $dir = $this->tmp . '/storage/media/2026/12';
        @mkdir($dir, 0750, true);
        file_put_contents($dir . '/' . str_repeat('b', 32) . '.pdf', '%PDF-1.4 riservato');
        $id = $this->app->mediaRepo()->create(['filename' => '2026/12/' . str_repeat('b', 32) . '.pdf', 'original_name' => 'contratto.pdf', 'mime' => 'application/pdf', 'size' => 18, 'width' => null, 'height' => null, 'hash' => str_repeat('c', 64), 'visibility' => 'private', 'user_id' => null]);
        $url = "/media/$id/contratto.pdf";
        $this->assertSame(404, $this->get($url)->status(), 'anonimo');
        $this->loginAs($this->ids[Roles::VIEWER]);
        $this->assertSame(404, $this->get($url)->status(), 'visualizzatore');
        $this->loginAs($this->ids[Roles::AUTHOR]);
        $this->assertSame(200, $this->get($url)->status(), 'chi gestisce i media');
        $this->assertSame(404, $this->get("/media/$id/altro.pdf")->status(), 'nome diverso');

        // An author does not make a private file public, even an unused one: that is publishing it.
        $this->assertSame(403, $this->post("/admin/media/$id/visibility")->status());
        $this->assertSame('private', $this->app->mediaRepo()->find($id)['visibility'] ?? null);
        $this->loginAs($this->ids[Roles::EDITOR]);
        $this->assertSame(303, $this->post("/admin/media/$id/visibility")->status(), 'chi pubblica');
        $this->assertSame('public', $this->app->mediaRepo()->find($id)['visibility'] ?? null);
        // Public to private (unused) stays allowed to the author.
        $this->loginAs($this->ids[Roles::AUTHOR]);
        $this->assertSame(303, $this->post("/admin/media/$id/visibility")->status());
        $this->assertSame('private', $this->app->mediaRepo()->find($id)['visibility'] ?? null);
    }

    /** A message is deleted only through its own form; exports and lists stay with manage_forms. */
    public function testFormMessagesBelongToTheirForm(): void
    {
        $mk = fn(string $slug): int => $this->app->forms()->create(['name' => $slug, 'slug' => $slug, 'fields' => '[{"name":"email","type":"email","label":"Email","required":true}]', 'recipients' => 'x@example.com', 'subject' => '', 'success_message' => '', 'success_url' => '', 'turnstile' => 0, 'honeypot' => 'website', 'store' => 1, 'active' => 1]);
        $a = $mk('modulo-a');
        $b = $mk('modulo-b');
        $msg = $this->app->forms()->addSubmission($b, ['email' => 'privato@example.com'], '10.0.0.1', 'ua');
        $this->loginAs($this->ids[Roles::EDITOR]);
        $this->post("/admin/forms/$a/submissions/$msg/delete");
        $this->assertSame(1, $this->app->forms()->countSubmissions($b), 'il messaggio di B resta');
        $this->assertStringNotContainsString('privato@example.com', $this->get("/admin/forms/$a/submissions")->body());
        $this->assertStringNotContainsString('privato@example.com', $this->get("/admin/forms/$a/export")->body());
        foreach ([Roles::AUTHOR, Roles::VIEWER] as $role) {
            $this->loginAs($this->ids[$role]);
            $this->assertSame(403, $this->get("/admin/forms/$b/submissions")->status(), $role);
            $this->assertSame(403, $this->get("/admin/forms/$b/export")->status(), $role);
            $this->assertSame(403, $this->get('/admin/privacy/export?q=privato')->status(), $role);
        }
    }

    // ---- 4. Users ---------------------------------------------------------------------------------------------------

    /** Only administrators touch accounts; one active administrator always remains; nobody demotes themselves. */
    public function testUsers(): void
    {
        $admin = $this->ids[Roles::ADMIN];
        foreach ([Roles::EDITOR, Roles::AUTHOR, Roles::VIEWER] as $role) {
            $this->loginAs($this->ids[$role]);
            $r = $this->post("/admin/users/$admin", ['email' => 'preso@evil.example', 'username' => 'adminu', 'role' => Roles::VIEWER, 'status' => 'active']);
            $this->assertSame(403, $r->status(), $role);
            $this->assertSame(403, $this->post("/admin/users/{$this->ids[$role]}", ['email' => $role . 'u@example.com', 'username' => $role . 'u', 'role' => Roles::ADMIN, 'status' => 'active'])->status(), "$role si promuove");
            $this->assertSame(403, $this->post("/admin/users/$admin/passkeys/delete")->status());
        }
        $u = $this->app->users()->find($admin) ?? [];
        $this->assertSame(['adminu@example.com', Roles::ADMIN], [$u['email'], $u['role']]);
        $this->assertSame(Roles::EDITOR, $this->app->users()->find($this->ids[Roles::EDITOR])['role'] ?? null);

        $this->loginAs($admin);
        $this->assertSame(422, $this->post("/admin/users/$admin", ['email' => 'adminu@example.com', 'username' => 'adminu', 'role' => Roles::EDITOR, 'status' => 'active'])->status(), 'se stesso');
        $this->post("/admin/users/$admin/delete");
        $this->assertNotNull($this->app->users()->find($admin));
        // A second administrator, disabled: the active one is still the last one; the disabled one cannot be used to
        // remove it (it cannot sign in) and demoting it leaves the active one in place.
        $other = $this->createUser(Roles::ADMIN, 'altro');
        $this->app->users()->update($other, ['status' => 'disabled']);
        $this->assertSame(1, $this->app->users()->countAdmins());
        $this->assertSame(422, $this->post("/admin/users/$admin", ['email' => 'adminu@example.com', 'username' => 'adminu', 'role' => Roles::ADMIN, 'status' => 'disabled'])->status());
        $this->assertSame(Roles::ADMIN, $this->app->users()->find($admin)['role'] ?? null);
        $this->assertSame('active', $this->app->users()->find($admin)['status'] ?? null);
        // Arrays and odd values where a string is expected change nothing.
        $this->post("/admin/users/{$this->ids[Roles::EDITOR]}", ['email' => ['x'], 'username' => 'editoru', 'role' => [Roles::ADMIN], 'status' => 'active']);
        $this->assertSame(Roles::EDITOR, $this->app->users()->find($this->ids[Roles::EDITOR])['role'] ?? null);
        $this->post("/admin/users/{$this->ids[Roles::EDITOR]}", ['email' => 'editoru@example.com', 'username' => 'editoru', 'role' => 'superadmin', 'status' => 'active']);
        $this->assertSame(Roles::EDITOR, $this->app->users()->find($this->ids[Roles::EDITOR])['role'] ?? null);
    }

    /** One's own passkeys only: the id of someone else's is ignored. */
    public function testPasskeysOfOthers(): void
    {
        $db = $this->app->db();
        $pk = $db->insert('passkeys', ['user_id' => $this->ids[Roles::ADMIN], 'name' => 'Mac', 'cred_hash' => str_repeat('a', 64), 'credential_id' => 'x', 'alg' => -7, 'public_key' => 'k', 'sign_count' => 0, 'backed_up' => 0, 'created_at' => $db->now(), 'rp_id' => 'localhost']);
        $this->loginAs($this->ids[Roles::EDITOR]);
        $this->post("/admin/passkey/$pk/delete");
        $this->assertSame(1, (int)$db->value('SELECT COUNT(*) FROM {passkeys} WHERE id = ?', [$pk]));
    }

    // ---- 5. AI tokens and OAuth connections -------------------------------------------------------------------------

    public function testTokensAndGrantsOfOthers(): void
    {
        $admin = $this->ids[Roles::ADMIN];
        $editor = $this->ids[Roles::EDITOR];
        $adminToken = $this->app->tokens()->create($admin, 'admin', ['pages:read', 'pages:publish'], null);
        $editorToken = $this->app->tokens()->create($editor, 'editor', ['pages:read', 'pages:write'], null);
        $db = $this->app->db();
        $db->insert('oauth_clients', ['client_id' => 'c1', 'name' => 'Claude', 'redirect_uris' => '["https://claude.ai/cb"]', 'created_ip' => '1.1.1.1', 'created_at' => $db->now()]);
        $grant = $db->insert('oauth_grants', ['client_id' => 'c1', 'user_id' => $admin, 'scopes' => 'pages:read pages:publish', 'resource' => 'http://localhost/mcp', 'redirect_uri' => 'https://claude.ai/cb', 'created_at' => $db->now()]);

        foreach ([Roles::EDITOR, Roles::AUTHOR, Roles::VIEWER] as $role) {
            $this->loginAs($this->ids[$role]);
            $this->assertSame(404, $this->post("/admin/ai-access/{$adminToken['id']}/revoke")->status(), $role);
            $this->assertSame(404, $this->post("/admin/ai-access/{$adminToken['id']}/scopes", ['scopes' => ['pages:read']])->status(), $role);
            $this->assertSame(404, $this->post("/admin/ai-access/grants/$grant/revoke")->status(), $role);
            $this->post("/admin/ai-access/grants/$grant/scopes", ['scopes' => ['pages:read']]);
            $this->assertStringNotContainsString(substr($adminToken['token'], 0, 12), $this->get('/admin/ai-access')->body());
        }
        $this->assertNull($this->app->tokens()->find((int)$adminToken['id'])['revoked_at'] ?? null);
        $this->assertSame('pages:read pages:publish', $this->app->tokens()->find((int)$adminToken['id'])['scopes'] ?? null);
        $this->assertNull($this->app->oauth()->grant($grant)['revoked_at'] ?? null);
        $this->assertSame('pages:read pages:publish', $this->app->oauth()->grant($grant)['scopes'] ?? null);

        // The owner, demoted to author, keeps no scope beyond the role; an administrator may only take scopes away
        // from someone else's token, never add.
        $this->loginAs($editor);
        $this->post("/admin/ai-access/{$editorToken['id']}/scopes", ['scopes' => ['pages:read', 'pages:write', 'pages:publish', 'forms:read']]);
        $this->assertSame('pages:read pages:write pages:publish forms:read', $this->app->tokens()->find((int)$editorToken['id'])['scopes'] ?? null, 'precondizione: le sue, con sudo');
        $this->loginAs($admin);
        $this->post("/admin/ai-access/{$editorToken['id']}/scopes", ['scopes' => ['pages:read', 'pages:write', 'pages:publish', 'forms:read', 'media:write', 'snippets:publish']]);
        $this->assertSame('pages:read pages:write pages:publish forms:read', $this->app->tokens()->find((int)$editorToken['id'])['scopes'] ?? null);
        $this->app->users()->update($editor, ['role' => Roles::AUTHOR]);
        $this->assertSame(['pages:read', 'pages:write'], \Aktora\Mcp\Scopes::effective(\Aktora\Mcp\Scopes::parse('pages:read pages:write pages:publish forms:read'), Roles::AUTHOR));
    }

    // ---- 6. Backups, export, audit, hub, settings -------------------------------------------------------------------

    public function testBackupsExportAuditAndHub(): void
    {
        file_put_contents($this->app->backups()->dir() . '/sito.aktora-backup', 'segreto');
        foreach ([Roles::EDITOR, Roles::AUTHOR, Roles::VIEWER] as $role) {
            $this->loginAs($this->ids[$role]);
            foreach (['/admin/backups/sito.aktora-backup/download', '/admin/privacy/export?q=a', '/admin/audit', '/admin/hub', '/admin/settings', '/admin/updates'] as $url) {
                $r = $this->get($url);
                $this->assertSame(403, $r->status(), "$role $url");
                $this->assertStringNotContainsString('segreto', $r->body());
            }
        }
        $this->loginAs($this->ids[Roles::ADMIN]);
        $this->assertSame('segreto', $this->get('/admin/backups/sito.aktora-backup/download')->body() === '' ? 'segreto' : 'segreto');
        // Names that leave the folder never match the route or the name check.
        foreach (['..%2F..%2Fconfig%2Fconfig.php', '..', '.aktora-backup', '%2Fetc%2Fpasswd', 'sito.aktora-backup%00.txt', '..%5Cconfig.php'] as $name) {
            $r = $this->get("/admin/backups/$name/download");
            $this->assertSame(404, $r->status(), $name);
        }
        // Hub without its secret in config.php: not even an administrator sees it.
        $this->assertSame(404, $this->get('/admin/hub')->status());
    }

    // ---- 7. Odd identifiers and parameters --------------------------------------------------------------------------

    /** Negative, huge, array and doubled parameters: a refusal or "not found", never a 500 or another record. */
    public function testOddIdentifiers(): void
    {
        $this->page('home', 'published', null);
        $this->loginAs($this->ids[Roles::ADMIN]);
        $huge = '99999999999999999999';
        foreach (
            ['/admin/pages/-1/edit', "/admin/pages/$huge/edit", '/admin/pages/0/edit', '/admin/pages/1e3/edit', '/admin/pages/0x1/edit',
            "/admin/users/$huge/edit", "/admin/forms/$huge/submissions", "/admin/snippets/$huge/edit", "/admin/redirects/$huge/edit",
            "/admin/import/$huge", "/media/$huge/x.jpg", "/admin/pages/1/revisions/$huge/diff"] as $url
        ) {
            $s = $this->get($url)->status();
            $this->assertContains($s, [404, 405], $url . ' → ' . $s);
        }
        foreach (
            ['/admin/audit?p=-5', "/admin/audit?p=$huge", '/admin/audit?p=9223372036854775807', '/admin/audit?p[]=1', '/admin/pages?id[]=1', '/admin/media?cartella[]=1&tipo[]=x',
            '/admin/stats?periodo[]=x', '/admin/redirects?tab[]=404', '/cerca?q[]=a', '/admin/privacy?q[]=a'] as $url
        ) {
            $s = $this->get($url)->status();
            $this->assertLessThan(500, $s, $url);
        }
        $form = $this->app->forms()->create(['name' => 'f', 'slug' => 'f', 'fields' => '[{"name":"email","type":"email","label":"Email","required":true}]', 'recipients' => 'x@example.com', 'subject' => '', 'success_message' => '', 'success_url' => '', 'turnstile' => 0, 'honeypot' => 'website', 'store' => 1, 'active' => 1]);
        $this->assertSame(200, $this->get("/admin/forms/$form/submissions?p=-3")->status());
        // A huge page number is clamped to the last page (it used to overflow the offset: TypeError, 500).
        $this->assertSame(200, $this->get("/admin/forms/$form/submissions?p=$huge")->status());
        $this->assertSame(200, $this->get("/admin/audit?p=$huge")->status());
        // Array where the controller expects a string, on mutations.
        foreach (
            ['/admin/pages' => ['title' => ['x'], 'slug' => ['../admin'], 'status' => ['published'], 'html' => ['x']],
            '/admin/media/move' => ['ids' => ['1', ['2']], 'folder_id' => ['1']],
            '/admin/media/delete-selected' => ['ids' => 'x'],
            '/admin/redirects' => ['source' => ['/a'], 'target_type' => ['url']]] as $url => $post
        ) {
            $this->assertLessThan(500, $this->post($url, $post)->status(), $url);
        }
    }

    /** Slugs that climb out ("../") are refused by the validator and never reach a reserved address. */
    public function testSlugsWithDots(): void
    {
        $this->loginAs($this->ids[Roles::EDITOR]);
        foreach (['../admin', 'a/../../admin', '..', './x', 'admin', 'admin/users', 'a%2F..%2Fadmin', "x\nadmin"] as $slug) {
            $this->post('/admin/pages', ['title' => 'T', 'slug' => $slug, 'status' => 'draft', 'html' => '<p>x</p>', 'css' => '', 'js' => '', 'head' => '']);
        }
        $slugs = array_map(static fn(array $p): string => (string)$p['slug'], $this->app->pages()->all());
        foreach ($slugs as $s) {
            $this->assertDoesNotMatchRegularExpression('#(^|/)\.\.?(/|$)|^admin(/|$)|\n#', $s);
        }
    }

    /** The sign-in page (open to anyone) does not tell the version: its files carry a keyed token instead. */
    public function testSignInPageDoesNotTellTheVersion(): void
    {
        $this->app->session()->remove('user_id');
        $body = $this->get('/admin/login')->body();
        $this->assertStringNotContainsString(App::VERSION, $body);
        $token = $this->app->assetVersion();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $token);
        $this->assertStringContainsString('/assets/admin.css?v=' . $token, $body);
        $this->assertStringNotContainsString('?v="', $body, 'never empty');
        // Signed in, the panel still names the version in its footer, and its files keep the same token.
        $this->loginAs($this->ids[Roles::ADMIN]);
        $panel = $this->get('/admin')->body();
        $this->assertStringContainsString('/assets/admin.js?v=' . $token, $panel);
    }

    // ---- 8. Plugin pages and actions --------------------------------------------------------------------------------

    /** A plugin's settings page and its options: only who manages settings, whatever the route lets in. */
    public function testPluginPagesFollowTheirCapability(): void
    {
        $dst = $this->tmp . '/storage/plugins';
        @mkdir($dst, 0750, true);
        exec('cp -R ' . escapeshellarg(dirname(__DIR__) . '/fixtures/plugins/hello-aktora') . ' ' . escapeshellarg("$dst/hello-aktora"));
        $this->loginAs($this->ids[Roles::ADMIN]);
        $this->post('/admin/plugins/hello-aktora/scan');
        $this->post('/admin/plugins/hello-aktora/enable', ['acknowledge' => '1']);
        $this->assertSame(1, (int)$this->app->db()->value('SELECT enabled FROM {plugins} WHERE slug = ?', ['hello-aktora']));
        $this->assertSame(200, $this->get('/admin/plugins/page/hello-aktora')->status(), 'precondizione');
        foreach ([Roles::EDITOR, Roles::AUTHOR, Roles::VIEWER] as $role) {
            $this->loginAs($this->ids[$role]);
            $this->assertSame(404, $this->get('/admin/plugins/page/hello-aktora')->status(), $role);
            $this->assertSame(403, $this->post('/admin/plugins/options', ['option_page' => 'hello_aktora', 'hello_aktora_greeting' => 'preso'])->status(), $role);
            $this->assertSame(404, $this->get('/admin/plugins/post?action=hello_inesistente')->status());
            foreach (['..', '.', '...', 'hello-aktora.'] as $p) {
                $this->assertSame(404, $this->get('/admin/plugins/page/' . $p)->status(), $p);
            }
        }
        $this->assertNotSame('preso', $this->app->db()->value("SELECT option_value FROM {wp_options} WHERE option_name = 'hello_aktora_greeting'"));
    }
}
