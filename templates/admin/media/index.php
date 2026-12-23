<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Media'); $currentPath = '/admin/media'; ob_start();
$bytes = static fn(int $b): string => \Aktora\Http\Controllers\MediaController::bytes($b);
$total = ['files' => 0, 'size' => 0, 'measured' => 0, 'original' => 0, 'stored' => 0];
foreach ($savings as $row) {
    foreach ($total as $k => $_) {
        $total[$k] += $row[$k];
    }
}
$saved = $total['original'] - $total['stored'];
$pct = static fn(int $orig, int $now): ?int => $orig > 0 ? (int)round(($orig - $now) * 100 / $orig) : null;
$from = $folder === null ? '' : (string)$folder;
$link = static fn(string $kind, string $o, ?string $f = null, ?bool $unused = null): string => $url('/admin/media') . '?' . http_build_query(array_filter(['cartella' => $f ?? $from, 'tipo' => $kind, 'ordine' => $o !== 'recent' ? $o : '', 'uso' => ($unused ?? $unusedOnly) ? 'no' : ''], static fn(string $v): bool => $v !== ''));
$here = $current !== null ? (string)$current['path'] : $t('Senza cartella');
$folderOptions = static function (?int $selected) use ($tree, $e, $t): string {
    $out = '<option value="0"' . ($selected === 0 ? ' selected' : '') . '>' . $e($t('Senza cartella')) . '</option>';
    foreach ($tree as $f) {
        $out .= '<option value="' . (int)$f['id'] . '"' . ($selected === (int)$f['id'] ? ' selected' : '') . '>' . str_repeat('&emsp;', (int)$f['depth'] - 1) . $e((string)$f['name']) . '</option>';
    }
    return $out;
};
?>
<h1><?= $e($t('Media')) ?></h1>
<form method="post" action="<?= $e($url('/admin/media/upload')) ?>" enctype="multipart/form-data" class="card upload-card" data-uploader data-upload-drop data-max-bytes="<?= (int)$maxBytes ?>" data-max-dimension="<?= (int)$maxDimension ?>"<?= $heicServer ? '' : ' data-heic-convert' ?>>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <input type="hidden" name="converted_from_bytes" value="">
  <input type="hidden" name="converted_from_name" value="">
  <input type="hidden" name="folder_id" value="<?= $current !== null ? (int)$current['id'] : 0 ?>">
  <input type="hidden" name="from" value="<?= $e($from) ?>">
  <div class="inline">
    <input type="file" name="file" required multiple class="grow" aria-label="<?= $e($t('File da caricare')) ?>" aria-describedby="upload-drop-hint" accept="<?= $e(implode(',', array_map(static fn(string $x): string => '.' . $x, $allowed))) ?>,.jpeg,.heif">
    <select name="visibility" class="shrink" aria-label="<?= $e($t('Visibilità dei file caricati')) ?>">
      <option value="public"><?= $e($t('Pubblico')) ?></option>
      <option value="private"><?= $e($t('Privato (solo utenti loggati)')) ?></option>
    </select>
    <button class="btn" type="submit"><?= $e($t('Carica')) ?></button>
  </div>
  <p class="help upload-hint" id="upload-drop-hint"><?= $e($t('Puoi scegliere più file insieme, oppure trascinarli qui o sull\'elenco dei file: vanno nella cartella aperta.')) ?></p>
  <ul class="upload-list" data-upload-list hidden aria-live="polite"></ul>
  <p class="help"><?= $th('I file caricati vanno in: {folder}.', ['folder' => '<strong>' . $e($here) . '</strong>']) ?></p>
  <p class="help"><?php if ($serverLimit !== null && $serverLimit['bytes'] < $configMax): ?><?= $th('Max {size} per file (limite di PHP su questo server: {setting}; {brand} ne accetterebbe {max}. Le foto più pesanti vengono ridotte dal browser prima dell\'invio; per alzare il limite serve {upload} e {post} più alti nel {ini} dell\'hosting).', ['size' => $e($bytes($maxBytes)), 'setting' => '<code>' . $e($serverLimit['setting']) . ' = ' . $e($serverLimit['value']) . '</code>', 'brand' => $e(\Aktora\Core\Brand::NAME), 'max' => $e($bytes($configMax)), 'upload' => '<code>upload_max_filesize</code>', 'post' => '<code>post_max_size</code>', 'ini' => '<code>php.ini</code>']) ?><?php else: ?><?= $e($t('Max {size} per file.', ['size' => $bytes($maxBytes)])) ?><?php endif; ?> <?= $e($t('Formati: {list}.', ['list' => implode(', ', $allowed)])) ?> <?php if ($maxDimension > 0): ?><?= $e($heicServer ? $t('Le immagini vengono ricodificate (metadati rimossi), raddrizzate e ridotte a {px} px sul lato lungo; le foto HEIC dell\'iPhone diventano JPEG.', ['px' => (int)$maxDimension]) : $t('Le immagini vengono ricodificate (metadati rimossi), raddrizzate e ridotte a {px} px sul lato lungo; le foto HEIC dell\'iPhone diventano JPEG (questo server non le legge: le converte il browser, se è Safari).', ['px' => (int)$maxDimension])) ?><?php else: ?><?= $e($heicServer ? $t('Le immagini vengono ricodificate (metadati rimossi), raddrizzate e ridotte; le foto HEIC dell\'iPhone diventano JPEG.') : $t('Le immagini vengono ricodificate (metadati rimossi), raddrizzate e ridotte; le foto HEIC dell\'iPhone diventano JPEG (questo server non le legge: le converte il browser, se è Safari).')) ?><?php endif; ?> <?= $th('SVG non ammesso. I file sono salvati fuori dalla webroot e serviti tramite {path}.', ['path' => '<code>/media/ID/' . $e($t('nome')) . '</code>']) ?></p>
</form>

<div class="media-layout">
<aside class="card media-folders" aria-label="<?= $e($t('Cartelle')) ?>">
  <h2 class="mt-0"><?= $e($t('Cartelle')) ?></h2>
  <ul class="folder-tree">
    <li><a href="<?= $e($link($type, $sort, '')) ?>" class="<?= $folder === null ? 'active' : '' ?>"><span><?= $e($t('Tutti i file')) ?></span><small><?= (int)$total['files'] ?></small></a></li>
    <li><a href="<?= $e($link($type, $sort, '0')) ?>" class="<?= $folder === 0 ? 'active' : '' ?>" data-folder-drop="0"><span><?= $e($t('Senza cartella')) ?></span><small><?= (int)$unfiled ?></small></a></li>
    <?php foreach ($tree as $f): ?>
    <li class="depth-<?= (int)$f['depth'] ?>"><a href="<?= $e($link($type, $sort, (string)$f['id'])) ?>" class="<?= $folder === (int)$f['id'] ? 'active' : '' ?>" data-folder-drop="<?= (int)$f['id'] ?>" title="<?= $e((string)$f['path']) ?>"><span><?= $e((string)$f['name']) ?></span><small><?= (int)$f['files'] ?></small></a></li>
    <?php endforeach; ?>
  </ul>
  <?php $canNest = $current === null || (int)$current['depth'] < \Aktora\Media\MediaFolders::MAX_DEPTH; ?>
  <form method="post" action="<?= $e($url('/admin/media/folders')) ?>" class="folder-new">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="parent_id" value="<?= $current !== null ? ($canNest ? (int)$current['id'] : (int)($current['parent_id'] ?? 0)) : 0 ?>">
    <label for="folder-name"><?= $e($current !== null ? ($canNest ? $t('Nuova cartella dentro «{name}»', ['name' => (string)$current['name']]) : $t('Nuova cartella accanto a «{name}»', ['name' => (string)$current['name']])) : $t('Nuova cartella')) ?></label>
    <div class="inline"><input type="text" id="folder-name" name="name" maxlength="<?= \Aktora\Media\MediaFolders::MAX_NAME ?>" required class="grow"><button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Crea')) ?></button></div>
    <?php if (!$canNest): ?><p class="help"><?= $e($t('Le cartelle arrivano al massimo a {n} livelli.', ['n' => \Aktora\Media\MediaFolders::MAX_DEPTH])) ?></p><?php endif; ?>
  </form>
  <?php if ($current !== null): ?>
  <details class="folder-manage">
    <summary><?= $e($t('Rinomina o elimina «{name}»', ['name' => (string)$current['name']])) ?></summary>
    <form method="post" action="<?= $e($url('/admin/media/folders/' . (int)$current['id'] . '/rename')) ?>">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <label for="folder-rename"><?= $e($t('Nuovo nome')) ?></label>
      <div class="inline"><input type="text" id="folder-rename" name="name" value="<?= $e((string)$current['name']) ?>" maxlength="<?= \Aktora\Media\MediaFolders::MAX_NAME ?>" required class="grow"><button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Rinomina')) ?></button></div>
    </form>
    <form method="post" action="<?= $e($url('/admin/media/folders/' . (int)$current['id'] . '/delete')) ?>" class="folder-delete">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <?php if ($folderFiles > 0): ?>
      <p class="help"><?= $e($folderFiles === 1 ? $t('Contiene 1 file, comprese le sottocartelle. "Tieni i file" li rimette in "Senza cartella" e i loro link continuano a funzionare; "Elimina cartella e file" li cancella per sempre e le pagine che li usano mostreranno immagini e link mancanti.') : $t('Contiene {n} file, comprese le sottocartelle. "Tieni i file" li rimette in "Senza cartella" e i loro link continuano a funzionare; "Elimina cartella e file" li cancella per sempre e le pagine che li usano mostreranno immagini e link mancanti.', ['n' => (int)$folderFiles])) ?></p>
      <button class="btn btn-ghost btn-sm" type="submit" name="files" value="0" data-confirm="<?= $e($t('Confermi? I file restano')) ?>"><?= $e($t('Elimina la cartella, tieni i file')) ?></button>
      <button class="btn btn-danger btn-sm" type="submit" name="files" value="1" data-confirm="<?= $e($folderFiles === 1 ? $t('Confermi? Elimina 1 file per sempre') : $t('Confermi? Elimina {n} file per sempre', ['n' => (int)$folderFiles])) ?>"><?= $e($t('Elimina cartella e file')) ?></button>
      <?php else: ?>
      <button class="btn btn-danger btn-sm" type="submit" name="files" value="0" data-confirm="<?= $e($t('Confermi?')) ?>"><?= $e($t('Elimina la cartella')) ?></button>
      <?php endif; ?>
    </form>
  </details>
  <?php endif; ?>
</aside>
<div class="card media-files" data-upload-drop>
  <h2 class="mt-0"><?= $e($current !== null ? (string)$current['path'] : ($folder === 0 ? $t('Senza cartella') : $t('Tutti i file'))) ?></h2>
  <nav class="subtabs" aria-label="<?= $e($t('Filtra per tipo')) ?>">
    <a href="<?= $e($link('', $sort)) ?>" class="<?= $type === '' ? 'active' : '' ?>"><?= $e($t('Tutti')) ?></a>
    <?php foreach ($savings as $key => $row): ?><a href="<?= $e($link($key, $sort)) ?>" class="<?= $type === $key ? 'active' : '' ?>"><?= $e(\Aktora\Media\MediaRepository::typeLabel((string)$key)) ?></a><?php endforeach; ?>
  </nav>
  <p class="help"><?= $e($t('Ordina:')) ?> <?php foreach (['recent' => $t('più recenti'), 'size' => $t('più pesanti'), 'saved' => $t('più spazio risparmiato')] as $k => $label): ?><?= $k === $sort ? '<strong>' . $e($label) . '</strong>' : '<a href="' . $e($link($type, $k)) . '">' . $e($label) . '</a>' ?><?= $k !== 'saved' ? ' · ' : '' ?><?php endforeach; ?>
    &nbsp;&nbsp;<?= $e($t('Mostra:')) ?> <?= $unusedOnly ? '<a href="' . $e($link($type, $sort, null, false)) . '">' . $e($t('tutti')) . '</a> · <strong>' . $e($t('non usati')) . '</strong>' : '<strong>' . $e($t('tutti')) . '</strong> · <a href="' . $e($link($type, $sort, null, true)) . '">' . $e($t('non usati')) . '</a>' ?></p>
  <?php if ($unusedOnly): ?><p class="help"><?= $th('File che {brand} non trova usati da nessuna parte: pagine (anche bozze), frammenti, stile dei moduli, Stile del sito, SEO e strumenti. {brand} non può sapere se un altro sito, un\'email o un social linkano un file.', ['brand' => $e(\Aktora\Core\Brand::NAME)]) ?></p><?php endif; ?>
<?php if (!$items): ?><p class="muted"><?= $e(match (true) {
    $type === '' && $folder === null => $unusedOnly ? $t('Nessun file non usato caricato.') : $t('Nessun file caricato.'),
    $type === '' => $unusedOnly ? $t('Nessun file non usato in questa cartella.') : $t('Nessun file in questa cartella.'),
    $folder === null => $unusedOnly ? $t('Nessun file non usato di questo tipo.') : $t('Nessun file di questo tipo.'),
    default => $unusedOnly ? $t('Nessun file non usato di questo tipo in questa cartella.') : $t('Nessun file di questo tipo in questa cartella.'),
}) ?></p><?php else: ?>
  <form method="post" action="<?= $e($url('/admin/media/move')) ?>" id="media-move" class="inline media-bulk">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="from" value="<?= $e($from) ?>">
    <label class="check m-0"><input type="checkbox" data-check-all="ids[]"> <?= $e($t('Tutti')) ?></label>
    <label for="move-to" class="sr-only"><?= $e($t('Cartella di destinazione')) ?></label>
    <select id="move-to" name="folder_id" class="shrink"><?= $folderOptions(null) ?></select>
    <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Sposta i selezionati')) ?></button>
    <button class="btn btn-danger btn-sm" type="submit" formaction="<?= $e($url('/admin/media/delete-selected')) ?>" data-confirm="<?= $e($t('Eliminare i file selezionati? Se qualcuno è usato nel sito te lo diciamo prima.')) ?>"><?= $e($t('Elimina i selezionati')) ?></button>
    <span class="muted media-drag-hint"><?= $e($t('oppure trascina i file su una cartella')) ?></span>
  </form>
  <table>
    <thead><tr><th class="check-col"><span class="sr-only"><?= $e($t('Seleziona')) ?></span></th><th></th><th><?= $e($t('Nome')) ?></th><th><?= $e($t('Tipo')) ?></th><th class="num"><?= $e($t('Originale')) ?></th><th class="num"><?= $e($t('Ora')) ?></th><th class="num"><?= $e($t('Risparmio')) ?></th><th><?= $e($t('Usato in')) ?></th><th><?= $e($t('Visibilità')) ?></th><th class="actions-col"><?= $e($t('Azioni')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($items as $m): $uses = $usage[(int)$m['id']] ?? []; $previous = \Aktora\Media\MediaService::previous($m); $href = $url('/media/' . $m['id'] . '/' . $publicName($m['original_name'])); $absolute = $siteUrl !== '' ? $siteUrl . '/media/' . (int)$m['id'] . '/' . $publicName($m['original_name']) : $href; $orig = $m['original_size'] !== null ? (int)$m['original_size'] : null; $p = $orig !== null ? $pct($orig, (int)$m['size']) : null; ?>
      <tr draggable="true" data-media-id="<?= (int)$m['id'] ?>">
        <td class="check-col"><input type="checkbox" name="ids[]" value="<?= (int)$m['id'] ?>" form="media-move" aria-label="<?= $e($t('Seleziona {name}', ['name' => $m['original_name']])) ?>"></td>
        <td><?php if (str_starts_with($m['mime'], 'image/')): ?><img class="thumb" src="<?= $e($href) ?>" alt="" loading="lazy"><?php else: ?><span class="thumb"><?= $e(strtoupper(pathinfo($m['original_name'], PATHINFO_EXTENSION))) ?></span><?php endif; ?></td>
        <td><?= $e($m['original_name']) ?><br><small><?php if ($folder === null && $m['folder_id'] !== null && isset($paths[(int)$m['folder_id']])): ?><?= $e($paths[(int)$m['folder_id']]) ?> · <?php endif; ?><?= $e($m['username'] ?? '—') ?> · <?= $e($time->format($m['created_at'])) ?></small></td>
        <td class="mono"><?= $e($m['mime']) ?><?php if ($m['width']): ?><br><small><?= (int)$m['width'] ?>×<?= (int)$m['height'] ?></small><?php endif; ?></td>
        <td class="num mono"><?= $orig !== null ? $e($bytes($orig)) : ('<span class="muted" title="' . $e($t('Caricato prima che {brand} registrasse il peso originale', ['brand' => \Aktora\Core\Brand::NAME])) . '">—</span>') ?></td>
        <td class="num mono"><?= $e($bytes((int)$m['size'])) ?></td>
        <td class="num"><?php if ($p === null): ?><span class="muted">—</span><?php elseif ($p > 0): ?><span class="badge badge-ok" title="<?= $e($t('{size} risparmiati', ['size' => $bytes($orig - (int)$m['size'])])) ?>">−<?= $p ?>%</span><?php elseif ($p < 0): ?><span class="badge badge-warn" title="<?= $e($t('Il file ricodificato è più pesante dell\'originale')) ?>">+<?= abs($p) ?>%</span><?php else: ?><span class="badge" title="<?= $e($t('Salvato così com\'è')) ?>">0%</span><?php endif; ?></td>
        <td class="media-usage"><?php if ($uses === []): ?><span class="muted"><?= $e($t('non usato')) ?></span><?php else: ?>
          <details><summary><?= $e(count($uses) === 1 ? $t('1 punto') : $t('{n} punti', ['n' => count($uses)])) ?></summary>
            <ul><?php foreach ($uses as $u): ?><li><a href="<?= $e($url($u['url'])) ?>"><?= $e($u['label']) ?></a></li><?php endforeach; ?></ul>
          </details><?php endif; ?></td>
        <?php $locked = ($uses !== [] || $m['visibility'] !== 'public') && !$can('publish_pages'); ?>
        <td>
          <?php if ($locked): ?><span class="badge <?= $m['visibility'] === 'public' ? 'badge-ok' : 'badge-warn' ?>" title="<?= $e($uses !== [] ? $t('Usato nel sito: lo cambia chi può pubblicare') : $t('Lo rende pubblico chi può pubblicare')) ?>"><?= $e($m['visibility'] === 'public' ? $t('pubblico') : $t('privato')) ?></span>
          <?php else: ?>
          <form method="post" action="<?= $e($url('/admin/media/' . $m['id'] . '/visibility')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>"><input type="hidden" name="from" value="<?= $e($from) ?>">
            <button class="badge badge-toggle <?= $m['visibility'] === 'public' ? 'badge-ok' : 'badge-warn' ?>" type="submit"><?= $e($m['visibility'] === 'public' ? $t('pubblico') : $t('privato')) ?></button>
          </form>
          <?php endif; ?>
        </td>
        <td>
          <div class="row-actions">
            <a class="btn btn-ghost btn-sm" href="<?= $e($href) ?>" target="_blank" rel="noopener"><?= $e($t('Apri')) ?></a>
            <button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($absolute) ?>" title="<?= $e($absolute) ?>"><?= $e($t('Copia URL')) ?></button>
            <?php if (!$locked): ?>
            <details class="media-replace">
              <summary class="btn btn-ghost btn-sm"><?= $e($t('Sostituisci')) ?></summary>
              <form method="post" action="<?= $e($url('/admin/media/' . $m['id'] . '/replace')) ?>" enctype="multipart/form-data">
                <input type="hidden" name="_token" value="<?= $e($csrf) ?>"><input type="hidden" name="from" value="<?= $e($from) ?>">
                <p class="help"><?= $e($uses !== [] ? $t('Un file "{family}" che prende il posto di questo: stesso indirizzo, quindi cambia ovunque è usato ({places}).', ['family' => \Aktora\Media\MediaService::familyLabel((string)$m['mime']), 'places' => count($uses) === 1 ? $t('1 punto') : $t('{n} punti', ['n' => count($uses)])]) : $t('Un file "{family}" che prende il posto di questo: stesso indirizzo, quindi cambia ovunque è usato.', ['family' => \Aktora\Media\MediaService::familyLabel((string)$m['mime'])])) ?></p>
                <input type="file" name="file" required aria-label="<?= $e($t('Nuovo file per {name}', ['name' => $m['original_name']])) ?>">
                <button class="btn btn-sm" type="submit"><?= $e($t('Sostituisci')) ?></button>
              </form>
            </details>
            <?php if ($previous !== null): ?>
            <form method="post" action="<?= $e($url('/admin/media/' . $m['id'] . '/restore')) ?>">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>"><input type="hidden" name="from" value="<?= $e($from) ?>">
              <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e($t('Confermi? Torna a {name}', ['name' => mb_strimwidth($previous['original_name'], 0, 24, '…')])) ?>" title="<?= $e($t('Torna alla versione sostituita: {name}', ['name' => $previous['original_name']])) ?>"><?= $e($t('Ripristina la precedente')) ?></button>
            </form>
            <?php endif; ?>
            <form method="post" action="<?= $e($url('/admin/media/' . $m['id'] . '/delete')) ?>">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>"><input type="hidden" name="from" value="<?= $e($from) ?>">
              <button class="btn btn-danger btn-sm" type="submit" <?= $uses === [] ? 'data-confirm="' . $e($t('Eliminare?')) . '"' : '' ?>><?= $e($t('Elimina')) ?></button>
            </form>
            <?php endif; ?>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
</div>
</div>
<form method="post" action="<?= $e($url('/admin/media/move')) ?>" id="media-drop" hidden>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <input type="hidden" name="from" value="<?= $e($from) ?>">
  <input type="hidden" name="folder_id" value="">
</form>

<?php if ($total['files'] > 0): ?>
<div class="grid grid-4">
  <div class="stat"><b><?= (int)$total['files'] ?></b><span><?= $e($t('file caricati')) ?></span></div>
  <div class="stat"><b><?= $e($bytes($total['size'])) ?></b><span><?= $e($t('spazio occupato ora')) ?></span></div>
  <div class="stat"><b><?= $total['measured'] > 0 ? $e($bytes($total['original'])) : '—' ?></b><span><?= $e($total['measured'] < $total['files'] ? $t('peso originale (di {n} file)', ['n' => (int)$total['measured']]) : $t('peso originale')) ?></span></div>
  <div class="stat"><b><?= $total['measured'] > 0 ? $e(($saved >= 0 ? '' : '+') . $bytes(abs($saved))) : '—' ?></b><span><?= $e($saved >= 0 ? $t('risparmiati') : $t('in più')) ?><?= $total['measured'] > 0 ? ' · ' . abs((int)$pct($total['original'], $total['stored'])) . '%' : '' ?></span></div>
</div>
<div class="card">
  <h2><?= $e($t('Spazio per tipo di file')) ?></h2>
  <table>
    <thead><tr><th><?= $e($t('Tipo')) ?></th><th class="num"><?= $e($t('File')) ?></th><th class="num"><?= $e($t('Peso originale')) ?></th><th class="num"><?= $e($t('Peso attuale')) ?></th><th class="num"><?= $e($t('Risparmio')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($savings as $key => $row): if ($row['files'] === 0) { continue; } $p = $pct($row['original'], $row['stored']); ?>
      <tr>
        <td><a href="<?= $e($link($key, $sort)) ?>"><?= $e(\Aktora\Media\MediaRepository::typeLabel((string)$key)) ?></a></td>
        <td class="num"><?= (int)$row['files'] ?></td>
        <td class="num"><?= $row['measured'] > 0 ? $e($bytes($row['original'])) : '—' ?></td>
        <td class="num"><?= $e($bytes($row['size'])) ?></td>
        <td class="num"><?php if ($p === null): ?>—<?php elseif ($p > 0): ?><span class="badge badge-ok">−<?= $p ?>%</span><?php elseif ($p < 0): ?><span class="badge badge-warn">+<?= abs($p) ?>%</span><?php else: ?><span class="badge">0%</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="help"><?= $e($t('Si risparmia sulle foto JPEG e WebP (ricodifica e riduzione) e sulle PNG (compressione massima, che però a volte non basta: una PNG già ottimizzata può crescere di poco). GIF, AVIF, video, audio, PDF e font restano come sono: su un hosting condiviso non ci sono gli strumenti per comprimerli.')) ?><?= $total['measured'] < $total['files'] ? ' ' . $e($t('I file caricati prima della versione 0.18 non hanno il peso originale: compaiono con "—" e non entrano nel conto.')) : '' ?></p>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
