<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Cache'); $currentPath = '/admin/cache'; ob_start();
$human = static function (int $bytes): string {
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1024 * 1024) {
        return number_format($bytes / 1024, 0, ',', '.') . ' KB';
    }
    return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
};
$cachedCount = count(array_filter($pages, static fn(array $p): bool => $p['cached']));
?>
<h1><?= $e($t('Cache')) ?></h1>
<p class="lead"><?= $e($t('Le pagine pubblicate si generano una volta e restano pronte su disco finché non cambia qualcosa (la pagina, un frammento che usa, un modulo). Un redirect o un errore 404 non vengono mai messi in cache.')) ?></p>
<div class="grid grid-4">
  <div class="stat"><b><?= $cachedCount ?> / <?= count($pages) ?></b><span><?= $e($t('pagine in cache')) ?></span></div>
  <div class="stat"><b><?= $human($stats['bytes']) ?></b><span><?= $e($t('spazio occupato')) ?></span></div>
  <div class="stat stat-text"><b><?= $stats['oldest'] !== null ? $e($time->format(gmdate('Y-m-d H:i:s', $stats['oldest']))) : '—' ?></b><span><?= $e($t('voce più vecchia')) ?></span></div>
  <div class="stat stat-text"><b><?= $stats['newest'] !== null ? $e($time->format(gmdate('Y-m-d H:i:s', $stats['newest']))) : '—' ?></b><span><?= $e($t('ultimo aggiornamento')) ?></span></div>
</div>

<form method="post" action="<?= $e($url('/admin/cache')) ?>" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <h2 class="mt-0"><?= $e($t('Impostazioni')) ?></h2>
  <label class="check"><input type="checkbox" name="page_cache_enabled" value="1" <?= $values['page_cache_enabled'] === '1' ? 'checked' : '' ?>> <?= $e($t('Metti in cache le pagine pubblicate')) ?></label>
  <p class="help"><?= $e($t('Spenta: ogni visita rigenera la pagina. Utile solo per capire un problema; su un sito normale tienila accesa.')) ?></p>
  <div class="field-row">
    <div><label for="page_cache_ttl_minutes"><?= $e($t('Durata in cache (minuti)')) ?></label>
      <input type="number" id="page_cache_ttl_minutes" name="page_cache_ttl_minutes" value="<?= $e($values['page_cache_ttl_minutes']) ?>" min="0" max="10080">
      <p class="help"><?= $e($t('0 = nessuna scadenza: resta finché non cambia la pagina (o non la svuoti qui sotto).')) ?></p></div>
    <div><label for="page_cache_browser_seconds"><?= $e($t('Cache del browser e di una eventuale CDN (secondi)')) ?></label>
      <input type="number" id="page_cache_browser_seconds" name="page_cache_browser_seconds" value="<?= $e($values['page_cache_browser_seconds']) ?>" min="0" max="86400">
      <p class="help"><?= $e($t('0 = nessuna istruzione (predefinito): il browser chiede sempre al server. Impostalo solo se sai che, dopo una modifica, puoi aspettare che scada (es. 300 = 5 minuti).')) ?></p></div>
  </div>
  <div class="actions"><button class="btn" type="submit"><?= $e($t('Salva')) ?></button></div>
</form>

<form method="post" action="<?= $e($url('/admin/cache/clear')) ?>" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <strong><?= $e($t('Svuota tutta la cache')) ?></strong>
  <p class="muted"><?= $e($t('Alla prossima visita ogni pagina viene rigenerata una volta. Non serve dopo una modifica normale: {brand} svuota già da sola la cache delle pagine toccate.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e($t('Svuotare tutta la cache?')) ?>"><?= $e($t('Svuota tutto')) ?></button>
</form>

<div class="card">
  <strong><?= $e($t('Pagine pubblicate')) ?></strong>
  <?php if (!$pages): ?>
    <p class="muted"><?= $e($t('Nessuna pagina pubblicata.')) ?></p>
  <?php else: ?>
  <table class="mt-m">
    <thead><tr><th><?= $e($t('Pagina')) ?></th><th><?= $e($t('Stato cache')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($pages as $p): ?>
      <tr>
        <td><a href="<?= $e($url('/admin/pages/' . $p['id'] . '/edit')) ?>"><?= $e($p['title']) ?></a> <span class="mono muted">/<?= $e($p['slug'] === $homeSlug ? '' : $p['slug']) ?></span></td>
        <td>
          <?php if (!empty($p['no_cache'])): ?><span class="badge" title="<?= $e($t('Impostato nell\'editor della pagina')) ?>"><?= $e($t('esclusa dalla cache')) ?></span>
          <?php elseif ($p['cached']): ?><span class="badge badge-ok"><?= $e($t('in cache')) ?></span>
          <?php else: ?><span class="muted"><?= $e($t('non ancora generata')) ?></span><?php endif; ?>
        </td>
        <td>
          <?php if ($p['cached']): ?>
          <form method="post" action="<?= $e($url('/admin/cache/pages/' . $p['id'] . '/forget')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Svuota')) ?></button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
