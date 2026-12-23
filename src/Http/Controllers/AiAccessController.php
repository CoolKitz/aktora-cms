<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;
use Aktora\I18n\PanelText;
use Aktora\Mcp\Scopes;
use Aktora\Mcp\TokenRepository;

/**
 * Personal access tokens for the MCP endpoint. Each user manages their own; administrators also see and can
 * revoke everyone's.
 */
final class AiAccessController extends BaseController
{
    /** @var array<int|string,int|null> form value => days */
    private const EXPIRY = ['30' => 30, '90' => 90, '365' => 365, 'never' => null];

    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        return $this->view();
    }

    /** @param array<string,string> $params */
    public function store(Request $request, array $params): Response
    {
        $user = $this->app->auth()->user();
        if ($user === null) {
            return $this->redirect('/admin/login');
        }
        $userId = (int)$user['id'];
        $allowed = Scopes::forRole((string)$user['role']);
        $name = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $request->postString('name')) ?? ''), 0, 100);
        $requested = $request->post['scopes'] ?? [];
        $scopes = is_array($requested) ? array_values(array_intersect($allowed, array_map('strval', array_filter($requested, 'is_string')))) : [];
        $expiry = $request->postString('expires', '90');

        $errors = [];
        if ($allowed === []) {
            $errors[] = PanelText::t('Il tuo ruolo non può creare token di accesso.');
        }
        if ($name === '') {
            $errors[] = PanelText::t('Dai un nome al token (es. "Claude Code sul portatile").');
        }
        if ($scopes === []) {
            $errors[] = PanelText::t('Scegli almeno un permesso.');
        }
        if (!array_key_exists($expiry, self::EXPIRY)) {
            $errors[] = PanelText::t('Scadenza non valida.');
        }
        if ($this->app->tokens()->countActive($userId) >= TokenRepository::MAX_PER_USER) {
            $errors[] = PanelText::t('Hai già {n} token attivi: revocane qualcuno.', ['n' => TokenRepository::MAX_PER_USER]);
        }
        if ($errors) {
            return $this->view(['errors' => $errors, 'old' => ['name' => $name, 'scopes' => $scopes, 'expires' => $expiry]], 422);
        }

        $days = self::EXPIRY[$expiry];
        $expiresAt = $days === null ? null : gmdate('Y-m-d H:i:s', time() + $days * 86400);
        $created = $this->app->tokens()->create($userId, $name, $scopes, $expiresAt);
        $this->audit($request, 'mcp.token_create', 'token', (string)$created['id'], ['name' => $name, 'scopes' => $scopes, 'expires_at' => $expiresAt]);
        // Shown in this response only: it is never stored in clear, not even in the session.
        return $this->view(['newToken' => $created['token'], 'newTokenName' => $name]);
    }

    /** @param array<string,string> $params */
    public function revoke(Request $request, array $params): Response
    {
        $token = $this->app->tokens()->find((int)$params['id']);
        $userId = $this->currentUserId();
        if ($token === null || ((int)$token['user_id'] !== $userId && !$this->app->auth()->can('manage_users'))) {
            return $this->notFound();
        }
        $this->app->tokens()->revoke((int)$token['id']);
        $this->audit($request, 'mcp.token_revoke', 'token', (string)$token['id'], ['name' => $token['name'], 'owner' => (int)$token['user_id']]);
        $this->flash('success', PanelText::t('Token "{name}" revocato: non funziona più da subito.', ['name' => (string)$token['name']]));
        return $this->redirect('/admin/ai-access');
    }

    /**
     * Edits the permissions of an active personal token without revoking it.
     * @param array<string,string> $params
     */
    public function updateScopes(Request $request, array $params): Response
    {
        $token = $this->app->tokens()->find((int)$params['id']);
        if ($token === null || $token['grant_id'] !== null) {
            return $this->notFound();
        }
        if ($token['revoked_at'] !== null || ($token['expires_at'] !== null && (string)$token['expires_at'] <= $this->app->db()->now())) {
            $this->flash('error', PanelText::t('Il token non è più attivo: creane uno nuovo.'));
            return $this->redirect('/admin/ai-access');
        }
        return $this->changeScopes(
            $request,
            'token',
            (int)$token['id'],
            (int)$token['user_id'],
            (string)$token['scopes'],
            (string)$token['name'],
            fn(array $scopes) => $this->app->tokens()->updateScopes((int)$token['id'], $scopes)
        );
    }

    /**
     * Edits the permissions of a connected app (OAuth grant), access tokens already issued included.
     * @param array<string,string> $params
     */
    public function updateGrantScopes(Request $request, array $params): Response
    {
        $grant = $this->app->oauth()->grant((int)$params['id']);
        if ($grant === null) {
            return $this->notFound();
        }
        $usable = array_filter($this->app->oauth()->grants((int)$grant['user_id']), fn($g) => (int)$g['id'] === (int)$grant['id'] && (int)$g['usable'] === 1);
        if ($grant['revoked_at'] !== null || $usable === []) {
            $this->flash('error', PanelText::t('L\'applicazione non è più collegata: ricollegala da Claude.'));
            return $this->redirect('/admin/ai-access');
        }
        $name = (string)(array_values($usable)[0]['client_name'] ?? 'Client MCP');
        return $this->changeScopes(
            $request,
            'grant',
            (int)$grant['id'],
            (int)$grant['user_id'],
            (string)$grant['scopes'],
            $name,
            fn(array $scopes) => $this->app->oauth()->updateGrantScopes((int)$grant['id'], $scopes)
        );
    }

    /**
     * Shared rules: the owner may grant anything their role allows (adding requires the password, typed in the
     * same form, since a detour through the confirmation page would lose the selection); an administrator acting
     * on someone else's item may only take permissions away; at least one permission must remain.
     * @param callable(list<string>):void $apply
     */
    private function changeScopes(Request $request, string $kind, int $id, int $ownerId, string $stored, string $name, callable $apply): Response
    {
        $isOwner = $ownerId === $this->currentUserId();
        if (!$isOwner && !$this->app->auth()->can('manage_users')) {
            return $this->notFound();
        }
        $owner = $this->app->users()->find($ownerId);
        $current = Scopes::parse($stored);
        $allowed = Scopes::forRole((string)($owner['role'] ?? ''));
        if (!$isOwner) {
            $allowed = array_values(array_intersect($allowed, $current));
        }
        $posted = $request->post['scopes'] ?? [];
        $chosen = is_array($posted) ? array_filter($posted, 'is_string') : [];
        // Canonical order, only known scopes the actor may grant here.
        $scopes = array_values(array_intersect($allowed, $chosen));

        if ($scopes === []) {
            $this->flash('error', $kind === 'grant'
                ? PanelText::t('L\'applicazione deve avere almeno un permesso: se non serve più, scollegala.')
                : PanelText::t('Un token deve avere almeno un permesso: se non serve più, revocalo.'));
            return $this->redirect('/admin/ai-access');
        }
        $added = array_values(array_diff($scopes, $current));
        $removed = array_values(array_diff($current, $scopes));
        if ($added === [] && $removed === []) {
            $this->flash('success', PanelText::t('Nessuna modifica ai permessi.'));
            return $this->redirect('/admin/ai-access');
        }
        if ($added !== [] && !$this->app->auth()->hasSudo()) {
            $password = $request->postString('password');
            $status = $password === '' ? 'missing' : (string)$this->app->auth()->reauthenticate($password, $request)['status'];
            if ($status === 'expired') {
                return $this->redirect('/admin/login');
            }
            if ($status !== 'ok') {
                $this->app->session()->set('scope_draft', ['kind' => $kind, 'id' => $id, 'scopes' => $scopes]);
                $this->flash('error', match ($status) {
                    'missing' => PanelText::t('Per aggiungere permessi scrivi la tua password nel riquadro e salva di nuovo: la scelta è stata conservata.'),
                    'locked' => PanelText::t('Troppi tentativi di password: riprova più tardi.'),
                    default => PanelText::t('Password non corretta: la scelta è stata conservata, riprova.'),
                });
                return $this->redirect('/admin/ai-access');
            }
        }
        $apply($scopes);
        $this->audit($request, $kind === 'grant' ? 'oauth.grant_scopes' : 'mcp.token_scopes', $kind === 'grant' ? 'oauth_grant' : 'token', (string)$id, [
            'name' => $name, 'owner' => $ownerId, 'added' => $added, 'removed' => $removed,
        ]);
        $this->flash('success', PanelText::t('Permessi di "{name}" aggiornati: valgono già dalla prossima chiamata.', ['name' => $name]));
        return $this->redirect('/admin/ai-access');
    }

    /** @param array<string,string> $params */
    public function revokeGrant(Request $request, array $params): Response
    {
        $grant = $this->app->oauth()->grant((int)$params['id']);
        if ($grant === null || ((int)$grant['user_id'] !== $this->currentUserId() && !$this->app->auth()->can('manage_users'))) {
            return $this->notFound();
        }
        $this->app->oauth()->revokeGrant((int)$grant['id']);
        $this->audit($request, 'oauth.grant_revoke', 'oauth_grant', (string)$grant['id'], ['client' => $grant['client_id'], 'owner' => (int)$grant['user_id']]);
        $this->flash('success', PanelText::t('Applicazione scollegata: il suo accesso è terminato.'));
        return $this->redirect('/admin/ai-access');
    }

    /** @param array<string,mixed> $extra */
    private function view(array $extra = [], int $status = 200): Response
    {
        $user = $this->app->auth()->user() ?? [];
        $isAdmin = $this->app->auth()->can('manage_users');
        $tokens = $isAdmin ? $this->app->tokens()->all() : $this->app->tokens()->forUser((int)($user['id'] ?? 0));
        $now = $this->app->db()->now();
        foreach ($tokens as &$t) {
            $t['state'] = match (true) {
                $t['revoked_at'] !== null => 'revocato',
                $t['expires_at'] !== null && (string)$t['expires_at'] <= $now => 'scaduto',
                default => 'attivo',
            };
        }
        unset($t);
        $request = $this->app->request();
        $host = $request !== null ? ($request->header('host', '') ?? '') : '';
        if (preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host) !== 1) {
            $host = $request !== null ? $request->host : 'localhost';
        }
        $endpoint = ($request !== null && $request->secure ? 'https' : 'http') . '://' . $host . $this->app->url('/mcp');
        $grants = $this->app->oauth()->grants($isAdmin ? null : (int)($user['id'] ?? 0));
        $draft = $this->app->session()->get('scope_draft');
        $this->app->session()->remove('scope_draft');
        return $this->render('admin/ai_access', $extra + [
            'tokens' => $tokens,
            'grants' => $grants,
            'isAdmin' => $isAdmin,
            'scopes' => Scopes::forRole((string)($user['role'] ?? '')),
            'scopeLabel' => fn(string $s) => Scopes::label($s),
            'scopesForRole' => fn(string $role) => Scopes::forRole($role),
            'currentUserId' => (int)($user['id'] ?? 0),
            'scopeDraft' => is_array($draft) && isset($draft['kind'], $draft['id'], $draft['scopes']) && is_array($draft['scopes']) ? $draft : null,
            'endpoint' => $endpoint,
            'serverName' => trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($this->app->settings()->get('site_name', 'aktora'))) ?? '', '-') ?: 'aktora',
            'old' => ['name' => '', 'scopes' => ['pages:read', 'pages:write', 'media:read'], 'expires' => '90'],
        ], $status);
    }
}
