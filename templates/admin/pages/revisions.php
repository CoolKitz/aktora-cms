<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Revisioni: ' . $page['title']; $currentPath = '/admin/pages'; ob_start(); $currentShown = false; ?>
<div class="toolbar">
  <h1>Revisioni · <?= $e($page['title']) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/pages/' . $page['id'] . '/edit')) ?>">Torna alla pagina</a>
</div>
<?php if (array_filter($revisions, fn($r) => (int)$r['pending'] === 1)): ?>
<div class="flash flash-warn">Ci sono modifiche proposte (da un assistente AI o da un autore). Non sono ancora sul sito: <?= !empty($publisher) ? 'guardale in anteprima, poi applicale o scartale.' : 'le applica chi può pubblicare; le tue puoi ritirarle.' ?></div>
<?php endif; ?>
<div class="card">
  <table>
    <thead><tr><th>#</th><th>Titolo</th><th>Autore</th><th>Data</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($revisions as $r):
        $pending = (int)$r['pending'] === 1;
        $isCurrent = !$pending && !$currentShown;
        $currentShown = $currentShown || $isCurrent; ?>
      <tr>
        <td class="mono"><?= (int)$r['id'] ?></td>
        <td><?= $e($r['title']) ?>
          <?php if ($pending): ?> <span class="badge badge-warn"><?= $r['source'] === 'ai' ? 'proposta AI in attesa' : 'proposta in attesa' ?></span><?php if (!empty($r['apply_at'])): ?> <span class="badge badge-ok">si applica il <?= $e($time->format($r['apply_at'])) ?></span><?php endif; ?>
          <?php elseif ($isCurrent): ?> <span class="badge badge-ok">attuale</span><?php endif; ?>
          <?php if (!$pending && $r['source'] === 'ai'): ?> <span class="badge">AI</span><?php endif; ?>
        </td>
        <td><?= $e($r['username'] ?? '—') ?></td>
        <td class="nowrap"><?= $e($time->format($r['created_at'])) ?></td>
        <td><div class="row-actions">
          <?php if (!$isCurrent): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/diff')) ?>">Confronta</a><?php endif; ?>
          <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/preview/' . $page['id'] . '/revisions/' . $r['id'])) ?>" target="_blank" rel="noopener">Anteprima</a>
          <?php if ($pending): ?>
          <?php if (!empty($canDecide)): ?>
          <form method="post" action="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/restore')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <input type="hidden" name="snippets_seen" value="<?= $e($snippetsSeen[(int)$r['id']] ?? '') ?>">
            <button class="btn btn-sm" type="submit" data-confirm="<?= $page['status'] === 'published' ? 'Va online. Applicare?' : 'Applicare?' ?>" title="<?= $page['status'] === 'published' ? 'La pagina è pubblicata: la modifica andrà subito online' : 'Applica la proposta alla bozza' ?>">Applica</button>
          </form>
          <?php endif; ?>
          <?php if (!empty($publisher) || (int)($r['user_id'] ?? 0) === (int)($me ?? -1)): ?>
          <form method="post" action="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/discard')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= !empty($publisher) ? 'Scartare?' : 'Ritirare?' ?>"><?= !empty($publisher) ? 'Scarta' : 'Ritira' ?></button>
          </form>
          <?php endif; ?>
          <?php elseif (!$isCurrent && !empty($canDecide)): ?>
          <form method="post" action="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/restore')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" data-confirm="Ripristinare?">Ripristina</button>
          </form>
          <?php endif; ?>
        </div>
        <?php if ($pending && ($snippetsChanged[(int)$r['id']] ?? []) !== []): ?><p class="help">Cambiati dopo questa proposta: <?= $e(implode(', ', $snippetsChanged[(int)$r['id']])) ?> (frammenti che richiama). L'anteprima li mostra come sono ora.</p><?php endif; ?>
        <?php if ($pending && $can('publish_pages')): ?>
        <div class="schedule-form">
          <form method="post" class="schedule-form" action="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/schedule')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <input type="hidden" name="snippets_seen" value="<?= $e($snippetsSeen[(int)$r['id']] ?? '') ?>">
            <label class="muted" for="apply-<?= (int)$r['id'] ?>">Applica il</label>
            <input type="datetime-local" id="apply-<?= (int)$r['id'] ?>" name="apply_at" value="<?= $e($time->input($r['apply_at'] ?? null)) ?>" title="Data e ora nel fuso <?= $e($time->zoneName()) ?>">
            <button class="btn btn-ghost btn-sm" type="submit"><?= empty($r['apply_at']) ? 'Programma' : 'Cambia' ?></button>
          </form>
          <?php if (!empty($r['apply_at'])): ?>
          <form method="post" action="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions/' . $r['id'] . '/schedule')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <input type="hidden" name="apply_at" value="">
            <button class="btn btn-ghost btn-sm" type="submit">Annulla</button>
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
