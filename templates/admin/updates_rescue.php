<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Ritorno alla versione precedente'); $currentPath = '/admin/updates'; ob_start(); ?>
<h1><?= $e($t('Ritorno alla versione precedente')) ?></h1>
<div class="card" data-update-rescue="<?= $e($rescue['url']) ?>" data-update-secret="<?= $e($rescue['secret']) ?>" data-update-page="<?= $e($url('/admin/updates')) ?>">
  <p data-update-message><?= $th('{b}In corso…{/b} Tieni aperta questa pagina: prima viene rimesso il codice, poi il database.', ['b' => '<strong>', '/b' => '</strong>']) ?></p>
  <noscript><p><?= $e($t('Serve JavaScript per completare il ritorno indietro.')) ?></p></noscript>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
