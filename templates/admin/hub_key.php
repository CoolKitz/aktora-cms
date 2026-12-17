<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Chiave del sito'; $currentPath = '/admin/hub'; ob_start(); ?>
<h1>Chiave di aggiornamento per <?= $e($siteName) ?></h1>
<div class="card">
  <p><strong>Copiala adesso: questa è l'unica volta che si vede.</strong> Al server è andata solo la sua impronta; se la perdi, disattiva questo sito e creane uno nuovo.</p>
  <input type="text" class="mono hub-key" value="<?= $e($key) ?>" readonly aria-label="Chiave di aggiornamento" autocomplete="off" spellcheck="false">
  <ol class="hub-steps">
    <li>Nel pannello del sito: <strong>Sistema → Aggiornamenti → Impostazioni</strong>.</li>
    <li>Incolla la chiave in <strong>Chiave di aggiornamento</strong> e scegli il canale <strong><?= $preview ? 'Anteprima (o Stabile)' : 'Stabile' ?></strong>, poi Salva.</li>
    <li>Premi <strong>Controlla ora</strong>: il sito compare in Siti collegati con il suo stato.</li>
  </ol>
  <p class="help">Identificativo: <span class="mono"><?= $e($siteId) ?></span> · server: <span class="mono"><?= $e($server) ?></span>.</p>
  <div class="actions"><a class="btn btn-ghost" href="<?= $e($url('/admin/hub')) ?>">Torna a Siti collegati</a></div>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
