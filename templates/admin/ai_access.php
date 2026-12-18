<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Accesso AI'); $currentPath = '/admin/ai-access'; ob_start();
$command = static fn(string $token): string => 'claude mcp add --transport http ' . $serverName . ' ' . $endpoint . ' --header "Authorization: Bearer ' . $token . '"';
?>
<h1><?= $e($t('Accesso AI')) ?></h1>
<p class="lead"><?= $th('Collega un assistente AI (per esempio Claude Code) al sito tramite MCP. L\'assistente lavora con un {b}token personale{/b} e solo con i permessi che scegli: le pagine nuove nascono in bozza e le modifiche alle pagine pubblicate diventano proposte da approvare in {i}Pagine → Revisioni{/i}.', ['b' => '<strong>', '/b' => '</strong>', 'i' => '<em>', '/i' => '</em>']) ?></p>

<?php if ($can('write_code')): ?>
<div class="card guide-card">
  <div class="guide-card-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5a2 2 0 0 1 2-2h9l5 5v11a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2z"/><path d="M14 3v5h5"/><path d="M8 13h8M8 17h5"/></svg></div>
  <div class="guide-card-text">
    <h2 class="m-0"><?= $e($t('Istruzioni per l\'AI')) ?></h2>
    <p class="help m-0"><?= $e($t('La guida che spiega all\'assistente come costruire pagine per questo sito: regole di {brand}, stile, frammenti, moduli e le tue regole. Le AI collegate qui la leggono da sole; per le altre si copia o si scarica.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  </div>
  <a class="btn btn-sm" href="<?= $e($url('/admin/ai-guide')) ?>"><?= $e($t('Apri le istruzioni')) ?></a>
</div>
<?php endif; ?>

<?php if (!empty($newToken)): ?>
<div class="card card-ok">
  <strong><?= $e($t('Token "{name}" creato', ['name' => (string)$newTokenName])) ?></strong>
  <p class="flash flash-warn"><?= $e($t('Copialo adesso: non verrà più mostrato. Trattalo come una password.')) ?></p>
  <div class="token-box"><code class="mono"><?= $e($newToken) ?></code><button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($newToken) ?>"><?= $e($t('Copia token')) ?></button></div>
  <p class="mt-l"><strong><?= $e($t('Comando per Claude Code')) ?></strong></p>
  <div class="token-box"><code class="mono"><?= $e($command($newToken)) ?></code><button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($command($newToken)) ?>"><?= $e($t('Copia comando')) ?></button></div>
  <p class="help"><?= $th('Eseguilo nel terminale, poi apri Claude Code e digita {mcp}: il server {server} deve risultare connesso. Aggiungi {scope} per usarlo in tutti i progetti.', ['mcp' => '<code>/mcp</code>', 'server' => '<code>' . $e($serverName) . '</code>', 'scope' => '<code>--scope user</code>']) ?></p>
</div>
<?php endif; ?>

<?php if ($scopes): ?>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" action="<?= $e($url('/admin/ai-access')) ?>" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <strong><?= $e($t('Nuovo token')) ?></strong>
  <label for="name"><?= $e($t('Nome')) ?></label>
  <input type="text" id="name" name="name" value="<?= $e($old['name']) ?>" maxlength="100" required placeholder="<?= $e($t('es. Claude Code sul portatile')) ?>">
  <label><?= $e($t('Permessi')) ?></label>
  <?php foreach ($scopes as $s): ?>
    <label class="check"><input type="checkbox" name="scopes[]" value="<?= $e($s) ?>" <?= in_array($s, $old['scopes'], true) ? 'checked' : '' ?>> <span><code><?= $e($s) ?></code> · <?= $e($scopeLabel($s)) ?></span></label>
  <?php endforeach; ?>
  <label for="expires"><?= $e($t('Scadenza')) ?></label>
  <select id="expires" name="expires">
    <?php foreach (['30' => $t('30 giorni'), '90' => $t('90 giorni'), '365' => $t('1 anno'), 'never' => $t('Nessuna (sconsigliato)')] as $v => $l): ?>
      <option value="<?= $e($v) ?>" <?= $old['expires'] === $v ? 'selected' : '' ?>><?= $e($l) ?></option>
    <?php endforeach; ?>
  </select>
  <p class="help"><?= $e($t('Per creare un token ti verrà chiesto di confermare la password. Cambiare password o reimpostare la 2FA disattiva i token creati prima.')) ?></p>
  <div class="actions"><button class="btn" type="submit"><?= $e($t('Crea token')) ?></button></div>
</form>
<?php else: ?>
<div class="card"><p class="muted"><?= $e($t('Il tuo ruolo non può creare token di accesso.')) ?></p></div>
<?php endif; ?>

<div class="card">
  <strong><?= $e($isAdmin ? $t('Tutti i token') : $t('I tuoi token')) ?></strong>
  <?php if (!$tokens): ?>
    <p class="muted"><?= $e($t('Nessun token.')) ?></p>
  <?php else: ?>
  <table>
    <thead><tr><th><?= $e($t('Nome')) ?></th><?php if ($isAdmin): ?><th><?= $e($t('Utente')) ?></th><?php endif; ?><th><?= $e($t('Permessi')) ?></th><th><?= $e($t('Scadenza')) ?></th><th><?= $e($t('Ultimo uso')) ?></th><th><?= $e($t('Stato')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($tokens as $tok): ?>
      <tr>
        <td><?= $e($tok['name']) ?><br><small class="mono"><?= $e($tok['token_hint']) ?></small></td>
        <?php if ($isAdmin): ?><td><?= $e($tok['username']) ?></td><?php endif; ?>
        <td>
          <span class="mono"><?= $e(str_replace(' ', ', ', (string)$tok['scopes'])) ?></span>
          <?php if ($tok['state'] === 'attivo'): ?>
          <?= $view->render('admin/_scope_editor', [
              'action' => '/admin/ai-access/' . $tok['id'] . '/scopes', 'kind' => 'token', 'itemId' => (int)$tok['id'],
              'held' => explode(' ', (string)$tok['scopes']), 'allowed' => $scopesForRole((string)$tok['role']),
              'own' => (int)$tok['user_id'] === $currentUserId, 'scopeDraft' => $scopeDraft, 'scopeLabel' => $scopeLabel,
              'url' => $url, 'csrf' => $csrf,
          ]) ?>
          <?php endif; ?>
        </td>
        <td class="nowrap"><?= $e($tok['expires_at'] !== null ? $time->format($tok['expires_at']) : $t('mai')) ?></td>
        <td><?= $e($tok['last_used_at'] !== null ? $time->format($tok['last_used_at']) : '—') ?><?php if ($tok['last_used_ip']): ?><br><small><?= $e($tok['last_used_ip']) ?></small><?php endif; ?></td>
        <td><span class="badge <?= $tok['state'] === 'attivo' ? 'badge-ok' : 'badge-err' ?>"><?= $e(match ($tok['state']) { 'attivo' => $t('attivo'), 'revocato' => $t('revocato'), 'scaduto' => $t('scaduto'), default => $tok['state'] }) ?></span></td>
        <td class="t-right">
          <?php if ($tok['state'] === 'attivo'): ?>
          <form method="post" action="<?= $e($url('/admin/ai-access/' . $tok['id'] . '/revoke')) ?>" class="d-inline">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Revocare?')) ?>" title="<?= $e($t('L\'assistente perderà subito l\'accesso')) ?>"><?= $e($t('Revoca')) ?></button>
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
  <strong><?= $e($t('Applicazioni collegate')) ?></strong>
  <p class="muted"><?= $e($t('Collegamenti approvati con il login di {brand}, per esempio aggiungendo il sito come connettore in claude.ai o in Claude Desktop. I loro token si rinnovano da soli; scollegare un\'applicazione la blocca subito.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <?php if (!$grants): ?>
    <p class="muted"><?= $e($t('Nessuna applicazione collegata.')) ?></p>
  <?php else: ?>
  <table>
    <thead><tr><th><?= $e($t('Applicazione')) ?></th><?php if ($isAdmin): ?><th><?= $e($t('Utente')) ?></th><?php endif; ?><th><?= $e($t('Permessi')) ?></th><th><?= $e($t('Collegata')) ?></th><th><?= $e($t('Ultimo uso')) ?></th><th><?= $e($t('Stato')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($grants as $g): $active = $g['revoked_at'] === null && (int)$g['usable'] === 1; ?>
      <tr>
        <td><?= $e($g['client_name'] ?? $t('Client MCP')) ?><br><small class="mono"><?= $e((string)parse_url((string)$g['redirect_uri'], PHP_URL_HOST)) ?></small></td>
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
        <td><span class="badge <?= $active ? 'badge-ok' : 'badge-err' ?>"><?= $e($active ? $t('attiva') : ($g['revoked_at'] !== null ? $t('scollegata') : $t('non più valida'))) ?></span></td>
        <td>
          <?php if ($g['revoked_at'] === null): ?>
          <div class="row-actions"><form method="post" action="<?= $e($url('/admin/ai-access/grants/' . $g['id'] . '/revoke')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Scollegare?')) ?>"><?= $e($t('Scollega')) ?></button>
          </form></div>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <p class="help"><?= $th('Per collegare claude.ai o Claude Desktop: Impostazioni → Connettori → Aggiungi connettore personalizzato, con l\'indirizzo {endpoint}. Si aprirà questa pagina di {brand} per accedere e scegliere i permessi.', ['endpoint' => '<code>' . $e($endpoint) . '</code>', 'brand' => $e(\Aktora\Core\Brand::NAME)]) ?></p>
</div>

<div class="card">
  <strong><?= $e($t('Indirizzo dell\'endpoint MCP')) ?></strong>
  <p><code class="mono"><?= $e($endpoint) ?></code></p>
  <p class="help"><?= $th('Accetta solo connessioni HTTPS (eccetto {ip} in sviluppo). Ogni chiamata viene registrata nell\'audit log.', ['ip' => '<code>127.0.0.1</code>']) ?></p>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
