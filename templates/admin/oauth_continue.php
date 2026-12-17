<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Richiesta di accesso'; $bare = true; ob_start(); ?>
<h1 class="auth-title">Richiesta di accesso al sito</h1>
<p><strong><?= $e($clientName) ?></strong> chiede di collegarsi a <strong><?= $e($siteName) ?></strong> tramite MCP.</p>
<p class="muted">Dopo l'approvazione verrai rimandato a <strong class="oauth-host"><?= $e($redirectHost) ?></strong>. Se non hai avviato tu questo collegamento, chiudi la pagina.</p>
<a class="btn btn-block" href="<?= $e($url($continueUrl)) ?>">Continua su <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?></a>
<p class="help center">Ti verrà chiesto di accedere e di scegliere i permessi.</p>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
