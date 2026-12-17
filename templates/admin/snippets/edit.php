<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $isNew ? 'Nuovo frammento' : 'Modifica: ' . $snippet['name']; $currentPath = '/admin/snippets'; $codeEditor = true; ob_start(); ?>
<div class="toolbar">
  <h1><?= $isNew ? 'Nuovo frammento' : $e($snippet['name']) ?></h1>
  <?php if (!$isNew): ?>
  <div class="inline">
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/preview')) ?>" target="_blank" rel="noopener">Anteprima</a>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions')) ?>">Revisioni</a>
  </div>
  <?php endif; ?>
</div>
<?php if (!$isNew): ?>
<div class="card">
  <strong>Tag da inserire in una pagina</strong>
  <div class="token-box"><code class="mono">&lt;!--snippet:<?= $e($snippet['snippet_key']) ?>--&gt;</code><button class="btn btn-ghost btn-sm" type="button" data-copy="<!--snippet:<?= $e($snippet['snippet_key']) ?>-->">Copia</button></div>
  <p class="help">
    <?php if (!$usedBy): ?>Non ancora usato da nessuna pagina pubblicata.
    <?php else: ?>Usato da: <?php foreach ($usedBy as $p): ?><?php if ((int)$p['id'] === 0): ?><?= $e($p['title']) ?><?php else: ?><a href="<?= $e($url('/admin/pages/' . $p['id'] . '/edit')) ?>"><?= $e($p['title']) ?></a><?php endif; ?><?= $p === end($usedBy) ? '' : ', ' ?><?php endforeach; ?>. Una modifica qui cambia subito quelle pagine.
    <?php endif; ?>
  </p>
</div>
<?php endif; ?>
<?php $noCode = !$can('write_code'); $authorOnly = !$can('publish_pages'); ?>
<?php if (!$isNew && $authorOnly && $usedBy): ?><div class="flash flash-warn">Questo frammento è usato da pagine online: quando salvi, la modifica diventa una <strong>proposta</strong> e va sul sito solo quando chi può pubblicare la approva. Chiave e inserimento automatico non si cambiano da qui.</div><?php endif; ?>
<?php if (!$isNew && ($pendingCount ?? 0) > 0): ?><div class="flash flash-warn"><?= (int)$pendingCount === 1 ? 'C\'è 1 proposta' : 'Ci sono ' . (int)$pendingCount . ' proposte' ?> di modifica in attesa per questo frammento. <a href="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/revisions')) ?>"><?= $authorOnly ? 'Guardale' : 'Rivedile' ?> nelle revisioni</a>.</div><?php endif; ?>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" action="<?= $e($url($isNew ? '/admin/snippets' : '/admin/snippets/' . $snippet['id'])) ?>" data-dirty-guard class="editor-form">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="card ed-main">
    <div class="field-row">
      <div><label for="name">Nome</label><input type="text" id="name" name="name" value="<?= $e($snippet['name']) ?>" required maxlength="100" placeholder="es. Intestazione del sito"></div>
      <div><label for="key">Chiave</label><input type="text" id="key" name="key" value="<?= $e($snippet['snippet_key']) ?>" data-auto-source="name" data-auto="<?= $isNew ? '1' : '0' ?>" maxlength="60" placeholder="es. header, footer-cta">
        <p class="help">Usata nel tag <code>&lt;!--snippet:chiave--&gt;</code>. Cambiarla rompe i richiami già scritti nelle pagine.</p></div>
    </div>
  </div>

  <?php $placement = (string)($snippet['placement'] ?? 'none'); $position = (string)($snippet['position'] ?? 'top'); ?>
  <div class="card placement">
    <strong>Inserimento automatico</strong>
    <p class="help">Per intestazione e footer non serve scrivere il tag in ogni pagina: scegli qui dove deve comparire.<?php if ($authorOnly): ?> <strong>Lo decide chi può pubblicare:</strong> per te resta com'è.<?php endif; ?></p>
    <?php if ($authorOnly): ?><fieldset disabled><?php endif; ?>
    <div class="placement-modes">
      <label class="check"><input type="radio" name="placement" value="none" <?= $placement === 'none' ? 'checked' : '' ?>> <span><strong>Solo dove inserisco il tag</strong><br><small>nell'HTML della pagina, con <code>&lt;!--snippet:chiave--&gt;</code></small></span></label>
      <label class="check"><input type="radio" name="placement" value="all" <?= $placement === 'all' ? 'checked' : '' ?>> <span><strong>In tutto il sito</strong><br><small>tutte le pagine, tranne quelle spuntate qui sotto</small></span></label>
      <label class="check"><input type="radio" name="placement" value="pages" <?= $placement === 'pages' ? 'checked' : '' ?>> <span><strong>Solo nelle pagine scelte</strong><br><small>quelle spuntate qui sotto</small></span></label>
    </div>
    <?php $onlyLang = (string)($snippet['placement_lang'] ?? ''); if (!empty($siteLanguages)): ?>
    <label for="placement_lang">Con "In tutto il sito": pagine in</label>
    <select id="placement_lang" name="placement_lang">
      <option value="">tutte le lingue</option>
      <?php foreach ($siteLanguages as $code => $langName): ?><option value="<?= $e($code) ?>" <?= $onlyLang === $code ? 'selected' : '' ?>>solo <?= $e($langName) ?> (<?= $e($code) ?>)</option><?php endforeach; ?>
    </select>
    <p class="help">Per un menu o un footer diverso per lingua: crea un frammento per ciascuna lingua e scegli qui dove va. Vale anche per le pagine create in seguito.</p>
    <?php else: ?><input type="hidden" name="placement_lang" value="<?= $e($onlyLang) ?>"><?php endif; ?>
    <label for="position">Posizione nella pagina</label>
    <select id="position" name="position">
      <option value="top" <?= $position === 'top' ? 'selected' : '' ?>>In cima, subito dopo l'apertura del body (intestazione, menu, avvisi)</option>
      <option value="bottom" <?= $position === 'bottom' ? 'selected' : '' ?>>In fondo, prima della chiusura del body (footer)</option>
    </select>
    <label>Pagine <span class="muted placement-hint">— <?= $placement === 'all' ? 'escluse' : 'dove compare' ?></span></label>
    <?php if (!$pages): ?>
      <p class="muted">Non ci sono ancora pagine.</p>
    <?php else: ?>
    <div class="page-picker">
      <?php foreach ($pages as $p): ?>
        <label class="check"><input type="checkbox" name="pages[]" value="<?= (int)$p['id'] ?>" <?= in_array((int)$p['id'], $selectedPages, true) ? 'checked' : '' ?>> <span><?= $e($p['title']) ?> <small class="mono">/<?= $e($p['slug']) ?></small><?php if ($p['status'] !== 'published'): ?> <span class="badge">bozza</span><?php endif; ?></span></label>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <p class="help">Se una pagina contiene già il tag di questo frammento, non viene inserito una seconda volta.</p>
    <?php if ($authorOnly): ?></fieldset><?php endif; ?>
  </div>

  <div class="live-split" data-live-split>
  <div class="card live-code">
    <div class="tabs">
      <button type="button" class="active" data-tab="tab-html">HTML</button>
      <button type="button" data-tab="tab-css">CSS</button>
      <?php if (!$noCode): ?><button type="button" data-tab="tab-js">JS</button><?php endif; ?>
    </div>
    <div id="tab-html" class="tab-panel active">
      <p class="help">Il markup del frammento, inserito al posto del tag nella pagina che lo richiama.</p>
      <textarea class="code h-360" data-lang="html" aria-label="HTML" name="html" spellcheck="false"><?= $e($snippet['html'] ?? '') ?></textarea>
    </div>
    <div id="tab-css" class="tab-panel">
      <p class="help">Aggiunto al CSS di ogni pagina che usa questo frammento (prima del CSS della pagina, che può quindi sovrascriverlo).</p>
      <textarea class="code h-300" data-lang="css" aria-label="CSS" name="css" spellcheck="false"><?= $e($snippet['css'] ?? '') ?></textarea>
    </div>
    <?php if (!$noCode): ?>
    <div id="tab-js" class="tab-panel">
      <p class="help">Aggiunto al JS di ogni pagina che usa questo frammento.</p>
      <textarea class="code h-300" data-lang="js" aria-label="JavaScript" name="js" spellcheck="false"><?= $e($snippet['js'] ?? '') ?></textarea>
    </div>
    <?php endif; ?>
  </div>
  <?= $view->render('admin/_live_preview', ['e' => $e, 'liveWindowUrl' => $url('/admin/live-window'), 'liveUrl' => $url('/admin/snippets/live'), 'liveName' => 'aktora-live-snippet']) ?>
  </div>

  <div class="actions savebar">
    <button class="btn" type="submit">Salva</button>
    <span class="muted kbd-hint">Ctrl/Cmd+S</span>
    <a class="btn btn-ghost" href="<?= $e($url('/admin/snippets')) ?>">Torna all'elenco</a>
  </div>
</form>
<?php if (!$isNew && !($authorOnly && $usedBy)): ?>
<form method="post" action="<?= $e($url('/admin/snippets/' . $snippet['id'] . '/delete')) ?>" class="card danger-zone">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <strong>Elimina frammento</strong> <span class="muted">— le pagine che lo richiamano mostreranno un segnaposto vuoto (operazione irreversibile, le revisioni verranno eliminate).</span>
  <div class="actions"><button class="btn btn-danger btn-sm" type="submit" data-confirm="Confermi l'eliminazione?">Elimina</button></div>
</form>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
