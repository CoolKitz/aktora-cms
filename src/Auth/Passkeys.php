<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Auth;

use Aktora\Auth\WebAuthn\CoseKey;
use Aktora\Auth\WebAuthn\WebAuthn;
use Aktora\Auth\WebAuthn\WebAuthnException;
use Aktora\Core\App;
use Aktora\Notify\Email;
use Aktora\Core\Request;
use Aktora\I18n\PanelText;

/**
 * Passkeys of the panel users: the options the browser needs, the one-time challenges (in the session, five
 * minutes, used once whatever the outcome) and the stored public keys. The checks themselves are in WebAuthn.
 * A passkey signs in on its own (it is two factors: the device and the fingerprint, face or PIN that unlocks it),
 * confirms the password for sensitive actions, and is required for the roles in security.require_passkey_roles.
 */
final class Passkeys
{
    public const CHALLENGE_SECONDS = 300;
    public const MAX_PER_USER = 20;
    public const MAX_NAME = 100;

    public function __construct(private App $app)
    {
    }

    /** @return list<array<string,mixed>> */
    public function forUser(int $userId): array
    {
        return $this->app->db()->fetchAll('SELECT id, name, created_at, last_used_at, backed_up FROM {passkeys} WHERE user_id = ? ORDER BY id', [$userId]);
    }

    /** Passkeys that work where the panel is now (made for another address, e.g. before it moved, they do not). */
    public function count(int $userId): int
    {
        $request = $this->app->request();
        if ($request === null) {
            return (int)$this->app->db()->value('SELECT COUNT(*) FROM {passkeys} WHERE user_id = ?', [$userId]);
        }
        // A passkey without its address was made before addresses were recorded, on the site's address: it does not
        // count once the panel has an address of its own.
        $legacy = $this->app->panelAddress()->active() ? 0 : 1;
        return (int)$this->app->db()->value('SELECT COUNT(*) FROM {passkeys} WHERE user_id = ? AND (rp_id = ? OR (rp_id IS NULL AND 1 = ?))', [$userId, $this->expected($request)[1], $legacy]);
    }

    /** Whether this passkey of the user is one of those count() counts: removing one that does not work here takes nothing away. */
    public function worksHere(int $userId, int $id): bool
    {
        $request = $this->app->request();
        if ($request === null) {
            return true;
        }
        $legacy = $this->app->panelAddress()->active() ? 0 : 1;
        return $this->app->db()->value('SELECT id FROM {passkeys} WHERE id = ? AND user_id = ? AND (rp_id = ? OR (rp_id IS NULL AND 1 = ?))', [$id, $userId, $this->expected($request)[1], $legacy]) !== null;
    }

    /** The host the request came to, without port (lower case). */
    public static function rpId(Request $request): string
    {
        // "esempio.it." and "esempio.it" are the same site.
        return rtrim(strtolower(explode(':', $request->header('host') ?? $request->host)[0]), '.');
    }

    /**
     * The panel's origin as the server sees the connection: https only when the server says so (the web server,
     * force_https, trusted proxies), never because the browser's Origin header claims it.
     */
    public static function serverOrigin(Request $request): string
    {
        $host = rtrim(strtolower($request->header('host') ?? ''), '.');
        $host = preg_match('/^[a-z0-9.\-]{1,253}(:\d{1,5})?\z/', $host) === 1 ? $host : strtolower($request->host);
        return ($request->secure ? 'https' : 'http') . '://' . $host;
    }

    /**
     * The origin and domain (RP ID) passkeys are bound to: from the site's public address (Impostazioni) when it is
     * set in https, so nothing a request declares decides it; otherwise the address the panel is open at.
     * @return array{0:string, 1:string} origin, RP ID
     */
    public function expected(Request $request): array
    {
        $panel = $this->app->panelAddress();
        if ($panel->active()) {
            // The panel on its own address: passkeys belong to that address.
            return [$panel->url(), $panel->host()];
        }
        $site = parse_url($this->app->settings()->get('site_url', ''));
        $local = ['localhost', '127.0.0.1'];
        // A local address (trying things out) binds only requests that come to this computer.
        if (
            is_array($site) && is_string($site['host'] ?? null)
            && (($site['scheme'] ?? '') === 'https' || (in_array(strtolower($site['host']), $local, true) && in_array(self::rpId($request), $local, true)))
        ) {
            // "esempio.it." is the same name, but browsers take the RP ID without the final dot.
            $host = rtrim(strtolower($site['host']), '.');
            return [strtolower($site['scheme']) . '://' . $host . (isset($site['port']) ? ':' . $site['port'] : ''), $host];
        }
        return [self::serverOrigin($request), self::rpId($request)];
    }

    /** Whether passkeys are bound to the site's public address (set in https) rather than to the request. */
    public function pinned(): bool
    {
        if ($this->app->panelAddress()->active()) {
            return true;
        }
        $site = parse_url($this->app->settings()->get('site_url', ''));
        return is_array($site) && ($site['scheme'] ?? '') === 'https' && is_string($site['host'] ?? null);
    }

    /**
     * Why passkeys cannot be used on this request, or null: they need https (or this computer, to try things out),
     * and the panel open at the site's own public address.
     */
    public function unavailable(Request $request): ?string
    {
        [$origin, $rpId] = $this->expected($request);
        if (!str_starts_with($origin, 'https://') && !in_array($rpId, ['localhost', '127.0.0.1'], true)) {
            return PanelText::t('Le passkey funzionano solo in https: imposta l\'indirizzo pubblico del sito in https (Impostazioni); se il sito è dietro un proxy o una CDN che fa da https, chi lo amministra deve dichiararlo in config.php (force_https o proxy fidati).');
        }
        if (self::rpId($request) !== $rpId) {
            return PanelText::t('Per usare le passkey apri il pannello dall\'indirizzo del sito: {url}', ['url' => $origin . '/admin']);
        }
        return null;
    }

    // ---- a new passkey ------------------------------------------------------------------------------------------

    /**
     * What navigator.credentials.create() needs (binary fields in base64url, decoded by admin.js).
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public function creationOptions(array $user, Request $request): array
    {
        $challenge = random_bytes(32);
        $this->app->session()->set('passkey_create', ['c' => WebAuthn::b64url($challenge), 'u' => (int)$user['id'], 't' => time()]);
        $exclude = array_map(
            static fn(array $r): array => ['type' => 'public-key', 'id' => (string)$r['credential_id']],
            $this->app->db()->fetchAll('SELECT credential_id FROM {passkeys} WHERE user_id = ?', [(int)$user['id']])
        );
        return [
            'challenge' => WebAuthn::b64url($challenge),
            'rp' => ['id' => $this->expected($request)[1], 'name' => mb_substr($this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME), 0, 64)],
            'user' => ['id' => $this->handle($user), 'name' => (string)$user['username'], 'displayName' => (string)$user['username']],
            'pubKeyCredParams' => array_map(static fn(int $alg): array => ['type' => 'public-key', 'alg' => $alg], CoseKey::ALGORITHMS),
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
            'attestation' => 'none',
            'excludeCredentials' => $exclude,
            'timeout' => self::CHALLENGE_SECONDS * 1000,
        ];
    }

    /**
     * Keeps the passkey the browser made for $user. Returns an error for the person, or null.
     * @param array<string,mixed> $user
     */
    public function create(array $user, Request $request, string $clientData, string $attestation, string $name): ?string
    {
        $pending = $this->take('passkey_create');
        if ($pending === null || $pending['u'] !== (int)$user['id']) {
            return PanelText::t('Richiesta scaduta: riprova.');
        }
        if ($this->count((int)$user['id']) >= self::MAX_PER_USER) {
            return PanelText::t('Hai già {n} passkey: rimuovine una prima di aggiungerne un\'altra.', ['n' => self::MAX_PER_USER]);
        }
        $clientJson = WebAuthn::fromB64url($clientData);
        $attObject = WebAuthn::fromB64url($attestation);
        $challenge = WebAuthn::fromB64url($pending['c']);
        if ($clientJson === null || $attObject === null || $challenge === null) {
            return PanelText::t('Risposta del browser non valida.');
        }
        try {
            [$origin, $rpId] = $this->expected($request);
            $key = WebAuthn::register($clientJson, $attObject, $challenge, $origin, $rpId);
        } catch (WebAuthnException $e) {
            $this->app->audit()->record((int)$user['id'], 'passkey.rejected', 'user', (string)$user['id'], $request->ip, $request->userAgent(), ['reason' => $e->getMessage()]);
            return $e->getMessage();
        }
        $hash = hash('sha256', $key['id']);
        if ((int)$this->app->db()->value('SELECT COUNT(*) FROM {passkeys} WHERE cred_hash = ?', [$hash]) > 0) {
            return PanelText::t('Questa passkey è già registrata.');
        }
        $name = trim((string)preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', '', $name));
        $name = mb_substr($name !== '' ? $name : 'Passkey', 0, self::MAX_NAME);
        $id = $this->app->db()->insert('passkeys', [
            'user_id' => (int)$user['id'], 'name' => $name, 'cred_hash' => $hash, 'credential_id' => WebAuthn::b64url($key['id']),
            'alg' => $key['alg'], 'public_key' => $key['key'], 'sign_count' => $key['count'], 'backed_up' => $key['backed_up'] ? 1 : 0,
            'created_at' => $this->app->db()->now(), 'rp_id' => $this->expected($request)[1],
        ]);
        $this->app->audit()->record((int)$user['id'], 'passkey.added', 'passkey', (string)$id, $request->ip, $request->userAgent(), ['name' => $name]);
        $this->tell($user, static fn(): array => [PanelText::t('Passkey aggiunta'), PanelText::t('È stata aggiunta una passkey al tuo account: "{name}".', ['name' => $name]) . "\n"
            . PanelText::t('Se non sei stato tu, accedi subito e rimuovila dal Profilo: cambiare la password non basta, la passkey resta finché non la rimuovi. Poi cambia anche la password.'), 'warn', PanelText::t('Controlla che sia stato tu')]);
        return null;
    }

    // ---- signing in, confirming ---------------------------------------------------------------------------------

    /**
     * What navigator.credentials.get() needs. 'login': any passkey of this site (the browser shows the ones it
     * has); 'confirm': only those of the user signed in.
     * @param array<string,mixed>|null $user
     * @return array<string,mixed>
     */
    public function requestOptions(string $purpose, Request $request, ?array $user = null): array
    {
        $challenge = random_bytes(32);
        $this->app->session()->set('passkey_' . $purpose, ['c' => WebAuthn::b64url($challenge), 'u' => (int)($user['id'] ?? 0), 't' => time()]);
        $allow = $user === null ? [] : array_map(
            static fn(array $r): array => ['type' => 'public-key', 'id' => (string)$r['credential_id']],
            $this->app->db()->fetchAll('SELECT credential_id FROM {passkeys} WHERE user_id = ?', [(int)$user['id']])
        );
        return [
            'challenge' => WebAuthn::b64url($challenge),
            'rpId' => $this->expected($request)[1],
            'allowCredentials' => $allow,
            'userVerification' => 'required',
            'timeout' => self::CHALLENGE_SECONDS * 1000,
        ];
    }

    /**
     * The user a passkey answer proves, or an error for the person. The challenge is spent whatever the outcome.
     * @param array{id:string, clientDataJSON:string, authenticatorData:string, signature:string, userHandle:string} $answer
     * @return array{user?:array<string,mixed>, error?:string}
     */
    public function verify(string $purpose, Request $request, array $answer): array
    {
        $pending = $this->take('passkey_' . $purpose);
        if ($pending === null) {
            return ['error' => PanelText::t('Richiesta scaduta: riprova.')];
        }
        $rawId = WebAuthn::fromB64url($answer['id']);
        $clientJson = WebAuthn::fromB64url($answer['clientDataJSON']);
        $authData = WebAuthn::fromB64url($answer['authenticatorData']);
        $signature = WebAuthn::fromB64url($answer['signature']);
        $challenge = WebAuthn::fromB64url($pending['c']);
        if ($rawId === null || $clientJson === null || $authData === null || $signature === null || $challenge === null || strlen($rawId) > 1023) {
            return ['error' => PanelText::t('Risposta del browser non valida.')];
        }
        $row = $this->app->db()->fetch('SELECT * FROM {passkeys} WHERE cred_hash = ?', [hash('sha256', $rawId)]);
        $user = $row !== null ? $this->app->users()->find((int)$row['user_id']) : null;
        $fail = function (string $reason, ?int $userId = null) use ($request): array {
            $this->app->audit()->record($userId, 'passkey.failed', 'user', $userId !== null ? (string)$userId : null, $request->ip, $request->userAgent(), ['reason' => $reason]);
            return ['error' => PanelText::t('Passkey non riconosciuta per questo sito.')];
        };
        if ($row === null || $user === null || $user['status'] !== 'active') {
            return $fail('unknown passkey');
        }
        if ($pending['u'] !== 0 && $pending['u'] !== (int)$user['id']) {
            return $fail('passkey of another user', (int)$user['id']);
        }
        // The handle the device keeps with the passkey must be this user's (a passkey moved to another account).
        $handle = $answer['userHandle'] !== '' ? WebAuthn::fromB64url($answer['userHandle']) : null;
        if ($handle !== null && !hash_equals((string)($user['webauthn_handle'] ?? ''), WebAuthn::b64url($handle))) {
            return $fail('user handle mismatch', (int)$user['id']);
        }
        try {
            [$origin, $rpId] = $this->expected($request);
            $count = WebAuthn::assert($clientJson, $authData, $signature, $challenge, $origin, $rpId, (int)$row['alg'], (string)$row['public_key'], (int)$row['sign_count']);
        } catch (WebAuthnException $e) {
            return $fail($e->getMessage(), (int)$user['id']);
        }
        $this->app->db()->update('passkeys', ['sign_count' => $count, 'last_used_at' => $this->app->db()->now()], ['id' => (int)$row['id']]);
        return ['user' => $user];
    }

    // ---- removing ---------------------------------------------------------------------------------------------

    /** @param array<string,mixed> $user */
    public function remove(array $user, int $passkeyId, Request $request, ?int $byUserId = null): bool
    {
        $row = $this->app->db()->fetch('SELECT id, name FROM {passkeys} WHERE id = ? AND user_id = ?', [$passkeyId, (int)$user['id']]);
        if ($row === null) {
            return false;
        }
        $this->app->db()->delete('passkeys', ['id' => $passkeyId]);
        $this->app->audit()->record($byUserId ?? (int)$user['id'], 'passkey.removed', 'passkey', (string)$passkeyId, $request->ip, $request->userAgent(), ['user' => (int)$user['id'], 'name' => (string)$row['name']]);
        $this->tell($user, static fn(): array => [PanelText::t('Passkey rimossa'), PanelText::t('È stata rimossa una passkey dal tuo account: "{name}".', ['name' => (string)$row['name']]) . "\n"
            . PanelText::t('Se non sei stato tu, accedi subito e cambia la password.'), 'warn', PanelText::t('Controlla che sia stato tu')]);
        return true;
    }

    /**
     * All passkeys of a user (an administrator helping someone who lost the device). Returns how many.
     * @param array<string,mixed> $user
     */
    public function removeAll(array $user, Request $request, int $byUserId): int
    {
        // All of them, also those of another address (count() only sees the ones that work here).
        $n = (int)$this->app->db()->value('SELECT COUNT(*) FROM {passkeys} WHERE user_id = ?', [(int)$user['id']]);
        if ($n === 0) {
            return 0;
        }
        $this->app->db()->delete('passkeys', ['user_id' => (int)$user['id']]);
        $this->app->audit()->record($byUserId, 'passkey.removed_all', 'user', (string)$user['id'], $request->ip, $request->userAgent(), ['count' => $n]);
        $this->tell($user, static fn(): array => [PanelText::t('Passkey rimosse'), PanelText::t('Un amministratore ha rimosso le passkey del tuo account ({count}). Puoi aggiungerne di nuove dal Profilo dopo l\'accesso.', ['count' => $n]), 'info', PanelText::t('Per tua informazione')]);
        return $n;
    }

    /**
     * After the credentials of a user changed (and the other sessions were closed): an email with the passkeys
     * that still sign in, since a passkey is a way in of its own — one added by someone else would stay.
     */
    public function remind(int $userId, ?string $alsoTo = null, bool $onlyExtra = false): void
    {
        $rows = $this->forUser($userId);
        $user = $rows !== [] ? $this->app->users()->find($userId) : null;
        if ($user === null || $user['status'] !== 'active') {
            return;
        }
        $request = $this->app->request();
        $base = $this->expectedBase($request);
        $write = static function () use ($rows, $base): array {
            $list = implode("\n", array_map(static fn(array $r): string => '- ' . PanelText::t('{name} (aggiunta il {date})', ['name' => (string)$r['name'], 'date' => substr((string)$r['created_at'], 0, 10)]), $rows));
            return [PanelText::t('Le tue passkey'), PanelText::t('Le credenziali del tuo account sono cambiate (password, verifica in due passaggi, accesso con Google o indirizzo email) e le altre sessioni sono state chiuse.') . "\n\n"
                . PanelText::t('Queste passkey continuano a farti entrare da sole:') . "\n" . $list . "\n\n"
                . PanelText::t('Se ne vedi una che non riconosci, rimuovila subito dal Profilo: {url}', ['url' => $base . '/admin/profile#passkey']), 'info', PanelText::t('Per tua informazione')];
        };
        if (!$onlyExtra) {
            $this->tell($user, $write);
        }
        if ($alsoTo !== null && strcasecmp($alsoTo, (string)$user['email']) !== 0) {
            $this->tell($user, $write, $alsoTo);
        }
    }

    /**
     * The address of a suspended user with passkeys was changed: the old address hears about it (no list: while
     * the account is suspended no passkey signs in).
     */
    public function addressChanged(int $userId, string $oldEmail): void
    {
        if ($this->count($userId) === 0) {
            return;
        }
        $this->tell($this->app->users()->find($userId) ?? [], static fn(): array => [PanelText::t('Indirizzo email cambiato'), PanelText::t('L\'indirizzo email del tuo account è stato cambiato da un amministratore e l\'account è sospeso: finché resta sospeso, né la password né le passkey fanno entrare.') . "\n"
            . PanelText::t('Se non te l\'aspettavi, contatta chi gestisce il sito.'), 'err', PanelText::t('Account sospeso')], $oldEmail);
    }

    /** The address links in emails start with: the site's public address, or the panel's own. */
    private function expectedBase(?Request $request): string
    {
        $site = rtrim($this->app->settings()->get('site_url', ''), '/');
        if ($site !== '' || $request === null) {
            return $site;
        }
        return $this->expected($request)[0];
    }

    // ---- helpers ----------------------------------------------------------------------------------------------

    /** @param array<string,mixed> $user */
    private function handle(array $user): string
    {
        $handle = (string)($user['webauthn_handle'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $handle) !== 1) {
            $handle = WebAuthn::b64url(random_bytes(32));
            $this->app->users()->update((int)$user['id'], ['webauthn_handle' => $handle]);
        }
        return $handle;
    }

    /**
     * The pending challenge of a ceremony, removed at once (used once), if still fresh.
     * @return array{c:string, u:int}|null
     */
    private function take(string $key): ?array
    {
        $p = $this->app->session()->get($key);
        $this->app->session()->remove($key);
        if (!is_array($p) || !is_string($p['c'] ?? null) || !is_int($p['u'] ?? null) || !is_int($p['t'] ?? null) || time() - $p['t'] > self::CHALLENGE_SECONDS) {
            return null;
        }
        return ['c' => $p['c'], 'u' => $p['u']];
    }

    /**
     * A notice to $user (or to $to, another address of theirs), written in their language.
     * @param array<string,mixed> $user
     * @param \Closure(): array{0: string, 1: string, 2: string, 3: string} $write subject, body, tone, label
     */
    private function tell(array $user, \Closure $write, ?string $to = null): void
    {
        $email = $to ?? (string)($user['email'] ?? '');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        $site = $this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME);
        [$subject, $notice] = PanelText::inLanguage(\Aktora\Core\App::panelLanguageOf($user, $this->app->settings()), static function () use ($write): array {
            [$subject, $body, $tone, $label] = $write();
            return [$subject, Email::notice(PanelText::t('Sicurezza'), $subject, $tone, $label, $body)];
        });
        $this->app->defer(function () use ($email, $subject, $notice, $site): void {
            $mailer = $this->app->mailer()->withTimeout(10);
            if (!$mailer->send([$email], "[$site] $subject", $notice)) {
                $this->app->logger()->warning('Passkey email failed', ['error' => $mailer->lastError()]);
            }
        });
    }
}
