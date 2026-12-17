<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Audit log'; $currentPath = '/admin/audit'; ob_start(); ?>
<h1>Audit log <small class="muted">(<?= (int)$total ?> eventi)</small></h1>
<div class="card">
  <table>
    <thead><tr><th>Data</th><th>Utente</th><th>Azione</th><th>Oggetto</th><th>IP</th><th>Dettagli</th></tr></thead>
    <tbody>
    <?php foreach ($entries as $a): ?>
      <tr>
        <td class="nowrap"><?= $e($time->format($a['created_at'], true)) ?></td>
        <td><?= $e($a['username'] ?? '—') ?></td>
        <td><span class="badge <?= str_contains($a['action'], 'failed') || str_contains($a['action'], 'denied') || str_contains($a['action'], 'rejected') || str_contains($a['action'], 'locked') ? 'badge-err' : '' ?>"><?= $e($a['action']) ?></span></td>
        <td class="mono"><?= $e(trim(($a['target_type'] ?? '') . ' ' . ($a['target_id'] ?? ''))) ?></td>
        <td class="mono"><?= $e($a['ip']) ?></td>
        <td class="mono"><small><?= $e($a['details'] ?? '') ?></small></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="pager">
    <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/audit?p=' . ($page - 1))) ?>">← Più recenti</a><?php endif; ?>
    <span class="muted">Pagina <?= (int)$page ?> di <?= (int)$pages ?></span>
    <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/audit?p=' . ($page + 1))) ?>">Più vecchi →</a><?php endif; ?>
  </div>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
