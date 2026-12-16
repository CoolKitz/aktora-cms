<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Autorizza ' . $clientName; $bare = true; ob_start(); ?>
<h1 class="auth-title">Autorizzare <?= $e($clientName) ?>?</h1>
<p class="help center">Nome dichiarato dall'applicazione: verifica soprattutto l'indirizzo di ritorno qui sotto.</p>
<p>L'applicazione potrà lavorare su <strong><?= $e($siteName) ?></strong> con il tuo account (<strong><?= $e($user['username'] ?? '') ?></strong>) e solo con i permessi che scegli. Le pagine nuove nascono in bozza e le modifiche alle pagine pubblicate restano proposte da approvare.</p>
<div class="oauth-target">
  <small>Al termine verrai rimandato a</small>
  <strong class="oauth-host"><?= $e($redirectHost) ?></strong>
</div>
<?php if ($loopback): ?>
<div class="flash flash-warn">Questo indirizzo è sul tuo computer: è normale per Claude Code, ma qualunque programma locale potrebbe usarlo. Autorizza solo se hai appena avviato tu il collegamento.</div>
<?php endif; ?>
<?php if ($tooMany): ?>
<div class="flash flash-error">Hai già il numero massimo di applicazioni collegate: scollegane una in Accesso AI.</div>
<?php endif; ?>
<form method="post" action="<?= $e($url('/admin/oauth/consent/' . $requestId)) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <?php if ($offered): ?>
  <label>Permessi</label>
  <?php foreach ($offered as $s): ?>
    <label class="check"><input type="checkbox" name="scopes[]" value="<?= $e($s) ?>" <?= $s === 'pages:publish' ? '' : 'checked' ?>> <span><?= $e($scopeLabel($s)) ?></span></label>
  <?php endforeach; ?>
  <p class="help">Pubblicare è disattivato di proposito: attivalo solo se vuoi che l'assistente possa mettere online le pagine da solo.</p>
  <?php else: ?>
  <div class="flash flash-error">Il tuo ruolo non può concedere nessuno dei permessi richiesti.</div>
  <?php endif; ?>
  <div class="actions">
    <?php if ($offered && !$tooMany): ?><button class="btn" type="submit" name="decision" value="approve">Autorizza</button><?php endif; ?>
    <button class="btn btn-ghost" type="submit" name="decision" value="deny">Rifiuta</button>
  </div>
  <p class="help">ID applicazione: <span class="mono"><?= $e($clientId) ?></span>. Puoi scollegarla in qualsiasi momento da Accesso AI.</p>
</form>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
