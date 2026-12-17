<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $isNew ? 'Nuovo utente' : 'Modifica utente'; $currentPath = '/admin/users'; $self = $user && (int)$user['id'] === (int)$target['id']; ob_start(); ?>
<h1><?= $isNew ? 'Nuovo utente' : 'Modifica: ' . $e($target['username']) ?></h1>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" action="<?= $e($url($isNew ? '/admin/users' : '/admin/users/' . $target['id'])) ?>" class="card" autocomplete="off">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="field-row">
    <div><label for="username">Nome utente</label><input type="text" id="username" name="username" value="<?= $e($target['username']) ?>" required pattern="[A-Za-z0-9._-]{3,60}"></div>
    <div><label for="email">Email</label><input type="email" id="email" name="email" value="<?= $e($target['email']) ?>" required></div>
  </div>
  <div class="field-row">
    <div><label for="role">Ruolo</label>
      <select id="role" name="role" <?= $self ? 'disabled' : '' ?>>
        <?php foreach ($roles as $r): ?><option value="<?= $e($r) ?>" <?= $target['role'] === $r ? 'selected' : '' ?>><?= $e($roleLabel($r)) ?></option><?php endforeach; ?>
      </select>
      <?php if ($self): ?><input type="hidden" name="role" value="<?= $e($target['role']) ?>"><?php endif; ?>
    </div>
    <div><label for="status">Stato</label>
      <select id="status" name="status" <?= $self ? 'disabled' : '' ?>>
        <option value="active" <?= $target['status'] === 'active' ? 'selected' : '' ?>>Attivo</option>
        <option value="disabled" <?= $target['status'] === 'disabled' ? 'selected' : '' ?>>Disattivato</option>
      </select>
      <?php if ($self): ?><input type="hidden" name="status" value="active"><?php endif; ?>
    </div>
  </div>
  <?php if ($isNew && !empty($invite)): ?>
  <p class="help">Niente password: all'email indicata parte un invito (valido 7 giorni) con cui l'utente sceglie la sua password<?= !empty($google) ? ' o collega il suo account Google' : '' ?>. Tu non la vedi mai.</p>
  <?php else: ?>
  <label for="password"><?= $isNew ? 'Password (min. 12 caratteri)' : 'Nuova password (lascia vuoto per non cambiarla)' ?></label>
  <input type="password" id="password" name="password" <?= $isNew ? 'required minlength="12"' : '' ?> autocomplete="new-password">
  <?php if ($isNew): ?><p class="help">Per mandare invece un invito via email, configura l'invio email (SMTP) e l'indirizzo del sito in Impostazioni.</p><?php endif; ?>
  <?php endif; ?>
  <p class="help">Ruoli: <strong>Amministratore</strong> tutto (2FA obbligatoria) · <strong>Editor</strong> pagine e media · <strong>Visualizzatore</strong> solo accesso alla dashboard.</p>
  <div class="actions">
    <button class="btn" type="submit"><?= $isNew ? 'Crea utente' : 'Salva' ?></button>
    <a class="btn btn-ghost" href="<?= $e($url('/admin/users')) ?>">Annulla</a>
  </div>
</form>
<?php if (!$isNew): ?>
<div class="grid grid-2">
  <form method="post" action="<?= $e($url('/admin/users/' . $target['id'] . '/reset-2fa')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong>Verifica in due passaggi</strong>
    <p class="muted"><?= (int)$target['totp_enabled'] ? 'Attiva. Azzerandola, l\'utente dovrà riconfigurarla al prossimo accesso.' : 'Non configurata.' ?></p>
    <?php if ((int)$target['totp_enabled']): ?><button class="btn btn-ghost btn-sm" type="submit" data-confirm="Azzerare la 2FA?">Azzera 2FA</button><?php endif; ?>
  </form>
  <form method="post" action="<?= $e($url('/admin/users/' . $target['id'] . '/send-reset')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong>Password</strong>
    <p class="muted">Invia a <?= $e($target['email']) ?> un link per impostare una nuova password (vale 30 minuti). Tu non la vedi mai.</p>
    <button class="btn btn-ghost btn-sm" type="submit">Invia link per reimpostare la password</button>
  </form>
  <?php if (\Aktora\Auth\Invitation::pending($target)): ?>
  <form method="post" action="<?= $e($url('/admin/users/' . $target['id'] . '/send-invite')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong>Invito</strong>
    <p class="muted">L'utente non ha ancora scelto come entrare. Puoi inviargli un nuovo invito (vale 7 giorni; quelli precedenti smettono di funzionare).</p>
    <button class="btn btn-ghost btn-sm" type="submit">Invia di nuovo l'invito</button>
  </form>
  <?php endif; ?>
  <?php if (!empty($targetPasskeys)): ?>
  <form method="post" action="<?= $e($url('/admin/users/' . $target['id'] . '/passkeys/delete')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong>Passkey</strong>
    <p class="muted"><?= (int)$targetPasskeys === 1 ? '1 passkey' : (int)$targetPasskeys . ' passkey' ?>. Rimuovile se l'utente ha perso il dispositivo: entrerà con password e codice e ne aggiungerà una nuova<?= $target['role'] === 'admin' ? ' (gli verrà chiesta subito)' : '' ?>. Riceve un'email.</p>
    <button class="btn btn-ghost btn-sm" type="submit" data-confirm="Confermi? Rimuovi le passkey">Rimuovi le passkey</button>
  </form>
  <?php endif; ?>
  <?php if (!empty($target['google_sub'])): ?>
  <form method="post" action="<?= $e($url('/admin/users/' . $target['id'] . '/google-unlink')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong>Accesso con Google</strong>
    <p class="muted">Collegato a <?= $e((string)($target['google_email'] ?? '')) ?>. Scollegalo se l'account Google è perso o compromesso: le sessioni dell'utente vengono chiuse.</p>
    <p class="muted">Password: <?php if ((int)($target['has_password'] ?? 1) === 0): ?>nessuna (entra solo con Google)<?php else: ?>impostata<?= !empty($target['password_set_at']) ? ' il ' . $e($time->format((string)$target['password_set_at'])) : '' ?><?php endif; ?>.</p>
    <?php if ((int)($target['has_password'] ?? 1) === 1): ?><label class="check"><input type="checkbox" name="clear_password" value="1"> Azzera anche la password (se l'account Google è stato rubato, chi l'aveva potrebbe averne aggiunta una); poi invia un nuovo invito</label><?php endif; ?>
    <button class="btn btn-ghost btn-sm" type="submit" data-confirm="Scollegare l'account Google di questo utente?">Scollega Google</button>
  </form>
  <?php endif; ?>
  <?php if (!$self): ?>
  <form method="post" action="<?= $e($url('/admin/users/' . $target['id'] . '/delete')) ?>" class="card danger-zone">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong>Elimina utente</strong>
    <p class="muted">Operazione irreversibile.</p>
    <button class="btn btn-danger btn-sm" type="submit" data-confirm="Confermi l'eliminazione?">Elimina</button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
