<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Accesso con un link'); $bare = true; ob_start(); ?>
<h1 class="auth-title"><?= $e($t('Accesso con un link')) ?></h1>
<?php if (!empty($sent)): ?>
  <?php if (!empty($error)): ?><div class="flash flash-error"><?= $e($error) ?></div><?php else: ?>
  <div class="flash flash-success"><?= $e($t('Se l\'account esiste e può entrare con un link, entro pochi minuti arriverà un\'email con il link e un codice. Valgono 15 minuti, una volta sola.')) ?></div>
  <?php endif; ?>
  <p class="muted"><?= $th('Apri il link {b}in questo browser{/b}. Se leggi l\'email su un altro dispositivo, scrivi qui il codice di 6 cifre.', ['b' => '<strong>', '/b' => '</strong>']) ?></p>
  <form method="post" action="<?= $e($url('/admin/login/link/codice')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <label for="code"><?= $e($t('Codice dall\'email')) ?></label>
    <input type="text" id="code" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required autofocus>
    <button class="btn btn-block" type="submit"><?= $e($t('Accedi con il codice')) ?></button>
  </form>
  <p class="help"><?= $e($t('Non è arrivato nulla? Controlla lo spam. Per sicurezza i link si possono chiedere solo poche volte all\'ora, e gli amministratori entrano con la passkey.')) ?></p>
<?php else: ?>
  <?php if (!empty($error)): ?><div class="flash flash-error"><?= $e($error) ?></div><?php endif; ?>
  <p class="muted"><?= $e($t('Scrivi email o nome utente: riceverai un link per entrare senza password. Se hai la verifica in due passaggi, dopo il link ti verrà chiesto il codice.')) ?></p>
  <form method="post" action="<?= $e($url('/admin/login/link')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <label for="login"><?= $e($t('Email o nome utente')) ?></label>
    <input type="text" id="login" name="login" value="<?= $e($login ?? '') ?>" required autofocus autocomplete="username" maxlength="191">
    <?php if (!empty($turnstileSiteKey)): ?>
    <div class="cf-turnstile turnstile-box" data-sitekey="<?= $e($turnstileSiteKey) ?>" data-theme="auto" data-size="flexible" data-language="<?= $e(\Aktora\I18n\PanelText::lang()) ?>" data-appearance="interaction-only"></div>
    <script nonce="<?= $e($nonce) ?>" src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    <?php endif; ?>
    <button class="btn btn-block" type="submit"><?= $e($t('Mandami il link')) ?></button>
  </form>
<?php endif; ?>
<p class="auth-foot"><a href="<?= $e($url('/admin/login')) ?>"><?= $e($t('← Torna all\'accesso')) ?></a></p>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
