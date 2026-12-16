<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Anteprima — ' . $previewTitle; $plain = true; ob_start();
$devices = ['computer' => 'Computer', 'tablet' => 'Tablet', 'telefono' => 'Telefono'];
$schemes = ['auto' => 'Automatico', 'chiaro' => 'Chiaro', 'scuro' => 'Scuro'];
?>
<div class="preview-page" data-preview-page>
  <div class="preview-bar">
    <a class="btn btn-ghost btn-sm" href="<?= $e($backUrl) ?>">← Torna</a>
    <strong class="preview-title"><?= $e($previewTitle) ?></strong>
    <div class="preview-controls">
      <div class="segmented" role="group" aria-label="Larghezza">
        <?php foreach ($devices as $k => $label): ?><button type="button" class="btn btn-ghost btn-sm" data-preview-device="<?= $e($k) ?>" aria-pressed="<?= $k === $device ? 'true' : 'false' ?>"><?= $e($label) ?></button><?php endforeach; ?>
      </div>
      <div class="segmented" role="group" aria-label="Colori">
        <?php foreach ($schemes as $k => $label): ?><button type="button" class="btn btn-ghost btn-sm" data-preview-scheme="<?= $e($k) ?>" aria-pressed="<?= $k === $scheme ? 'true' : 'false' ?>"><?= $e($label) ?></button><?php endforeach; ?>
      </div>
      <a class="btn btn-ghost btn-sm" href="<?= $e($frameUrl) ?>" target="_blank" rel="noopener">Apri a tutta pagina ↗</a>
    </div>
  </div>
  <p class="help preview-note">La pagina è isolata dal pannello: i suoi script funzionano ma non vedono la tua sessione, e ciò che salva nel browser (per esempio la scelta del tema) vale solo finché l'anteprima è aperta.</p>
  <div class="preview-stage" data-device="<?= $e($device) ?>">
    <iframe class="preview-frame" src="<?= $e($frameUrl) ?>" title="Anteprima di <?= $e($previewTitle) ?>" sandbox="allow-scripts allow-forms allow-popups" data-scheme="<?= $e($scheme) ?>"></iframe>
  </div>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
