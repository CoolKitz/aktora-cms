<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Pagine'); $currentPath = '/admin/pages'; ob_start(); ?>
<div class="toolbar">
  <h1><?= $e($t('Pagine')) ?></h1>
  <div class="inline">
<?php if ($can('manage_settings')): ?>    <a class="btn btn-ghost" href="<?= $e($url('/admin/import')) ?>"><?= $e($t('Importa da WordPress')) ?></a>
<?php endif; ?>
    <a class="btn btn-ghost" href="<?= $e($url('/admin/seo/check')) ?>"><?= $e($t('Controllo pagine')) ?></a>
    <a class="btn" href="<?= $e($url('/admin/pages/new')) ?>"><?= $e($t('+ Nuova pagina')) ?></a>
  </div>
</div>
<div class="card">
<?php if (!$pages): ?>
  <p class="muted"><?= $th('Nessuna pagina. Crea la prima: lo slug {slug} sarà la home del sito.', ['slug' => '<code>' . $e($homeSlug) . '</code>']) ?></p>
<?php else: ?>
  <table>
    <thead><tr><th><?= $e($t('Titolo')) ?></th><th><?= $e($t('Slug')) ?></th><th><?= $e($t('Stato')) ?></th><th><?= $e($t('Aggiornata')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($pages as $p): ?>
      <tr>
        <td><a href="<?= $e($url('/admin/pages/' . $p['id'] . '/edit')) ?>"><?= $e($p['title']) ?></a><?php if ($p['slug'] === $homeSlug): ?> <span class="badge"><?= $e($t('home')) ?></span><?php endif; ?><?php if ((int)($p['pending'] ?? 0) > 0): ?> <a class="badge badge-warn" href="<?= $e($url('/admin/pages/' . $p['id'] . '/revisions')) ?>"><?= $e($t('proposta AI')) ?></a><?php endif; ?></td>
        <td class="mono">/<?= $e($p['slug']) ?></td>
        <td>
          <?php if ($p['status'] !== 'published' && !empty($p['publish_at'])): ?><span class="badge badge-warn" title="<?= $e($t('Andrà online da sola')) ?>"><?= $e($t('programmata · {date}', ['date' => $time->format($p['publish_at'])])) ?></span>
          <?php else: ?><span class="badge <?= $p['status'] === 'published' ? 'badge-ok' : '' ?>"><?= $e($p['status'] === 'published' ? $t('pubblicata') : $t('bozza')) ?></span><?php endif; ?>
          <?php if (!empty($p['unpublish_at'])): ?><br><small class="muted nowrap"><?= $e($t('ritiro: {date}', ['date' => $time->format($p['unpublish_at'])])) ?></small><?php endif; ?>
          <?php if (!empty($p['next_apply_at'])): ?><br><small class="muted nowrap"><?= $e($t('proposta il {date}', ['date' => $time->format($p['next_apply_at'])])) ?></small><?php endif; ?>
        </td>
        <td class="nowrap"><?= $e($time->format($p['updated_at'])) ?></td>
        <td>
          <div class="row-actions">
            <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/preview/' . $p['id'])) ?>" target="_blank" rel="noopener"><?= $e($t('Anteprima')) ?></a>
            <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/pages/' . $p['id'] . '/revisions')) ?>"><?= $e($t('Revisioni')) ?></a>
            <?php if (!empty($canDuplicate)): ?>
            <form method="post" action="<?= $e($url('/admin/pages/' . $p['id'] . '/duplicate')) ?>">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
              <button class="btn btn-ghost btn-sm" type="submit" title="<?= $e($t('Crea una copia in bozza')) ?>"><?= $e($t('Duplica')) ?></button>
            </form>
            <?php endif; ?>
            <form method="post" action="<?= $e($url('/admin/pages/' . $p['id'] . '/delete')) ?>">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
              <button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Eliminare?')) ?>" title="<?= $e($t('Elimina la pagina e tutte le sue revisioni')) ?>"><?= $e($t('Elimina')) ?></button>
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
