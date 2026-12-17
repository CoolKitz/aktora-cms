<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Importa da WordPress'; $currentPath = '/admin/pages'; ob_start();
$wpStatus = ['publish' => 'pubblicato', 'draft' => 'bozza', 'pending' => 'in revisione', 'future' => 'programmato', 'private' => 'privato'];
$kb = static fn(int $b): string => $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : number_format(max(1, (int)round($b / 1024)), 0, ',', '.') . ' KB';
$pagesCount = count(array_filter($items, static fn(array $i): bool => $i['kind'] === 'page'));
$postsCount = count($items) - $pagesCount;
$ignored = (array)($job['options']['ignored'] ?? []);
$report = $job['report'];
$isRest = $migration['rest'];
$otherHosts = (array)$migration['other_hosts'];
?>
<div class="toolbar">
  <h1>Importa da WordPress</h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/import')) ?>">Tutte le importazioni</a>
</div>
<p class="lead"><strong><?= $e($job['site_title'] ?: 'Sito WordPress') ?></strong> · <?= $e($job['base_url']) ?> · <?php if ($isRest): ?>collegamento al sito<?php else: ?>file <span class="mono"><?= $e($job['original_name']) ?></span><?php endif; ?></p>

<?php if ($job['status'] === 'reading'): ?>
<div class="card" data-import-step="<?= $e($url('/admin/import/' . (int)$job['id'] . '/step')) ?>" data-import-index="<?= $e($url('/admin/import')) ?>">
  <h2>Lettura del sito</h2>
  <p><strong data-import-phase><?= $e(\Aktora\Import\WpRestImport::READ_PHASES[$job['phase'] ?? ''] ?? 'In corso') ?></strong></p>
  <p data-import-progress><?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> legge il sito una richiesta alla volta, per non appesantirlo.</p>
  <progress class="import-progress" aria-label="Lettura in corso"></progress>
  <p class="help">Tieni aperta questa pagina: alla fine vedrai il riepilogo e il rapporto di migrazione. Se la chiudi, riaprila e la lettura riprende (se hai dato la password per le applicazioni, solo da questa sessione).</p>
  <form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/step')) ?>" data-import-manual>
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost btn-sm" type="submit">Continua</button>
  </form>
</div>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/delete')) ?>" class="actions">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-ghost btn-sm" type="submit">Annulla</button>
</form>

<?php elseif ($job['status'] === 'failed'): ?>
<div class="card card-warn">
  <h2>Lettura non riuscita</h2>
  <?php foreach ((array)($report['errors'] ?? []) as $err): ?><p><?= $e((string)$err) ?></p><?php endforeach; ?>
  <p class="help">Nessuna pagina è stata creata.</p>
</div>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/delete')) ?>" class="actions">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-sm" type="submit">Togli dall'elenco e riprova</button>
</form>

<?php elseif ($job['status'] === 'ready'): ?>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/start')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="card">
    <h2>2. Scegli cosa importare</h2>
    <p class="help"><?= $isRest ? 'Sul sito' : 'Nel file' ?>: <?= (int)$pagesCount ?> pagine e <?= (int)$postsCount ?> articoli. Sono già spuntati quelli pubblicati su WordPress; bozze e contenuti privati restano fuori, a meno che non li spunti.<?php if ($ignored !== []): ?> Non vengono importati: <?= $e(implode(', ', array_map(static fn($k, $v) => $v . ' ' . $k, array_keys($ignored), $ignored))) ?> (menu, prodotti e altri tipi di contenuto di WordPress).<?php endif; ?></p>
    <label class="check"><input type="checkbox" name="download" value="1" checked> Scarica immagini e file dal sito d'origine e aggiorna gli indirizzi nel testo</label>
    <p class="help">Solo i file usati dalle pagine scelte (e la loro immagine in evidenza), da <?= $e((string)parse_url((string)$job['base_url'], PHP_URL_HOST)) ?> e solo in https. Le immagini vengono ricodificate come ogni caricamento.</p>
    <?php if ($otherHosts !== []): ?>
    <fieldset class="import-hosts">
      <legend>File su altri domini</legend>
      <p class="help mt-0">Le pagine usano anche file caricati su questi domini (di solito una CDN). Spunta quelli da cui scaricarli: gli altri restano collegati al vecchio indirizzo.</p>
      <?php foreach ($otherHosts as $host => $n): ?>
      <label class="check"><input type="checkbox" name="hosts[]" value="<?= $e((string)$host) ?>"> <span><span class="mono"><?= $e((string)$host) ?></span> <small class="muted"><?= (int)$n ?> <?= (int)$n === 1 ? 'indirizzo' : 'indirizzi' ?></small></span></label>
      <?php endforeach; ?>
    </fieldset>
    <?php endif; ?>
    <label class="check"><input type="checkbox" name="redirects" value="1" checked> Crea i redirect 301 dai vecchi indirizzi di WordPress</label>
    <p class="help">Così i link già indicizzati da Google portano alle nuove pagine. Funzionano quando pubblichi la pagina di destinazione.</p>
    <?php if ($postsCount > 0): ?>
    <label class="check"><input type="checkbox" name="blog_page" value="1" checked> <span>Crea la pagina <code>blog</code> (in bozza) con l'elenco degli articoli</span></label>
    <p class="help">Gli articoli diventano pagine sotto <code>blog/</code>. La pagina usa il tag <code>&lt;!--elenco:blog 20--&gt;</code>, che si aggiorna da solo quando pubblichi o ritiri un articolo.</p>
    <?php endif; ?>
  </div>

  <div class="card">
    <table class="import-table">
      <thead><tr><th><input type="checkbox" data-check-all="items[]" aria-label="Seleziona tutto"></th><th>Titolo</th><th>Tipo</th><th>Su WordPress</th><th>Nuovo indirizzo</th><th>Da sapere</th></tr></thead>
      <tbody>
      <?php foreach ($items as $i): $m = $i['meta']; ?>
        <tr>
          <td><input type="checkbox" name="items[]" value="<?= (int)$i['id'] ?>" <?= (int)$i['selected'] === 1 ? 'checked' : '' ?> aria-label="Importa <?= $e($i['title']) ?>"></td>
          <td><?= $e($i['title'] ?: '(senza titolo)') ?></td>
          <td><?= $i['kind'] === 'post' ? 'Articolo' : 'Pagina' ?></td>
          <td><?= $e($wpStatus[$i['wp_status']] ?? (string)$i['wp_status']) ?></td>
          <td class="mono">/<?= $e($i['slug']) ?></td>
          <td><?php ob_start(); ?>
            <?php if (!empty($m['renamed'])): ?><span class="badge badge-warn" title="Lo slug originale era già usato">rinominata</span> <?php endif; ?>
            <?php if (!empty($m['too_big'])): ?><span class="badge badge-err">contenuto troppo grande: arriverà vuota</span> <?php endif; ?>
            <?php if (!empty($m['shortcodes'])): ?><span class="badge badge-warn" title="Gli shortcode restano come testo: vanno sostituiti a mano">shortcode: <?= $e(implode(', ', array_slice($m['shortcodes'], 0, 4))) ?><?= count($m['shortcodes']) > 4 ? '…' : '' ?></span> <?php endif; ?>
            <?php if (!empty($m['scripts'])): ?><span class="badge badge-warn" title="Script o iframe incorporati: controllali prima di pubblicare">script/iframe</span> <?php endif; ?>
            <?php if (!empty($m['files'])): ?><small class="muted"><?= count($m['files']) ?> file</small><?php endif; ?>
          <?php $cell = trim((string)ob_get_clean()); echo $cell !== '' ? '<div>' . $cell . '</div>' : ''; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($isRest): ?><?= $view->render('admin/import/report', ['editable' => true] + get_defined_vars()) ?><?php endif; ?>
  <div class="actions"><button class="btn" type="submit">Importa</button> <span class="muted">Puoi lasciare la pagina aperta: l'importazione procede a piccoli passi.</span></div>
</form>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/delete')) ?>" class="actions">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-ghost btn-sm" type="submit">Annulla questa importazione</button>
</form>

<?php elseif ($job['status'] === 'running'): ?>
<div class="card" data-import-step="<?= $e($url('/admin/import/' . (int)$job['id'] . '/step')) ?>" data-import-index="<?= $e($url('/admin/import')) ?>">
  <h2>Importazione in corso</h2>
  <p><strong data-import-phase><?= $e(\Aktora\Import\WordPressImport::PHASES[$job['phase'] ?? ''] ?? 'In corso') ?></strong></p>
  <p data-import-progress>File scaricati: <?= (int)$progress['media_done'] ?> di <?= (int)$progress['media'] ?> · Pagine create: <?= (int)$progress['content_done'] ?> di <?= (int)$progress['content'] ?></p>
  <progress class="import-progress" max="<?= max(1, (int)$progress['media'] + (int)$progress['content']) ?>" value="<?= (int)$progress['media_done'] + (int)$progress['content_done'] ?>"></progress>
  <p class="help">Tieni aperta questa pagina finché non finisce. Se la chiudi, riaprila e l'importazione riprende da dove era rimasta.</p>
  <form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/step')) ?>" data-import-manual>
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost btn-sm" type="submit">Continua</button>
  </form>
</div>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/delete')) ?>" class="actions">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-ghost btn-sm" type="submit" data-confirm="Interrompere? Le pagine e i file già creati restano.">Interrompi l'importazione</button>
</form>

<?php else: ?>
<div class="grid grid-4 import-stats">
  <div class="stat"><b><?= (int)($report['pages'] ?? 0) ?></b><span>pagine create</span></div>
  <div class="stat"><b><?= (int)($report['posts'] ?? 0) ?></b><span>articoli creati</span></div>
  <div class="stat"><b><?= (int)($report['media'] ?? 0) ?></b><span>file scaricati<?= (int)($report['media_failed'] ?? 0) > 0 ? ' · ' . (int)$report['media_failed'] . ' non riusciti' : '' ?></span></div>
  <div class="stat"><b><?= (int)($report['redirects'] ?? 0) + (int)($report['rules'] ?? 0) ?></b><span>redirect creati<?= (int)($report['rules_failed'] ?? 0) > 0 ? ' · ' . (int)$report['rules_failed'] . ' non riusciti' : '' ?></span></div>
</div>
<div class="card">
  <h2>Resoconto</h2>
  <p>Tutte le pagine sono in <strong>bozza</strong>: controllale e pubblicale da <a href="<?= $e($url('/admin/pages')) ?>">Pagine</a>.</p>
  <?php if ((int)($report['bytes_original'] ?? 0) > 0): $orig = (int)$report['bytes_original']; $stored = (int)$report['bytes_stored']; ?>
  <p>File: <?= $e($kb($orig)) ?> scaricati, <?= $e($kb($stored)) ?> <?= $stored < $orig ? 'dopo l\'ottimizzazione (' . (int)round(100 - $stored * 100 / $orig) . '% in meno)' : 'dopo la ricodifica di sicurezza (i file erano già molto compressi)' ?>.</p>
  <?php endif; ?>
  <?php if ((int)($report['snippets'] ?? 0) > 0): ?><p>Frammenti creati dal codice del vecchio sito: <?= (int)$report['snippets'] ?>, in <a href="<?= $e($url('/admin/snippets')) ?>">Frammenti</a>, non inseriti in nessuna pagina.</p><?php endif; ?>
  <?php if (!empty($report['blog_page'])): ?><p>Pagina del blog: <a href="<?= $e($url('/admin/pages/' . (int)$report['blog_page'] . '/edit')) ?>">blog</a> (bozza), con l'elenco automatico degli articoli.</p><?php endif; ?>
  <?php foreach ((array)($report['errors'] ?? []) as $err): ?><p class="help warn"><?= $e((string)$err) ?></p><?php endforeach; ?>
  <?php if ($failedMedia !== []): ?>
  <h2>File non scaricati</h2>
  <table>
    <thead><tr><th>File</th><th>Motivo</th></tr></thead>
    <tbody><?php foreach ($failedMedia as $f): ?><tr><td class="mono"><?= $e((string)$f['title']) ?><br><small class="muted"><?= $e((string)$f['link']) ?></small></td><td><?= $e((string)$f['note']) ?></td></tr><?php endforeach; ?></tbody>
  </table>
  <p class="help">Nel testo delle pagine questi file puntano ancora al vecchio sito: caricali a mano in Media e sostituisci l'indirizzo.</p>
  <?php endif; ?>
  <?php $created = array_filter($items, static fn(array $i): bool => $i['result_id'] !== null); if ($created !== []): ?>
  <h2>Pagine create</h2>
  <table>
    <thead><tr><th>Titolo</th><th>Indirizzo</th><th>Da sapere</th></tr></thead>
    <tbody>
    <?php foreach ($created as $i): $m = $i['meta']; ?>
      <tr>
        <td><a href="<?= $e($url('/admin/pages/' . (int)$i['result_id'] . '/edit')) ?>"><?= $e($i['title'] ?: '(senza titolo)') ?></a></td>
        <td class="mono">/<?= $e($i['slug']) ?></td>
        <td><?php if (!empty($m['shortcodes']) || !empty($m['scripts'])): ?><div><?php if (!empty($m['shortcodes'])): ?><span class="badge badge-warn">shortcode da sostituire</span><?php endif; ?><?php if (!empty($m['scripts'])): ?> <span class="badge badge-warn">script/iframe</span><?php endif; ?></div><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php if ($isRest): ?><?= $view->render('admin/import/report', ['editable' => false] + get_defined_vars()) ?><?php endif; ?>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/delete')) ?>" class="actions">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-ghost btn-sm" type="submit">Togli dall'elenco</button>
  <span class="muted">Le pagine e i file creati restano.</span>
</form>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
