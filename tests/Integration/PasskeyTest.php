<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Auth\WebAuthn\Cbor;
use Aktora\Auth\WebAuthn\WebAuthn;
use Aktora\Auth\WebAuthn\WebAuthnException;
use Aktora\Core\Response;
use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;
use Aktora\Core\Brand;

/** Passkeys with a software authenticator: real keys (ES256, EdDSA, RS256), real signatures, and the attacks. */
final class PasskeyTest extends AppTestCase
{
    private const ORIGIN = 'http://localhost';

    // ---- a tiny authenticator ---------------------------------------------------------------------------------

    private static function cbor(mixed $v): string
    {
        $head = static function (int $major, int $n): string {
            return match (true) {
                $n < 24 => chr(($major << 5) | $n),
                $n < 256 => chr(($major << 5) | 24) . chr($n),
                $n < 65536 => chr(($major << 5) | 25) . pack('n', $n),
                default => chr(($major << 5) | 26) . pack('N', $n),
            };
        };
        if (is_int($v)) {
            return $v >= 0 ? $head(0, $v) : $head(1, -1 - $v);
        }
        if ($v instanceof \Aktora\Auth\WebAuthn\CborBytes) {
            return $head(2, strlen($v->bytes)) . $v->bytes;
        }
        if (is_string($v)) {
            return $head(3, strlen($v)) . $v;
        }
        if (is_array($v)) {
            $out = $head(5, count($v));
            foreach ($v as $k => $item) {
                $out .= self::cbor($k) . self::cbor($item);
            }
            return $out;
        }
        throw new \LogicException('cbor');
    }

    private static function b(string $bytes): \Aktora\Auth\WebAuthn\CborBytes
    {
        return new \Aktora\Auth\WebAuthn\CborBytes($bytes);
    }

    /** @return array{kind:string, private:mixed, cose:array<int,mixed>, id:string, handle:string, count:int} */
    private function device(string $kind = 'es256'): array
    {
        if ($kind === 'eddsa') {
            $pair = sodium_crypto_sign_keypair();
            $cose = [1 => 1, 3 => -8, -1 => 6, -2 => self::b(sodium_crypto_sign_publickey($pair))];
            $private = sodium_crypto_sign_secretkey($pair);
        } elseif ($kind === 'rs256') {
            $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            $d = openssl_pkey_get_details($private)['rsa'];
            $cose = [1 => 3, 3 => -257, -1 => self::b($d['n']), -2 => self::b($d['e'])];
        } else {
            $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $d = openssl_pkey_get_details($private)['ec'];
            $cose = [1 => 2, 3 => -7, -1 => 1, -2 => self::b(str_pad($d['x'], 32, "\0", STR_PAD_LEFT)), -3 => self::b(str_pad($d['y'], 32, "\0", STR_PAD_LEFT))];
        }
        return ['kind' => $kind, 'private' => $private, 'cose' => $cose, 'id' => random_bytes(32), 'handle' => '', 'count' => 0];
    }

    private function sign(array $dev, string $data): string
    {
        if ($dev['kind'] === 'eddsa') {
            return sodium_crypto_sign_detached($data, $dev['private']);
        }
        openssl_sign($data, $sig, $dev['private'], OPENSSL_ALGO_SHA256);
        return $sig;
    }

    /** @return array<string,mixed> */
    private function json(Response $r): array
    {
        return (array)json_decode($r->body(), true);
    }

    /**
     * Registers $dev through the panel (the user is logged in); $tweak changes what the "browser" sends.
     * @param array<string,mixed> $tweak
     */
    private function register(array &$dev, array $tweak = []): Response
    {
        $o = $this->json($this->request('POST', '/admin/passkey/options', ['_token' => $this->app->csrf()->token()], ['Origin' => self::ORIGIN, 'X-Aktora-Step' => '1']))['options'];
        $dev['handle'] = $o['user']['id'];
        $client = json_encode(['type' => $tweak['type'] ?? 'webauthn.create', 'challenge' => $tweak['challenge'] ?? $o['challenge'], 'origin' => $tweak['origin'] ?? self::ORIGIN, 'crossOrigin' => false]);
        $flags = $tweak['flags'] ?? 0x45;
        $auth = hash('sha256', $tweak['rp'] ?? 'localhost', true) . chr($flags) . pack('N', 0) . str_repeat("\0", 16)
            . pack('n', strlen($dev['id'])) . $dev['id'] . self::cbor($dev['cose']);
        $att = self::cbor(['fmt' => 'none', 'attStmt' => [], 'authData' => self::b($auth)]);
        return $this->request('POST', '/admin/passkey', ['_token' => $this->app->csrf()->token(), 'clientDataJSON' => WebAuthn::b64url((string)$client),
            'attestationObject' => WebAuthn::b64url($att), 'name' => $tweak['name'] ?? 'Telefono'], ['Origin' => self::ORIGIN, 'X-Aktora-Step' => '1']);
    }

    /**
     * Signs in (or confirms) with $dev; $tweak changes what the "browser" sends.
     * @param array<string,mixed> $tweak
     */
    private function use(array &$dev, string $purpose = 'login', array $tweak = []): Response
    {
        $base = $purpose === 'login' ? '/admin/login/passkey' : '/admin/reauth/passkey';
        $o = $this->json($this->request('POST', $base . '/options', ['_token' => $this->app->csrf()->token()], ['Origin' => self::ORIGIN]))['options'];
        $client = (string)json_encode(['type' => 'webauthn.get', 'challenge' => $tweak['challenge'] ?? $o['challenge'], 'origin' => $tweak['origin'] ?? self::ORIGIN]);
        $dev['count'] = $tweak['count'] ?? $dev['count'] + 1;
        $auth = hash('sha256', $tweak['rp'] ?? 'localhost', true) . chr($tweak['flags'] ?? 0x05) . pack('N', $dev['count']);
        $sig = $this->sign($dev, $auth . hash('sha256', $client, true));
        return $this->request('POST', $base, ['_token' => $this->app->csrf()->token(), 'id' => WebAuthn::b64url($dev['id']), 'clientDataJSON' => WebAuthn::b64url($client),
            'authenticatorData' => WebAuthn::b64url($auth), 'signature' => WebAuthn::b64url($tweak['signature'] ?? $sig), 'userHandle' => $tweak['handle'] ?? $dev['handle']], ['Origin' => self::ORIGIN]);
    }

    private function editor(string $name = 'editor'): int
    {
        $id = $this->createUser(Roles::EDITOR, $name);
        $this->loginAs($id);
        return $id;
    }

    // ---- the tests ---------------------------------------------------------------------------------------------

    public function testAddSignInAndConfirmWithEveryAlgorithm(): void
    {
        foreach (['es256', 'eddsa', 'rs256'] as $i => $kind) {
            $userId = $this->editor('utente' . $i);
            $dev = $this->device($kind);
            $r = $this->register($dev);
            $this->assertTrue($this->json($r)['ok'] ?? false, $kind . ': ' . $r->body());
            $this->assertSame(1, $this->app->passkeys()->count($userId));

            $this->logout();
            $r = $this->use($dev);
            $this->assertTrue($this->json($r)['ok'] ?? false, $kind . ': ' . $r->body());
            $this->assertSame($userId, $this->app->auth()->user()['id'] ?? null, 'signed in with the passkey alone');

            $this->app->session()->set('sudo_until', 0);
            $this->assertTrue($this->json($this->use($dev, 'confirm'))['ok'] ?? false);
            $this->assertTrue($this->app->auth()->hasSudo(), 'the password confirmed with the passkey');
            $this->logout();
        }
        $this->assertSame(3, (int)$this->app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'passkey.added'"));
    }

    public function testAttacksOnRegistration(): void
    {
        $this->editor();
        foreach (
            [
            'another origin' => ['origin' => 'https://evil.example'],
            'another site' => ['rp' => 'evil.example'],
            'not a creation' => ['type' => 'webauthn.get'],
            'no fingerprint or PIN' => ['flags' => 0x41],
            'another challenge' => ['challenge' => WebAuthn::b64url(random_bytes(32))],
            ] as $case => $tweak
        ) {
            $dev = $this->device();
            $r = $this->register($dev, $tweak);
            $this->assertSame(422, $r->status(), $case . ': ' . $r->body());
        }
        $this->assertSame(0, (int)$this->app->db()->value('SELECT COUNT(*) FROM {passkeys}'));

        // The challenge is used once, even after a failure.
        $dev = $this->device();
        $this->assertTrue($this->json($this->register($dev, ['name' => "Mac\u{202E}<b>"]))['ok'] ?? false);
        $this->assertSame('Mac<b>', $this->app->db()->value('SELECT name FROM {passkeys}'), 'invisible characters out (HTML is escaped when shown)');
        $again = $this->register($dev);
        $this->assertSame(422, $again->status(), 'the same passkey twice');

        // Without a fresh password confirmation, adding is refused.
        $this->app->session()->set('sudo_until', 0);
        $r = $this->request('POST', '/admin/passkey/options', ['_token' => $this->app->csrf()->token()], ['Origin' => self::ORIGIN, 'X-Aktora-Step' => '1']);
        $this->assertSame(403, $r->status());
        $this->assertSame('reauth', $this->json($r)['status'] ?? null);
    }

    public function testAttacksOnSignIn(): void
    {
        $userId = $this->editor();
        $dev = $this->device();
        $this->register($dev);
        $this->logout();
        foreach (
            [
            'another origin' => ['origin' => 'https://evil.example'],
            'another site' => ['rp' => 'evil.example'],
            'no fingerprint or PIN' => ['flags' => 0x01],
            'a forged signature' => ['signature' => str_repeat("\1", 70)],
            'an old challenge' => ['challenge' => WebAuthn::b64url(random_bytes(32))],
            'another user handle' => ['handle' => WebAuthn::b64url(random_bytes(32))],
            ] as $case => $tweak
        ) {
            $r = $this->use($dev, 'login', $tweak);
            $this->assertSame(401, $r->status(), $case . ': ' . $r->body());
            $this->assertNull($this->app->auth()->user(), $case);
        }
        // A copied key: the counter does not grow.
        $this->assertTrue($this->json($this->use($dev, 'login', ['count' => 50]))['ok'] ?? false);
        $this->logout();
        $this->assertSame(401, $this->use($dev, 'login', ['count' => 50])->status(), 'same counter again');
        $this->assertSame(401, $this->use($dev, 'login', ['count' => 10])->status(), 'counter going back');

        // An unknown passkey; another user's passkey to confirm.
        $stranger = $this->device();
        $this->assertSame(401, $this->use($stranger)->status());
        $this->editor('altro');
        $this->assertSame(401, $this->use($dev, 'confirm', ['count' => 60])->status(), 'a passkey of someone else does not confirm');
        $this->assertFalse($this->app->auth()->hasSudo() && (int)$this->app->session()->get('sudo_until', 0) > time() + 400);

        $this->assertSame(419, $this->request('POST', '/admin/login/passkey', ['id' => 'x'], ['Origin' => 'https://evil.example'])->status(), 'not from another site');
        $this->assertGreaterThan(0, (int)$this->app->db()->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'passkey.failed' AND user_id = ?", [$userId]));
    }

    public function testRequiredForAdministrators(): void
    {
        $config = $this->app->config();
        $config['security']['require_passkey_roles'] = ['admin'];
        $this->app = $this->makeApp($config);
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        $r = $this->get('/admin/pages');
        $this->assertSame(303, $r->status());
        $this->assertStringEndsWith('/admin/passkey/setup', (string)$r->header('Location'));
        // An update must always be able to finish, passkey or not (only the update pages answer during it).
        $this->assertSame(200, $this->get('/admin/updates')->status());
        $this->assertNotSame(303, $this->request('POST', '/admin/updates/step', ['_token' => $this->app->csrf()->token()], ['Origin' => 'http://localhost', 'X-Aktora-Step' => '1'])->status());
        $setup = $this->get('/admin/passkey/setup')->body();
        $this->assertStringContainsString('Il tuo ruolo richiede una', $setup);
        $this->assertStringContainsString('data-passkey-create', $setup);

        $dev = $this->device();
        $this->assertTrue($this->json($this->register($dev))['ok'] ?? false);
        $this->assertSame(200, $this->get('/admin/pages')->status(), 'with a passkey the panel opens');
        $profile = $this->get('/admin/profile')->body();
        $this->assertStringContainsString('Telefono', $profile);

        // The last one cannot be removed; an administrator removes those of another user.
        $id = (int)$this->app->db()->value('SELECT id FROM {passkeys}');
        $this->post('/admin/passkey/' . $id . '/delete');
        $this->assertSame(1, $this->app->passkeys()->count($admin));
        // One made for the old address of a site that moved works nowhere here: it can be removed (17/12/2026).
        $this->app->db()->insert('passkeys', ['user_id' => $admin, 'name' => 'Vecchio dominio', 'cred_hash' => str_repeat('b', 64), 'credential_id' => 'BBBB', 'alg' => -7, 'public_key' => 'k', 'sign_count' => 0, 'created_at' => '2026-12-01 00:00:00', 'rp_id' => 'vecchio.example']);
        $old = (int)$this->app->db()->value('SELECT id FROM {passkeys} WHERE rp_id = ?', ['vecchio.example']);
        $this->post('/admin/passkey/' . $old . '/delete');
        $this->assertNull($this->app->db()->value('SELECT id FROM {passkeys} WHERE id = ?', [$old]), 'the passkey of the old address is gone');
        $this->assertSame(1, $this->app->passkeys()->count($admin), 'the one that works here stays');
        $this->post('/admin/passkey/' . $id . '/delete');
        $this->assertSame(1, $this->app->passkeys()->count($admin), 'and is still the last one: it cannot be removed');
        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->app->db()->insert('passkeys', ['user_id' => $editor, 'name' => 'x', 'cred_hash' => str_repeat('a', 64), 'credential_id' => 'AAAA', 'alg' => -7, 'public_key' => 'k', 'sign_count' => 0, 'created_at' => '2026-12-01 00:00:00']);
        $this->assertStringContainsString('Rimuovi le passkey', $this->get('/admin/users/' . $editor . '/edit')->body());
        $this->post('/admin/users/' . $editor . '/passkeys/delete');
        $this->assertSame(0, $this->app->passkeys()->count($editor));
    }

    public function testFixesFromTheAttackRound(): void
    {
        // RSA keys with a degenerate exponent (1, even) or an even modulus are refused: with e = 1 a signature is
        // just the padded digest, which anyone could write.
        $rsa = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]))['rsa'];
        foreach (['e = 1' => [$rsa['n'], "\x01"], 'e = 2' => [$rsa['n'], "\x02"], 'e = 65538' => [$rsa['n'], "\x01\x00\x02"], 'even n' => [substr($rsa['n'], 0, -1) . "\x00", $rsa['e']]] as $case => [$n, $e]) {
            try {
                \Aktora\Auth\WebAuthn\CoseKey::import([1 => 3, 3 => -257, -1 => self::b($n), -2 => self::b($e)]);
                $this->fail($case);
            } catch (WebAuthnException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(-257, \Aktora\Auth\WebAuthn\CoseKey::import([1 => 3, 3 => -257, -1 => self::b($rsa['n']), -2 => self::b($rsa['e'])])['alg']);

        // Passkeys are bound to the site's public address when it is set in https.
        $this->editor();
        $this->app->settings()->set('site_url', 'https://www.example.it');
        $r = $this->request('POST', '/admin/passkey/options', ['_token' => $this->app->csrf()->token()], ['Origin' => self::ORIGIN, 'X-Aktora-Step' => '1']);
        $this->assertSame(400, $r->status());
        $this->assertStringContainsString('https://www.example.it/admin', (string)($this->json($r)['error'] ?? ''));
        $this->assertSame(400, $this->request('POST', '/admin/login/passkey/options', ['_token' => $this->app->csrf()->token()], ['Origin' => self::ORIGIN])->status());
        $this->assertSame(['https://www.example.it', 'www.example.it'], $this->app->passkeys()->expected($this->app->request() ?? throw new \LogicException()));
        $this->app->settings()->set('site_url', '');
    }

    public function testTokensWaitAndCredentialChangesRemindThePasskeys(): void
    {
        $mails = [];
        $this->app->setService('mailer', new \Aktora\Forms\Mailer('noreply@example.com', 'Aktora', function (string $to, string $subject, string $body) use (&$mails): bool {
            $mails[] = [$to, $subject, $body];
            return true;
        }));
        $config = $this->app->config();
        $config['security']['require_passkey_roles'] = ['admin'];
        $mailer = $this->app->mailer();
        $this->app = $this->makeApp($config);
        $this->app->setService('mailer', $mailer);
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $token = $this->app->tokens()->create($admin, 'test', ['pages:read'], null)['token'];
        $mcp = fn(): int => $this->request('POST', '/mcp', [], ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'])->status();
        $this->assertSame(401, $mcp(), 'the tokens of an administrator without a passkey wait');

        $this->loginAs($admin);
        $dev = $this->device();
        $this->assertTrue($this->json($this->register($dev))['ok'] ?? false);
        $this->assertNotSame(401, $mcp(), 'and work again once there is one');

        // The administrator's own last passkey cannot go through the Users route either.
        $this->post('/admin/users/' . $admin . '/passkeys/delete');
        $this->assertSame(1, $this->app->passkeys()->count($admin));

        // Changing the credentials tells which passkeys still sign in.
        $this->app->runDeferred();
        $mails = [];
        $this->app->auth()->invalidateSessions($admin);
        $this->app->runDeferred();
        $this->assertCount(1, $mails);
        $this->assertSame('[' . Brand::NAME . '] Le tue passkey', (string)iconv_mime_decode($mails[0][1]));
        $this->assertStringContainsString('- Telefono', $mails[0][2]);
    }

    public function testFixesFromTheSecondRound(): void
    {
        $mails = [];
        $config = $this->app->config();
        $config['security']['require_passkey_roles'] = ['admin'];
        $this->app = $this->makeApp($config);
        $this->app->setService('mailer', new \Aktora\Forms\Mailer('noreply@example.com', 'Aktora', function (string $to, string $subject, string $body) use (&$mails): bool {
            $mails[] = [$to, (string)iconv_mime_decode($subject), $body];
            return true;
        }));
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);

        // [A] The panel open at another address than the site's: a warning, never a lockout.
        $this->app->settings()->set('site_url', 'https://www.cliente.it');
        $this->assertSame(303, $this->get('/admin/pages')->status(), 'with the site address in https the requirement holds');
        $this->assertSame(303, $this->get('/admin/settings')->status(), 'the full settings too');
        // [J] Only the address can be corrected before the passkey, and only towards https.
        $this->assertStringContainsString('Usa questo indirizzo', $this->get('/admin/passkey/site-url')->body());
        $this->assertStringContainsString('correggilo qui', $this->get('/admin/passkey/setup')->body());
        $this->assertSame(303, $this->post('/admin/settings', ['site_name' => 'X', 'site_url' => 'http://localhost', 'smtp_host' => 'smtp.evil.example'])->status());
        $this->assertSame('https://www.cliente.it', $this->app->settings()->get('site_url'), 'the full settings stay behind the requirement');
        // [L] Only https:// + the address the panel is open at, whatever is sent; the other administrators are told.
        $other = $this->createUser(Roles::ADMIN, 'secondo');
        $mails = [];
        $this->assertSame(303, $this->post('/admin/passkey/site-url', ['site_url' => 'https://attacker.example'])->status());
        $this->assertSame('https://localhost', $this->app->settings()->get('site_url'));
        $this->app->runDeferred();
        $this->assertSame(['secondo@example.com'], array_column(array_filter($mails, static fn(array $m): bool => str_contains($m[1], 'Indirizzo del sito')), 0));
        $this->assertSame(422, $this->request('POST', '/admin/passkey/site-url', ['_token' => $this->app->csrf()->token()], ['Origin' => 'http://localhost', 'Host' => 'localhost:99999'])->status(), 'not a valid port');
        $this->app->settings()->set('site_url', 'https://www.cliente.it');
        // [I] A local address binds only requests to this computer.
        $this->app->settings()->set('site_url', 'http://localhost');
        $this->assertSame(303, $this->get('/admin/pages')->status());
        $this->app->settings()->set('site_url', 'https://www.cliente.it');
        // [F] Decided on what the server knows: aliases of the site, a final dot, a different Host do not turn it off.
        $this->app->settings()->set('site_url', 'https://cliente.it');
        foreach (['www.cliente.it', 'cliente.it.', 'altro.example'] as $host) {
            $this->assertSame(303, $this->request('GET', '/admin/users', [], ['Host' => $host])->status(), $host);
        }
        $this->assertSame('cliente.it', \Aktora\Auth\Passkeys::rpId(\Aktora\Core\Request::fromGlobals(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'Cliente.IT.:443'], [], [], [], [])));
        // Without it, only where the server itself sees https: an Origin header claiming https changes nothing.
        $this->app->settings()->set('site_url', '');
        $this->assertSame(303, $this->get('/admin/pages')->status(), 'here (localhost) passkeys can be made');
        $r = $this->request('GET', '/admin/pages', [], ['Host' => 'esempio.it', 'Origin' => 'https://esempio.it']);
        $this->assertSame(200, $r->status(), 'plain http on a real host: a warning, not a lockout');
        $this->assertStringContainsString('Le passkey funzionano solo in https', $r->body());
        $this->assertStringContainsString('force_https', $r->body(), 'it says how to fix it');

        // [E] A final dot in the address.
        $this->app->settings()->set('site_url', 'https://Esempio.it./');
        $this->assertSame('esempio.it', $this->app->passkeys()->expected($this->app->request() ?? throw new \LogicException())[1]);
        $this->app->settings()->set('site_url', '');

        // [D] A suspension or a new role sends no reminder; a new address tells the old one too.
        $dev = $this->device();
        $this->register($dev);
        $editor = $this->createUser(Roles::EDITOR, 'editor');
        $this->app->db()->insert('passkeys', ['user_id' => $editor, 'name' => 'Tablet', 'cred_hash' => str_repeat('b', 64), 'credential_id' => 'BBBB', 'alg' => -7, 'public_key' => 'k', 'sign_count' => 0, 'created_at' => '2026-12-01 00:00:00']);
        $this->app->runDeferred();
        $mails = [];
        $this->post('/admin/users/' . $editor, ['email' => 'editor@example.com', 'username' => 'editor', 'role' => Roles::EDITOR, 'status' => 'disabled', 'password' => '']);
        $this->app->runDeferred();
        $this->assertSame([], $mails, 'no reminder for a suspension');
        $this->post('/admin/users/' . $editor, ['email' => 'editor@example.com', 'username' => 'editor', 'role' => Roles::EDITOR, 'status' => 'active', 'password' => '']);
        $this->post('/admin/users/' . $editor, ['email' => 'nuovo@example.com', 'username' => 'editor', 'role' => Roles::EDITOR, 'status' => 'active', 'password' => '']);
        $this->app->runDeferred();
        $this->assertEqualsCanonicalizing(['nuovo@example.com', 'editor@example.com'], array_column($mails, 0), 'both addresses');
        $this->assertStringContainsString('http://localhost/admin/profile#passkey', $mails[0][2], 'a complete link');

        // [H] An address changed together with a suspension: the old address hears about it.
        $mails = [];
        $this->post('/admin/users/' . $editor, ['email' => 'altro@example.com', 'username' => 'editor', 'role' => Roles::EDITOR, 'status' => 'disabled', 'password' => '']);
        $this->app->runDeferred();
        $this->assertSame([['nuovo@example.com', '[' . Brand::NAME . '] Indirizzo email cambiato']], array_map(static fn(array $m): array => [$m[0], $m[1]], $mails));
    }

    public function testCborRefusesWhatIsNotNeeded(): void
    {
        foreach (["\x9f\x01\xff" => 'indefinite', "\x5a\xff\xff\xff\xff" => 'truncated', "\xa2\x01\x01\x01\x02" => 'repeated key', "\xf9\x3c\x00" => 'float', str_repeat("\x81", 20) . "\x01" => 'too deep', "\x01\x02" => 'extra bytes'] as $data => $case) {
            try {
                Cbor::decodeAll((string)$data);
                $this->fail($case);
            } catch (WebAuthnException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([1 => -7, 'a' => true], Cbor::decodeAll("\xa2\x01\x26\x61a\xf5"));
    }
}
