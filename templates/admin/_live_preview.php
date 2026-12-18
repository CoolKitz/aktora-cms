<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php /* Live preview next to (or under) the code editor. $liveUrl: where the form is sent; $liveName: frame name. */ ?>
  <div class="live-divider" role="separator" aria-orientation="vertical" aria-label="<?= $e($t('Allarga o stringi l\'anteprima (frecce sinistra e destra)')) ?>" tabindex="0" data-live-divider></div>
  <aside class="card live-preview" aria-label="<?= $e($t('Anteprima dal vivo')) ?>" data-live-preview data-no-dirty data-preview-url="<?= $e($liveUrl) ?>" data-live-name="<?= $e($liveName) ?>" data-live-window-url="<?= $e($liveWindowUrl) ?>">
    <div class="live-head">
      <h2><?= $e($t('Anteprima dal vivo')) ?></h2>
      <button class="btn btn-ghost btn-sm live-toggle" type="button" data-live-toggle aria-expanded="false"><?= $e($t('Mostra l\'anteprima')) ?></button>
    </div>
    <div class="live-body" data-live-body>
      <div class="live-tools">
        <div class="seg" role="group" aria-label="<?= $e($t('Dispositivo')) ?>">
          <button type="button" data-live-device="desktop" aria-pressed="true"><?= $e($t('Computer')) ?></button>
          <button type="button" data-live-device="tablet" aria-pressed="false"><?= $e($t('Tablet')) ?></button>
          <button type="button" data-live-device="phone" aria-pressed="false"><?= $e($t('Telefono')) ?></button>
        </div>
        <label class="check live-auto"><input type="checkbox" data-live-auto checked> <?= $e($t('Aggiorna da sola')) ?></label>
        <button class="btn btn-ghost btn-sm" type="button" data-live-refresh title="<?= $e($t('Aggiorna l\'anteprima (⌘↵ o Ctrl+Invio)')) ?>"><?= $e($t('Aggiorna')) ?></button>
        <button class="btn btn-ghost btn-sm" type="button" data-live-window title="<?= $e($t('Un\'altra finestra del pannello che si aggiorna insieme a questa: comoda con due schermi')) ?>"><?= $e($t('Apri in una finestra ↗')) ?></button>
      </div>
      <div class="live-frame" data-live-frame><iframe name="<?= $e($liveName) ?>" title="<?= $e($t('Anteprima con le modifiche non salvate')) ?>" sandbox="allow-scripts"></iframe></div>
      <p class="help m-0"><?= $e($t('Le modifiche non sono ancora salvate: qui le vedi prima. Link e moduli non portano da nessuna parte; script e animazioni funzionano.')) ?></p>
    </div>
  </aside>
