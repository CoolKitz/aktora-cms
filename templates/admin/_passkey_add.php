<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php /* Adding a passkey: a name, the button (admin.js runs the ceremony), the message. $passkeysUnavailable: why not, or null. */ ?>
<?php if (empty($passkeysUnavailable)): ?>
<div class="passkey-add" data-passkey-create data-options="<?= $e($url('/admin/passkey/options')) ?>" data-url="<?= $e($url('/admin/passkey')) ?>" data-token="<?= $e($csrf) ?>">
  <label for="passkey-name"><?= $e($t('Nome della passkey')) ?> <span class="muted"><?= $e($t('(per riconoscerla, es. "iPhone di Mauro", "Mac dell\'ufficio")')) ?></span></label>
  <div class="inline"><input type="text" id="passkey-name" maxlength="<?= \Aktora\Auth\Passkeys::MAX_NAME ?>" class="grow" autocomplete="off"><button class="btn" type="button" data-passkey-start><?= $e($t('Aggiungi una passkey')) ?></button></div>
  <p class="help passkey-message" role="alert" data-passkey-message hidden></p>
  <?php if (empty($passkeysPinned)): ?><p class="help"><?= $th('Consiglio: imposta in Impostazioni l\'{b}indirizzo pubblico del sito{/b} in https (per esempio https://www.tuosito.it): le passkey vengono legate a quell\'indirizzo invece che a quello da cui è aperto il pannello.', ['b' => '<strong>', '/b' => '</strong>']) ?></p><?php endif; ?>
</div>
<?php else: ?>
<p class="flash flash-warn"><?= $e((string)$passkeysUnavailable) ?></p>
<?php endif; ?>
