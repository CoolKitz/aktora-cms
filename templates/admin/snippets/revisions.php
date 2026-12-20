<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Revisioni: {title}', ['title' => $snippet['name']]); $currentPath = '/admin/snippets'; ob_start(); $currentShown = false; ?>
<div class="toolbar">
  <h1><?= $e($t('Revisioni · {title}', ['title' => $snippet['name']])) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/edit')) ?>"><?= $e($t('Torna al frammento')) ?></a>
</div>
<?php if (array_filter($revisions, fn($r) => (int)$r['pending'] === 1)): ?>
<div class="flash flash-warn"><?= $e(!empty($publisher) ? $t('Ci sono modifiche proposte (da un assistente AI o da un autore). Non sono ancora attive: guardale in anteprima, poi applicale o scartale.') : $t('Ci sono modifiche proposte (da un assistente AI o da un autore). Non sono ancora attive: le applica chi può pubblicare; le tue puoi ritirarle.')) ?><?php if ($usedBy): ?> <?= $e($t('Applicarle cambia subito {pages}.', ['pages' => implode(', ', array_map(static fn(array $p): string => (string)$p['title'], $usedBy))])) ?><?php endif; ?></div>
<?php endif; ?>
<div class="card">
  <table>
    <thead><tr><th>#</th><th><?= $e($t('Nome')) ?></th><th><?= $e($t('Autore')) ?></th><th><?= $e($t('Data')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($revisions as $r):
        $pending = (int)$r['pending'] === 1;
        $isCurrent = !$pending && !$currentShown;
        $currentShown = $currentShown || $isCurrent; ?>
      <tr>
        <td class="mono"><?= (int)$r['id'] ?></td>
        <td><?= $e($r['name']) ?>
          <?php if ($pending): ?> <span class="badge badge-warn"><?= $e($r['source'] === 'ai' ? $t('proposta AI in attesa') : $t('proposta in attesa')) ?></span>
          <?php elseif ($isCurrent): ?> <span class="badge badge-ok"><?= $e($t('attuale')) ?></span><?php endif; ?>
          <?php if (!$pending && $r['source'] === 'ai'): ?> <span class="badge">AI</span><?php endif; ?>
        </td>
        <td><?= $e($r['username'] ?? '—') ?></td>
        <td class="nowrap"><?= $e($time->format($r['created_at'])) ?></td>
        <td><div class="row-actions">
          <?php if (!$isCurrent): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions/' . $r['id'] . '/diff')) ?>"><?= $e($t('Confronta')) ?></a><?php endif; ?>
          <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions/' . $r['id'] . '/preview')) ?>" target="_blank" rel="noopener"><?= $e($t('Anteprima')) ?></a>
          <?php if ($pending): ?>
          <?php if (!empty($canDecide) && !isset($codeRefused[(int)$r['id']])): ?>
          <form method="post" action="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions/' . $r['id'] . '/restore')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-sm" type="submit" data-confirm="<?= $e($usedBy ? $t('Cambia pagine già online. Applicare?') : $t('Applicare?')) ?>" title="<?= $e($usedBy ? $t('Usato da pagine pubblicate: la modifica è visibile subito') : $t('Applica la proposta')) ?>"><?= $e($t('Applica')) ?></button>
          </form>
          <?php endif; ?>
          <?php if (!empty($publisher) || (int)($r['user_id'] ?? 0) === (int)($me ?? -1)): ?>
          <form method="post" action="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions/' . $r['id'] . '/discard')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e(!empty($publisher) ? $t('Scartare?') : $t('Ritirare?')) ?>"><?= $e(!empty($publisher) ? $t('Scarta') : $t('Ritira')) ?></button>
          </form>
          <?php endif; ?>
          <?php elseif (!$isCurrent && !empty($canDecide)): ?>
          <form method="post" action="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions/' . $r['id'] . '/restore')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e($t('Ripristinare?')) ?>"><?= $e($t('Ripristina')) ?></button>
          </form>
          <?php endif; ?>
        </div>
        <?php if ($pending && isset($codeRefused[(int)$r['id']])): ?><p class="help"><?= $e($codeRefused[(int)$r['id']]) ?></p><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
