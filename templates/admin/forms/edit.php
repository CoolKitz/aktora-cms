<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $isNew ? $t('Nuovo modulo') : $t('Modulo: {name}', ['name' => $form['name']]); $currentPath = '/admin/forms'; $codeEditor = true; $formBuilder = true; ob_start();
$placement = (string)($form['placement'] ?? 'none');
$position = (string)($form['position'] ?? 'bottom');
$typeLabels = ['text' => $t('Testo breve'), 'email' => $t('Email'), 'tel' => $t('Telefono'), 'number' => $t('Numero'), 'date' => $t('Data'), 'textarea' => $t('Testo lungo'), 'select' => $t('Menu a tendina'), 'radio' => $t('Scelta singola'), 'checkbox' => $t('Casella di spunta'), 'hidden' => $t('Campo nascosto')];
$slugHint = $form['slug'] ?: $t('identificativo');
?>
<div class="toolbar">
  <h1><?= $e($isNew ? $t('Nuovo modulo') : $form['name']) ?></h1>
  <?php if (!$isNew): ?>
  <div class="inline">
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/forms/' . $form['id'] . '/preview')) ?>" target="_blank" rel="noopener"><?= $e($t('Anteprima')) ?></a>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/forms/' . $form['id'] . '/submissions')) ?>"><?= $e($t('Messaggi ricevuti')) ?></a>
  </div>
  <?php endif; ?>
</div>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if (!$turnstileConfigured && (int)$form['turnstile']): ?><div class="flash flash-warn"><?= $th('Cloudflare Turnstile non è configurato: inserisci site key e secret in {a}Impostazioni{/a}, oppure disattiva Turnstile per questo modulo qui sotto, altrimenti gli invii verranno rifiutati.', ['a' => '<a href="' . $e($url('/admin/settings')) . '">', '/a' => '</a>']) ?></div><?php endif; ?>

<form method="post" action="<?= $e($url($isNew ? '/admin/forms' : '/admin/forms/' . $form['id'])) ?>" data-dirty-guard>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <input type="hidden" name="id" value="<?= (int)($form['id'] ?? 0) ?>">

  <div class="card">
    <div class="field-row">
      <div><label for="name"><?= $e($t('Nome del modulo')) ?></label><input type="text" id="name" name="name" value="<?= $e($form['name']) ?>" required maxlength="120" placeholder="<?= $e($t('es. Contatti')) ?>"></div>
      <div><label for="slug"><?= $e($t('Identificativo')) ?></label><input type="text" id="slug" name="slug" value="<?= $e($form['slug']) ?>" required maxlength="80" pattern="[a-z0-9-]+" placeholder="<?= $e($t('contatti')) ?>" data-auto-source="name" data-auto="<?= $isNew ? '1' : '0' ?>">
        <p class="help"><?= $th('Usato nel tag {code} e nell\'indirizzo di invio.', ['code' => '<code>&lt;!--form:' . $e($t('identificativo')) . '--&gt;</code>']) ?></p></div>
    </div>
    <div class="field-row">
      <div><label for="submit_label"><?= $e($t('Testo del pulsante di invio')) ?></label><input type="text" id="submit_label" name="submit_label" value="<?= $e($form['submit_label'] ?? '') ?>" maxlength="60" placeholder="<?= $e($t('Invia')) ?>"></div>
      <div><label class="check field-check"><input type="checkbox" name="active" value="1" <?= (int)$form['active'] ? 'checked' : '' ?>> <?= $e($t('Modulo attivo (se lo disattivi sparisce dalle pagine e non accetta invii)')) ?></label></div>
    </div>
  </div>

  <div class="card">
    <h2><?= $e($t('Campi')) ?></h2>
    <div class="fb" data-form-builder data-field-defaults="<?= $e((string)json_encode((object)($fieldDefaults ?? []), JSON_UNESCAPED_UNICODE)) ?>">
      <div class="fb-palette" role="group" aria-label="<?= $e($t('Aggiungi un campo')) ?>">
        <span class="fb-palette-title"><?= $e($t('Aggiungi:')) ?></span>
        <?php foreach ($typeLabels as $type => $label): ?>
          <button type="button" class="btn btn-ghost btn-sm" data-add="<?= $e($type) ?>">+ <?= $e($label) ?></button>
        <?php endforeach; ?>
      </div>
      <p class="fb-error flash flash-error" hidden></p>
      <ol class="fb-list"></ol>
      <p class="fb-empty muted" hidden><?= $e($t('Nessun campo: aggiungine uno dai pulsanti qui sopra.')) ?></p>
      <p class="help"><?= $th('Trascina un campo dalla maniglia {handle} per spostarlo, oppure usa le frecce. Clicca su un campo per modificarne i dettagli.', ['handle' => '<span aria-hidden="true">⠿</span>']) ?></p>
    </div>
    <details class="fb-json">
      <summary><?= $e($t('Modifica come JSON (avanzato)')) ?></summary>
      <textarea id="fields" name="fields" class="mono json-area" spellcheck="false" aria-label="<?= $e($t('Campi in JSON')) ?>"><?= $e($form['fields']) ?></textarea>
      <div class="actions"><button type="button" class="btn btn-ghost btn-sm" data-fb-reload><?= $e($t('Applica il JSON all\'editor')) ?></button></div>
    </details>
  </div>

  <div class="card">
    <h2><?= $e($t('Stile')) ?></h2>
    <p class="help"><?= $th('CSS solo per questo modulo: viene aggiunto alle pagine dove il modulo compare. Usa {own} per riferirti solo a lui; classi utili: {classes}.', ['own' => '<code>.aktora-form--' . $e($slugHint) . '</code>', 'classes' => '<code>.aktora-field</code>, <code>.aktora-field--half</code>, <code>.aktora-help</code>, <code>.aktora-req</code>, <code>.aktora-submit</code>']) ?></p>
    <textarea class="code h-240" data-lang="css" aria-label="<?= $e($t('CSS del modulo')) ?>" name="css" spellcheck="false"><?= $e(($form['css'] ?? '') !== '' || !$isNew ? (string)($form['css'] ?? '') : $baseCss) ?></textarea>
    <div class="actions"><button type="button" class="btn btn-ghost btn-sm" data-copy="<?= $e($baseCss) ?>"><?= $e($t('Copia lo stile di base')) ?></button> <span class="help"><?= $e($t('da incollare qui sopra come punto di partenza.')) ?></span></div>
  </div>

  <div class="card">
    <h2><?= $e($t('Invio e anti-spam')) ?></h2>
    <div class="field-row">
      <div><label for="recipients"><?= $e($t('Invia i messaggi via email a (separati da virgola)')) ?></label><input type="text" id="recipients" name="recipients" value="<?= $e($form['recipients'] ?? '') ?>" placeholder="<?= $e($t('info@tuodominio.it')) ?>"></div>
      <div><label for="subject"><?= $e($t('Oggetto dell\'email')) ?></label><input type="text" id="subject" name="subject" value="<?= $e($form['subject'] ?? '') ?>" maxlength="200" placeholder="<?= $e($t('Nuovo messaggio dal sito')) ?>"></div>
    </div>
    <div class="field-row">
      <div><label for="success_message"><?= $e($t('Messaggio dopo l\'invio')) ?></label><input type="text" id="success_message" name="success_message" value="<?= $e($form['success_message'] ?? '') ?>" maxlength="500"></div>
      <div><label for="success_url"><?= $e($t('Oppure manda a questa pagina (opzionale)')) ?></label><input type="text" id="success_url" name="success_url" value="<?= $e($form['success_url'] ?? '') ?>" maxlength="500" placeholder="<?= $e($t('/grazie')) ?>"></div>
    </div>
    <label class="check"><input type="checkbox" name="store" value="1" <?= (int)$form['store'] ? 'checked' : '' ?>> <?= $e($t('Salva i messaggi in {brand} (li trovi in "Messaggi ricevuti")', ['brand' => \Aktora\Core\Brand::NAME])) ?></label>
    <label class="check"><input type="checkbox" name="turnstile" value="1" <?= (int)$form['turnstile'] ? 'checked' : '' ?>> <?= $e($t('Protezione anti-bot con Cloudflare Turnstile')) ?></label>
    <details class="fb-advanced">
      <summary><?= $e($t('Avanzate')) ?></summary>
      <label for="honeypot"><?= $e($t('Nome del campo trappola per i bot (honeypot)')) ?></label>
      <input type="text" id="honeypot" name="honeypot" value="<?= $e($form['honeypot'] ?? 'website') ?>" pattern="[a-z][a-z0-9_-]{0,59}">
      <p class="help"><?= $e($t('Un campo invisibile che le persone non compilano e i bot sì. Va cambiato solo se coincide con il nome di un tuo campo.')) ?></p>
    </details>
  </div>

  <div class="card placement">
    <h2><?= $e($t('Dove compare')) ?></h2>
    <div class="placement-modes">
      <label class="check"><input type="radio" name="placement" value="none" <?= $placement === 'none' ? 'checked' : '' ?>> <span><strong><?= $e($t('Solo dove inserisco il tag')) ?></strong><br><small><?= $th('nell\'HTML di una pagina, con {code}', ['code' => '<code>&lt;!--form:' . $e($slugHint) . '--&gt;</code>']) ?></small></span></label>
      <label class="check"><input type="radio" name="placement" value="all" <?= $placement === 'all' ? 'checked' : '' ?>> <span><strong><?= $e($t('In tutto il sito')) ?></strong><br><small><?= $e($t('tutte le pagine, tranne quelle spuntate qui sotto')) ?></small></span></label>
      <label class="check"><input type="radio" name="placement" value="pages" <?= $placement === 'pages' ? 'checked' : '' ?>> <span><strong><?= $e($t('Solo nelle pagine scelte')) ?></strong><br><small><?= $e($t('quelle spuntate qui sotto')) ?></small></span></label>
    </div>
    <?php $onlyLang = (string)($form['placement_lang'] ?? ''); if (!empty($siteLanguages)): ?>
    <label for="placement_lang"><?= $e($t('Con "In tutto il sito": pagine in')) ?></label>
    <select id="placement_lang" name="placement_lang">
      <option value=""><?= $e($t('tutte le lingue')) ?></option>
      <?php foreach ($siteLanguages as $code => $langName): ?><option value="<?= $e($code) ?>" <?= $onlyLang === $code ? 'selected' : '' ?>><?= $e($t('solo {lang} ({code})', ['lang' => $langName, 'code' => $code])) ?></option><?php endforeach; ?>
    </select>
    <p class="help"><?= $e($t('Per un menu o un footer diverso per lingua: crea un frammento per ciascuna lingua e scegli qui dove va. Vale anche per le pagine create in seguito.')) ?></p>
    <?php else: ?><input type="hidden" name="placement_lang" value="<?= $e($onlyLang) ?>"><?php endif; ?>

    <label for="position"><?= $e($t('Punto della pagina')) ?></label>
    <select id="position" name="position">
      <option value="bottom" <?= $position !== 'top' ? 'selected' : '' ?>><?= $e($t('In fondo al contenuto, sopra il footer')) ?></option>
      <option value="top" <?= $position === 'top' ? 'selected' : '' ?>><?= $e($t('In cima al contenuto, sotto l\'intestazione')) ?></option>
    </select>
    <label><?= $e($t('Pagine')) ?> <span class="muted placement-hint">— <?= $e($placement === 'all' ? $t('escluse') : $t('dove compare')) ?></span></label>
    <?php if (!$pages): ?>
      <p class="muted"><?= $e($t('Non ci sono ancora pagine.')) ?></p>
    <?php else: ?>
    <div class="page-picker">
      <?php foreach ($pages as $p): ?>
        <label class="check"><input type="checkbox" name="pages[]" value="<?= (int)$p['id'] ?>" <?= in_array((int)$p['id'], $selectedPages, true) ? 'checked' : '' ?>> <span><?= $e($p['title']) ?> <small class="mono">/<?= $e($p['slug']) ?></small><?php if ($p['status'] !== 'published'): ?> <span class="badge"><?= $e($t('bozza')) ?></span><?php endif; ?></span></label>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <p class="help"><?= $e($t('Per un punto preciso della pagina (per esempio in mezzo al testo) scegli "Solo dove inserisco il tag" e metti il tag nell\'HTML. Se una pagina contiene già il tag, il modulo non viene inserito due volte.')) ?></p>
  </div>

  <div class="actions savebar">
    <button class="btn" type="submit"><?= $e($t('Salva')) ?></button>
    <button class="btn btn-ghost" type="submit" formaction="<?= $e($url('/admin/forms/preview')) ?>" formtarget="_blank"><?= $e($t('Anteprima delle modifiche')) ?></button>
    <span class="muted kbd-hint">Ctrl/Cmd+S</span>
    <a class="btn btn-ghost" href="<?= $e($url('/admin/forms')) ?>"><?= $e($t('Torna all\'elenco')) ?></a>
  </div>
</form>

<?php if (!$isNew): ?>
<div class="card">
  <strong><?= $e($t('Inserire il modulo in una pagina')) ?></strong>
  <div class="token-box"><code class="mono">&lt;!--form:<?= $e($form['slug']) ?>--&gt;</code><button class="btn btn-ghost btn-sm" type="button" data-copy="<!--form:<?= $e($form['slug']) ?>-->"><?= $e($t('Copia')) ?></button></div>
  <p class="help"><?= $e($t('Incolla questo tag nell\'HTML della pagina, nel punto in cui vuoi il modulo: {brand} lo sostituisce con il modulo e il suo stile. Non serve se hai scelto l\'inserimento automatico.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <details class="fb-advanced">
    <summary><?= $e($t('Codice HTML completo (avanzato)')) ?></summary>
    <p class="help"><?= $e($t('Solo se vuoi personalizzare il markup a mano: in quel caso le modifiche fatte qui ai campi non si aggiornano nella pagina.')) ?></p>
    <div class="actions"><button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($snippet) ?>"><?= $e($t('Copia il codice')) ?></button></div>
    <textarea class="code h-240" data-lang="html" aria-label="<?= $e($t('Codice HTML del modulo')) ?>" readonly><?= $e($snippet) ?></textarea>
  </details>
</div>
<form method="post" action="<?= $e($url('/admin/forms/' . $form['id'] . '/delete')) ?>" class="card danger-zone">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <strong><?= $e($t('Elimina modulo')) ?></strong> <span class="muted">— <?= $e($t('elimina anche tutti i messaggi ricevuti.')) ?></span>
  <div class="actions"><button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Confermi l\'eliminazione?')) ?>"><?= $e($t('Elimina')) ?></button></div>
</form>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
