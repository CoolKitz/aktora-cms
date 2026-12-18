<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Verifica in due passaggi'); $bare = true; ob_start(); ?>
<h1><?= $e($t('Verifica in due passaggi')) ?></h1>
<p class="muted"><?= $e($t('Inserisci il codice a 6 cifre generato dalla tua app di autenticazione.')) ?></p>
<?php if (!empty($error)): ?><div class="flash flash-error"><?= $e($error) ?></div><?php endif; ?>
<form method="post" action="<?= $e($url('/admin/login/2fa')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <label for="code"><?= $e($t('Codice')) ?></label>
  <input type="text" id="code" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" autofocus>
  <button class="btn btn-block" type="submit"><?= $e($t('Verifica')) ?></button>
  <details class="recovery-code">
    <summary><?= $e($t('Usa un codice di recupero')) ?></summary>
    <label for="recovery"><?= $e($t('Codice di recupero')) ?></label>
    <input type="text" id="recovery" name="recovery" maxlength="12" autocomplete="off">
  </details>
</form>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
