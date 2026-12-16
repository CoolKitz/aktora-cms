<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Nuova password'; $bare = true; ob_start(); ?>
<h1 class="auth-title">Nuova password</h1>
<?php if (empty($valid)): ?>
  <div class="flash flash-error">Il link non è valido o è scaduto (vale 30 minuti e una volta sola).</div>
  <p class="auth-foot"><a href="<?= $e($url('/admin/forgot')) ?>">Chiedine uno nuovo</a> · <a href="<?= $e($url('/admin/login')) ?>">Accedi</a></p>
<?php else: ?>
  <?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
  <p class="muted">Account <strong><?= $e($username) ?></strong>. Dopo il cambio tutte le sessioni aperte verranno chiuse.</p>
  <form method="post" action="<?= $e($url('/admin/reset')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="text" name="username" value="<?= $e($username) ?>" autocomplete="username" hidden>
    <label for="new_password">Nuova password</label>
    <input type="password" id="new_password" name="new_password" required autofocus autocomplete="new-password" minlength="12">
    <label for="confirm_password">Ripeti la nuova password</label>
    <input type="password" id="confirm_password" name="confirm_password" required autocomplete="new-password" minlength="12">
    <p class="help">Almeno 12 caratteri, senza il nome utente o l'email. Una frase lunga è più sicura e facile da ricordare.</p>
    <button class="btn btn-block" type="submit">Salva la nuova password</button>
  </form>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
