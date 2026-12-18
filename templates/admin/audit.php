<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Audit log'); $currentPath = '/admin/audit'; ob_start(); ?>
<h1><?= $e($t('Audit log')) ?> <small class="muted">(<?= $e((int)$total === 1 ? $t('1 evento') : $t('{n} eventi', ['n' => (int)$total])) ?>)</small></h1>
<div class="card">
  <table>
    <thead><tr><th><?= $e($t('Data')) ?></th><th><?= $e($t('Utente')) ?></th><th><?= $e($t('Azione')) ?></th><th><?= $e($t('Oggetto')) ?></th><th>IP</th><th><?= $e($t('Dettagli')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($entries as $a): ?>
      <tr>
        <td class="nowrap"><?= $e($time->format($a['created_at'], true)) ?></td>
        <td><?= $e($a['username'] ?? '—') ?></td>
        <td><span class="badge <?= str_contains($a['action'], 'failed') || str_contains($a['action'], 'denied') || str_contains($a['action'], 'rejected') || str_contains($a['action'], 'locked') ? 'badge-err' : '' ?>"><?= $e(\Aktora\Audit\AuditLog::label($a['action'])) ?></span> <small class="muted mono"><?= $e($a['action']) ?></small></td>
        <td class="mono"><?= $e(trim(($a['target_type'] ?? '') . ' ' . ($a['target_id'] ?? ''))) ?></td>
        <td class="mono"><?= $e($a['ip']) ?></td>
        <td class="mono"><small><?= $e($a['details'] ?? '') ?></small></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <div class="pager">
    <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/audit?p=' . ($page - 1))) ?>"><?= $e($t('← Più recenti')) ?></a><?php endif; ?>
    <span class="muted"><?= $e($t('Pagina {page} di {pages}', ['page' => (int)$page, 'pages' => (int)$pages])) ?></span>
    <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/audit?p=' . ($page + 1))) ?>"><?= $e($t('Più vecchi →')) ?></a><?php endif; ?>
  </div>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
