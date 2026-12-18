<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Indirizzo del pannello'); $bare = true; ob_start(); ?>
<h1 class="auth-title"><?= $e($t('Pannello su questo indirizzo')) ?></h1>
<p><?= $e($t('Questo indirizzo arriva al sito giusto. Confermi di spostare il pannello qui?')) ?></p>
<p class="mono"><?= $e($panelUrl) ?>/admin</p>
<ul class="help">
  <li><?= $e($t('Da ora il pannello si apre solo qui; {site}/admin porterà qui.', ['site' => (string)$site])) ?></li>
  <li><?= $e($t('Dovrai entrare di nuovo, e le passkey vanno aggiunte di nuovo per questo indirizzo.')) ?></li>
  <li><?= $th('Se usi l\'accesso con Google, aggiungi in Google Cloud l\'indirizzo {url}.', ['url' => '<span class="mono">' . $e($panelUrl) . '/oauth/google/callback</span>']) ?></li>
</ul>
<form method="post" action="<?= $e($url('/aktora/panel-check/' . $token)) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn" type="submit"><?= $e($t('Sposta il pannello qui')) ?></button>
</form>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
