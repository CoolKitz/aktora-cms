<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Frammenti'); $currentPath = '/admin/snippets'; ob_start(); ?>
<div class="toolbar">
  <h1><?= $e($t('Frammenti')) ?></h1>
  <a class="btn" href="<?= $e($url('/admin/snippets/new')) ?>"><?= $e($t('+ Nuovo frammento')) ?></a>
</div>
<p class="lead"><?= $th('Blocchi di HTML/CSS/JS riusabili fra più pagine (intestazione, footer, menu…). Si richiamano in una pagina con {code} dentro il codice HTML.', ['code' => '<code>&lt;!--snippet:' . $e($t('chiave')) . '--&gt;</code>']) ?></p>
<div class="card">
<?php if (!$snippets): ?>
  <p class="muted"><?= $e($t('Nessun frammento. Crea per esempio "header" o "footer" e richiamalo nelle pagine.')) ?></p>
<?php else: ?>
  <table>
    <thead><tr><th><?= $e($t('Nome')) ?></th><th><?= $e($t('Chiave')) ?></th><th><?= $e($t('Usato da')) ?></th><th><?= $e($t('Aggiornato')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($snippets as $s): ?>
      <tr>
        <td><a href="<?= $e($url('/admin/snippets/' . $s['id'] . '/edit')) ?>"><?= $e($s['name']) ?></a><?php if ((int)($s['pending'] ?? 0) > 0): ?> <a class="badge badge-warn" href="<?= $e($url('/admin/snippets/' . $s['id'] . '/revisions')) ?>"><?= $e($t('proposta AI')) ?></a><?php endif; ?></td>
        <td class="mono">&lt;!--snippet:<?= $e($s['snippet_key']) ?>--&gt;<?php if ($s['placement'] !== 'none'): ?><br><span class="badge badge-ok"><?= $e($s['placement'] === 'all' ? $t('tutto il sito') : $t('pagine scelte')) ?> · <?= $e($s['position'] === 'bottom' ? $t('in fondo') : $t('in cima')) ?></span><?php endif; ?></td>
        <td class="used-by"><?php if (!$s['used_by']): ?><span class="muted"><?= $e($t('nessuna pagina pubblicata')) ?></span><?php elseif ($s['placement'] === 'all' && count($s['used_by']) > 5): ?><?= $e($t('tutte le pagine pubblicate ({n})', ['n' => count($s['used_by'])])) ?><?php else: ?><?php foreach ($s['used_by'] as $p): ?><?php if ((int)$p['id'] === 0): ?><?= $e($p['title']) ?> <?php else: ?><a href="<?= $e($url('/admin/pages/' . $p['id'] . '/edit')) ?>"><?= $e($p['title']) ?></a> <?php endif; ?><?php endforeach; ?><?php endif; ?></td>
        <td class="nowrap"><?= $e($time->format($s['updated_at'])) ?></td>
        <td>
          <div class="row-actions">
            <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/snippets/' . $s['id'] . '/preview')) ?>" target="_blank" rel="noopener"><?= $e($t('Anteprima')) ?></a>
            <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/snippets/' . $s['id'] . '/revisions')) ?>"><?= $e($t('Revisioni')) ?></a>
            <form method="post" action="<?= $e($url('/admin/snippets/' . $s['id'] . '/delete')) ?>">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
              <button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Eliminare?')) ?>" title="<?= $e($t('Le pagine che lo richiamano mostreranno un segnaposto vuoto')) ?>"><?= $e($t('Elimina')) ?></button>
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
