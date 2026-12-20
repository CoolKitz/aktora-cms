<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php ob_start();
$pending = (int)$rev['pending'] === 1;
$changed = array_values(array_filter($sections, fn($s) => $s['changed']));
$same = array_map(fn($s) => $s['label'], array_values(array_filter($sections, fn($s) => !$s['changed'])));
$line = static function (array $l) use ($e): string {
    if (isset($l['mid']) && $l['mid'] !== '') {
        return $e($l['pre']) . '<mark>' . $e($l['mid']) . '</mark>' . $e($l['suf']);
    }
    return $e($l['text']);
};
?>
<div class="toolbar">
  <h1><?= $e($t('Confronto · {subject}', ['subject' => $subject])) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url($base . '/revisions')) ?>"><?= $e($t('Torna alle revisioni')) ?></a>
</div>
<p class="lead"><?= $pending ? $th('Versione attuale {arrow} {b}proposta AI #{id}{/b} (non ancora applicata).', ['arrow' => '<span class="diff-arrow">→</span>', 'b' => '<strong>', '/b' => '</strong>', 'id' => (string)(int)$rev['id']]) : $th('Versione attuale {arrow} revisione #{id} del {date} (cosa cambierebbe ripristinandola).', ['arrow' => '<span class="diff-arrow">→</span>', 'id' => (string)(int)$rev['id'], 'date' => $e($time->format($rev['created_at']))]) ?>
  <span class="diff-legend"><span class="diff-del-chip"><?= $e($t('− tolto')) ?></span> <span class="diff-add-chip"><?= $e($t('+ aggiunto')) ?></span></span></p>

<?php if (!$changed): ?>
<div class="card"><p class="muted"><?= $e($t('Nessuna differenza con la versione attuale.')) ?></p></div>
<?php endif; ?>

<?php foreach ($changed as $s): ?>
<div class="card diff-card">
  <h2><?= $e($s['label']) ?></h2>
  <?php if ($s['hunks'] === null): ?>
    <p class="muted"><?= $e($t('Le due versioni sono troppo diverse per un confronto riga per riga: usa l\'anteprima.')) ?></p>
  <?php else: ?>
  <table class="diff">
    <?php foreach ($s['hunks'] as $h => $hunk): ?>
      <?php if ($h > 0): ?><tr class="diff-gap"><td colspan="3">⋯</td></tr><?php endif; ?>
      <?php foreach ($hunk as $l): ?>
      <tr class="diff-<?= $e($l['type']) ?>">
        <td class="diff-no"><?= $l['old'] !== null ? (int)$l['old'] : '' ?></td>
        <td class="diff-no"><?= $l['new'] !== null ? (int)$l['new'] : '' ?></td>
        <td class="diff-text"><span class="diff-sign"><?= $l['type'] === 'del' ? '−' : ($l['type'] === 'add' ? '+' : ' ') ?></span><?= $line($l) ?></td>
      </tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>
<?php endforeach; ?>

<?php if ($same && $changed): ?><p class="help"><?= $e($t('Invariati: {names}.', ['names' => implode(', ', $same)])) ?></p><?php endif; ?>
<?php if (in_array('HTML', array_column($changed, 'label'), true)): ?><p class="help"><?= $e($t('Per rendere leggibile il confronto, le righe di codice molto lunghe sono mostrate andando a capo tra un tag e l\'altro: il contenuto salvato non cambia.')) ?></p><?php endif; ?>

<?php if (!empty($snippetsChanged)): ?><div class="flash flash-warn"><?= $e($t('Cambiati dopo questa proposta: {names} (frammenti che richiama). Il confronto qui sopra non li comprende: guarda l\'anteprima, che li mostra come sono ora.', ['names' => implode(', ', $snippetsChanged)])) ?></div><?php endif; ?>
<?php if (!empty($codeRefused)): ?><div class="flash flash-error"><?= $e($codeRefused) ?></div><?php endif; ?>
<?php if ($changed): ?>
<div class="actions">
  <a class="btn btn-ghost" href="<?= $e($url($previewUrl)) ?>" target="_blank" rel="noopener"><?= $e($t('Anteprima')) ?></a>
  <?php if ($pending): ?>
  <?php if (($canDecide ?? true) && empty($codeRefused)): ?>
  <form method="post" action="<?= $e($url($base . '/revisions/' . (int)$rev['id'] . '/restore')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="snippets_seen" value="<?= $e($snippetsSeen ?? '') ?>">
    <button class="btn" type="submit" data-confirm="<?= $e($live ? $t('Va online. Applicare?') : $t('Applicare?')) ?>"><?= $e($t('Applica la proposta')) ?></button>
  </form>
  <?php endif; ?>
  <?php if ($canDiscard ?? true): ?>
  <form method="post" action="<?= $e($url($base . '/revisions/' . (int)$rev['id'] . '/discard')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost" type="submit" data-confirm="<?= $e(($canDecide ?? true) ? $t('Scartare?') : $t('Ritirare?')) ?>"><?= $e(($canDecide ?? true) ? $t('Scarta') : $t('Ritira la proposta')) ?></button>
  </form>
  <?php endif; ?>
  <?php elseif ($canDecide ?? true): ?>
  <form method="post" action="<?= $e($url($base . '/revisions/' . (int)$rev['id'] . '/restore')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost" type="submit" data-confirm="<?= $e($t('Ripristinare?')) ?>"><?= $e($t('Ripristina questa revisione')) ?></button>
  </form>
  <?php endif; ?>
</div>
<?php if ($live): ?><p class="help"><?= $e($liveNote) ?></p><?php endif; ?>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
