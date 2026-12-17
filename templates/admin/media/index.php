<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Media'; $currentPath = '/admin/media'; ob_start();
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
$link = static fn(string $t, string $o, ?string $f = null, ?bool $unused = null): string => $url('/admin/media') . '?' . http_build_query(array_filter(['cartella' => $f ?? $from, 'tipo' => $t, 'ordine' => $o !== 'recent' ? $o : '', 'uso' => ($unused ?? $unusedOnly) ? 'no' : ''], static fn(string $v): bool => $v !== ''));
$here = $current !== null ? (string)$current['path'] : 'Senza cartella';
$folderOptions = static function (?int $selected) use ($tree, $e): string {
    $out = '<option value="0"' . ($selected === 0 ? ' selected' : '') . '>Senza cartella</option>';
    foreach ($tree as $f) {
        $out .= '<option value="' . (int)$f['id'] . '"' . ($selected === (int)$f['id'] ? ' selected' : '') . '>' . str_repeat('&emsp;', (int)$f['depth'] - 1) . $e((string)$f['name']) . '</option>';
    }
    return $out;
};
?>
<h1>Media</h1>
<form method="post" action="<?= $e($url('/admin/media/upload')) ?>" enctype="multipart/form-data" class="card upload-card" data-uploader data-upload-drop data-max-bytes="<?= (int)$maxBytes ?>" data-max-dimension="<?= (int)$maxDimension ?>"<?= $heicServer ? '' : ' data-heic-convert' ?>>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <input type="hidden" name="converted_from_bytes" value="">
  <input type="hidden" name="converted_from_name" value="">
  <input type="hidden" name="folder_id" value="<?= $current !== null ? (int)$current['id'] : 0 ?>">
  <input type="hidden" name="from" value="<?= $e($from) ?>">
  <div class="inline">
    <input type="file" name="file" required multiple class="grow" aria-describedby="upload-drop-hint" accept="<?= $e(implode(',', array_map(static fn(string $x): string => '.' . $x, $allowed))) ?>,.jpeg,.heif">
    <select name="visibility" class="shrink">
      <option value="public">Pubblico</option>
      <option value="private">Privato (solo utenti loggati)</option>
    </select>
    <button class="btn" type="submit">Carica</button>
  </div>
  <p class="help upload-hint" id="upload-drop-hint">Puoi scegliere più file insieme, oppure trascinarli qui o sull'elenco dei file: vanno nella cartella aperta.</p>
  <ul class="upload-list" data-upload-list hidden aria-live="polite"></ul>
  <p class="help">I file caricati vanno in: <strong><?= $e($here) ?></strong>.</p>
  <p class="help">Max <?= $e($bytes($maxBytes)) ?> per file<?php if ($serverLimit !== null && $serverLimit['bytes'] < $configMax): ?> (limite di PHP su questo server: <code><?= $e($serverLimit['setting']) ?> = <?= $e($serverLimit['value']) ?></code>; <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> ne accetterebbe <?= $e($bytes($configMax)) ?>. Le foto più pesanti vengono ridotte dal browser prima dell'invio; per alzare il limite serve <code>upload_max_filesize</code> e <code>post_max_size</code> più alti nel <code>php.ini</code> dell'hosting)<?php endif; ?>. Formati: <?= $e(implode(', ', $allowed)) ?>. Le immagini vengono ricodificate (metadati rimossi), raddrizzate e ridotte<?= $maxDimension > 0 ? ' a ' . (int)$maxDimension . ' px sul lato lungo' : '' ?>; le foto HEIC dell'iPhone diventano JPEG<?= $heicServer ? '' : ' (questo server non le legge: le converte il browser, se è Safari)' ?>. SVG non ammesso. I file sono salvati fuori dalla webroot e serviti tramite <code>/media/ID/nome</code>.</p>
</form>

<div class="media-layout">
<aside class="card media-folders" aria-label="Cartelle">
  <h2 class="mt-0">Cartelle</h2>
  <ul class="folder-tree">
    <li><a href="<?= $e($link($type, $sort, '')) ?>" class="<?= $folder === null ? 'active' : '' ?>"><span>Tutti i file</span><small><?= (int)$total['files'] ?></small></a></li>
    <li><a href="<?= $e($link($type, $sort, '0')) ?>" class="<?= $folder === 0 ? 'active' : '' ?>" data-folder-drop="0"><span>Senza cartella</span><small><?= (int)$unfiled ?></small></a></li>
    <?php foreach ($tree as $f): ?>
    <li class="depth-<?= (int)$f['depth'] ?>"><a href="<?= $e($link($type, $sort, (string)$f['id'])) ?>" class="<?= $folder === (int)$f['id'] ? 'active' : '' ?>" data-folder-drop="<?= (int)$f['id'] ?>" title="<?= $e((string)$f['path']) ?>"><span><?= $e((string)$f['name']) ?></span><small><?= (int)$f['files'] ?></small></a></li>
    <?php endforeach; ?>
  </ul>
  <?php $canNest = $current === null || (int)$current['depth'] < \Aktora\Media\MediaFolders::MAX_DEPTH; ?>
  <form method="post" action="<?= $e($url('/admin/media/folders')) ?>" class="folder-new">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="parent_id" value="<?= $current !== null ? ($canNest ? (int)$current['id'] : (int)($current['parent_id'] ?? 0)) : 0 ?>">
    <label for="folder-name">Nuova cartella<?= $current !== null ? ($canNest ? ' dentro «' . $e((string)$current['name']) . '»' : ' accanto a «' . $e((string)$current['name']) . '»') : '' ?></label>
    <div class="inline"><input type="text" id="folder-name" name="name" maxlength="<?= \Aktora\Media\MediaFolders::MAX_NAME ?>" required class="grow"><button class="btn btn-ghost btn-sm" type="submit">Crea</button></div>
    <?php if (!$canNest): ?><p class="help">Le cartelle arrivano al massimo a <?= \Aktora\Media\MediaFolders::MAX_DEPTH ?> livelli.</p><?php endif; ?>
  </form>
  <?php if ($current !== null): ?>
  <details class="folder-manage">
    <summary>Rinomina o elimina «<?= $e((string)$current['name']) ?>»</summary>
    <form method="post" action="<?= $e($url('/admin/media/folders/' . (int)$current['id'] . '/rename')) ?>">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <label for="folder-rename">Nuovo nome</label>
      <div class="inline"><input type="text" id="folder-rename" name="name" value="<?= $e((string)$current['name']) ?>" maxlength="<?= \Aktora\Media\MediaFolders::MAX_NAME ?>" required class="grow"><button class="btn btn-ghost btn-sm" type="submit">Rinomina</button></div>
    </form>
    <form method="post" action="<?= $e($url('/admin/media/folders/' . (int)$current['id'] . '/delete')) ?>" class="folder-delete">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <?php if ($folderFiles > 0): ?>
      <p class="help">Contiene <?= $folderFiles === 1 ? '1 file' : (int)$folderFiles . ' file' ?>, comprese le sottocartelle. "Tieni i file" li rimette in "Senza cartella" e i loro link continuano a funzionare; "Elimina cartella e file" li cancella per sempre e le pagine che li usano mostreranno immagini e link mancanti.</p>
      <button class="btn btn-ghost btn-sm" type="submit" name="files" value="0" data-confirm="Confermi? I file restano">Elimina la cartella, tieni i file</button>
      <button class="btn btn-danger btn-sm" type="submit" name="files" value="1" data-confirm="Confermi? Elimina <?= $folderFiles === 1 ? '1 file' : (int)$folderFiles . ' file' ?> per sempre">Elimina cartella e file</button>
      <?php else: ?>
      <button class="btn btn-danger btn-sm" type="submit" name="files" value="0" data-confirm="Confermi?">Elimina la cartella</button>
      <?php endif; ?>
    </form>
  </details>
  <?php endif; ?>
</aside>
<div class="card media-files" data-upload-drop>
  <h2 class="mt-0"><?= $e($current !== null ? (string)$current['path'] : ($folder === 0 ? 'Senza cartella' : 'Tutti i file')) ?></h2>
  <nav class="subtabs" aria-label="Filtra per tipo">
    <a href="<?= $e($link('', $sort)) ?>" class="<?= $type === '' ? 'active' : '' ?>">Tutti</a>
    <?php foreach ($savings as $key => $row): ?><a href="<?= $e($link($key, $sort)) ?>" class="<?= $type === $key ? 'active' : '' ?>"><?= $e($row['label']) ?></a><?php endforeach; ?>
  </nav>
  <p class="help">Ordina: <?php foreach (['recent' => 'più recenti', 'size' => 'più pesanti', 'saved' => 'più spazio risparmiato'] as $k => $label): ?><?= $k === $sort ? '<strong>' . $e($label) . '</strong>' : '<a href="' . $e($link($type, $k)) . '">' . $e($label) . '</a>' ?><?= $k !== 'saved' ? ' · ' : '' ?><?php endforeach; ?>
    &nbsp;&nbsp;Mostra: <?= $unusedOnly ? '<a href="' . $e($link($type, $sort, null, false)) . '">tutti</a> · <strong>non usati</strong>' : '<strong>tutti</strong> · <a href="' . $e($link($type, $sort, null, true)) . '">non usati</a>' ?></p>
  <?php if ($unusedOnly): ?><p class="help">File che <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> non trova usati da nessuna parte: pagine (anche bozze), frammenti, stile dei moduli, Stile del sito, SEO e strumenti. <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> non può sapere se un altro sito, un'email o un social linkano un file.</p><?php endif; ?>
<?php if (!$items): ?><p class="muted">Nessun file<?= $unusedOnly ? ' non usato' : '' ?><?= $type !== '' ? ' di questo tipo' : '' ?><?= $folder !== null ? ' in questa cartella' : ($type === '' ? ' caricato' : '') ?>.</p><?php else: ?>
  <form method="post" action="<?= $e($url('/admin/media/move')) ?>" id="media-move" class="inline media-bulk">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="from" value="<?= $e($from) ?>">
    <label class="check m-0"><input type="checkbox" data-check-all="ids[]"> Tutti</label>
    <label for="move-to" class="sr-only">Cartella di destinazione</label>
    <select id="move-to" name="folder_id" class="shrink"><?= $folderOptions(null) ?></select>
    <button class="btn btn-ghost btn-sm" type="submit">Sposta i selezionati</button>
    <button class="btn btn-danger btn-sm" type="submit" formaction="<?= $e($url('/admin/media/delete-selected')) ?>" data-confirm="Eliminare i file selezionati? Se qualcuno è usato nel sito te lo diciamo prima.">Elimina i selezionati</button>
    <span class="muted media-drag-hint">oppure trascina i file su una cartella</span>
  </form>
  <table>
    <thead><tr><th class="check-col"><span class="sr-only">Seleziona</span></th><th></th><th>Nome</th><th>Tipo</th><th class="num">Originale</th><th class="num">Ora</th><th class="num">Risparmio</th><th>Usato in</th><th>Visibilità</th><th class="actions-col">Azioni</th></tr></thead>
    <tbody>
    <?php foreach ($items as $m): $uses = $usage[(int)$m['id']] ?? []; $previous = \Aktora\Media\MediaService::previous($m); $href = $url('/media/' . $m['id'] . '/' . $publicName($m['original_name'])); $absolute = $siteUrl !== '' ? $siteUrl . '/media/' . (int)$m['id'] . '/' . $publicName($m['original_name']) : $href; $orig = $m['original_size'] !== null ? (int)$m['original_size'] : null; $p = $orig !== null ? $pct($orig, (int)$m['size']) : null; ?>
      <tr draggable="true" data-media-id="<?= (int)$m['id'] ?>">
        <td class="check-col"><input type="checkbox" name="ids[]" value="<?= (int)$m['id'] ?>" form="media-move" aria-label="Seleziona <?= $e($m['original_name']) ?>"></td>
        <td><?php if (str_starts_with($m['mime'], 'image/')): ?><img class="thumb" src="<?= $e($href) ?>" alt="" loading="lazy"><?php else: ?><span class="thumb"><?= $e(strtoupper(pathinfo($m['original_name'], PATHINFO_EXTENSION))) ?></span><?php endif; ?></td>
        <td><?= $e($m['original_name']) ?><br><small><?php if ($folder === null && $m['folder_id'] !== null && isset($paths[(int)$m['folder_id']])): ?><?= $e($paths[(int)$m['folder_id']]) ?> · <?php endif; ?><?= $e($m['username'] ?? '—') ?> · <?= $e($time->format($m['created_at'])) ?></small></td>
        <td class="mono"><?= $e($m['mime']) ?><?php if ($m['width']): ?><br><small><?= (int)$m['width'] ?>×<?= (int)$m['height'] ?></small><?php endif; ?></td>
        <td class="num mono"><?= $orig !== null ? $e($bytes($orig)) : ('<span class="muted" title="Caricato prima che ' . \Aktora\Core\Brand::NAME . ' registrasse il peso originale">—</span>') ?></td>
        <td class="num mono"><?= $e($bytes((int)$m['size'])) ?></td>
        <td class="num"><?php if ($p === null): ?><span class="muted">—</span><?php elseif ($p > 0): ?><span class="badge badge-ok" title="<?= $e($bytes($orig - (int)$m['size'])) ?> risparmiati">−<?= $p ?>%</span><?php elseif ($p < 0): ?><span class="badge badge-warn" title="Il file ricodificato è più pesante dell'originale">+<?= abs($p) ?>%</span><?php else: ?><span class="badge" title="Salvato così com'è">0%</span><?php endif; ?></td>
        <td class="media-usage"><?php if ($uses === []): ?><span class="muted">non usato</span><?php else: ?>
          <details><summary><?= count($uses) === 1 ? '1 punto' : count($uses) . ' punti' ?></summary>
            <ul><?php foreach ($uses as $u): ?><li><a href="<?= $e($url($u['url'])) ?>"><?= $e($u['label']) ?></a></li><?php endforeach; ?></ul>
          </details><?php endif; ?></td>
        <?php $locked = $uses !== [] && !$can('publish_pages'); ?>
        <td>
          <?php if ($locked): ?><span class="badge <?= $m['visibility'] === 'public' ? 'badge-ok' : 'badge-warn' ?>" title="Usato nel sito: lo cambia chi può pubblicare"><?= $m['visibility'] === 'public' ? 'pubblico' : 'privato' ?></span>
          <?php else: ?>
          <form method="post" action="<?= $e($url('/admin/media/' . $m['id'] . '/visibility')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>"><input type="hidden" name="from" value="<?= $e($from) ?>">
            <button class="badge badge-toggle <?= $m['visibility'] === 'public' ? 'badge-ok' : 'badge-warn' ?>" type="submit"><?= $m['visibility'] === 'public' ? 'pubblico' : 'privato' ?></button>
          </form>
          <?php endif; ?>
        </td>
        <td>
          <div class="row-actions">
            <a class="btn btn-ghost btn-sm" href="<?= $e($href) ?>" target="_blank" rel="noopener">Apri</a>
            <button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($absolute) ?>" title="<?= $e($absolute) ?>">Copia URL</button>
            <?php if (!$locked): ?>
            <details class="media-replace">
              <summary class="btn btn-ghost btn-sm">Sostituisci</summary>
              <form method="post" action="<?= $e($url('/admin/media/' . $m['id'] . '/replace')) ?>" enctype="multipart/form-data">
                <input type="hidden" name="_token" value="<?= $e($csrf) ?>"><input type="hidden" name="from" value="<?= $e($from) ?>">
                <p class="help">Un file "<?= $e(\Aktora\Media\MediaService::family((string)$m['mime'])) ?>" che prende il posto di questo: stesso indirizzo, quindi cambia ovunque è usato<?= $uses !== [] ? ' (' . (count($uses) === 1 ? '1 punto' : count($uses) . ' punti') . ')' : '' ?>.</p>
                <input type="file" name="file" required aria-label="Nuovo file per <?= $e($m['original_name']) ?>">
                <button class="btn btn-sm" type="submit">Sostituisci</button>
              </form>
            </details>
            <?php if ($previous !== null): ?>
            <form method="post" action="<?= $e($url('/admin/media/' . $m['id'] . '/restore')) ?>">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>"><input type="hidden" name="from" value="<?= $e($from) ?>">
              <button class="btn btn-ghost btn-sm" type="submit" data-confirm="Confermi? Torna a <?= $e(mb_strimwidth($previous['original_name'], 0, 24, '…')) ?>" title="Torna alla versione sostituita: <?= $e($previous['original_name']) ?>">Ripristina la precedente</button>
            </form>
            <?php endif; ?>
            <form method="post" action="<?= $e($url('/admin/media/' . $m['id'] . '/delete')) ?>">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>"><input type="hidden" name="from" value="<?= $e($from) ?>">
              <button class="btn btn-danger btn-sm" type="submit" <?= $uses === [] ? 'data-confirm="Eliminare?"' : '' ?>>Elimina</button>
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
  <div class="stat"><b><?= (int)$total['files'] ?></b><span>file caricati</span></div>
  <div class="stat"><b><?= $e($bytes($total['size'])) ?></b><span>spazio occupato ora</span></div>
  <div class="stat"><b><?= $total['measured'] > 0 ? $e($bytes($total['original'])) : '—' ?></b><span>peso originale<?= $total['measured'] < $total['files'] ? ' (di ' . (int)$total['measured'] . ' file)' : '' ?></span></div>
  <div class="stat"><b><?= $total['measured'] > 0 ? $e(($saved >= 0 ? '' : '+') . $bytes(abs($saved))) : '—' ?></b><span><?= $saved >= 0 ? 'risparmiati' : 'in più' ?><?= $total['measured'] > 0 ? ' · ' . abs((int)$pct($total['original'], $total['stored'])) . '%' : '' ?></span></div>
</div>
<div class="card">
  <h2>Spazio per tipo di file</h2>
  <table>
    <thead><tr><th>Tipo</th><th class="num">File</th><th class="num">Peso originale</th><th class="num">Peso attuale</th><th class="num">Risparmio</th></tr></thead>
    <tbody>
    <?php foreach ($savings as $key => $row): if ($row['files'] === 0) { continue; } $p = $pct($row['original'], $row['stored']); ?>
      <tr>
        <td><a href="<?= $e($link($key, $sort)) ?>"><?= $e($row['label']) ?></a></td>
        <td class="num"><?= (int)$row['files'] ?></td>
        <td class="num"><?= $row['measured'] > 0 ? $e($bytes($row['original'])) : '—' ?></td>
        <td class="num"><?= $e($bytes($row['size'])) ?></td>
        <td class="num"><?php if ($p === null): ?>—<?php elseif ($p > 0): ?><span class="badge badge-ok">−<?= $p ?>%</span><?php elseif ($p < 0): ?><span class="badge badge-warn">+<?= abs($p) ?>%</span><?php else: ?><span class="badge">0%</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="help">Si risparmia sulle foto JPEG e WebP (ricodifica e riduzione) e sulle PNG (compressione massima, che però a volte non basta: una PNG già ottimizzata può crescere di poco). GIF, AVIF, video, audio, PDF e font restano come sono: su un hosting condiviso non ci sono gli strumenti per comprimerli.<?= $total['measured'] < $total['files'] ? ' I file caricati prima della versione 0.18 non hanno il peso originale: compaiono con "—" e non entrano nel conto.' : '' ?></p>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
