<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Revisioni: ' . $snippet['name']; $currentPath = '/admin/snippets'; ob_start(); $currentShown = false; ?>
<div class="toolbar">
  <h1>Revisioni · <?= $e($snippet['name']) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/edit')) ?>">Torna al frammento</a>
</div>
<?php if (array_filter($revisions, fn($r) => (int)$r['pending'] === 1)): ?>
<div class="flash flash-warn">Ci sono modifiche proposte (da un assistente AI o da un autore). Non sono ancora attive: <?= !empty($publisher) ? 'guardale in anteprima, poi applicale o scartale.' : 'le applica chi può pubblicare; le tue puoi ritirarle.' ?><?php if ($usedBy): ?> Applicarle cambia subito <?php foreach ($usedBy as $p): ?><?= $e($p['title']) ?><?= $p === end($usedBy) ? '' : ', ' ?><?php endforeach; ?>.<?php endif; ?></div>
<?php endif; ?>
<div class="card">
  <table>
    <thead><tr><th>#</th><th>Nome</th><th>Autore</th><th>Data</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($revisions as $r):
        $pending = (int)$r['pending'] === 1;
        $isCurrent = !$pending && !$currentShown;
        $currentShown = $currentShown || $isCurrent; ?>
      <tr>
        <td class="mono"><?= (int)$r['id'] ?></td>
        <td><?= $e($r['name']) ?>
          <?php if ($pending): ?> <span class="badge badge-warn"><?= $r['source'] === 'ai' ? 'proposta AI in attesa' : 'proposta in attesa' ?></span>
          <?php elseif ($isCurrent): ?> <span class="badge badge-ok">attuale</span><?php endif; ?>
          <?php if (!$pending && $r['source'] === 'ai'): ?> <span class="badge">AI</span><?php endif; ?>
        </td>
        <td><?= $e($r['username'] ?? '—') ?></td>
        <td class="nowrap"><?= $e($time->format($r['created_at'])) ?></td>
        <td><div class="row-actions">
          <?php if (!$isCurrent): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions/' . $r['id'] . '/diff')) ?>">Confronta</a><?php endif; ?>
          <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions/' . $r['id'] . '/preview')) ?>" target="_blank" rel="noopener">Anteprima</a>
          <?php if ($pending): ?>
          <?php if (!empty($canDecide)): ?>
          <form method="post" action="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions/' . $r['id'] . '/restore')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-sm" type="submit" data-confirm="<?= $usedBy ? 'Cambia pagine già online. Applicare?' : 'Applicare?' ?>" title="<?= $usedBy ? 'Usato da pagine pubblicate: la modifica è visibile subito' : 'Applica la proposta' ?>">Applica</button>
          </form>
          <?php endif; ?>
          <?php if (!empty($publisher) || (int)($r['user_id'] ?? 0) === (int)($me ?? -1)): ?>
          <form method="post" action="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions/' . $r['id'] . '/discard')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= !empty($publisher) ? 'Scartare?' : 'Ritirare?' ?>"><?= !empty($publisher) ? 'Scarta' : 'Ritira' ?></button>
          </form>
          <?php endif; ?>
          <?php elseif (!$isCurrent && !empty($canDecide)): ?>
          <form method="post" action="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions/' . $r['id'] . '/restore')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" data-confirm="Ripristinare?">Ripristina</button>
          </form>
          <?php endif; ?>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
