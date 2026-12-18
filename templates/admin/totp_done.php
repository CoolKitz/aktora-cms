<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('2FA attivata'); $bare = true; ob_start(); ?>
<h1><?= $e($t('2FA attivata')) ?></h1>
<p><?= $th('Conserva questi {b}codici di recupero{/b} in un posto sicuro: ognuno funziona una sola volta e ti permette di entrare se perdi il dispositivo. {b}Non verranno mostrati di nuovo.{/b}', ['b' => '<strong>', '/b' => '</strong>']) ?></p>
<div class="codes">
  <?php foreach ($codes as $c): ?><span><?= $e($c) ?></span><?php endforeach; ?>
</div>
<div class="actions">
  <button class="btn btn-ghost" type="button" data-copy="<?= $e(implode("\n", $codes)) ?>"><?= $e($t('Copia codici')) ?></button>
  <a class="btn" href="<?= $e($url('/admin')) ?>"><?= $e($t('Vai alla dashboard')) ?></a>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
