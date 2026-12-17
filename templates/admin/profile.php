<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Profilo'; $currentPath = '/admin/profile'; ob_start();
$hasPassword = (int)($user['has_password'] ?? 1) === 1; ?>
<h1>Il tuo profilo</h1>
<div class="grid grid-2">
  <div class="card">
    <p><small>Utente</small><br><strong><?= $e($user['username']) ?></strong></p>
    <p><small>Email</small><br><?= $e($user['email']) ?></p>
    <p><small>Ruolo</small><br><?= $e(\Aktora\Users\Roles::label((string)$user['role'])) ?></p>
    <p><small>2FA</small><br><?= (int)$user['totp_enabled'] ? 'attiva' : 'non attiva' ?> · <a href="<?= $e($url('/admin/2fa/setup')) ?>"><?= (int)$user['totp_enabled'] ? 'sostituisci dispositivo' : 'attiva ora' ?></a></p>
  </div>
  <form method="post" action="<?= $e($url('/admin/profile/password')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong><?= $hasPassword ? 'Cambia password' : 'Imposta una password' ?></strong>
    <?php if (!empty($errors)): ?><div class="errors mt-s"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php if ($hasPassword): ?>
    <label for="current_password">Password attuale</label>
    <input type="password" id="current_password" name="current_password" required autocomplete="current-password">
    <?php else: ?>
    <p class="muted">Oggi entri solo con Google. Una password è una seconda via, utile se Google non è disponibile.</p>
    <?php endif; ?>
    <label for="new_password">Nuova password (min. 12 caratteri)</label>
    <input type="password" id="new_password" name="new_password" required minlength="12" autocomplete="new-password">
    <label for="confirm_password">Conferma nuova password</label>
    <input type="password" id="confirm_password" name="confirm_password" required minlength="12" autocomplete="new-password">
    <div class="actions"><button class="btn" type="submit"><?= $hasPassword ? 'Aggiorna password' : 'Imposta la password' ?></button></div>
  </form>
  <?php if (!empty($google) || !empty($user['google_sub'])): ?>
  <div class="card">
    <strong>Accesso con Google</strong>
    <?php if (!empty($user['google_sub'])): ?>
      <p class="muted">Collegato a <strong><?= $e((string)($user['google_email'] ?? '')) ?></strong>.<?= (int)$user['totp_enabled'] ? ' Dopo Google ti viene comunque chiesto il codice della verifica in due passaggi.' : '' ?></p>
      <form method="post" action="<?= $e($url('/admin/profile/google/unlink')) ?>">
        <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
        <button class="btn btn-ghost btn-sm" type="submit" data-confirm="Scollegare l'account Google?" <?= $hasPassword ? '' : 'disabled' ?>>Scollega</button>
      </form>
      <?php if (!$hasPassword): ?><p class="help">Per scollegarlo imposta prima una password.</p><?php endif; ?>
    <?php else: ?>
      <p class="muted">Collega il tuo account Google per entrare con un clic. <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> ricorda l'account scelto, non solo l'email.</p>
      <form method="post" action="<?= $e($url('/admin/profile/google')) ?>">
        <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
        <button class="btn btn-ghost btn-sm btn-google" type="submit">Collega Google</button>
      </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<div class="card" id="passkey">
  <h2 class="mt-0">Passkey</h2>
  <p class="help">Con una passkey entri con l'impronta, il volto o il PIN del dispositivo, senza password né codice, e confermi così anche le operazioni delicate. Puoi averne più di una (telefono, computer, chiavetta).<?= !empty($passkeyRequired) ? ' <strong>Il tuo ruolo ne richiede almeno una.</strong>' : '' ?> A ogni passkey aggiunta o rimossa ricevi un'email.</p>
  <?php if (!empty($passkeys)): ?>
  <table>
    <thead><tr><th>Nome</th><th>Aggiunta</th><th>Ultimo uso</th><th></th><th class="actions-col"></th></tr></thead>
    <tbody>
    <?php foreach ($passkeys as $pk): ?>
      <tr>
        <td><?= $e((string)$pk['name']) ?></td>
        <td><?= $e($time->format((string)$pk['created_at'])) ?></td>
        <td><?= $pk['last_used_at'] !== null ? $e($time->format((string)$pk['last_used_at'])) : '<span class="muted">mai</span>' ?></td>
        <td><?php if ((int)$pk['backed_up'] === 1): ?><span class="badge" title="Copiata dal gestore delle password sugli altri dispositivi dello stesso account">sincronizzata</span><?php endif; ?></td>
        <td><form method="post" action="<?= $e($url('/admin/passkey/' . (int)$pk['id'] . '/delete')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-danger btn-sm" type="submit" data-confirm="Rimuovere?">Rimuovi</button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?><p class="muted">Nessuna passkey.</p><?php endif; ?>
  <?= $view->render('admin/_passkey_add', get_defined_vars()) ?>
</div>
<form method="post" action="<?= $e($url('/admin/profile/appearance')) ?>" class="card" id="appearance" data-appearance-form>
  <h2>Aspetto del pannello</h2>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <p class="help">Vale solo per te. Il cambio si vede subito.</p>
  <fieldset class="theme-choice"><legend class="sr-only">Stile</legend>
    <?php foreach (\Aktora\Core\PanelTheme::THEMES as $k => $l): ?>
    <label><input type="radio" name="theme" value="<?= $e($k) ?>" <?= $panel['theme'] === $k ? 'checked' : '' ?>><span class="theme-swatch sw-<?= $e($k) ?>" aria-hidden="true"></span><?= $e($l) ?><small><?= $k === 'glass' ? 'Pannelli di vetro sui colori del logo' : 'Sobrio, a tinta unita, più leggero sui computer datati' ?></small></label>
    <?php endforeach; ?>
  </fieldset>
  <label>Aspetto</label>
  <div class="seg" role="radiogroup" aria-label="Aspetto">
    <?php foreach (\Aktora\Core\PanelTheme::APPEARANCES as $k => $l): ?>
    <label class="seg-opt"><input type="radio" name="appearance" value="<?= $e($k) ?>" <?= $panel['appearance'] === $k ? 'checked' : '' ?>><span><?= $e($l) ?></span></label>
    <?php endforeach; ?>
  </div>
  <p class="help">Automatico segue l'impostazione chiaro/scuro del computer o del telefono e cambia da solo quando il sistema passa al buio.</p>
  <div class="actions"><button class="btn" type="submit">Salva</button></div>
</form>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
