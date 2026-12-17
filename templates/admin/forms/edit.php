<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $isNew ? 'Nuovo modulo' : 'Modulo: ' . $form['name']; $currentPath = '/admin/forms'; $codeEditor = true; $formBuilder = true; ob_start();
$placement = (string)($form['placement'] ?? 'none');
$position = (string)($form['position'] ?? 'bottom');
$typeLabels = ['text' => 'Testo breve', 'email' => 'Email', 'tel' => 'Telefono', 'number' => 'Numero', 'date' => 'Data', 'textarea' => 'Testo lungo', 'select' => 'Menu a tendina', 'radio' => 'Scelta singola', 'checkbox' => 'Casella di spunta', 'hidden' => 'Campo nascosto'];
?>
<div class="toolbar">
  <h1><?= $isNew ? 'Nuovo modulo' : $e($form['name']) ?></h1>
  <?php if (!$isNew): ?>
  <div class="inline">
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/forms/' . $form['id'] . '/preview')) ?>" target="_blank" rel="noopener">Anteprima</a>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/forms/' . $form['id'] . '/submissions')) ?>">Messaggi ricevuti</a>
  </div>
  <?php endif; ?>
</div>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if (!$turnstileConfigured && (int)$form['turnstile']): ?><div class="flash flash-warn">Cloudflare Turnstile non è configurato: inserisci site key e secret in <a href="<?= $e($url('/admin/settings')) ?>">Impostazioni</a>, oppure disattiva Turnstile per questo modulo qui sotto, altrimenti gli invii verranno rifiutati.</div><?php endif; ?>

<form method="post" action="<?= $e($url($isNew ? '/admin/forms' : '/admin/forms/' . $form['id'])) ?>" data-dirty-guard>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <input type="hidden" name="id" value="<?= (int)($form['id'] ?? 0) ?>">

  <div class="card">
    <div class="field-row">
      <div><label for="name">Nome del modulo</label><input type="text" id="name" name="name" value="<?= $e($form['name']) ?>" required maxlength="120" placeholder="es. Contatti"></div>
      <div><label for="slug">Identificativo</label><input type="text" id="slug" name="slug" value="<?= $e($form['slug']) ?>" required maxlength="80" pattern="[a-z0-9-]+" placeholder="contatti" data-auto-source="name" data-auto="<?= $isNew ? '1' : '0' ?>">
        <p class="help">Usato nel tag <code>&lt;!--form:identificativo--&gt;</code> e nell'indirizzo di invio.</p></div>
    </div>
    <div class="field-row">
      <div><label for="submit_label">Testo del pulsante di invio</label><input type="text" id="submit_label" name="submit_label" value="<?= $e($form['submit_label'] ?? '') ?>" maxlength="60" placeholder="Invia"></div>
      <div><label class="check field-check"><input type="checkbox" name="active" value="1" <?= (int)$form['active'] ? 'checked' : '' ?>> Modulo attivo (se lo disattivi sparisce dalle pagine e non accetta invii)</label></div>
    </div>
  </div>

  <div class="card">
    <h2>Campi</h2>
    <div class="fb" data-form-builder>
      <div class="fb-palette" role="group" aria-label="Aggiungi un campo">
        <span class="fb-palette-title">Aggiungi:</span>
        <?php foreach ($typeLabels as $type => $label): ?>
          <button type="button" class="btn btn-ghost btn-sm" data-add="<?= $e($type) ?>">+ <?= $e($label) ?></button>
        <?php endforeach; ?>
      </div>
      <p class="fb-error flash flash-error" hidden></p>
      <ol class="fb-list"></ol>
      <p class="fb-empty muted" hidden>Nessun campo: aggiungine uno dai pulsanti qui sopra.</p>
      <p class="help">Trascina un campo dalla maniglia <span aria-hidden="true">⠿</span> per spostarlo, oppure usa le frecce. Clicca su un campo per modificarne i dettagli.</p>
    </div>
    <details class="fb-json">
      <summary>Modifica come JSON (avanzato)</summary>
      <textarea id="fields" name="fields" class="mono json-area" spellcheck="false" aria-label="Campi in JSON"><?= $e($form['fields']) ?></textarea>
      <div class="actions"><button type="button" class="btn btn-ghost btn-sm" data-fb-reload>Applica il JSON all'editor</button></div>
    </details>
  </div>

  <div class="card">
    <h2>Stile</h2>
    <p class="help">CSS solo per questo modulo: viene aggiunto alle pagine dove il modulo compare. Usa <code>.aktora-form--<?= $e($form['slug'] ?: 'identificativo') ?></code> per riferirti solo a lui; classi utili: <code>.aktora-field</code>, <code>.aktora-field--half</code>, <code>.aktora-help</code>, <code>.aktora-req</code>, <code>.aktora-submit</code>.</p>
    <textarea class="code h-240" data-lang="css" aria-label="CSS del modulo" name="css" spellcheck="false"><?= $e(($form['css'] ?? '') !== '' || !$isNew ? (string)($form['css'] ?? '') : $baseCss) ?></textarea>
    <div class="actions"><button type="button" class="btn btn-ghost btn-sm" data-copy="<?= $e($baseCss) ?>">Copia lo stile di base</button> <span class="help">da incollare qui sopra come punto di partenza.</span></div>
  </div>

  <div class="card">
    <h2>Invio e anti-spam</h2>
    <div class="field-row">
      <div><label for="recipients">Invia i messaggi via email a (separati da virgola)</label><input type="text" id="recipients" name="recipients" value="<?= $e($form['recipients'] ?? '') ?>" placeholder="info@tuodominio.it"></div>
      <div><label for="subject">Oggetto dell'email</label><input type="text" id="subject" name="subject" value="<?= $e($form['subject'] ?? '') ?>" maxlength="200" placeholder="Nuovo messaggio dal sito"></div>
    </div>
    <div class="field-row">
      <div><label for="success_message">Messaggio dopo l'invio</label><input type="text" id="success_message" name="success_message" value="<?= $e($form['success_message'] ?? '') ?>" maxlength="500"></div>
      <div><label for="success_url">Oppure manda a questa pagina (opzionale)</label><input type="text" id="success_url" name="success_url" value="<?= $e($form['success_url'] ?? '') ?>" maxlength="500" placeholder="/grazie"></div>
    </div>
    <label class="check"><input type="checkbox" name="store" value="1" <?= (int)$form['store'] ? 'checked' : '' ?>> Salva i messaggi in <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> (li trovi in "Messaggi ricevuti")</label>
    <label class="check"><input type="checkbox" name="turnstile" value="1" <?= (int)$form['turnstile'] ? 'checked' : '' ?>> Protezione anti-bot con Cloudflare Turnstile</label>
    <details class="fb-advanced">
      <summary>Avanzate</summary>
      <label for="honeypot">Nome del campo trappola per i bot (honeypot)</label>
      <input type="text" id="honeypot" name="honeypot" value="<?= $e($form['honeypot'] ?? 'website') ?>" pattern="[a-z][a-z0-9_-]{0,59}">
      <p class="help">Un campo invisibile che le persone non compilano e i bot sì. Va cambiato solo se coincide con il nome di un tuo campo.</p>
    </details>
  </div>

  <div class="card placement">
    <h2>Dove compare</h2>
    <div class="placement-modes">
      <label class="check"><input type="radio" name="placement" value="none" <?= $placement === 'none' ? 'checked' : '' ?>> <span><strong>Solo dove inserisco il tag</strong><br><small>nell'HTML di una pagina, con <code>&lt;!--form:<?= $e($form['slug'] ?: 'identificativo') ?>--&gt;</code></small></span></label>
      <label class="check"><input type="radio" name="placement" value="all" <?= $placement === 'all' ? 'checked' : '' ?>> <span><strong>In tutto il sito</strong><br><small>tutte le pagine, tranne quelle spuntate qui sotto</small></span></label>
      <label class="check"><input type="radio" name="placement" value="pages" <?= $placement === 'pages' ? 'checked' : '' ?>> <span><strong>Solo nelle pagine scelte</strong><br><small>quelle spuntate qui sotto</small></span></label>
    </div>
    <?php $onlyLang = (string)($form['placement_lang'] ?? ''); if (!empty($siteLanguages)): ?>
    <label for="placement_lang">Con "In tutto il sito": pagine in</label>
    <select id="placement_lang" name="placement_lang">
      <option value="">tutte le lingue</option>
      <?php foreach ($siteLanguages as $code => $langName): ?><option value="<?= $e($code) ?>" <?= $onlyLang === $code ? 'selected' : '' ?>>solo <?= $e($langName) ?> (<?= $e($code) ?>)</option><?php endforeach; ?>
    </select>
    <p class="help">Per un menu o un footer diverso per lingua: crea un frammento per ciascuna lingua e scegli qui dove va. Vale anche per le pagine create in seguito.</p>
    <?php else: ?><input type="hidden" name="placement_lang" value="<?= $e($onlyLang) ?>"><?php endif; ?>

    <label for="position">Punto della pagina</label>
    <select id="position" name="position">
      <option value="bottom" <?= $position !== 'top' ? 'selected' : '' ?>>In fondo al contenuto, sopra il footer</option>
      <option value="top" <?= $position === 'top' ? 'selected' : '' ?>>In cima al contenuto, sotto l'intestazione</option>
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
    <p class="help">Per un punto preciso della pagina (per esempio in mezzo al testo) scegli "Solo dove inserisco il tag" e metti il tag nell'HTML. Se una pagina contiene già il tag, il modulo non viene inserito due volte.</p>
  </div>

  <div class="actions savebar">
    <button class="btn" type="submit">Salva</button>
    <button class="btn btn-ghost" type="submit" formaction="<?= $e($url('/admin/forms/preview')) ?>" formtarget="_blank">Anteprima delle modifiche</button>
    <span class="muted kbd-hint">Ctrl/Cmd+S</span>
    <a class="btn btn-ghost" href="<?= $e($url('/admin/forms')) ?>">Torna all'elenco</a>
  </div>
</form>

<?php if (!$isNew): ?>
<div class="card">
  <strong>Inserire il modulo in una pagina</strong>
  <div class="token-box"><code class="mono">&lt;!--form:<?= $e($form['slug']) ?>--&gt;</code><button class="btn btn-ghost btn-sm" type="button" data-copy="<!--form:<?= $e($form['slug']) ?>-->">Copia</button></div>
  <p class="help">Incolla questo tag nell'HTML della pagina, nel punto in cui vuoi il modulo: <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> lo sostituisce con il modulo e il suo stile. Non serve se hai scelto l'inserimento automatico.</p>
  <details class="fb-advanced">
    <summary>Codice HTML completo (avanzato)</summary>
    <p class="help">Solo se vuoi personalizzare il markup a mano: in quel caso le modifiche fatte qui ai campi non si aggiornano nella pagina.</p>
    <div class="actions"><button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($snippet) ?>">Copia il codice</button></div>
    <textarea class="code h-240" data-lang="html" aria-label="Codice HTML del modulo" readonly><?= $e($snippet) ?></textarea>
  </details>
</div>
<form method="post" action="<?= $e($url('/admin/forms/' . $form['id'] . '/delete')) ?>" class="card danger-zone">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <strong>Elimina modulo</strong> <span class="muted">— elimina anche tutti i messaggi ricevuti.</span>
  <div class="actions"><button class="btn btn-danger btn-sm" type="submit" data-confirm="Confermi l'eliminazione?">Elimina</button></div>
</form>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
