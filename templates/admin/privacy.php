<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Privacy (GDPR)'); $currentPath = '/admin/privacy'; ob_start(); ?>
<h1><?= $e($t('Privacy (GDPR)')) ?></h1>
<div class="grid grid-2">
  <form method="post" action="<?= $e($url('/admin/privacy/settings')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong><?= $e($t('Conservazione dei dati')) ?></strong>
    <label for="form_retention_days"><?= $e($t('Elimina i messaggi dei moduli dopo (giorni, 0 = mai)')) ?></label>
    <input type="number" id="form_retention_days" name="form_retention_days" min="0" max="3650" value="<?= $e($values['form_retention_days']) ?>">
    <label for="audit_retention_days"><?= $e($t('Elimina il registro attività dopo (giorni, 0 = mai)')) ?></label>
    <input type="number" id="audit_retention_days" name="audit_retention_days" min="0" max="3650" value="<?= $e($values['audit_retention_days']) ?>">
    <label class="check"><input type="checkbox" name="anonymize_ip" value="1" <?= $values['anonymize_ip'] === '1' ? 'checked' : '' ?>> <?= $e($t('Anonimizza l\'IP e non salvare il browser di chi compila i moduli')) ?></label>
    <p class="help"><?= $e($t('Vale ovunque {brand} tiene traccia di un invio: messaggio salvato, email di notifica e registro attività (l\'ultima parte dell\'IP viene azzerata, per esempio 93.40.12.0). Gli accessi al pannello conservano l\'IP completo per la sicurezza.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
    <p class="help"><?= $e($t('{brand} non imposta cookie sulle pagine pubbliche: il banner cookie serve solo se le pagine o i plugin usano strumenti di terze parti (analytics, mappe, video…).', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
    <div class="actions"><button class="btn" type="submit"><?= $e($t('Salva')) ?></button></div>
  </form>
  <form method="get" action="<?= $e($url('/admin/privacy')) ?>" class="card">
    <strong><?= $e($t('Richieste degli interessati')) ?></strong>
    <p class="muted"><?= $e($t('Cerca i messaggi che contengono l\'email (o un altro dato) di una persona per esportarli (diritto di accesso) o eliminarli (diritto all\'oblio).')) ?></p>
    <label for="q"><?= $e($t('Email o testo (min. 3 caratteri)')) ?></label>
    <input type="text" id="q" name="q" value="<?= $e($q) ?>" minlength="3" required>
    <div class="actions"><button class="btn btn-ghost" type="submit"><?= $e($t('Cerca')) ?></button></div>
  </form>
</div>
<?php if ($q !== ''): ?>
<div class="card">
  <div class="toolbar">
    <strong><?= $e(count($results) === 1 ? $t('1 messaggio trovato per “{q}”', ['q' => $q]) : $t('{n} messaggi trovati per “{q}”', ['n' => count($results), 'q' => $q])) ?></strong>
    <?php if ($results): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/privacy/export?q=' . rawurlencode($q))) ?>"><?= $e($t('Esporta JSON')) ?></a><?php endif; ?>
  </div>
  <?php foreach ($results as $r): ?>
    <div class="privacy-row">
      <span class="mono muted"><?= $e($r['form_name']) ?> · <?= $e($time->format($r['created_at'])) ?></span>
      <table><?php foreach ($r['fields'] as $k => $v): if ((string)$v === '') continue; ?><tr><th class="w-160"><?= $e($k) ?></th><td class="pre-wrap"><?= $e($v) ?></td></tr><?php endforeach; ?></table>
    </div>
  <?php endforeach; ?>
  <?php if ($results): ?>
  <form method="post" action="<?= $e($url('/admin/privacy/erase')) ?>" class="inline mt-l">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="q" value="<?= $e($q) ?>">
    <input class="maxw-200" type="text" name="confirm" placeholder="<?= $e($t('Scrivi {word}', ['word' => $t('ELIMINA')])) ?>" required autocomplete="off">
    <button class="btn btn-danger btn-sm" type="submit"><?= $e($t('Elimina tutti questi messaggi')) ?></button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
