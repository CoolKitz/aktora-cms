<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Redirect'); $currentPath = '/admin/redirects'; ob_start();
$canWrite = $can('publish_pages');
?>
<div class="toolbar">
  <h1><?= $e($t('Redirect')) ?></h1>
  <?php if ($canWrite): ?><a class="btn" href="<?= $e($url('/admin/redirects/new')) ?>">+ <?= $e($t('Nuovo redirect')) ?></a><?php endif; ?>
</div>
<p class="lead"><?= $e($t('Portano chi apre un vecchio indirizzo alla pagina giusta. Le pagine pubblicate hanno sempre la precedenza: un redirect scatta solo dove non c\'è una pagina.')) ?></p>
<nav class="subtabs">
  <a href="<?= $e($url('/admin/redirects')) ?>" class="<?= $tab === 'redirects' ? 'active' : '' ?>"><?= $e($t('Redirect ({n})', ['n' => (int)$counts['redirects']])) ?></a>
  <a href="<?= $e($url('/admin/redirects?tab=404')) ?>" class="<?= $tab === '404' ? 'active' : '' ?>"><?= $e($t('Indirizzi non trovati ({n})', ['n' => (int)$counts['notFound']])) ?></a>
</nav>

<?php if ($tab === 'redirects'): ?>
<div class="card">
  <form method="get" action="<?= $e($url('/admin/redirects')) ?>" class="inline">
    <input type="text" name="q" value="<?= $e($search) ?>" placeholder="<?= $e($t('Cerca un indirizzo…')) ?>" class="maxw-320" aria-label="<?= $e($t('Cerca')) ?>">
    <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Cerca')) ?></button>
    <?php if ($search !== ''): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/redirects')) ?>"><?= $e($t('Mostra tutti')) ?></a><?php endif; ?>
  </form>
  <?php if (!$redirects): ?>
    <p class="muted mt-l"><?= $e($search !== '' ? $t('Nessun redirect trovato.') : $t('Nessun redirect. Quando cambi lo slug di una pagina pubblicata {brand} ne crea uno da solo.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <?php else: ?>
  <table class="mt-l">
    <thead><tr><th><?= $e($t('Da')) ?></th><th><?= $e($t('A')) ?></th><th><?= $e($t('Codice')) ?></th><th><?= $e($t('Usi')) ?></th><th><?= $e($t('Origine')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($redirects as $r):
        $dead = $r['target_type'] === 'page' && ($r['page_slug'] === null || $r['page_status'] !== 'published'); ?>
      <tr>
        <td class="mono"><?= $e($r['source']) ?><?= $r['match_type'] === 'prefix' ? '<span class="muted">/…</span>' : '' ?></td>
        <td>
          <?php if ($r['target_type'] === 'gone'): ?><span class="muted"><?= $e($t('Non più disponibile')) ?></span>
          <?php elseif ($r['target_type'] === 'page'): ?>
            <?php if ($r['page_slug'] === null): ?><span class="badge badge-err"><?= $e($t('pagina eliminata')) ?></span>
            <?php else: ?><a href="<?= $e($url('/admin/pages/' . (int)$r['target_page_id'] . '/edit')) ?>"><?= $e($r['page_title']) ?></a> <span class="mono muted">/<?= $e($r['page_slug'] === $homeSlug ? '' : $r['page_slug']) ?></span><?php if ($dead): ?> <span class="badge badge-warn" title="<?= $e($t('Finché la pagina non è pubblicata il vecchio indirizzo dà 404')) ?>"><?= $e($t('non pubblicata')) ?></span><?php endif; ?><?php endif; ?>
          <?php elseif ($r['target_type'] === 'url'): ?><span class="mono"><?= $e($r['target']) ?></span> <span class="badge"><?= $e($t('esterno')) ?></span>
          <?php else: ?><span class="mono"><?= $e($r['target']) ?></span><?php endif; ?>
          <?php if ((int)$r['append_rest'] === 1): ?><span class="muted">/…</span><?php endif; ?>
          <?php if (!empty($r['note'])): ?><br><small class="muted"><?= $e($r['note']) ?></small><?php endif; ?>
        </td>
        <td><span class="badge <?= (int)$r['code'] === 410 ? '' : 'badge-ok' ?>"><?= (int)$r['code'] ?></span></td>
        <td class="nowrap"><?= (int)$r['hits'] ?><?php if (!empty($r['last_hit_at'])): ?><br><small class="muted"><?= $e($time->format($r['last_hit_at'])) ?></small><?php endif; ?></td>
        <td><small class="muted"><?= $e(\Aktora\Redirects\Redirects::originLabel((string)$r['origin'])) ?></small></td>
        <td><div class="row-actions">
          <?php if ($canWrite): ?>
          <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/redirects/' . (int)$r['id'] . '/edit')) ?>"><?= $e($t('Modifica')) ?></a>
          <form method="post" action="<?= $e($url('/admin/redirects/' . (int)$r['id'] . '/delete')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Eliminare?')) ?>"><?= $e($t('Elimina')) ?></button>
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
  <strong><?= $e($t('Importa ed esporta')) ?></strong>
  <p class="help"><?= $th('File CSV con le colonne {cols} (la prima riga può essere l\'intestazione). "a" può essere un percorso del sito, l\'indirizzo di una pagina o un indirizzo esterno https; vuota o codice 410 = non più disponibile. Gli indirizzi già presenti vengono aggiornati.', ['cols' => '<code>da;a;codice;corrispondenza;aggiungi_resto;nota</code>']) ?></p>
  <div class="card-row">
    <strong><?= $e($t('Esporta')) ?></strong>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/redirects/export')) ?>"><?= $e($t('Esporta CSV')) ?></a>
  </div>
  <?php if ($canWrite): ?>
  <form method="post" action="<?= $e($url('/admin/redirects/import')) ?>" enctype="multipart/form-data" class="card-row">
    <strong><?= $e($t('Importa')) ?></strong>
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="file" name="csv" accept=".csv,text/csv" required aria-label="<?= $e($t('File CSV')) ?>">
    <button class="btn btn-sm" type="submit"><?= $e($t('Importa')) ?></button>
    <label class="check m-0"><input type="checkbox" name="external_ok" value="1"> <?= $e($t('Il file contiene destinazioni su altri siti: importale')) ?></label>
  </form>
  <?php endif; ?>
</div>

<?php else: ?>
<div class="card">
  <p class="help mt-0"><?= $th('Gli indirizzi del sito che i visitatori hanno cercato senza trovarli, dal più richiesto. Non vengono salvati IP, solo il sito di provenienza, e dei parametri solo quelli dei vecchi indirizzi (es. {param}), mai valori come email o codici; i tentativi dei bot ({login}, {env}…) sono esclusi. Al massimo {max} indirizzi; quelli non più richiesti da 90 giorni spariscono da soli.', ['param' => '<code>?p=123</code>', 'login' => '<code>wp-login.php</code>', 'env' => '<code>.env</code>', 'max' => (string)\Aktora\Redirects\NotFoundLog::MAX_ROWS]) ?></p>
  <?php if (!$notFound): ?>
    <p class="muted"><?= $e($t('Nessun indirizzo non trovato.')) ?></p>
  <?php else: ?>
  <table>
    <thead><tr><th><?= $e($t('Indirizzo')) ?></th><th><?= $e($t('Richieste')) ?></th><th><?= $e($t('Ultima')) ?></th><th><?= $e($t('Da')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($notFound as $n): ?>
      <tr>
        <td class="mono"><?= $e($n['path']) ?></td>
        <td><?= (int)$n['hits'] ?></td>
        <td class="nowrap"><?= $e($time->format($n['last_seen'])) ?></td>
        <td><small class="muted"><?= $e($n['referrer'] ?? '—') ?></small></td>
        <td><div class="row-actions">
          <?php if ($canWrite): ?><a class="btn btn-sm" href="<?= $e($url('/admin/redirects/new?source=' . rawurlencode((string)$n['path']))) ?>"><?= $e($t('Crea redirect')) ?></a><?php endif; ?>
          <form method="post" action="<?= $e($url('/admin/redirects/not-found/' . (int)$n['id'] . '/delete')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" title="<?= $e($t('Toglilo dall\'elenco')) ?>"><?= $e($t('Ignora')) ?></button>
          </form>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <form method="post" action="<?= $e($url('/admin/redirects/not-found/clear')) ?>" class="mt-l">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e($t('Svuotare l\'elenco?')) ?>"><?= $e($t('Svuota l\'elenco')) ?></button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
