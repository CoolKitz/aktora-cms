<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Controllo pagine'; $currentPath = '/admin/pages'; ob_start(); ?>
<div class="toolbar">
  <h1>Controllo pagine</h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/pages')) ?>">Torna alle pagine</a>
</div>
<p class="lead">Una lettura veloce di titoli, descrizioni e contenuto delle pagine pubblicate: non blocca nulla, sono solo spunti. Guarda solo quello scritto nella pagina stessa: non conta il contenuto di frammenti o moduli inseriti automaticamente.</p>
<div class="grid grid-4">
  <div class="stat"><b><?= count($results) ?></b><span>pagine pubblicate</span></div>
  <div class="stat"><b><?= $withIssues ?></b><span>con qualche spunto</span></div>
  <div class="stat"><b><?= count($results) - $withIssues - $excluded ?></b><span>senza problemi trovati</span></div>
  <div class="stat"><b><?= $excluded ?></b><span>escluse dai motori (non controllate)</span></div>
</div>
<?php if (!$results): ?>
<div class="card"><p class="muted">Nessuna pagina pubblicata.</p></div>
<?php else: ?>
<div class="card">
  <table>
    <thead><tr><th>Pagina</th><th>Spunti</th></tr></thead>
    <tbody>
    <?php foreach ($results as $r): $p = $r['page']; ?>
      <tr>
        <td class="nowrap"><a href="<?= $e($url('/admin/pages/' . (int)$p['id'] . '/edit')) ?>"><?= $e((string)$p['title']) ?></a> <span class="mono muted">/<?= $e((string)$p['slug']) ?></span></td>
        <td>
          <?php if ($r['excluded']): ?><span class="badge" title="Ha il noindex: niente da controllare">esclusa dai motori</span>
          <?php elseif (!$r['issues']): ?><span class="badge badge-ok">nessuno</span>
          <?php else: ?>
            <ul class="checklist m-0">
              <?php foreach ($r['issues'] as $issue): ?><li><span class="dot warn"></span><div><?= $e($issue) ?></div></li><?php endforeach; ?>
            </ul>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
