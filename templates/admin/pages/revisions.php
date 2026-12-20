<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Revisioni: {title}', ['title' => $page['title']]); $currentPath = '/admin/pages'; ob_start(); $currentShown = false; ?>
<div class="toolbar">
  <h1><?= $e($t('Revisioni · {title}', ['title' => $page['title']])) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/pages/' . $page['id'] . '/edit')) ?>"><?= $e($t('Torna alla pagina')) ?></a>
</div>
<?php if (array_filter($revisions, fn($r) => (int)$r['pending'] === 1)): ?>
<div class="flash flash-warn"><?= $e(!empty($publisher) ? $t('Ci sono modifiche proposte (da un assistente AI o da un autore). Non sono ancora sul sito: guardale in anteprima, poi applicale o scartale.') : $t('Ci sono modifiche proposte (da un assistente AI o da un autore). Non sono ancora sul sito: le applica chi può pubblicare; le tue puoi ritirarle.')) ?></div>
<?php endif; ?>
<div class="card">
  <table>
    <thead><tr><th>#</th><th><?= $e($t('Titolo')) ?></th><th><?= $e($t('Autore')) ?></th><th><?= $e($t('Data')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($revisions as $r):
        $pending = (int)$r['pending'] === 1;
        $isCurrent = !$pending && !$currentShown;
        $currentShown = $currentShown || $isCurrent; ?>
      <tr>
        <td class="mono"><?= (int)$r['id'] ?></td>
        <td><?= $e($r['title']) ?>
          <?php if ($pending): ?> <span class="badge badge-warn"><?= $e($r['source'] === 'ai' ? $t('proposta AI in attesa') : $t('proposta in attesa')) ?></span><?php if (!empty($r['apply_at'])): ?> <span class="badge badge-ok"><?= $e($t('si applica il {date}', ['date' => $time->format($r['apply_at'])])) ?></span><?php endif; ?>
          <?php elseif ($isCurrent): ?> <span class="badge badge-ok"><?= $e($t('attuale')) ?></span><?php endif; ?>
          <?php if (!$pending && $r['source'] === 'ai'): ?> <span class="badge">AI</span><?php endif; ?>
        </td>
        <td><?= $e($r['username'] ?? '—') ?></td>
        <td class="nowrap"><?= $e($time->format($r['created_at'])) ?></td>
        <td><div class="row-actions">
          <?php if (!$isCurrent): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/diff')) ?>"><?= $e($t('Confronta')) ?></a><?php endif; ?>
          <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/preview/' . $page['id'] . '/revisions/' . $r['id'])) ?>" target="_blank" rel="noopener"><?= $e($t('Anteprima')) ?></a>
          <?php if ($pending): ?>
          <?php if (!empty($canDecide) && !isset($codeRefused[(int)$r['id']])): ?>
          <form method="post" action="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/restore')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <input type="hidden" name="snippets_seen" value="<?= $e($snippetsSeen[(int)$r['id']] ?? '') ?>">
            <button class="btn btn-sm" type="submit" data-confirm="<?= $e($page['status'] === 'published' ? $t('Va online. Applicare?') : $t('Applicare?')) ?>" title="<?= $e($page['status'] === 'published' ? $t('La pagina è pubblicata: la modifica andrà subito online') : $t('Applica la proposta alla bozza')) ?>"><?= $e($t('Applica')) ?></button>
          </form>
          <?php endif; ?>
          <?php if (!empty($publisher) || (int)($r['user_id'] ?? 0) === (int)($me ?? -1)): ?>
          <form method="post" action="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/discard')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e(!empty($publisher) ? $t('Scartare?') : $t('Ritirare?')) ?>"><?= $e(!empty($publisher) ? $t('Scarta') : $t('Ritira')) ?></button>
          </form>
          <?php endif; ?>
          <?php elseif (!$isCurrent && !empty($canDecide)): ?>
          <form method="post" action="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/restore')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e($t('Ripristinare?')) ?>"><?= $e($t('Ripristina')) ?></button>
          </form>
          <?php endif; ?>
        </div>
        <?php if ($pending && isset($codeRefused[(int)$r['id']])): ?><p class="help"><?= $e($codeRefused[(int)$r['id']]) ?></p><?php endif; ?>
        <?php if ($pending && ($snippetsChanged[(int)$r['id']] ?? []) !== []): ?><p class="help"><?= $e($t('Cambiati dopo questa proposta: {names} (frammenti che richiama). L\'anteprima li mostra come sono ora.', ['names' => implode(', ', $snippetsChanged[(int)$r['id']])])) ?></p><?php endif; ?>
        <?php if ($pending && $can('publish_pages')): ?>
        <div class="schedule-form">
          <form method="post" class="schedule-form" action="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/schedule')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <input type="hidden" name="snippets_seen" value="<?= $e($snippetsSeen[(int)$r['id']] ?? '') ?>">
            <label class="muted" for="apply-<?= (int)$r['id'] ?>"><?= $e($t('Applica il')) ?></label>
            <input type="datetime-local" id="apply-<?= (int)$r['id'] ?>" name="apply_at" value="<?= $e($time->input($r['apply_at'] ?? null)) ?>" title="<?= $e($t('Data e ora nel fuso {zone}', ['zone' => $time->zoneName()])) ?>">
            <button class="btn btn-ghost btn-sm" type="submit"><?= $e(empty($r['apply_at']) ? $t('Programma') : $t('Cambia')) ?></button>
          </form>
          <?php if (!empty($r['apply_at'])): ?>
          <form method="post" action="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/schedule')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <input type="hidden" name="apply_at" value="">
            <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Annulla')) ?></button>
          </form>
          <?php endif; ?>
        </div>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
