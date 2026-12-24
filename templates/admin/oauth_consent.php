<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Autorizza {app}', ['app' => $clientName]); $bare = true; ob_start(); ?>
<h1 class="auth-title"><?= $e($t('Autorizzare {app}?', ['app' => $clientName])) ?></h1>
<p class="help center"><?= $e($t('Nome dichiarato dall\'applicazione: verifica soprattutto l\'indirizzo di ritorno qui sotto.')) ?></p>
<p><?= $th('L\'applicazione potrà lavorare su {site} con il tuo account ({user}) e solo con i permessi che scegli. Le pagine nuove nascono in bozza e le modifiche alle pagine pubblicate restano proposte da approvare.', ['site' => '<strong>' . $e($siteName) . '</strong>', 'user' => '<strong>' . $e($user['username'] ?? '') . '</strong>']) ?></p>
<div class="oauth-target">
  <small><?= $e($t('Al termine verrai rimandato a')) ?></small>
  <strong class="oauth-host"><?= $e($redirectHost) ?></strong>
</div>
<?php if ($loopback): ?>
<div class="flash flash-warn"><?= $e($t('Questo indirizzo è sul tuo computer: è normale per Claude Code, ma qualunque programma locale potrebbe usarlo. Autorizza solo se hai appena avviato tu il collegamento.')) ?></div>
<?php endif; ?>
<?php if ($tooMany): ?>
<div class="flash flash-error"><?= $e($t('Hai già il numero massimo di applicazioni collegate: scollegane una in Accesso AI.')) ?></div>
<?php endif; ?>
<form method="post" action="<?= $e($url('/admin/oauth/consent/' . $requestId)) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <?php if ($offered): ?>
  <label><?= $e($t('Permessi')) ?></label>
  <?php foreach ($offered as $s): ?>
    <label class="check"><input type="checkbox" name="scopes[]" value="<?= $e($s) ?>" <?= in_array($s, \Aktora\Mcp\Scopes::PUBLISHING, true) ? '' : 'checked' ?>> <span><?= $e($scopeLabel($s)) ?></span></label>
  <?php endforeach; ?>
  <?php if (array_intersect($offered, \Aktora\Mcp\Scopes::PUBLISHING) !== []): ?>
  <p class="help"><?= $e($t('Pubblicare è disattivato di proposito, per le pagine e per i frammenti: attivalo solo se vuoi che l\'assistente possa mettere online da solo le pagine e le modifiche ai frammenti già usati da pagine pubblicate.')) ?></p>
  <?php endif; ?>
  <?php else: ?>
  <div class="flash flash-error"><?= $e($t('Il tuo ruolo non può concedere nessuno dei permessi richiesti.')) ?></div>
  <?php endif; ?>
  <div class="actions">
    <?php if ($offered && !$tooMany): ?><button class="btn" type="submit" name="decision" value="approve"><?= $e($t('Autorizza')) ?></button><?php endif; ?>
    <button class="btn btn-ghost" type="submit" name="decision" value="deny"><?= $e($t('Rifiuta')) ?></button>
  </div>
  <p class="help"><?= $th('ID applicazione: {id}. Puoi scollegarla in qualsiasi momento da Accesso AI.', ['id' => '<span class="mono">' . $e($clientId) . '</span>']) ?></p>
</form>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
