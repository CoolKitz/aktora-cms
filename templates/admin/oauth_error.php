<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Autorizzazione non riuscita'); $bare = true; ob_start(); ?>
<h1 class="auth-title"><?= $e($t('Autorizzazione non riuscita')) ?></h1>
<div class="flash flash-error"><?= $e($message) ?></div>
<p class="muted"><?= $e($t('Nessun accesso è stato concesso. Puoi chiudere questa pagina.')) ?></p>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
