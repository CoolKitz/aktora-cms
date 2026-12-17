<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Configura la verifica in due passaggi'; $bare = true; ob_start(); ?>
<h1>Configura la verifica in due passaggi</h1>
<?php if (!empty($alreadyEnabled)): ?>
  <div class="flash flash-success">La 2FA è già attiva. Completando questa procedura sostituirai il dispositivo attuale.</div>
<?php else: ?>
  <p class="muted">Per il tuo ruolo la 2FA è obbligatoria. Usa un'app di autenticazione (Google Authenticator, Authy, 1Password, Bitwarden…).</p>
<?php endif; ?>
<p><small>Account</small><br><strong><?= $e($account) ?></strong></p>
<?php if ($qr !== null): ?>
<p><small>Inquadra il codice QR con l'app di autenticazione</small></p>
<div class="qr"><img src="<?= $e($qr) ?>" alt="Codice QR per l'app di autenticazione" width="200" height="200"></div>
<?php else: ?>
<p class="help">Il nome del sito è troppo lungo per un codice QR: inserisci nell'app la chiave qui sotto.</p>
<?php endif; ?>
<details class="mt-s"<?= $qr === null ? ' open' : '' ?>><summary class="muted">Non riesci a inquadrarlo? Inserisci la chiave a mano</summary>
  <p><small>Chiave segreta (tipo "basato sul tempo")</small></p>
  <div class="secret"><?= $e($secretChunks) ?></div>
  <p class="mt-s"><a href="<?= $e($uri) ?>">Apri direttamente nell'app di autenticazione</a> <small>(da smartphone)</small></p>
</details>
<form method="post" action="<?= $e($url('/admin/2fa/setup')) ?>" class="mt-l">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <label for="code">Codice a 6 cifre mostrato dall'app</label>
  <input type="text" id="code" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required autofocus>
  <button class="btn btn-block" type="submit">Attiva 2FA</button>
</form>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
