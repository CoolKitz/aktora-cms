<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Chiave del sito'); $currentPath = '/admin/hub'; ob_start(); ?>
<h1><?= $e($t('Chiave di aggiornamento per {site}', ['site' => $siteName])) ?></h1>
<div class="card">
  <p><strong><?= $e($t('Copiala adesso: questa è l\'unica volta che si vede.')) ?></strong> <?= $e($t('Al server è andata solo la sua impronta; se la perdi, disattiva questo sito e creane uno nuovo.')) ?></p>
  <input type="text" class="mono hub-key" value="<?= $e($key) ?>" readonly aria-label="<?= $e($t('Chiave di aggiornamento')) ?>" autocomplete="off" spellcheck="false">
  <ol class="hub-steps">
    <li><?= $th('Nel pannello del sito: {b}Sistema → Aggiornamenti → Impostazioni{/b}.', ['b' => '<strong>', '/b' => '</strong>']) ?></li>
    <li><?= $th('Incolla la chiave in {b}Chiave di aggiornamento{/b} e scegli il canale {channel}, poi Salva.', ['b' => '<strong>', '/b' => '</strong>', 'channel' => '<strong>' . $e($preview ? $t('Anteprima (o Stabile)') : $t('Stabile')) . '</strong>']) ?></li>
    <li><?= $th('Premi {b}Controlla ora{/b}: il sito compare in Siti collegati con il suo stato.', ['b' => '<strong>', '/b' => '</strong>']) ?></li>
  </ol>
  <p class="help"><?= $th('Identificativo: {id} · server: {server}.', ['id' => '<span class="mono">' . $e($siteId) . '</span>', 'server' => '<span class="mono">' . $e($server) . '</span>']) ?></p>
  <div class="actions"><a class="btn btn-ghost" href="<?= $e($url('/admin/hub')) ?>"><?= $e($t('Torna a Siti collegati')) ?></a></div>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
