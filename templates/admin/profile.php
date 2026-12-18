<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Profilo'); $currentPath = '/admin/profile'; ob_start();
$hasPassword = (int)($user['has_password'] ?? 1) === 1; ?>
<h1><?= $e($t('Il tuo profilo')) ?></h1>
<div class="grid grid-2">
  <div class="card">
    <p><small><?= $e($t('Utente')) ?></small><br><strong><?= $e($user['username']) ?></strong></p>
    <p><small><?= $e($t('Email')) ?></small><br><?= $e($user['email']) ?></p>
    <p><small><?= $e($t('Ruolo')) ?></small><br><?= $e(\Aktora\Users\Roles::label((string)$user['role'])) ?></p>
    <p><small>2FA</small><br><?= $e((int)$user['totp_enabled'] ? $t('attiva') : $t('non attiva')) ?> · <a href="<?= $e($url('/admin/2fa/setup')) ?>"><?= $e((int)$user['totp_enabled'] ? $t('sostituisci dispositivo') : $t('attiva ora')) ?></a></p>
  </div>
  <form method="post" action="<?= $e($url('/admin/profile/password')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong><?= $e($hasPassword ? $t('Cambia password') : $t('Imposta una password')) ?></strong>
    <?php if (!empty($errors)): ?><div class="errors mt-s"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <?php if ($hasPassword): ?>
    <label for="current_password"><?= $e($t('Password attuale')) ?></label>
    <input type="password" id="current_password" name="current_password" required autocomplete="current-password">
    <?php else: ?>
    <p class="muted"><?= $e($t('Oggi entri solo con Google. Una password è una seconda via, utile se Google non è disponibile.')) ?></p>
    <?php endif; ?>
    <label for="new_password"><?= $e($t('Nuova password (min. 12 caratteri)')) ?></label>
    <input type="password" id="new_password" name="new_password" required minlength="12" autocomplete="new-password">
    <label for="confirm_password"><?= $e($t('Conferma nuova password')) ?></label>
    <input type="password" id="confirm_password" name="confirm_password" required minlength="12" autocomplete="new-password">
    <div class="actions"><button class="btn" type="submit"><?= $e($hasPassword ? $t('Aggiorna password') : $t('Imposta la password')) ?></button></div>
  </form>
  <?php if (!empty($google) || !empty($user['google_sub'])): ?>
  <div class="card">
    <strong><?= $e($t('Accesso con Google')) ?></strong>
    <?php if (!empty($user['google_sub'])): ?>
      <p class="muted"><?= $th('Collegato a {email}.', ['email' => '<strong>' . $e((string)($user['google_email'] ?? '')) . '</strong>']) ?><?= (int)$user['totp_enabled'] ? ' ' . $e($t('Dopo Google ti viene comunque chiesto il codice della verifica in due passaggi.')) : '' ?></p>
      <form method="post" action="<?= $e($url('/admin/profile/google/unlink')) ?>">
        <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
        <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e($t('Scollegare l\'account Google?')) ?>" <?= $hasPassword ? '' : 'disabled' ?>><?= $e($t('Scollega')) ?></button>
      </form>
      <?php if (!$hasPassword): ?><p class="help"><?= $e($t('Per scollegarlo imposta prima una password.')) ?></p><?php endif; ?>
    <?php else: ?>
      <p class="muted"><?= $e($t('Collega il tuo account Google per entrare con un clic. {brand} ricorda l\'account scelto, non solo l\'email.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
      <form method="post" action="<?= $e($url('/admin/profile/google')) ?>">
        <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
        <button class="btn btn-ghost btn-sm btn-google" type="submit"><?= $e($t('Collega Google')) ?></button>
      </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<div class="card" id="passkey">
  <h2 class="mt-0"><?= $e($t('Passkey')) ?></h2>
  <p class="help"><?= $e($t('Con una passkey entri con l\'impronta, il volto o il PIN del dispositivo, senza password né codice, e confermi così anche le operazioni delicate. Puoi averne più di una (telefono, computer, chiavetta).')) ?><?= !empty($passkeyRequired) ? ' <strong>' . $e($t('Il tuo ruolo ne richiede almeno una.')) . '</strong>' : '' ?> <?= $e($t('A ogni passkey aggiunta o rimossa ricevi un\'email.')) ?></p>
  <?php if (!empty($passkeys)): ?>
  <table>
    <thead><tr><th><?= $e($t('Nome')) ?></th><th><?= $e($t('Aggiunta')) ?></th><th><?= $e($t('Ultimo uso')) ?></th><th></th><th class="actions-col"></th></tr></thead>
    <tbody>
    <?php foreach ($passkeys as $pk): ?>
      <tr>
        <td><?= $e((string)$pk['name']) ?></td>
        <td><?= $e($time->format((string)$pk['created_at'])) ?></td>
        <td><?= $pk['last_used_at'] !== null ? $e($time->format((string)$pk['last_used_at'])) : '<span class="muted">' . $e($t('mai')) . '</span>' ?></td>
        <td><?php if ((int)$pk['backed_up'] === 1): ?><span class="badge" title="<?= $e($t('Copiata dal gestore delle password sugli altri dispositivi dello stesso account')) ?>"><?= $e($t('sincronizzata')) ?></span><?php endif; ?></td>
        <td><form method="post" action="<?= $e($url('/admin/passkey/' . (int)$pk['id'] . '/delete')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Rimuovere?')) ?>"><?= $e($t('Rimuovi')) ?></button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?><p class="muted"><?= $e($t('Nessuna passkey.')) ?></p><?php endif; ?>
  <?= $view->render('admin/_passkey_add', get_defined_vars()) ?>
</div>
<form method="post" action="<?= $e($url('/admin/profile/language')) ?>" class="card" id="language">
  <h2><?= $e($t('Lingua del pannello')) ?></h2>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <label for="lang"><?= $e($t('Lingua')) ?></label>
  <select id="lang" name="lang">
    <?php $siteLang = $panelLang ?? \Aktora\I18n\PanelText::DEFAULT; ?>
    <option value=""<?= (string)($user['lang'] ?? '') === '' ? ' selected' : '' ?>><?= $e($t('Come il sito ({lang})', ['lang' => \Aktora\I18n\PanelText::LANGUAGES[$siteLang] ?? $siteLang])) ?></option>
    <?php foreach (\Aktora\I18n\PanelText::LANGUAGES as $k => $l): ?><option value="<?= $e($k) ?>" lang="<?= $e($k) ?>"<?= (string)($user['lang'] ?? '') === $k ? ' selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
  </select>
  <p class="help"><?= $e($t('Vale solo per te: pannello, email e PDF che ricevi. Il sito pubblico non cambia.')) ?></p>
  <div class="actions"><button class="btn" type="submit"><?= $e($t('Salva')) ?></button></div>
</form>
<form method="post" action="<?= $e($url('/admin/profile/appearance')) ?>" class="card" id="appearance" data-appearance-form>
  <h2><?= $e($t('Aspetto del pannello')) ?></h2>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <p class="help"><?= $e($t('Vale solo per te. Il cambio si vede subito.')) ?></p>
  <fieldset class="theme-choice"><legend class="sr-only"><?= $e($t('Stile')) ?></legend>
    <?php foreach (\Aktora\Core\PanelTheme::THEMES as $k => $l): ?>
    <label><input type="radio" name="theme" value="<?= $e($k) ?>" <?= $panel['theme'] === $k ? 'checked' : '' ?>><span class="theme-swatch sw-<?= $e($k) ?>" aria-hidden="true"></span><?= $e($t($l)) ?><small><?= $e($k === 'glass' ? $t('Pannelli di vetro sui colori del logo') : $t('Sobrio, a tinta unita, più leggero sui computer datati')) ?></small></label>
    <?php endforeach; ?>
  </fieldset>
  <label><?= $e($t('Aspetto')) ?></label>
  <div class="seg" role="radiogroup" aria-label="<?= $e($t('Aspetto')) ?>">
    <?php foreach (\Aktora\Core\PanelTheme::APPEARANCES as $k => $l): ?>
    <label class="seg-opt"><input type="radio" name="appearance" value="<?= $e($k) ?>" <?= $panel['appearance'] === $k ? 'checked' : '' ?>><span><?= $e($t($l)) ?></span></label>
    <?php endforeach; ?>
  </div>
  <p class="help"><?= $e($t('Automatico segue l\'impostazione chiaro/scuro del computer o del telefono e cambia da solo quando il sistema passa al buio.')) ?></p>
  <div class="actions"><button class="btn" type="submit"><?= $e($t('Salva')) ?></button></div>
</form>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
