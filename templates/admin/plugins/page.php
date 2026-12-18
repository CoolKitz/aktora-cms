<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $pageTitle; $currentPath = '/admin/plugins'; ob_start(); ?>
<div class="toolbar">
  <h1><?= $e($pageTitle) ?> <small class="muted"><?= $e($t('plugin {slug}', ['slug' => $pluginSlug])) ?></small></h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/plugins')) ?>"><?= $e($t('Tutti i plugin')) ?></a>
</div>
<div class="card wp-plugin-page">
<?= $pluginHtml ?>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
