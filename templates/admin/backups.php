<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Backup'; $currentPath = '/admin/backups'; ob_start(); ?>
<h1>Backup</h1>
<div class="grid grid-2">
  <form method="post" action="<?= $e($url('/admin/backups')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong>Nuovo backup</strong>
    <p class="muted">Contiene database, media, plugin e loro dati. Viene sempre cifrato.</p>
    <label class="check"><input type="radio" name="portable" value="0" checked> Sul server (cifrato con la chiave di questa installazione: ripristinabile solo qui)</label>
    <label class="check"><input type="radio" name="portable" value="1"> Scaricabile (cifrato con una password: ripristinabile su qualsiasi hosting)</label>
    <div class="field-row">
      <div><label for="password">Password (solo per lo scaricabile, min. 12)</label><input type="password" id="password" name="password" autocomplete="new-password"></div>
      <div><label for="password_confirm">Ripeti password</label><input type="password" id="password_confirm" name="password_confirm" autocomplete="new-password"></div>
    </div>
    <div class="actions"><button class="btn" type="submit">Crea backup</button></div>
  </form>
  <form method="post" action="<?= $e($url('/admin/backups/settings')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong>Backup automatici</strong>
    <label class="check"><input type="checkbox" name="backup_auto" value="1" <?= $auto ? 'checked' : '' ?>> Un backup al giorno sul server</label>
    <label for="backup_keep">Quanti backup automatici conservare</label>
    <input type="number" id="backup_keep" name="backup_keep" min="1" max="60" value="<?= (int)$keep ?>">
    <p class="help">Senza cron: il backup parte alla prima visita dell'area admin dopo 24 ore. Con un cron: <code>php bin/aktora maintenance:run</code>. Ultimo backup: <?= $last ? $e($time->format(gmdate('Y-m-d H:i:s', $last))) : 'mai' ?>.</p>
    <p class="help">I backup sul server non proteggono da un guasto dell'hosting: scarica periodicamente un backup con password.</p>
    <div class="actions"><button class="btn btn-ghost" type="submit">Salva</button></div>
  </form>
</div>

<div class="card">
  <div class="toolbar"><strong>Backup disponibili</strong>
    <form method="post" action="<?= $e($url('/admin/backups/upload')) ?>" enctype="multipart/form-data" class="inline">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <input type="file" name="file" accept=".aktorabak" required>
      <button class="btn btn-ghost btn-sm" type="submit">Carica backup</button>
    </form>
  </div>
  <p class="help">Upload massimo del server: <?= $e($maxUpload) ?>. Per file più grandi copia il backup via FTP in <code>storage/backups/</code>.</p>
  <?php if (!$backups): ?><p class="muted">Nessun backup.</p><?php else: ?>
  <table>
    <thead><tr><th>File</th><th>Tipo</th><th>Dimensione</th><th>Data</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($backups as $b): ?>
      <tr>
        <td class="mono"><?= $e($b['name']) ?></td>
        <td><span class="badge <?= $b['portable'] ? 'badge-ok' : '' ?>"><?= $b['portable'] ? 'con password' : 'solo questo server' ?></span></td>
        <td class="mono"><?= number_format($b['size'] / 1048576, 1, ',', '.') ?> MB</td>
        <td class="nowrap"><?= $e($time->format(gmdate('Y-m-d H:i:s', $b['mtime']))) ?></td>
        <td class="t-right nowrap">
          <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/backups/' . $b['name'] . '/download')) ?>">Scarica</a>
          <form method="post" action="<?= $e($url('/admin/backups/' . $b['name'] . '/delete')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-danger btn-sm" type="submit" data-confirm="Eliminare?">Elimina</button></form>
        </td>
      </tr>
      <tr>
        <td colspan="5">
          <details><summary class="muted">Ripristina questo backup…</summary>
            <form method="post" action="<?= $e($url('/admin/backups/' . $b['name'] . '/restore')) ?>" class="inline mt-xs">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
              <?php if ($b['portable']): ?><input class="maxw-240" type="password" name="password" placeholder="Password del backup" required autocomplete="off"><?php endif; ?>
              <input class="maxw-200" type="text" name="confirm" placeholder="Scrivi RIPRISTINA" required autocomplete="off">
              <button class="btn btn-danger btn-sm" type="submit">Ripristina</button>
              <span class="help">Sostituisce database, media e plugin attuali. Al termine tutti dovranno rifare il login.</span>
            </form>
          </details>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
