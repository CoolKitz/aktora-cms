<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Eliminare i file?'; $currentPath = '/admin/media'; ob_start();
$count = count($files);
$usedCount = count($used);
?>
<h1>Eliminare <?= $count === 1 ? 'il file' : $count . ' file' ?>?</h1>
<div class="card">
  <p><?= $usedCount === 1 ? 'Uno dei file scelti è usato' : $usedCount . ' dei file scelti sono usati' ?> nel sito: dopo l'eliminazione quelle pagine mostreranno un'immagine o un link mancante. L'eliminazione non si può annullare.</p>
  <table class="no-stack">
    <thead><tr><th>File</th><th>Usato in</th></tr></thead>
    <tbody>
    <?php foreach ($used as $m): ?>
      <tr>
        <td><?= $e((string)$m['original_name']) ?></td>
        <td><?php foreach ($usage[(int)$m['id']] ?? [] as $i => $place): ?><?= $i > 0 ? ', ' : '' ?><?php if ((string)$place['url'] !== ''): ?><a href="<?= $e($url((string)$place['url'])) ?>"><?= $e((string)$place['label']) ?></a><?php else: ?><?= $e((string)$place['label']) ?><?php endif; ?><?php endforeach; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($count > $usedCount): ?><p class="help">Gli altri <?= $count - $usedCount ?> file scelti non sono usati da nessuna parte.</p><?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/media/delete-selected')) ?>" class="mt-s">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="from" value="<?= $e($from) ?>">
    <?php foreach ($files as $m): ?><input type="hidden" name="ids[]" value="<?= (int)$m['id'] ?>"><?php endforeach; ?>
    <label for="confirm">Per confermare scrivi <strong>ELIMINA</strong></label>
    <input type="text" id="confirm" name="confirm" autocomplete="off" required pattern="ELIMINA" class="maxw-320"<?= $wrong ? ' aria-invalid="true"' : '' ?>>
    <?php if ($wrong): ?><p class="help">Scrivi esattamente ELIMINA, in maiuscolo.</p><?php endif; ?>
    <div class="actions">
      <button class="btn btn-danger" type="submit">Elimina <?= $count === 1 ? 'il file' : 'i ' . $count . ' file' ?></button>
      <a class="btn btn-ghost" href="<?= $e($url('/admin/media' . ($from !== '' ? '?cartella=' . rawurlencode($from) : ''))) ?>">Annulla</a>
    </div>
  </form>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
