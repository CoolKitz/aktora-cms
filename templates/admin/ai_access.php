<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Accesso AI'; $currentPath = '/admin/ai-access'; ob_start();
$command = static fn(string $token): string => 'claude mcp add --transport http ' . $serverName . ' ' . $endpoint . ' --header "Authorization: Bearer ' . $token . '"';
?>
<h1>Accesso AI</h1>
<p class="lead">Collega un assistente AI (per esempio Claude Code) al sito tramite MCP. L'assistente lavora con un <strong>token personale</strong> e solo con i permessi che scegli: le pagine nuove nascono in bozza e le modifiche alle pagine pubblicate diventano proposte da approvare in <em>Pagine → Revisioni</em>.</p>

<?php if ($can('write_code')): ?>
<div class="card guide-card">
  <div class="guide-card-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5a2 2 0 0 1 2-2h9l5 5v11a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2z"/><path d="M14 3v5h5"/><path d="M8 13h8M8 17h5"/></svg></div>
  <div class="guide-card-text">
    <h2 class="m-0">Istruzioni per l'AI</h2>
    <p class="help m-0">La guida che spiega all'assistente come costruire pagine per questo sito: regole di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>, stile, frammenti, moduli e le tue regole. Le AI collegate qui la leggono da sole; per le altre si copia o si scarica.</p>
  </div>
  <a class="btn btn-sm" href="<?= $e($url('/admin/ai-guide')) ?>">Apri le istruzioni</a>
</div>
<?php endif; ?>

<?php if (!empty($newToken)): ?>
<div class="card card-ok">
  <strong>Token "<?= $e($newTokenName) ?>" creato</strong>
  <p class="flash flash-warn">Copialo adesso: non verrà più mostrato. Trattalo come una password.</p>
  <div class="token-box"><code class="mono"><?= $e($newToken) ?></code><button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($newToken) ?>">Copia token</button></div>
  <p class="mt-l"><strong>Comando per Claude Code</strong></p>
  <div class="token-box"><code class="mono"><?= $e($command($newToken)) ?></code><button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($command($newToken)) ?>">Copia comando</button></div>
  <p class="help">Eseguilo nel terminale, poi apri Claude Code e digita <code>/mcp</code>: il server <code><?= $e($serverName) ?></code> deve risultare connesso. Aggiungi <code>--scope user</code> per usarlo in tutti i progetti.</p>
</div>
<?php endif; ?>

<?php if ($scopes): ?>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" action="<?= $e($url('/admin/ai-access')) ?>" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <strong>Nuovo token</strong>
  <label for="name">Nome</label>
  <input type="text" id="name" name="name" value="<?= $e($old['name']) ?>" maxlength="100" required placeholder="es. Claude Code sul portatile">
  <label>Permessi</label>
  <?php foreach ($scopes as $s): ?>
    <label class="check"><input type="checkbox" name="scopes[]" value="<?= $e($s) ?>" <?= in_array($s, $old['scopes'], true) ? 'checked' : '' ?>> <span><code><?= $e($s) ?></code> · <?= $e($scopeLabel($s)) ?></span></label>
  <?php endforeach; ?>
  <label for="expires">Scadenza</label>
  <select id="expires" name="expires">
    <?php foreach (['30' => '30 giorni', '90' => '90 giorni', '365' => '1 anno', 'never' => 'Nessuna (sconsigliato)'] as $v => $l): ?>
      <option value="<?= $e($v) ?>" <?= $old['expires'] === $v ? 'selected' : '' ?>><?= $e($l) ?></option>
    <?php endforeach; ?>
  </select>
  <p class="help">Per creare un token ti verrà chiesto di confermare la password. Cambiare password o reimpostare la 2FA disattiva i token creati prima.</p>
  <div class="actions"><button class="btn" type="submit">Crea token</button></div>
</form>
<?php else: ?>
<div class="card"><p class="muted">Il tuo ruolo non può creare token di accesso.</p></div>
<?php endif; ?>

<div class="card">
  <strong><?= $isAdmin ? 'Tutti i token' : 'I tuoi token' ?></strong>
  <?php if (!$tokens): ?>
    <p class="muted">Nessun token.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>Nome</th><?php if ($isAdmin): ?><th>Utente</th><?php endif; ?><th>Permessi</th><th>Scadenza</th><th>Ultimo uso</th><th>Stato</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($tokens as $t): ?>
      <tr>
        <td><?= $e($t['name']) ?><br><small class="mono"><?= $e($t['token_hint']) ?></small></td>
        <?php if ($isAdmin): ?><td><?= $e($t['username']) ?></td><?php endif; ?>
        <td>
          <span class="mono"><?= $e(str_replace(' ', ', ', (string)$t['scopes'])) ?></span>
          <?php if ($t['state'] === 'attivo'): ?>
          <?= $view->render('admin/_scope_editor', [
              'action' => '/admin/ai-access/' . $t['id'] . '/scopes', 'kind' => 'token', 'itemId' => (int)$t['id'],
              'held' => explode(' ', (string)$t['scopes']), 'allowed' => $scopesForRole((string)$t['role']),
              'own' => (int)$t['user_id'] === $currentUserId, 'scopeDraft' => $scopeDraft, 'scopeLabel' => $scopeLabel,
              'url' => $url, 'csrf' => $csrf,
          ]) ?>
          <?php endif; ?>
        </td>
        <td class="nowrap"><?= $e($t['expires_at'] !== null ? $time->format($t['expires_at']) : 'mai') ?></td>
        <td><?= $e($t['last_used_at'] !== null ? $time->format($t['last_used_at']) : '—') ?><?php if ($t['last_used_ip']): ?><br><small><?= $e($t['last_used_ip']) ?></small><?php endif; ?></td>
        <td><span class="badge <?= $t['state'] === 'attivo' ? 'badge-ok' : 'badge-err' ?>"><?= $e($t['state']) ?></span></td>
        <td class="t-right">
          <?php if ($t['state'] === 'attivo'): ?>
          <form method="post" action="<?= $e($url('/admin/ai-access/' . $t['id'] . '/revoke')) ?>" class="d-inline">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-danger btn-sm" type="submit" data-confirm="Revocare?" title="L'assistente perderà subito l'accesso">Revoca</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<div class="card">
  <strong>Applicazioni collegate</strong>
  <p class="muted">Collegamenti approvati con il login di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>, per esempio aggiungendo il sito come connettore in claude.ai o in Claude Desktop. I loro token si rinnovano da soli; scollegare un'applicazione la blocca subito.</p>
  <?php if (!$grants): ?>
    <p class="muted">Nessuna applicazione collegata.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>Applicazione</th><?php if ($isAdmin): ?><th>Utente</th><?php endif; ?><th>Permessi</th><th>Collegata</th><th>Ultimo uso</th><th>Stato</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($grants as $g): $active = $g['revoked_at'] === null && (int)$g['usable'] === 1; ?>
      <tr>
        <td><?= $e($g['client_name'] ?? 'Client MCP') ?><br><small class="mono"><?= $e((string)parse_url((string)$g['redirect_uri'], PHP_URL_HOST)) ?></small></td>
        <?php if ($isAdmin): ?><td><?= $e($g['username']) ?></td><?php endif; ?>
        <td>
          <span class="mono"><?= $e(str_replace(' ', ', ', (string)$g['scopes'])) ?></span>
          <?php if ($active): ?>
          <?= $view->render('admin/_scope_editor', [
              'action' => '/admin/ai-access/grants/' . $g['id'] . '/scopes', 'kind' => 'grant', 'itemId' => (int)$g['id'],
              'held' => explode(' ', (string)$g['scopes']), 'allowed' => $scopesForRole((string)$g['role']),
              'own' => (int)$g['user_id'] === $currentUserId, 'scopeDraft' => $scopeDraft, 'scopeLabel' => $scopeLabel,
              'url' => $url, 'csrf' => $csrf,
          ]) ?>
          <?php endif; ?>
        </td>
        <td class="nowrap"><?= $e($time->format($g['created_at'])) ?></td>
        <td class="nowrap"><?= $e($g['last_used_at'] !== null ? $time->format($g['last_used_at']) : '—') ?></td>
        <td><span class="badge <?= $active ? 'badge-ok' : 'badge-err' ?>"><?= $active ? 'attiva' : ($g['revoked_at'] !== null ? 'scollegata' : 'non più valida') ?></span></td>
        <td>
          <?php if ($g['revoked_at'] === null): ?>
          <div class="row-actions"><form method="post" action="<?= $e($url('/admin/ai-access/grants/' . $g['id'] . '/revoke')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-danger btn-sm" type="submit" data-confirm="Scollegare?">Scollega</button>
          </form></div>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <p class="help">Per collegare claude.ai o Claude Desktop: Impostazioni → Connettori → Aggiungi connettore personalizzato, con l'indirizzo <code><?= $e($endpoint) ?></code>. Si aprirà questa pagina di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> per accedere e scegliere i permessi.</p>
</div>

<div class="card">
  <strong>Indirizzo dell'endpoint MCP</strong>
  <p><code class="mono"><?= $e($endpoint) ?></code></p>
  <p class="help">Accetta solo connessioni HTTPS (eccetto <code>127.0.0.1</code> in sviluppo). Ogni chiamata viene registrata nell'audit log.</p>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
