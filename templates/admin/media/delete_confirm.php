<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Eliminare i file?'); $currentPath = '/admin/media'; ob_start();
$count = count($files);
$usedCount = count($used);
?>
<h1><?= $e($count === 1 ? $t('Eliminare il file?') : $t('Eliminare {n} file?', ['n' => $count])) ?></h1>
<div class="card">
  <p><?= $e($usedCount === 1 ? $t('Uno dei file scelti è usato nel sito: dopo l\'eliminazione quelle pagine mostreranno un\'immagine o un link mancante. L\'eliminazione non si può annullare.') : $t('{n} dei file scelti sono usati nel sito: dopo l\'eliminazione quelle pagine mostreranno un\'immagine o un link mancante. L\'eliminazione non si può annullare.', ['n' => $usedCount])) ?></p>
  <table class="no-stack">
    <thead><tr><th><?= $e($t('File')) ?></th><th><?= $e($t('Usato in')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($used as $m): ?>
      <tr>
        <td><?= $e((string)$m['original_name']) ?></td>
        <td><?php foreach ($usage[(int)$m['id']] ?? [] as $i => $place): ?><?= $i > 0 ? ', ' : '' ?><?php if ((string)$place['url'] !== ''): ?><a href="<?= $e($url((string)$place['url'])) ?>"><?= $e((string)$place['label']) ?></a><?php else: ?><?= $e((string)$place['label']) ?><?php endif; ?><?php endforeach; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($count > $usedCount): ?><p class="help"><?= $e($t('Gli altri {n} file scelti non sono usati da nessuna parte.', ['n' => $count - $usedCount])) ?></p><?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/media/delete-selected')) ?>" class="mt-s">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="from" value="<?= $e($from) ?>">
    <?php foreach ($files as $m): ?><input type="hidden" name="ids[]" value="<?= (int)$m['id'] ?>"><?php endforeach; ?>
    <label for="confirm"><?= $th('Per confermare scrivi {b}ELIMINA{/b}', ['b' => '<strong>', '/b' => '</strong>']) ?></label>
    <input type="text" id="confirm" name="confirm" autocomplete="off" required pattern="<?= $e($t('ELIMINA')) ?>" class="maxw-320"<?= $wrong ? ' aria-invalid="true"' : '' ?>>
    <?php if ($wrong): ?><p class="help"><?= $e($t('Scrivi esattamente {word}.', ['word' => $t('ELIMINA')])) ?></p><?php endif; ?>
    <div class="actions">
      <button class="btn btn-danger" type="submit"><?= $e($count === 1 ? $t('Elimina il file') : $t('Elimina i {n} file', ['n' => $count])) ?></button>
      <a class="btn btn-ghost" href="<?= $e($url('/admin/media' . ($from !== '' ? '?cartella=' . rawurlencode($from) : ''))) ?>"><?= $e($t('Annulla')) ?></a>
    </div>
  </form>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
