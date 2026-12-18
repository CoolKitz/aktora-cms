<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Password dimenticata'); $bare = true; ob_start(); ?>
<h1 class="auth-title"><?= $e($t('Password dimenticata')) ?></h1>
<?php if (!empty($unavailable)): ?>
  <p class="muted"><?= $e($t('Il recupero via email non è attivo su questo sito. Chiedi a un amministratore di inviarti un link per reimpostare la password (Utenti).')) ?></p>
<?php elseif (!empty($sent)): ?>
  <div class="flash flash-success"><?= $e($t('Se l\'indirizzo corrisponde a un account, entro pochi minuti arriverà un\'email con un link per impostare una nuova password. Il link vale 30 minuti.')) ?></div>
  <p class="help"><?= $e($t('Non è arrivato nulla? Controlla lo spam. Per sicurezza i link si possono chiedere solo poche volte all\'ora.')) ?></p>
<?php else: ?>
  <?php if (!empty($error)): ?><div class="flash flash-error"><?= $e($error) ?></div><?php endif; ?>
  <p class="muted"><?= $e($t('Scrivi email o nome utente: riceverai un link per impostare una nuova password.')) ?></p>
  <form method="post" action="<?= $e($url('/admin/forgot')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <label for="login"><?= $e($t('Email o nome utente')) ?></label>
    <input type="text" id="login" name="login" value="<?= $e($login ?? '') ?>" required autofocus autocomplete="username" maxlength="191">
    <?php if (!empty($turnstileSiteKey)): ?>
    <div class="cf-turnstile turnstile-box" data-sitekey="<?= $e($turnstileSiteKey) ?>" data-theme="auto" data-size="flexible" data-language="<?= $e(\Aktora\I18n\PanelText::lang()) ?>" data-appearance="interaction-only"></div>
    <script nonce="<?= $e($nonce) ?>" src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    <?php endif; ?>
    <button class="btn btn-block" type="submit"><?= $e($t('Invia il link')) ?></button>
  </form>
<?php endif; ?>
<p class="auth-foot"><a href="<?= $e($url('/admin/login')) ?>"><?= $e($t('← Torna all\'accesso')) ?></a></p>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
