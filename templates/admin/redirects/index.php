<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Redirect'; $currentPath = '/admin/redirects'; ob_start();
$canWrite = $can('publish_pages');
$origins = \Aktora\Redirects\Redirects::ORIGINS;
?>
<div class="toolbar">
  <h1>Redirect</h1>
  <?php if ($canWrite): ?><a class="btn" href="<?= $e($url('/admin/redirects/new')) ?>">+ Nuovo redirect</a><?php endif; ?>
</div>
<p class="lead">Portano chi apre un vecchio indirizzo alla pagina giusta. Le pagine pubblicate hanno sempre la precedenza: un redirect scatta solo dove non c'è una pagina.</p>
<nav class="subtabs">
  <a href="<?= $e($url('/admin/redirects')) ?>" class="<?= $tab === 'redirects' ? 'active' : '' ?>">Redirect (<?= (int)$counts['redirects'] ?>)</a>
  <a href="<?= $e($url('/admin/redirects?tab=404')) ?>" class="<?= $tab === '404' ? 'active' : '' ?>">Indirizzi non trovati (<?= (int)$counts['notFound'] ?>)</a>
</nav>

<?php if ($tab === 'redirects'): ?>
<div class="card">
  <form method="get" action="<?= $e($url('/admin/redirects')) ?>" class="inline">
    <input type="text" name="q" value="<?= $e($search) ?>" placeholder="Cerca un indirizzo…" class="maxw-320" aria-label="Cerca">
    <button class="btn btn-ghost btn-sm" type="submit">Cerca</button>
    <?php if ($search !== ''): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/redirects')) ?>">Mostra tutti</a><?php endif; ?>
  </form>
  <?php if (!$redirects): ?>
    <p class="muted mt-l"><?= $search !== '' ? 'Nessun redirect trovato.' : ('Nessun redirect. Quando cambi lo slug di una pagina pubblicata ' . \Aktora\Core\Brand::NAME . ' ne crea uno da solo.') ?></p>
  <?php else: ?>
  <table class="mt-l">
    <thead><tr><th>Da</th><th>A</th><th>Codice</th><th>Usi</th><th>Origine</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($redirects as $r):
        $dead = $r['target_type'] === 'page' && ($r['page_slug'] === null || $r['page_status'] !== 'published'); ?>
      <tr>
        <td class="mono"><?= $e($r['source']) ?><?= $r['match_type'] === 'prefix' ? '<span class="muted">/…</span>' : '' ?></td>
        <td>
          <?php if ($r['target_type'] === 'gone'): ?><span class="muted">Non più disponibile</span>
          <?php elseif ($r['target_type'] === 'page'): ?>
            <?php if ($r['page_slug'] === null): ?><span class="badge badge-err">pagina eliminata</span>
            <?php else: ?><a href="<?= $e($url('/admin/pages/' . (int)$r['target_page_id'] . '/edit')) ?>"><?= $e($r['page_title']) ?></a> <span class="mono muted">/<?= $e($r['page_slug'] === $homeSlug ? '' : $r['page_slug']) ?></span><?php if ($dead): ?> <span class="badge badge-warn" title="Finché la pagina non è pubblicata il vecchio indirizzo dà 404">non pubblicata</span><?php endif; ?><?php endif; ?>
          <?php elseif ($r['target_type'] === 'url'): ?><span class="mono"><?= $e($r['target']) ?></span> <span class="badge">esterno</span>
          <?php else: ?><span class="mono"><?= $e($r['target']) ?></span><?php endif; ?>
          <?php if ((int)$r['append_rest'] === 1): ?><span class="muted">/…</span><?php endif; ?>
          <?php if (!empty($r['note'])): ?><br><small class="muted"><?= $e($r['note']) ?></small><?php endif; ?>
        </td>
        <td><span class="badge <?= (int)$r['code'] === 410 ? '' : 'badge-ok' ?>"><?= (int)$r['code'] ?></span></td>
        <td class="nowrap"><?= (int)$r['hits'] ?><?php if (!empty($r['last_hit_at'])): ?><br><small class="muted"><?= $e($time->format($r['last_hit_at'])) ?></small><?php endif; ?></td>
        <td><small class="muted"><?= $e($origins[$r['origin']] ?? $r['origin']) ?></small></td>
        <td><div class="row-actions">
          <?php if ($canWrite): ?>
          <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/redirects/' . (int)$r['id'] . '/edit')) ?>">Modifica</a>
          <form method="post" action="<?= $e($url('/admin/redirects/' . (int)$r['id'] . '/delete')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-danger btn-sm" type="submit" data-confirm="Eliminare?">Elimina</button>
          </form>
          <?php endif; ?>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<div class="card">
  <strong>Importa ed esporta</strong>
  <p class="help">File CSV con le colonne <code>da;a;codice;corrispondenza;aggiungi_resto;nota</code> (la prima riga può essere l'intestazione). "a" può essere un percorso del sito, l'indirizzo di una pagina o un indirizzo esterno https; vuota o codice 410 = non più disponibile. Gli indirizzi già presenti vengono aggiornati.</p>
  <div class="inline">
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/redirects/export')) ?>">Esporta CSV</a>
    <?php if ($canWrite): ?>
    <form method="post" action="<?= $e($url('/admin/redirects/import')) ?>" enctype="multipart/form-data" class="inline">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <input type="file" name="csv" accept=".csv,text/csv" required aria-label="File CSV">
      <label class="check m-0"><input type="checkbox" name="external_ok" value="1"> Il file contiene destinazioni su altri siti: importale</label>
      <button class="btn btn-sm" type="submit">Importa</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<?php else: ?>
<div class="card">
  <p class="help mt-0">Gli indirizzi del sito che i visitatori hanno cercato senza trovarli, dal più richiesto. Non vengono salvati IP, solo il sito di provenienza, e dei parametri solo quelli dei vecchi indirizzi (es. <code>?p=123</code>), mai valori come email o codici; i tentativi dei bot (<code>wp-login.php</code>, <code>.env</code>…) sono esclusi. Al massimo <?= \Aktora\Redirects\NotFoundLog::MAX_ROWS ?> indirizzi; quelli non più richiesti da 90 giorni spariscono da soli.</p>
  <?php if (!$notFound): ?>
    <p class="muted">Nessun indirizzo non trovato.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>Indirizzo</th><th>Richieste</th><th>Ultima</th><th>Da</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($notFound as $n): ?>
      <tr>
        <td class="mono"><?= $e($n['path']) ?></td>
        <td><?= (int)$n['hits'] ?></td>
        <td class="nowrap"><?= $e($time->format($n['last_seen'])) ?></td>
        <td><small class="muted"><?= $e($n['referrer'] ?? '—') ?></small></td>
        <td><div class="row-actions">
          <?php if ($canWrite): ?><a class="btn btn-sm" href="<?= $e($url('/admin/redirects/new?source=' . rawurlencode((string)$n['path']))) ?>">Crea redirect</a><?php endif; ?>
          <form method="post" action="<?= $e($url('/admin/redirects/not-found/' . (int)$n['id'] . '/delete')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" title="Toglilo dall'elenco">Ignora</button>
          </form>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <form method="post" action="<?= $e($url('/admin/redirects/not-found/clear')) ?>" class="mt-l">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost btn-sm" type="submit" data-confirm="Svuotare l'elenco?">Svuota l'elenco</button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
