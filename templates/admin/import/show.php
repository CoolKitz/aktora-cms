<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Rapporto di migrazione'); $currentPath = '/admin/pages'; ob_start();
$wpStatus = ['publish' => $t('pubblicato'), 'draft' => $t('bozza'), 'pending' => $t('in revisione'), 'future' => $t('programmato'), 'private' => $t('privato')];
$kb = static fn(int $b): string => $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : number_format(max(1, (int)round($b / 1024)), 0, ',', '.') . ' KB';
$pagesCount = count(array_filter($items, static fn(array $i): bool => $i['kind'] === 'page'));
$postsCount = count($items) - $pagesCount;
$ignored = (array)($job['options']['ignored'] ?? []);
$report = $job['report'];
$isRest = $migration['rest'];
$otherHosts = (array)$migration['other_hosts'];
?>
<div class="toolbar">
  <h1><?= $e($t('Importa da WordPress')) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/import')) ?>"><?= $e($t('Tutte le importazioni')) ?></a>
</div>
<p class="lead"><strong><?= $e($job['site_title'] ?: $t('Sito WordPress')) ?></strong> · <?= $e($job['base_url']) ?> · <?php if ($isRest): ?><?= $e($t('collegamento al sito')) ?><?php else: ?><?= $th('file {name}', ['name' => '<span class="mono">' . $e($job['original_name']) . '</span>']) ?><?php endif; ?></p>

<?php if ($job['status'] === 'reading'): ?>
<div class="card" data-import-step="<?= $e($url('/admin/import/' . (int)$job['id'] . '/step')) ?>" data-import-index="<?= $e($url('/admin/import')) ?>">
  <h2><?= $e($t('Lettura del sito')) ?></h2>
  <p><strong data-import-phase><?= $e(\Aktora\Import\WpRestImport::phaseLabel((string)($job['phase'] ?? ''))) ?></strong></p>
  <p data-import-progress><?= $e($t('{brand} legge il sito una richiesta alla volta, per non appesantirlo.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <progress class="import-progress" aria-label="<?= $e($t('Lettura in corso')) ?>"></progress>
  <p class="help"><?= $e($t('Tieni aperta questa pagina: alla fine vedrai il riepilogo e il rapporto di migrazione. Se la chiudi, riaprila e la lettura riprende (se hai dato la password per le applicazioni, solo da questa sessione).')) ?></p>
  <form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/step')) ?>" data-import-manual>
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Continua')) ?></button>
  </form>
</div>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/delete')) ?>" class="actions">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Annulla')) ?></button>
</form>

<?php elseif ($job['status'] === 'failed'): ?>
<div class="card card-warn">
  <h2><?= $e($t('Lettura non riuscita')) ?></h2>
  <?php foreach ((array)($report['errors'] ?? []) as $err): ?><p><?= $e((string)$err) ?></p><?php endforeach; ?>
  <p class="help"><?= $e($t('Nessuna pagina è stata creata.')) ?></p>
</div>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/delete')) ?>" class="actions">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-sm" type="submit"><?= $e($t('Togli dall\'elenco e riprova')) ?></button>
</form>

<?php elseif ($job['status'] === 'ready'): ?>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/start')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="card">
    <h2><?= $e($t('2. Scegli cosa importare')) ?></h2>
    <p class="help"><?= $e($isRest ? $t('Sul sito: {pages} pagine e {posts} articoli.', ['pages' => (int)$pagesCount, 'posts' => (int)$postsCount]) : $t('Nel file: {pages} pagine e {posts} articoli.', ['pages' => (int)$pagesCount, 'posts' => (int)$postsCount])) ?> <?= $e($t('Sono già spuntati quelli pubblicati su WordPress; bozze e contenuti privati restano fuori, a meno che non li spunti.')) ?><?php if ($ignored !== []): ?> <?= $e($t('Non vengono importati: {list} (menu, prodotti e altri tipi di contenuto di WordPress).', ['list' => implode(', ', array_map(static fn($k, $v) => $v . ' ' . $k, array_keys($ignored), $ignored))])) ?><?php endif; ?></p>
    <label class="check"><input type="checkbox" name="download" value="1" checked> <?= $e($t('Scarica immagini e file dal sito d\'origine e aggiorna gli indirizzi nel testo')) ?></label>
    <p class="help"><?= $e($t('Solo i file usati dalle pagine scelte (e la loro immagine in evidenza), da {host} e solo in https. Le immagini vengono ricodificate come ogni caricamento.', ['host' => (string)parse_url((string)$job['base_url'], PHP_URL_HOST)])) ?></p>
    <?php if ($otherHosts !== []): ?>
    <fieldset class="import-hosts">
      <legend><?= $e($t('File su altri domini')) ?></legend>
      <p class="help mt-0"><?= $e($t('Le pagine usano anche file caricati su questi domini (di solito una CDN). Spunta quelli da cui scaricarli: gli altri restano collegati al vecchio indirizzo.')) ?></p>
      <?php foreach ($otherHosts as $host => $n): ?>
      <label class="check"><input type="checkbox" name="hosts[]" value="<?= $e((string)$host) ?>"> <span><span class="mono"><?= $e((string)$host) ?></span> <small class="muted"><?= $e((int)$n === 1 ? $t('1 indirizzo') : $t('{n} indirizzi', ['n' => (int)$n])) ?></small></span></label>
      <?php endforeach; ?>
    </fieldset>
    <?php endif; ?>
    <label class="check"><input type="checkbox" name="redirects" value="1" checked> <?= $e($t('Crea i redirect 301 dai vecchi indirizzi di WordPress')) ?></label>
    <p class="help"><?= $e($t('Così i link già indicizzati da Google portano alle nuove pagine. Funzionano quando pubblichi la pagina di destinazione.')) ?></p>
    <?php if ($postsCount > 0): ?>
    <label class="check"><input type="checkbox" name="blog_page" value="1" checked> <span><?= $th('Crea la pagina {code} (in bozza) con l\'elenco degli articoli', ['code' => '<code>blog</code>']) ?></span></label>
    <p class="help"><?= $th('Gli articoli diventano pagine sotto {dir}. La pagina usa il tag {tag}, che si aggiorna da solo quando pubblichi o ritiri un articolo.', ['dir' => '<code>blog/</code>', 'tag' => '<code>&lt;!--elenco:blog 20--&gt;</code>']) ?></p>
    <?php endif; ?>
  </div>

  <div class="card">
    <table class="import-table">
      <thead><tr><th><input type="checkbox" data-check-all="items[]" aria-label="<?= $e($t('Seleziona tutto')) ?>"></th><th><?= $e($t('Titolo')) ?></th><th><?= $e($t('Tipo')) ?></th><th><?= $e($t('Su WordPress')) ?></th><th><?= $e($t('Nuovo indirizzo')) ?></th><th><?= $e($t('Da sapere')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($items as $i): $m = $i['meta']; ?>
        <tr>
          <td><input type="checkbox" name="items[]" value="<?= (int)$i['id'] ?>" <?= (int)$i['selected'] === 1 ? 'checked' : '' ?> aria-label="<?= $e($t('Importa {title}', ['title' => $i['title']])) ?>"></td>
          <td><?= $e($i['title'] ?: $t('(senza titolo)')) ?></td>
          <td><?= $e($i['kind'] === 'post' ? $t('Articolo') : $t('Pagina')) ?></td>
          <td><?= $e($wpStatus[$i['wp_status']] ?? (string)$i['wp_status']) ?></td>
          <td class="mono">/<?= $e($i['slug']) ?></td>
          <td><?php ob_start(); ?>
            <?php if (!empty($m['renamed'])): ?><span class="badge badge-warn" title="<?= $e($t('Lo slug originale era già usato')) ?>"><?= $e($t('rinominata')) ?></span> <?php endif; ?>
            <?php if (!empty($m['too_big'])): ?><span class="badge badge-err"><?= $e($t('contenuto troppo grande: arriverà vuota')) ?></span> <?php endif; ?>
            <?php if (!empty($m['shortcodes'])): ?><span class="badge badge-warn" title="<?= $e($t('Gli shortcode restano come testo: vanno sostituiti a mano')) ?>"><?= $e($t('shortcode: {list}', ['list' => implode(', ', array_slice($m['shortcodes'], 0, 4)) . (count($m['shortcodes']) > 4 ? '…' : '')])) ?></span> <?php endif; ?>
            <?php if (!empty($m['scripts'])): ?><span class="badge badge-warn" title="<?= $e($t('Script o iframe incorporati: controllali prima di pubblicare')) ?>">script/iframe</span> <?php endif; ?>
            <?php if (!empty($m['files'])): ?><small class="muted"><?= $e($t('{n} file', ['n' => count($m['files'])])) ?></small><?php endif; ?>
          <?php $cell = trim((string)ob_get_clean()); echo $cell !== '' ? '<div>' . $cell . '</div>' : ''; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($isRest): ?><?= $view->render('admin/import/report', ['editable' => true] + get_defined_vars()) ?><?php endif; ?>
  <div class="actions"><button class="btn" type="submit"><?= $e($t('Importa')) ?></button> <span class="muted"><?= $e($t('Puoi lasciare la pagina aperta: l\'importazione procede a piccoli passi.')) ?></span></div>
</form>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/delete')) ?>" class="actions">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Annulla questa importazione')) ?></button>
</form>

<?php elseif ($job['status'] === 'running'): ?>
<div class="card" data-import-step="<?= $e($url('/admin/import/' . (int)$job['id'] . '/step')) ?>" data-import-index="<?= $e($url('/admin/import')) ?>">
  <h2><?= $e($t('Importazione in corso')) ?></h2>
  <p><strong data-import-phase><?= $e(\Aktora\Import\WordPressImport::phaseLabel((string)($job['phase'] ?? ''))) ?></strong></p>
  <p data-import-progress><?= $e($t('File scaricati: {media_done} di {media} · Pagine create: {content_done} di {content}', ['media_done' => (int)$progress['media_done'], 'media' => (int)$progress['media'], 'content_done' => (int)$progress['content_done'], 'content' => (int)$progress['content']])) ?></p>
  <progress class="import-progress" max="<?= max(1, (int)$progress['media'] + (int)$progress['content']) ?>" value="<?= (int)$progress['media_done'] + (int)$progress['content_done'] ?>"></progress>
  <p class="help"><?= $e($t('Tieni aperta questa pagina finché non finisce. Se la chiudi, riaprila e l\'importazione riprende da dove era rimasta.')) ?></p>
  <form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/step')) ?>" data-import-manual>
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Continua')) ?></button>
  </form>
</div>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/delete')) ?>" class="actions">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e($t('Interrompere? Le pagine e i file già creati restano.')) ?>"><?= $e($t('Interrompi l\'importazione')) ?></button>
</form>

<?php else: ?>
<div class="grid grid-4 import-stats">
  <div class="stat"><b><?= (int)($report['pages'] ?? 0) ?></b><span><?= $e($t('pagine create')) ?></span></div>
  <div class="stat"><b><?= (int)($report['posts'] ?? 0) ?></b><span><?= $e($t('articoli creati')) ?></span></div>
  <div class="stat"><b><?= (int)($report['media'] ?? 0) ?></b><span><?= $e($t('file scaricati')) ?><?= (int)($report['media_failed'] ?? 0) > 0 ? ' · ' . $e($t('{n} non riusciti', ['n' => (int)$report['media_failed']])) : '' ?></span></div>
  <div class="stat"><b><?= (int)($report['redirects'] ?? 0) + (int)($report['rules'] ?? 0) ?></b><span><?= $e($t('redirect creati')) ?><?= (int)($report['rules_failed'] ?? 0) > 0 ? ' · ' . $e($t('{n} non riusciti', ['n' => (int)$report['rules_failed']])) : '' ?></span></div>
</div>
<div class="card">
  <h2><?= $e($t('Resoconto')) ?></h2>
  <p><?= $th('Tutte le pagine sono in {b}bozza{/b}: controllale e pubblicale da {a}Pagine{/a}.', ['b' => '<strong>', '/b' => '</strong>', 'a' => '<a href="' . $e($url('/admin/pages')) . '">', '/a' => '</a>']) ?></p>
  <?php if ((int)($report['bytes_original'] ?? 0) > 0): $orig = (int)$report['bytes_original']; $stored = (int)$report['bytes_stored']; ?>
  <p><?= $e($stored < $orig ? $t('File: {orig} scaricati, {stored} dopo l\'ottimizzazione ({pct}% in meno).', ['orig' => $kb($orig), 'stored' => $kb($stored), 'pct' => (int)round(100 - $stored * 100 / $orig)]) : $t('File: {orig} scaricati, {stored} dopo la ricodifica di sicurezza (i file erano già molto compressi).', ['orig' => $kb($orig), 'stored' => $kb($stored)])) ?></p>
  <?php endif; ?>
  <?php if ((int)($report['snippets'] ?? 0) > 0): ?><p><?= $th('Frammenti creati dal codice del vecchio sito: {n}, in {a}Frammenti{/a}, non inseriti in nessuna pagina.', ['n' => (string)(int)$report['snippets'], 'a' => '<a href="' . $e($url('/admin/snippets')) . '">', '/a' => '</a>']) ?></p><?php endif; ?>
  <?php if (!empty($report['blog_page'])): ?><p><?= $th('Pagina del blog: {a}blog{/a} (bozza), con l\'elenco automatico degli articoli.', ['a' => '<a href="' . $e($url('/admin/pages/' . (int)$report['blog_page'] . '/edit')) . '">', '/a' => '</a>']) ?></p><?php endif; ?>
  <?php foreach ((array)($report['errors'] ?? []) as $err): ?><p class="help warn"><?= $e((string)$err) ?></p><?php endforeach; ?>
  <?php if ($failedMedia !== []): ?>
  <h2><?= $e($t('File non scaricati')) ?></h2>
  <table>
    <thead><tr><th><?= $e($t('File')) ?></th><th><?= $e($t('Motivo')) ?></th></tr></thead>
    <tbody><?php foreach ($failedMedia as $f): ?><tr><td class="mono"><?= $e((string)$f['title']) ?><br><small class="muted"><?= $e((string)$f['link']) ?></small></td><td><?= $e((string)$f['note']) ?></td></tr><?php endforeach; ?></tbody>
  </table>
  <p class="help"><?= $e($t('Nel testo delle pagine questi file puntano ancora al vecchio sito: caricali a mano in Media e sostituisci l\'indirizzo.')) ?></p>
  <?php endif; ?>
  <?php $created = array_filter($items, static fn(array $i): bool => $i['result_id'] !== null); if ($created !== []): ?>
  <h2><?= $e($t('Pagine create')) ?></h2>
  <table>
    <thead><tr><th><?= $e($t('Titolo')) ?></th><th><?= $e($t('Indirizzo')) ?></th><th><?= $e($t('Da sapere')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($created as $i): $m = $i['meta']; ?>
      <tr>
        <td><a href="<?= $e($url('/admin/pages/' . (int)$i['result_id'] . '/edit')) ?>"><?= $e($i['title'] ?: $t('(senza titolo)')) ?></a></td>
        <td class="mono">/<?= $e($i['slug']) ?></td>
        <td><?php if (!empty($m['shortcodes']) || !empty($m['scripts'])): ?><div><?php if (!empty($m['shortcodes'])): ?><span class="badge badge-warn"><?= $e($t('shortcode da sostituire')) ?></span><?php endif; ?><?php if (!empty($m['scripts'])): ?> <span class="badge badge-warn">script/iframe</span><?php endif; ?></div><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php if ($isRest): ?><?= $view->render('admin/import/report', ['editable' => false] + get_defined_vars()) ?><?php endif; ?>
<form method="post" action="<?= $e($url('/admin/import/' . (int)$job['id'] . '/delete')) ?>" class="actions">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Togli dall\'elenco')) ?></button>
  <span class="muted"><?= $e($t('Le pagine e i file creati restano.')) ?></span>
</form>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
