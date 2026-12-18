<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $isNew ? $t('Nuova pagina') : $t('Modifica: {title}', ['title' => $page['title']]); $currentPath = '/admin/pages'; $codeEditor = true; ob_start(); ?>
<div class="toolbar">
  <h1><?= $isNew ? $e($t('Nuova pagina')) : $e($page['title']) ?></h1>
  <?php if (!$isNew): ?>
  <div class="inline">
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/preview/' . $page['id'])) ?>" target="_blank" rel="noopener"><?= $e($t('Anteprima')) ?></a>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/pages/' . $page['id'] . '/revisions')) ?>"><?= $e($t('Revisioni')) ?></a>
    <?php if (!empty($canDuplicate)): ?>
    <form method="post" action="<?= $e($url('/admin/pages/' . $page['id'] . '/duplicate')) ?>">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <button class="btn btn-ghost btn-sm" type="submit" title="<?= $e($t('Crea una copia in bozza (le modifiche non salvate qui non vengono copiate)')) ?>"><?= $e($t('Duplica')) ?></button>
    </form>
    <?php endif; ?>
    <?php if ($page['status'] === 'published'): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/' . $page['slug'])) ?>" target="_blank" rel="noopener"><?= $e($t('Apri ↗')) ?></a><?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<?php $noCode = !$can('write_code'); ?>
<?php if (!empty($proposing)): ?><div class="flash flash-warn"><?= $th('Questa pagina è online (o programmata): quando salvi, la modifica diventa una {b}proposta{/b} e va sul sito solo quando chi può pubblicare la approva. Indirizzo, lingua, stato e date non si cambiano da qui.', ['b' => '<strong>', '/b' => '</strong>']) ?></div><?php endif; ?>
<?php if (!$isNew && ($pendingCount ?? 0) > 0): ?><div class="flash flash-warn"><?= $e((int)$pendingCount === 1 ? $t('C\'è 1 proposta di modifica in attesa per questa pagina.') : $t('Ci sono {n} proposte di modifica in attesa per questa pagina.', ['n' => (int)$pendingCount])) ?> <?= $can('publish_pages') ? $th('{a}Rivedile nelle revisioni{/a}.', ['a' => '<a href="' . $e($url('/admin/pages/' . $page['id'] . '/revisions')) . '">', '/a' => '</a>']) : $th('{a}Guardale nelle revisioni{/a}.', ['a' => '<a href="' . $e($url('/admin/pages/' . $page['id'] . '/revisions')) . '">', '/a' => '</a>']) ?></div><?php endif; ?>
<?php if (!$isNew && $page['status'] !== 'published' && !empty($page['publish_at'])): ?><div class="flash flash-success"><?= !empty($page['unpublish_at']) ? $th('Programmata: andrà online il {date} e verrà ritirata il {end}.', ['date' => '<strong>' . $e($time->format($page['publish_at'])) . '</strong>', 'end' => '<strong>' . $e($time->format($page['unpublish_at'])) . '</strong>']) : $th('Programmata: andrà online il {date}.', ['date' => '<strong>' . $e($time->format($page['publish_at'])) . '</strong>']) ?></div><?php elseif (!$isNew && $page['status'] === 'published' && !empty($page['unpublish_at'])): ?><div class="flash flash-warn"><?= $th('Verrà ritirata dal sito il {date}.', ['date' => '<strong>' . $e($time->format($page['unpublish_at'])) . '</strong>']) ?></div><?php endif; ?>
<?php if (!empty($redirectNotice)): ?>
<div class="flash flash-success inline-flash">
  <span><?= $th('L\'indirizzo è cambiato: chi apre il vecchio {from} arriva qui (redirect 301).', ['from' => '<code>' . $e($redirectNotice['from']) . '</code>']) ?></span>
  <form method="post" action="<?= $e($url('/admin/redirects/' . $redirectNotice['id'] . '/delete')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="return_page" value="<?= (int)$page['id'] ?>">
    <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Annulla il redirect')) ?></button>
  </form>
</div>
<?php endif; ?>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" action="<?= $e($url($isNew ? '/admin/pages' : '/admin/pages/' . $page['id'])) ?>" data-dirty-guard class="editor-form">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <input type="hidden" name="opened_at" value="<?= $e($openedAt ?? '') ?>">
  <div class="card ed-main">
    <div class="field-row">
      <div><label for="title"><?= $e($t('Titolo')) ?></label><input type="text" id="title" name="title" value="<?= $e($page['title']) ?>" required maxlength="255"></div>
      <div><label for="slug"><?= $e($t('Slug (URL)')) ?></label><input type="text" id="slug" name="slug" value="<?= $e($page['slug']) ?>" data-auto-source="title" data-auto="<?= $isNew ? '1' : '0' ?>" maxlength="191" placeholder="<?= $e($t('es. home, chi-siamo, servizi/web')) ?>" <?= !empty($proposing) ? 'readonly' : '' ?>></div>
    </div>
    <div class="field-row">
      <div><label for="status"><?= $e($t('Stato')) ?></label>
        <select id="status" name="status" <?= !empty($proposing) ? 'disabled' : '' ?>>
          <option value="draft" <?= $page['status'] !== 'published' ? 'selected' : '' ?>><?= $e($t('Bozza')) ?></option>
          <option value="published" <?= $page['status'] === 'published' ? 'selected' : '' ?> <?= $can('publish_pages') ? '' : 'disabled' ?>><?= $e($t('Pubblicata')) ?></option>
        </select></div>
      <div><label for="meta_title"><?= $e($t('Meta title (opzionale)')) ?></label><input type="text" id="meta_title" name="meta_title" value="<?= $e($page['meta_title'] ?? '') ?>" maxlength="255"></div>
    </div>
  </div>
  <details class="card page-settings" open data-mobile-closed>
    <summary><strong><?= $e($t('Impostazioni della pagina')) ?></strong> <span class="muted"><?= $e($t('— pubblicazione programmata, cache, sitemap, password, lingua')) ?></span></summary>
    <?php $canPublish = $can('publish_pages'); ?>
    <div class="schedule-row">
      <div><label for="publish_at"><?= $e($t('Pubblica il')) ?> <span class="muted"><?= $e($t('(facoltativo)')) ?></span></label>
        <input type="datetime-local" id="publish_at" name="publish_at" value="<?= $e($page['publish_at_typed'] ?? $time->input($page['publish_at'] ?? null)) ?>" <?= $canPublish ? '' : 'disabled' ?>></div>
      <div><label for="unpublish_at"><?= $e($t('Ritira il')) ?> <span class="muted"><?= $e($t('(facoltativo)')) ?></span></label>
        <input type="datetime-local" id="unpublish_at" name="unpublish_at" value="<?= $e($page['unpublish_at_typed'] ?? $time->input($page['unpublish_at'] ?? null)) ?>" <?= $canPublish ? '' : 'disabled' ?>></div>
    </div>
    <p class="help"><?= $th('Per pubblicare più tardi lascia lo stato su {b}Bozza{/b} e scegli data e ora: la pagina andrà online da sola. "Ritira il" la rimette in bozza all\'ora indicata. Orari nel fuso {zone} (Impostazioni).', ['b' => '<strong>', '/b' => '</strong>', 'zone' => $e($time->zoneName())]) ?></p>
    <label class="check"><input type="checkbox" name="no_cache" value="1" <?= !empty($page['no_cache']) ? 'checked' : '' ?>> <?= $e($t('Non mettere in cache questa pagina')) ?></label>
    <p class="help"><?= $e($t('Per contenuto che cambia da solo (orari, contatori, chiamate a servizi esterni via JavaScript). Le altre pagine non ne risentono.')) ?> <?php if ($can('manage_settings')): ?><?= $th('{a}Gestione della cache{/a}.', ['a' => '<a href="' . $e($url('/admin/cache')) . '">', '/a' => '</a>']) ?><?php endif; ?></p>
    <label class="check"><input type="checkbox" name="no_site_style" value="1" <?= !empty($page['no_site_style']) ? 'checked' : '' ?>> <?= $e($t('Non usare lo stile del sito')) ?></label>
    <p class="help"><?= $th('Per una pagina che porta già tutto il suo stile (es. una landing completa): non riceve colori, font, CSS e JS globali di {style}.', ['style' => $can('manage_settings') ? '<a href="' . $e($url('/admin/style')) . '">' . $e($t('Stile del sito')) . '</a>' : $e($t('Stile del sito'))]) ?></p>
    <label class="check"><input type="checkbox" name="no_sitemap" value="1" <?= !empty($page['no_sitemap']) ? 'checked' : '' ?>> <?= $e($t('Non includere nella sitemap')) ?></label>
    <p class="help"><?= $e($t('Per pagine legali, di ringraziamento o di servizio che non serve far trovare con una ricerca sul sito.')) ?></p>
    <div class="field-row">
      <div><label for="sitemap_priority"><?= $e($t('Priorità nella sitemap')) ?> <span class="muted"><?= $e($t('(facoltativa)')) ?></span></label>
        <select id="sitemap_priority" name="sitemap_priority">
          <option value=""><?= $e($t('— nessuna —')) ?></option>
          <?php foreach (\Aktora\Seo\Seo::SITEMAP_PRIORITIES as $v): ?><option value="<?= $e($v) ?>" <?= ($page['sitemap_priority'] ?? '') === $v ? 'selected' : '' ?>><?= $e($v) ?></option><?php endforeach; ?>
        </select></div>
      <div><label for="sitemap_changefreq"><?= $e($t('Frequenza di aggiornamento')) ?> <span class="muted"><?= $e($t('(facoltativa)')) ?></span></label>
        <select id="sitemap_changefreq" name="sitemap_changefreq">
          <option value=""><?= $e($t('— nessuna —')) ?></option>
          <?php foreach (['always' => $t('sempre'), 'hourly' => $t('ogni ora'), 'daily' => $t('ogni giorno'), 'weekly' => $t('ogni settimana'), 'monthly' => $t('ogni mese'), 'yearly' => $t('ogni anno'), 'never' => $t('mai')] as $v => $l): ?><option value="<?= $e($v) ?>" <?= ($page['sitemap_changefreq'] ?? '') === $v ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
        </select></div>
    </div>
    <p class="help"><?= $e($t('Solo un suggerimento ai motori di ricerca: non garantiscono di seguirlo.')) ?></p>
    <?php if (!empty($accessTool)): ?>
    <div class="access-box">
      <label for="access_password"><?= $e($t('Password della pagina')) ?> <?= !empty($isProtected) ? '<span class="badge badge-warn">' . $e($t('protetta')) . '</span>' : '<span class="muted">' . $e($t('(facoltativa)')) . '</span>' ?></label>
      <input type="password" id="access_password" name="access_password" autocomplete="new-password" minlength="<?= \Aktora\Tools\PageAccess::MIN_LENGTH ?>" maxlength="<?= \Aktora\Tools\PageAccess::MAX_LENGTH ?>" placeholder="<?= $e(!empty($isProtected) ? $t('Lascia vuoto per non cambiarla') : $t('Almeno {n} caratteri', ['n' => \Aktora\Tools\PageAccess::MIN_LENGTH])) ?>" <?= $can('publish_pages') ? '' : 'disabled' ?>>
      <?php if (!empty($isProtected) && $can('publish_pages')): ?><label class="check"><input type="checkbox" name="access_remove" value="1"> <?= $e($t('Togli la password (la pagina diventa visibile a tutti)')) ?></label><?php endif; ?>
      <p class="help"><?= $th('Chi apre la pagina deve inserire questa password; con quella giusta la vede per 30 giorni. Dalla una sola volta a chi deve leggerla: {brand} non la mostra più. La pagina protetta resta fuori da cache, sitemap, ricerca ed elenchi.', ['brand' => $e(\Aktora\Core\Brand::NAME)]) ?><?= $can('publish_pages') ? '' : ' ' . $e($t('Solo chi può pubblicare pagine può cambiarla.')) ?></p>
    </div>
    <?php endif; ?>
    <label for="meta_description"><?= $e($t('Meta description (opzionale)')) ?></label>
    <input type="text" id="meta_description" name="meta_description" value="<?= $e($page['meta_description'] ?? '') ?>" maxlength="500">
    <div class="field-row">
      <div><label for="lang"><?= $e($t('Lingua della pagina')) ?></label>
        <input type="text" id="lang" name="lang" value="<?= $e($page['lang'] ?? 'it') ?>" list="langs" maxlength="10" required pattern="[a-z]{2,3}(-[A-Za-z]{2,4})?" <?= !empty($proposing) ? 'readonly' : '' ?>>
        <datalist id="langs"><?php foreach (['it', 'en', 'de', 'fr', 'es', 'pt', 'nl', 'en-GB', 'en-US', 'de-CH', 'fr-CH'] as $l): ?><option value="<?= $e($l) ?>"><?php endforeach; ?></datalist>
      </div>
      <div><label for="translation_of"><?= $e($t('È la traduzione di…')) ?></label>
        <select id="translation_of" name="translation_of" <?= !empty($proposing) ? 'disabled' : '' ?>>
          <option value="0"><?= $e($t('— nessuna —')) ?></option>
          <?php foreach ($otherPages as $op): ?><option value="<?= (int)$op['id'] ?>" <?= (int)$op['id'] === (int)$translationOf ? 'selected' : '' ?>><?= $e($op['title']) ?> (/<?= $e($op['slug']) ?>, <?= $e($op['lang'] ?? 'it') ?>)</option><?php endforeach; ?>
        </select>
      </div>
    </div>
    <?php if ($translations): ?><p class="help"><?= $e($t('Versioni collegate:')) ?> <?php foreach ($translations as $tr): ?><a href="<?= $e($url('/admin/pages/' . $tr['id'] . '/edit')) ?>"><?= $e($tr['lang'] ?? '') ?></a> <?php endforeach; ?><?= $th('— {brand} aggiunge automaticamente i tag {code}hreflang{/code} tra le versioni pubblicate.', ['brand' => $e(\Aktora\Core\Brand::NAME), 'code' => '<code>', '/code' => '</code>']) ?></p><?php endif; ?>
  </details>

  <?php
    $ogImage = (int)($page['og_image_id'] ?? 0);
    $seoOpen = !empty($errors) || ($page['og_title'] ?? '') !== '' || ($page['og_description'] ?? '') !== '' || $ogImage > 0 || !empty($page['jsonld']) || !empty($page['no_index']);
    $host = (string)(parse_url($publicBase, PHP_URL_HOST) ?: '');
    // Labels of Seo::TYPES in the language of the panel (the constant also validates the keys).
    $ogTypes = ['website' => $t('Pagina'), 'article' => $t('Articolo')];
  ?>
  <details class="card seo-card" <?= $seoOpen ? 'open' : '' ?>>
    <summary><strong><?= $e($t('Condivisione e SEO')) ?></strong> <span class="muted"><?= $e($t('— come appare il link sui social e nei risultati di ricerca')) ?></span></summary>
    <label class="check"><input type="checkbox" id="no_index" name="no_index" value="1" <?= !empty($page['no_index']) ? 'checked' : '' ?>> <?= $e($t('Escludi dai motori di ricerca (noindex)')) ?></label>
    <p class="help"><?= $e($t('La pagina resta online e raggiungibile, ma Google e gli altri motori non la mostrano nei risultati. Utile per pagine di test, ringraziamenti, landing a termine.')) ?></p>
    <div class="seo-grid">
      <div>
        <label for="og_title"><?= $e($t('Titolo per la condivisione')) ?></label>
        <input type="text" id="og_title" name="og_title" value="<?= $e($page['og_title'] ?? '') ?>" maxlength="255" placeholder="<?= $e($t('Se vuoto: meta title o titolo della pagina')) ?>">
        <label for="og_description"><?= $e($t('Descrizione per la condivisione')) ?></label>
        <input type="text" id="og_description" name="og_description" value="<?= $e($page['og_description'] ?? '') ?>" maxlength="500" placeholder="<?= $e($t('Se vuota: meta description')) ?>">
        <div class="field-row">
          <div><label for="og_image_id"><?= $e($t('Immagine')) ?></label>
            <select id="og_image_id" name="og_image_id">
              <option value="0" data-src="<?= $e($defaultShareImage['url'] ?? '') ?>" data-w="<?= (int)($defaultShareImage['width'] ?? 0) ?>" data-h="<?= (int)($defaultShareImage['height'] ?? 0) ?>"><?= $e($defaultShareImage !== null ? $t('— predefinita del sito —') : $t('— nessuna —')) ?></option>
              <?php if ($ogImage > 0 && !in_array($ogImage, array_map('intval', array_column($shareImages, 'id')), true)): ?>
                <option value="<?= $ogImage ?>" data-src="" selected><?= $e($t('Immagine #{id} — non più disponibile (privata o eliminata)', ['id' => $ogImage])) ?></option>
              <?php endif; ?>
              <?php foreach ($shareImageGroups as $label => $group): ?><?php if ($label !== ''): ?><optgroup label="<?= $e((string)$label) ?>"><?php endif; ?>
                <?php foreach ($group as $m): ?>
                  <option value="<?= (int)$m['id'] ?>" data-src="<?= $e($url('/media/' . (int)$m['id'] . '/' . \Aktora\Media\MediaService::publicFilename((string)$m['original_name']))) ?>" data-w="<?= (int)($m['width'] ?? 0) ?>" data-h="<?= (int)($m['height'] ?? 0) ?>" <?= (int)$m['id'] === $ogImage ? 'selected' : '' ?>><?= $e($m['original_name']) ?><?= !empty($m['width']) ? ' · ' . (int)$m['width'] . '×' . (int)$m['height'] : '' ?></option>
                <?php endforeach; ?>
              <?php if ($label !== ''): ?></optgroup><?php endif; ?><?php endforeach; ?>
            </select></div>
          <div><label for="og_type"><?= $e($t('Tipo')) ?></label>
            <select id="og_type" name="og_type">
              <?php foreach (\Aktora\Seo\Seo::TYPES as $v => $l): ?><option value="<?= $e($v) ?>" <?= ($page['og_type'] ?? 'website') === $v ? 'selected' : '' ?>><?= $e($ogTypes[$v] ?? $l) ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <p class="help" id="og-image-hint"><?= $e($t('Misura consigliata 1200×630 (JPG o PNG). Le immagini si caricano in Media.')) ?></p>
      </div>
      <div class="share-preview" aria-hidden="true" data-host="<?= $e($host) ?>" data-fallback-title="<?= $e(($page['meta_title'] ?? '') !== '' ? $page['meta_title'] : ($page['title'] ?? '')) ?>" data-fallback-desc="<?= $e($page['meta_description'] ?? '') ?>">
        <div class="share-img"><img alt="" hidden></div>
        <div class="share-body">
          <div class="share-host"><?= $e($host) ?></div>
          <div class="share-title"></div>
          <div class="share-desc"></div>
        </div>
      </div>
    </div>
    <label for="jsonld"><?= $e($t('Dati strutturati (JSON-LD)')) ?> <span class="muted"><?= $e($t('(facoltativo)')) ?></span></label>
    <div class="inline jsonld-templates">
      <span class="muted"><?= $e($t('Inserisci un modello:')) ?></span>
      <?php foreach ($jsonldTemplates as $key => $tpl): ?>
        <button class="btn btn-ghost btn-sm" type="button" data-jsonld-template="<?= $e($tpl['json']) ?>"><?= $e($tpl['label']) ?></button>
      <?php endforeach; ?>
    </div>
    <textarea id="jsonld" name="jsonld" class="json-area" spellcheck="false" placeholder='{"@context": "https://schema.org", "@type": "…"}'><?= $e($page['jsonld'] ?? '') ?></textarea>
    <p class="help"><?= $th('Controllato al salvataggio. Il link canonico, i tag Open Graph e Twitter/X sono generati da {brand}; sulla home anche i dati del sito e dell\'attività ({seo}).', ['brand' => $e(\Aktora\Core\Brand::NAME), 'seo' => $can('manage_settings') ? '<a href="' . $e($url('/admin/seo')) . '">' . $e($t('SEO e condivisione')) . '</a>' : $e($t('SEO e condivisione'))]) ?></p>
  </details>

  <?php if ($snippets || $forms):
      $snippetNames = array_column($snippets, 'name', 'snippet_key');
      $formNames = array_column($forms, 'name', 'slug');
      $names = static fn(array $keys, array $map) => array_map(fn($k) => $map[$k] ?? $k, $keys);
      $autoTop = array_merge($names($autoSnippets['top'] ?? [], $snippetNames), $names($autoForms['top'] ?? [], $formNames));
      $autoBottom = array_merge($names($autoForms['bottom'] ?? [], $formNames), $names($autoSnippets['bottom'] ?? [], $snippetNames)); ?>
  <div class="card">
    <strong><?= $e($t('Frammenti e moduli')) ?></strong>
    <?php if ($autoTop): ?><p class="help"><?= $th('In cima a questa pagina compare già automaticamente: {names}.', ['names' => '<strong>' . $e(implode(', ', $autoTop)) . '</strong>']) ?></p><?php endif; ?>
    <?php if ($autoBottom): ?><p class="help"><?= $th('In fondo compare già automaticamente: {names}.', ['names' => '<strong>' . $e(implode(', ', $autoBottom)) . '</strong>']) ?></p><?php endif; ?>
    <p class="help"><?= $e($t('Per inserirne uno in un punto preciso, copia il tag e incollalo nell\'HTML qui sotto.')) ?></p>
    <div class="inline">
      <?php foreach ($snippets as $s): ?>
      <button class="btn btn-ghost btn-sm" type="button" data-copy="<!--snippet:<?= $e($s['snippet_key']) ?>-->" title="<?= $e($t('Frammento')) ?>">▦ <?= $e($s['name']) ?></button>
      <?php endforeach; ?>
      <?php foreach ($forms as $f): ?>
      <button class="btn btn-ghost btn-sm" type="button" data-copy="<!--form:<?= $e($f['slug']) ?>-->" title="<?= $e($t('Modulo')) ?>">✉ <?= $e($f['name']) ?></button>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <div class="live-split" data-live-split>
  <div class="card live-code">
    <div class="tabs">
      <button type="button" class="active" data-tab="tab-html">HTML</button>
      <button type="button" data-tab="tab-css">CSS</button>
      <?php if (!$noCode): ?>
      <button type="button" data-tab="tab-js">JS</button>
      <button type="button" data-tab="tab-head">&lt;head&gt;</button>
      <?php endif; ?>
    </div>
    <div id="tab-html" class="tab-panel active">
      <p class="help"><?= $th('Incolla il markup del body, oppure un documento completo ({code}): in quel caso CSS, JS e head verranno iniettati nel documento.', ['code' => '<code>&lt;!DOCTYPE html&gt;…</code>']) ?><?php if ($noCode): ?> <?= $th('Il tuo ruolo non aggiunge codice JavaScript (script, attributi {on}, link {js}): quello che c\'è già resta, JS e head della pagina li cambia chi può scrivere codice.', ['on' => '<code>on…</code>', 'js' => '<code>javascript:</code>']) ?><?php endif; ?></p>
      <textarea class="code h-420" data-lang="html" aria-label="HTML" name="html" spellcheck="false"><?= $e($page['html'] ?? '') ?></textarea>
    </div>
    <div id="tab-css" class="tab-panel">
      <p class="help"><?= $th('Inserito in un tag {tag} nell\'head.', ['tag' => '<code>&lt;style&gt;</code>']) ?></p>
      <textarea class="code h-420" data-lang="css" aria-label="CSS" name="css" spellcheck="false"><?= $e($page['css'] ?? '') ?></textarea>
    </div>
    <?php if (!$noCode): ?>
    <div id="tab-js" class="tab-panel">
      <p class="help"><?= $th('Inserito in un tag {tag} a fine body.', ['tag' => '<code>&lt;script&gt;</code>']) ?></p>
      <textarea class="code h-420" data-lang="js" aria-label="JavaScript" name="js" spellcheck="false"><?= $e($page['js'] ?? '') ?></textarea>
    </div>
    <div id="tab-head" class="tab-panel">
      <p class="help"><?= $e($t('Tag aggiuntivi per l\'head: font, meta, link a librerie esterne…')) ?></p>
      <textarea class="code h-200" data-lang="html" aria-label="Head" name="head" spellcheck="false"><?= $e($page['head'] ?? '') ?></textarea>
    </div>
    <?php endif; ?>
  </div>
  <?= $view->render('admin/_live_preview', ['e' => $e, 'liveWindowUrl' => $url('/admin/live-window'), 'liveUrl' => $url('/admin/pages/' . ($isNew ? 0 : (int)$page['id']) . '/live'), 'liveName' => 'aktora-live-page']) ?>
  </div>

  <div class="actions savebar">
    <button class="btn" type="submit"><?= $e($t('Salva')) ?></button>
    <span class="muted kbd-hint">Ctrl/Cmd+S</span>
    <a class="btn btn-ghost" href="<?= $e($url('/admin/pages')) ?>"><?= $e($t('Torna all\'elenco')) ?></a>
  </div>
</form>
<?php if (!$isNew && empty($proposing)): ?>
<form method="post" action="<?= $e($url('/admin/pages/' . $page['id'] . '/delete')) ?>" class="card danger-zone">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <strong><?= $e($t('Elimina pagina')) ?></strong> <span class="muted"><?= $e($t('— operazione irreversibile (le revisioni verranno eliminate).')) ?></span>
  <?php if ($page['status'] === 'published' || ($incomingRedirects ?? 0) > 0): ?>
  <div class="field-row">
    <div><label for="redirect_choice"><?= $page['status'] === 'published' ? $th('Chi apre il suo indirizzo ({slug})…', ['slug' => '<code>/' . $e($page['slug']) . '</code>']) : $th('Chi apre i redirect che portano qui ({slug})…', ['slug' => '<code>/' . $e($page['slug']) . '</code>']) ?></label>
      <select id="redirect_choice" name="redirect_choice">
        <option value="page"><?= $e($t('va a un\'altra pagina (301)')) ?></option>
        <option value="gone"><?= $e($t('trova "Non più disponibile" (410)')) ?></option>
        <option value="none"><?= $e($t('trova "Pagina non trovata" (404)')) ?></option>
      </select></div>
    <div data-show-if="redirect_choice:page"><label for="redirect_page_id"><?= $e($t('Pagina')) ?></label>
      <select id="redirect_page_id" name="redirect_page_id">
        <?php foreach ($otherPages as $op): if (($op['status'] ?? '') !== 'published') continue; ?><option value="<?= (int)$op['id'] ?>" <?= $op['slug'] === ($homeSlug ?? 'home') ? 'selected' : '' ?>><?= $e($op['title']) ?> (/<?= $e($op['slug']) ?>)</option><?php endforeach; ?>
      </select></div>
  </div>
  <?php if (($incomingRedirects ?? 0) > 0): ?><p class="help"><?= $e($t('{n} redirect portano a questa pagina: seguiranno la stessa scelta.', ['n' => (int)$incomingRedirects])) ?></p><?php endif; ?>
  <?php endif; ?>
  <div class="actions mt-s"><button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Confermi l\'eliminazione?')) ?>"><?= $e($t('Elimina')) ?></button></div>
</form>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
