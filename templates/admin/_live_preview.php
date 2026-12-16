<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php /* Live preview next to (or under) the code editor. $liveUrl: where the form is sent; $liveName: frame name. */ ?>
  <div class="live-divider" role="separator" aria-orientation="vertical" aria-label="Allarga o stringi l'anteprima (frecce sinistra e destra)" tabindex="0" data-live-divider></div>
  <aside class="card live-preview" aria-label="Anteprima dal vivo" data-live-preview data-no-dirty data-preview-url="<?= $e($liveUrl) ?>" data-live-name="<?= $e($liveName) ?>" data-live-window-url="<?= $e($liveWindowUrl) ?>">
    <div class="live-head">
      <h2>Anteprima dal vivo</h2>
      <button class="btn btn-ghost btn-sm live-toggle" type="button" data-live-toggle aria-expanded="false">Mostra l'anteprima</button>
    </div>
    <div class="live-body" data-live-body>
      <div class="live-tools">
        <div class="seg" role="group" aria-label="Dispositivo">
          <button type="button" data-live-device="desktop" aria-pressed="true">Computer</button>
          <button type="button" data-live-device="tablet" aria-pressed="false">Tablet</button>
          <button type="button" data-live-device="phone" aria-pressed="false">Telefono</button>
        </div>
        <label class="check live-auto"><input type="checkbox" data-live-auto checked> Aggiorna da sola</label>
        <button class="btn btn-ghost btn-sm" type="button" data-live-refresh title="Aggiorna l'anteprima (⌘↵ o Ctrl+Invio)">Aggiorna</button>
        <button class="btn btn-ghost btn-sm" type="button" data-live-window title="Un'altra finestra del pannello che si aggiorna insieme a questa: comoda con due schermi">Apri in una finestra ↗</button>
      </div>
      <div class="live-frame" data-live-frame><iframe name="<?= $e($liveName) ?>" title="Anteprima con le modifiche non salvate" sandbox="allow-scripts"></iframe></div>
      <p class="help m-0">Le modifiche non sono ancora salvate: qui le vedi prima. Link e moduli non portano da nessuna parte; script e animazioni funzionano.</p>
    </div>
  </aside>
