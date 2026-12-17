<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Pagine'; $currentPath = '/admin/pages'; ob_start(); ?>
<div class="toolbar">
  <h1>Pagine</h1>
  <div class="inline">
<?php if ($can('manage_settings')): ?>    <a class="btn btn-ghost" href="<?= $e($url('/admin/import')) ?>">Importa da WordPress</a>
<?php endif; ?>
    <a class="btn btn-ghost" href="<?= $e($url('/admin/seo/check')) ?>">Controllo pagine</a>
    <a class="btn" href="<?= $e($url('/admin/pages/new')) ?>">+ Nuova pagina</a>
  </div>
</div>
<div class="card">
<?php if (!$pages): ?>
  <p class="muted">Nessuna pagina. Crea la prima: lo slug <code><?= $e($homeSlug) ?></code> sarà la home del sito.</p>
<?php else: ?>
  <table>
    <thead><tr><th>Titolo</th><th>Slug</th><th>Stato</th><th>Aggiornata</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($pages as $p): ?>
      <tr>
        <td><a href="<?= $e($url('/admin/pages/' . $p['id'] . '/edit')) ?>"><?= $e($p['title']) ?></a><?php if ($p['slug'] === $homeSlug): ?> <span class="badge">home</span><?php endif; ?><?php if ((int)($p['pending'] ?? 0) > 0): ?> <a class="badge badge-warn" href="<?= $e($url('/admin/pages/' . $p['id'] . '/revisions')) ?>">proposta AI</a><?php endif; ?></td>
        <td class="mono">/<?= $e($p['slug']) ?></td>
        <td>
          <?php if ($p['status'] !== 'published' && !empty($p['publish_at'])): ?><span class="badge badge-warn" title="Andrà online da sola">programmata · <?= $e($time->format($p['publish_at'])) ?></span>
          <?php else: ?><span class="badge <?= $p['status'] === 'published' ? 'badge-ok' : '' ?>"><?= $p['status'] === 'published' ? 'pubblicata' : 'bozza' ?></span><?php endif; ?>
          <?php if (!empty($p['unpublish_at'])): ?><br><small class="muted nowrap">ritiro: <?= $e($time->format($p['unpublish_at'])) ?></small><?php endif; ?>
          <?php if (!empty($p['next_apply_at'])): ?><br><small class="muted nowrap">proposta il <?= $e($time->format($p['next_apply_at'])) ?></small><?php endif; ?>
        </td>
        <td class="nowrap"><?= $e($time->format($p['updated_at'])) ?></td>
        <td>
          <div class="row-actions">
            <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/preview/' . $p['id'])) ?>" target="_blank" rel="noopener">Anteprima</a>
            <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/pages/' . $p['id'] . '/revisions')) ?>">Revisioni</a>
            <?php if (!empty($canDuplicate)): ?>
            <form method="post" action="<?= $e($url('/admin/pages/' . $p['id'] . '/duplicate')) ?>">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
              <button class="btn btn-ghost btn-sm" type="submit" title="Crea una copia in bozza">Duplica</button>
            </form>
            <?php endif; ?>
            <form method="post" action="<?= $e($url('/admin/pages/' . $p['id'] . '/delete')) ?>">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
              <button class="btn btn-danger btn-sm" type="submit" data-confirm="Eliminare?" title="Elimina la pagina e tutte le sue revisioni">Elimina</button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
