<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Backup'); $currentPath = '/admin/backups'; ob_start(); ?>
<h1><?= $e($t('Backup')) ?></h1>
<div class="grid grid-2">
  <form method="post" action="<?= $e($url('/admin/backups')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong><?= $e($t('Nuovo backup')) ?></strong>
    <p class="muted"><?= $e($t('Contiene database, media, plugin e loro dati. Viene sempre cifrato.')) ?></p>
    <label class="check"><input type="radio" name="portable" value="0" checked> <?= $e($t('Sul server (cifrato con la chiave di questa installazione: ripristinabile solo qui)')) ?></label>
    <label class="check"><input type="radio" name="portable" value="1"> <?= $e($t('Scaricabile (cifrato con una password: ripristinabile su qualsiasi hosting)')) ?></label>
    <div class="field-row">
      <div><label for="password"><?= $e($t('Password (solo per lo scaricabile, min. 12)')) ?></label><input type="password" id="password" name="password" autocomplete="new-password"></div>
      <div><label for="password_confirm"><?= $e($t('Ripeti password')) ?></label><input type="password" id="password_confirm" name="password_confirm" autocomplete="new-password"></div>
    </div>
    <div class="actions"><button class="btn" type="submit"><?= $e($t('Crea backup')) ?></button></div>
  </form>
  <form method="post" action="<?= $e($url('/admin/backups/settings')) ?>" class="card">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <strong><?= $e($t('Backup automatici')) ?></strong>
    <label class="check"><input type="checkbox" name="backup_auto" value="1" <?= $auto ? 'checked' : '' ?>> <?= $e($t('Un backup al giorno sul server')) ?></label>
    <label for="backup_keep"><?= $e($t('Quanti backup automatici conservare')) ?></label>
    <input type="number" id="backup_keep" name="backup_keep" min="1" max="60" value="<?= (int)$keep ?>">
    <p class="help"><?= $th('Un backup automatico al giorno, nel fuso orario del sito: senza cron parte alla prima visita dell\'area admin del giorno; con un cron, alla sua chiamata ({command}). I backup manuali e quelli fatti prima di un aggiornamento non lo sostituiscono. Ultimo backup: {last}.', ['command' => '<code>php bin/aktora maintenance:run</code>', 'last' => $last ? $e($time->format(gmdate('Y-m-d H:i:s', $last))) : $e($t('mai'))]) ?></p>
    <p class="help"><?= $e($t('I backup sul server non proteggono da un guasto dell\'hosting: scarica periodicamente un backup con password.')) ?></p>
    <div class="actions"><button class="btn btn-ghost" type="submit"><?= $e($t('Salva')) ?></button></div>
  </form>
</div>

<div class="card">
  <h2><?= $e($t('Backup disponibili')) ?></h2>
  <form method="post" action="<?= $e($url('/admin/backups/upload')) ?>" enctype="multipart/form-data" class="card-row">
    <strong><?= $e($t('Carica un backup da questo computer')) ?></strong>
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="file" name="file" accept=".aktorabak" required aria-label="<?= $e($t('Backup da caricare')) ?>">
    <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Carica backup')) ?></button>
  </form>
  <p class="help"><?= $th('Upload massimo del server: {max}. Per file più grandi copia il backup via FTP in {dir}.', ['max' => $e($maxUpload), 'dir' => '<code>storage/backups/</code>']) ?></p>
  <?php if (!$backups): ?><p class="muted"><?= $e($t('Nessun backup.')) ?></p><?php else: ?>
  <table>
    <thead><tr><th><?= $e($t('File')) ?></th><th><?= $e($t('Tipo')) ?></th><th><?= $e($t('Dimensione')) ?></th><th><?= $e($t('Data')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($backups as $b): ?>
      <tr>
        <td class="mono"><?= $e($b['name']) ?></td>
        <td><span class="badge <?= $b['portable'] ? 'badge-ok' : '' ?>"><?= $e($b['portable'] ? $t('con password') : $t('solo questo server')) ?></span></td>
        <td class="mono"><?= number_format($b['size'] / 1048576, 1, ',', '.') ?> MB</td>
        <td class="nowrap"><?= $e($time->format(gmdate('Y-m-d H:i:s', $b['mtime']))) ?></td>
        <td class="t-right nowrap">
          <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/backups/' . $b['name'] . '/download')) ?>"><?= $e($t('Scarica')) ?></a>
          <form method="post" action="<?= $e($url('/admin/backups/' . $b['name'] . '/delete')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Eliminare?')) ?>"><?= $e($t('Elimina')) ?></button></form>
        </td>
      </tr>
      <tr>
        <td colspan="5">
          <details><summary class="muted"><?= $e($t('Ripristina questo backup…')) ?></summary>
            <form method="post" action="<?= $e($url('/admin/backups/' . $b['name'] . '/restore')) ?>" class="inline mt-xs">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
              <?php if ($b['portable']): ?><input class="maxw-240" type="password" name="password" placeholder="<?= $e($t('Password del backup')) ?>" required autocomplete="off"><?php endif; ?>
              <input class="maxw-200" type="text" name="confirm" placeholder="<?= $e($t('Scrivi {word}', ['word' => $t('RIPRISTINA')])) ?>" required autocomplete="off">
              <button class="btn btn-danger btn-sm" type="submit"><?= $e($t('Ripristina')) ?></button>
              <span class="help"><?= $e($t('Sostituisce database, media e plugin attuali. Al termine tutti dovranno rifare il login.')) ?></span>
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
