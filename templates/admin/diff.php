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
  <h1>Confronto · <?= $e($subject) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url($base . '/revisions')) ?>">Torna alle revisioni</a>
</div>
<p class="lead">Versione attuale <span class="diff-arrow">→</span> <?= $pending ? '<strong>proposta AI #' . (int)$rev['id'] . '</strong> (non ancora applicata)' : 'revisione #' . (int)$rev['id'] . ' del ' . $e($time->format($rev['created_at'])) . ' (cosa cambierebbe ripristinandola)' ?>.
  <span class="diff-legend"><span class="diff-del-chip">− tolto</span> <span class="diff-add-chip">+ aggiunto</span></span></p>

<?php if (!$changed): ?>
<div class="card"><p class="muted">Nessuna differenza con la versione attuale.</p></div>
<?php endif; ?>

<?php foreach ($changed as $s): ?>
<div class="card diff-card">
  <h2><?= $e($s['label']) ?></h2>
  <?php if ($s['hunks'] === null): ?>
    <p class="muted">Le due versioni sono troppo diverse per un confronto riga per riga: usa l'anteprima.</p>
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

<?php if ($same && $changed): ?><p class="help">Invariati: <?= $e(implode(', ', $same)) ?>.</p><?php endif; ?>
<?php if (in_array('HTML', array_column($changed, 'label'), true)): ?><p class="help">Per rendere leggibile il confronto, le righe di codice molto lunghe sono mostrate andando a capo tra un tag e l'altro: il contenuto salvato non cambia.</p><?php endif; ?>

<?php if (!empty($snippetsChanged)): ?><div class="flash flash-warn">Cambiati dopo questa proposta: <?= $e(implode(', ', $snippetsChanged)) ?> (frammenti che richiama). Il confronto qui sopra non li comprende: guarda l'anteprima, che li mostra come sono ora.</div><?php endif; ?>
<?php if ($changed): ?>
<div class="actions">
  <a class="btn btn-ghost" href="<?= $e($url($previewUrl)) ?>" target="_blank" rel="noopener">Anteprima</a>
  <?php if ($pending): ?>
  <?php if ($canDecide ?? true): ?>
  <form method="post" action="<?= $e($url($base . '/revisions/' . (int)$rev['id'] . '/restore')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="snippets_seen" value="<?= $e($snippetsSeen ?? '') ?>">
    <button class="btn" type="submit" data-confirm="<?= $live ? 'Va online. Applicare?' : 'Applicare?' ?>">Applica la proposta</button>
  </form>
  <?php endif; ?>
  <?php if ($canDiscard ?? true): ?>
  <form method="post" action="<?= $e($url($base . '/revisions/' . (int)$rev['id'] . '/discard')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost" type="submit" data-confirm="<?= ($canDecide ?? true) ? 'Scartare?' : 'Ritirare?' ?>"><?= ($canDecide ?? true) ? 'Scarta' : 'Ritira la proposta' ?></button>
  </form>
  <?php endif; ?>
  <?php elseif ($canDecide ?? true): ?>
  <form method="post" action="<?= $e($url($base . '/revisions/' . (int)$rev['id'] . '/restore')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost" type="submit" data-confirm="Ripristinare?">Ripristina questa revisione</button>
  </form>
  <?php endif; ?>
</div>
<?php if ($live): ?><p class="help"><?= $e($liveNote) ?></p><?php endif; ?>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
