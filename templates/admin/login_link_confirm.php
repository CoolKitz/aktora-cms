<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Accesso con un link'); $bare = true; ob_start(); ?>
<h1 class="auth-title"><?= $e($t('Accesso con un link')) ?></h1>
<?php if (($state ?? '') === 'ok'): ?>
  <p class="muted"><?= $th('Stai per entrare come {user}.', ['user' => '<strong>' . $e($username) . '</strong>']) ?></p>
  <form method="post" action="<?= $e($url('/admin/login/link/conferma')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-block" type="submit" autofocus><?= $e($t('Accedi come {user}', ['user' => $username])) ?></button>
  </form>
  <p class="help"><?= $e($t('Se non hai chiesto tu questo accesso, chiudi la pagina: senza questo pulsante nessuno entra.')) ?></p>
<?php elseif (($state ?? '') === 'elsewhere'): ?>
  <div class="flash flash-error"><?= $e($t('Questo link funziona solo nel browser in cui hai chiesto l\'accesso.')) ?></div>
  <p class="muted"><?= $e($t('Torna su quel browser e aprilo lì, oppure scrivi nella pagina rimasta aperta il codice di 6 cifre che trovi nell\'email.')) ?></p>
<?php else: ?>
  <div class="flash flash-error"><?= $e($t('Il link non è valido o è scaduto (vale 15 minuti e una volta sola).')) ?></div>
  <p class="auth-foot"><a href="<?= $e($url('/admin/login/link')) ?>"><?= $e($t('Chiedine uno nuovo')) ?></a> · <a href="<?= $e($url('/admin/login')) ?>"><?= $e($t('Accedi')) ?></a></p>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
