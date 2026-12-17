<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Conferma'; $bare = true; ob_start();
$hasPassword = (int)($user['has_password'] ?? 1) === 1; ?>
<h1>Conferma che sei tu</h1>
<?php if (!empty($error)): ?><div class="flash flash-error"><?= $e($error) ?></div><?php endif; ?>
<?php if (!empty($awaitingCode)): ?>
<p class="muted">Account Google confermato. Inserisci ora il codice dell'app di autenticazione.</p>
<form method="post" action="<?= $e($url('/admin/reauth/code')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <label for="code">Codice a 6 cifre</label>
  <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,8}" maxlength="8" required autofocus>
  <button class="btn btn-block" type="submit">Conferma</button>
</form>
<?php else: ?>
<p class="muted">Per le operazioni sensibili (utenti, impostazioni, 2FA) <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> chiede di confermare chi sei. La conferma vale 5 minuti.</p>
<?php if ($hasPassword): ?>
<form method="post" action="<?= $e($url('/admin/reauth')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <label for="password">Password di <?= $e($user['username'] ?? '') ?></label>
  <input type="password" id="password" name="password" required autocomplete="current-password" autofocus>
  <button class="btn btn-block" type="submit">Conferma</button>
</form>
<?php endif; ?>
<?php if (!empty($passkeys)): ?>
<?php if ($hasPassword): ?><div class="auth-or"><span>oppure</span></div><?php endif; ?>
<button class="btn btn-ghost btn-block" type="button" data-passkey-confirm data-options="<?= $e($url('/admin/reauth/passkey/options')) ?>" data-url="<?= $e($url('/admin/reauth/passkey')) ?>" data-token="<?= $e($csrf) ?>">Conferma con una passkey</button>
<p class="help passkey-message" role="alert" data-passkey-message hidden></p>
<?php endif; ?>
<?php if (!empty($google)): ?>
<?php if ($hasPassword): ?><div class="auth-or"><span>oppure</span></div><?php endif; ?>
<form method="post" action="<?= $e($url('/admin/reauth/google')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-ghost btn-block btn-google" type="submit">Conferma con Google</button>
</form>
<?php if ((int)($user['totp_enabled'] ?? 0) === 1): ?><p class="help">Dopo Google ti verrà chiesto anche il codice dell'app di autenticazione.</p><?php endif; ?>
<?php endif; ?>
<?php endif; ?>
<p class="auth-foot"><a href="<?= $e($url($back ?? '/admin')) ?>">Annulla</a></p>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
