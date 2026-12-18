<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Accesso'); $bare = true; $mascot = true; ob_start(); ?>
<?php if (!empty($panelMoved)): ?><div class="flash flash-success"><?= $e($t('Il pannello ora è su questo indirizzo. Entra di nuovo: se sei un amministratore ti verrà chiesto di aggiungere una passkey per qui.')) ?></div><?php endif; ?>
<?php if (!empty($error)): ?><div class="flash flash-error"><?= $e($error) ?></div><?php endif; ?>
<form method="post" action="<?= $e($url('/admin/login')) ?>" autocomplete="on">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <label for="login"><?= $e($t('Email o nome utente')) ?></label>
  <input type="text" id="login" name="login" value="<?= $e($login ?? '') ?>" required autofocus autocomplete="username webauthn" maxlength="191">
  <label for="password"><?= $e($t('Password')) ?></label>
  <input type="password" id="password" name="password" required autocomplete="current-password">
  <?php if (!empty($turnstileSiteKey)): ?>
  <div class="cf-turnstile turnstile-box" data-sitekey="<?= $e($turnstileSiteKey) ?>" data-theme="auto" data-size="flexible" data-language="<?= $e(\Aktora\I18n\PanelText::lang()) ?>" data-appearance="interaction-only"></div>
  <script nonce="<?= $e($nonce) ?>" src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
  <?php endif; ?>
  <button class="btn btn-block" type="submit"><?= $e($t('Accedi')) ?></button>
</form>
<div class="auth-or"><span><?= $e($t('oppure')) ?></span></div>
<button class="btn btn-ghost btn-block" type="button" data-passkey-login data-options="<?= $e($url('/admin/login/passkey/options')) ?>" data-url="<?= $e($url('/admin/login/passkey')) ?>" data-token="<?= $e($csrf) ?>" hidden><?= $e($t('Accedi con una passkey')) ?></button>
<p class="help passkey-message" role="alert" data-passkey-message hidden></p>
<?php if (!empty($google)): ?>
<a class="btn btn-ghost btn-block btn-google" href="<?= $e($url('/admin/login/google')) ?>"><svg aria-hidden="true" width="18" height="18" viewBox="0 0 48 48"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.6 5.4 2.7 13.3l7.9 6.1C12.5 13.6 17.8 9.5 24 9.5z"/><path fill="#4285F4" d="M46.1 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.4c-.5 2.9-2.2 5.3-4.6 6.9l7.4 5.8c4.3-4 6.9-9.9 6.9-17.2z"/><path fill="#FBBC05" d="M10.6 28.6c-.5-1.4-.8-3-.8-4.6s.3-3.2.8-4.6l-7.9-6.1C1 16.6 0 20.2 0 24s1 7.4 2.7 10.7l7.9-6.1z"/><path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.4-5.8c-2.1 1.4-4.8 2.3-8.5 2.3-6.2 0-11.5-4.1-13.4-9.9l-7.9 6.1C6.6 42.6 14.6 48 24 48z"/></svg> <?= $e($t('Accedi con Google')) ?></a>
<?php endif; ?>
<?php if (!empty($loginLink)): ?><a class="btn btn-ghost btn-block" href="<?= $e($url('/admin/login/link')) ?>"><?= $e($t('Accedi con un link via email')) ?></a><?php endif; ?>
<?php if (!empty($canReset)): ?><p class="auth-foot"><a href="<?= $e($url('/admin/forgot')) ?>"><?= $e($t('Password dimenticata?')) ?></a></p><?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
