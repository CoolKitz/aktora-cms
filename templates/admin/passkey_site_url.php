<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Indirizzo del sito'); $bare = true; ob_start(); ?>
<h1><?= $e($t('Indirizzo del sito')) ?></h1>
<p class="muted"><?= $th('Le passkey sono legate all\'indirizzo pubblico del sito, oggi {url}. Se è sbagliato, qui puoi sostituirlo con quello da cui stai usando il pannello; ogni altro cambio si fa da Impostazioni, dopo aver aggiunto la passkey. Gli altri amministratori ricevono un\'email.', ['url' => '<strong>' . $e($siteUrl !== '' ? $siteUrl : $t('non impostato')) . '</strong>']) ?></p>
<?php if ($here !== null): ?>
<form method="post" action="<?= $e($url('/admin/passkey/site-url')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <p><strong><?= $e($here) ?></strong></p>
  <button class="btn btn-block" type="submit"><?= $e($t('Usa questo indirizzo')) ?></button>
</form>
<?php else: ?>
<div class="flash flash-error"><?= $e($t('L\'indirizzo da cui è aperto il pannello non è valido: apri il pannello dall\'indirizzo giusto del sito.')) ?></div>
<?php endif; ?>
<div class="auth-foot"><a href="<?= $e($url('/admin/passkey/setup')) ?>"><?= $e($t('Torna alla passkey')) ?></a></div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
