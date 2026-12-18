<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Anteprima dal vivo'); $plain = true; ob_start(); ?>
<div class="live-window" data-live-window-page>
  <p class="live-window-note"><?= $e($t('Anteprima dal vivo: si aggiorna insieme all\'editor che l\'ha aperta, con le modifiche non ancora salvate. Chiudi questa finestra quando hai finito.')) ?></p>
  <div class="live-window-frame" data-live-window-frame></div>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
