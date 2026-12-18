<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Richiesta di accesso'); $bare = true; ob_start(); ?>
<h1 class="auth-title"><?= $e($t('Richiesta di accesso al sito')) ?></h1>
<p><?= $th('{app} chiede di collegarsi a {site} tramite MCP.', ['app' => '<strong>' . $e($clientName) . '</strong>', 'site' => '<strong>' . $e($siteName) . '</strong>']) ?></p>
<p class="muted"><?= $th('Dopo l\'approvazione verrai rimandato a {host}. Se non hai avviato tu questo collegamento, chiudi la pagina.', ['host' => '<strong class="oauth-host">' . $e($redirectHost) . '</strong>']) ?></p>
<a class="btn btn-block" href="<?= $e($url($continueUrl)) ?>"><?= $e($t('Continua su {brand}', ['brand' => \Aktora\Core\Brand::NAME])) ?></a>
<p class="help center"><?= $e($t('Ti verrà chiesto di accedere e di scegliere i permessi.')) ?></p>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
