<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Moduli'; $currentPath = '/admin/forms'; ob_start(); ?>
<div class="toolbar">
  <h1>Moduli di contatto</h1>
  <a class="btn" href="<?= $e($url('/admin/forms/new')) ?>">+ Nuovo modulo</a>
</div>
<div class="card">
<?php if (!$forms): ?>
  <p class="muted">Nessun modulo. Crea un modulo, aggiungi i campi, poi scegli dove farlo comparire (o inserisci il suo tag in una pagina).</p>
<?php else: ?>
  <table>
    <thead><tr><th>Nome</th><th>Tag / inserimento</th><th>Messaggi</th><th>Anti-spam</th><th>Stato</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($forms as $f): ?>
      <tr>
        <td><a href="<?= $e($url('/admin/forms/' . $f['id'] . '/edit')) ?>"><?= $e($f['name']) ?></a></td>
        <td><span class="mono">&lt;!--form:<?= $e($f['slug']) ?>--&gt;</span><?php if (($f['placement'] ?? 'none') !== 'none'): ?><br><span class="badge badge-ok"><?= $f['placement'] === 'all' ? 'tutto il sito' : 'pagine scelte' ?> · <?= $f['position'] === 'top' ? 'in cima' : 'in fondo' ?></span><?php endif; ?></td>
        <td><a href="<?= $e($url('/admin/forms/' . $f['id'] . '/submissions')) ?>"><?= (int)$f['submissions'] ?></a><?php if ((int)$f['unread'] > 0): ?> <span class="badge badge-warn"><?= (int)$f['unread'] ?> nuovi</span><?php endif; ?></td>
        <td><?= (int)$f['turnstile'] ? '<span class="badge badge-ok">Turnstile + honeypot</span>' : '<span class="badge">honeypot</span>' ?></td>
        <td><span class="badge <?= (int)$f['active'] ? 'badge-ok' : 'badge-err' ?>"><?= (int)$f['active'] ? 'attivo' : 'disattivato' ?></span></td>
        <td><div class="row-actions"><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/forms/' . $f['id'] . '/preview')) ?>" target="_blank" rel="noopener">Anteprima</a><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/forms/' . $f['id'] . '/submissions')) ?>">Messaggi</a></div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
