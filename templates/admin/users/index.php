<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Utenti'; $currentPath = '/admin/users'; ob_start(); ?>
<div class="toolbar">
  <h1>Utenti</h1>
  <a class="btn" href="<?= $e($url('/admin/users/new')) ?>">+ Nuovo utente</a>
</div>
<div class="card">
  <table>
    <thead><tr><th>Utente</th><th>Email</th><th>Ruolo</th><th>Stato</th><th>2FA</th><th>Ultimo accesso</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr>
        <td><a href="<?= $e($url('/admin/users/' . $u['id'] . '/edit')) ?>"><?= $e($u['username']) ?></a></td>
        <td><?= $e($u['email']) ?></td>
        <td><?= $e($roleLabel($u['role'])) ?></td>
        <td><span class="badge <?= $u['status'] === 'active' ? 'badge-ok' : 'badge-err' ?>"><?= $u['status'] === 'active' ? 'attivo' : 'disattivato' ?></span><?php if (\Aktora\Auth\Invitation::pending($u)): ?> <span class="badge badge-warn">invito in attesa</span><?php endif; ?><?php if (!empty($u['google_sub'])): ?> <span class="badge">Google</span><?php endif; ?></td>
        <td><span class="badge <?= (int)$u['totp_enabled'] ? 'badge-ok' : 'badge-warn' ?>"><?= (int)$u['totp_enabled'] ? 'attiva' : 'no' ?></span></td>
        <td class="nowrap"><?= $e($u['last_login_at'] !== null ? $time->format($u['last_login_at']) : '—') ?></td>
        <td class="t-right"><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/users/' . $u['id'] . '/edit')) ?>">Modifica</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
