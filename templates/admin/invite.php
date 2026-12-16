<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Invito'; $bare = true; ob_start(); ?>
<h1 class="auth-title">Benvenuto</h1>
<?php if (empty($valid)): ?>
  <div class="flash flash-error">L'invito non è valido o è scaduto (vale 7 giorni e una volta sola). Chiedi all'amministratore di inviarne uno nuovo.</div>
  <p class="auth-foot"><a href="<?= $e($url('/admin/login')) ?>">Vai all'accesso</a></p>
<?php else: ?>
  <?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
  <p class="muted">Account <strong><?= $e($username) ?></strong> (<?= $e($email) ?>). Scegli come entrare nel pannello<?= $google ? ': con Google, con una password, o con tutti e due (la password puoi aggiungerla anche dopo, dal profilo)' : '' ?>.<?= $needs2fa ? ' Subito dopo attiverai la verifica in due passaggi con un\'app di autenticazione.' : '' ?></p>
  <?php if ($google): ?>
  <form method="post" action="<?= $e($url('/admin/invito/google')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost btn-block btn-google" type="submit">Collega il mio account Google</button>
  </form>
  <div class="auth-or"><span>oppure scegli una password</span></div>
  <?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/invito')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="text" name="username" value="<?= $e($username) ?>" autocomplete="username" hidden>
    <label for="new_password">Password</label>
    <input type="password" id="new_password" name="new_password" required autocomplete="new-password" minlength="12">
    <label for="confirm_password">Ripeti la password</label>
    <input type="password" id="confirm_password" name="confirm_password" required autocomplete="new-password" minlength="12">
    <p class="help">Almeno 12 caratteri, senza il nome utente o l'email.</p>
    <button class="btn btn-block" type="submit">Salva la password ed entra</button>
  </form>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
