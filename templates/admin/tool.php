<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $name . ' · Strumenti'; $currentPath = '/admin/tools'; ob_start();
use Aktora\Tools\Tools;
/** @var string $key @var array{enabled: bool, config: array<string,mixed>} $s */
$c = $s['config'];
$pagePicker = static function (string $name, array $selected) use ($pages, $e): string {
    if ($pages === []) {
        return '<p class="muted">Non ci sono ancora pagine.</p>';
    }
    $out = '<div class="page-picker">';
    foreach ($pages as $p) {
        $out .= '<label class="check"><input type="checkbox" name="' . $e($name) . '[]" value="' . (int)$p['id'] . '"' . (in_array((int)$p['id'], $selected, true) ? ' checked' : '') . '> <span>'
            . $e((string)$p['title']) . ' <small class="mono">/' . $e((string)$p['slug']) . '</small></span></label>';
    }
    return $out . '</div>';
};
$color = static function (string $name, string $id, string $label, string $value, string $placeholder, string $default = '#000000') use ($e): string {
    return '<div><label for="' . $e($id) . '">' . $e($label) . '</label><div class="inline"><input type="color" value="' . $e($value !== '' ? $value : $default) . '" data-color-for="' . $e($id) . '" aria-label="Scegli: ' . $e($label) . '">'
        . '<input type="text" id="' . $e($id) . '" name="' . $e($name) . '" value="' . $e($value) . '" placeholder="' . $e($placeholder) . '" maxlength="7" pattern="#[0-9a-fA-F]{6}" class="mono"></div></div>';
};
$selectorsHelp = static function (string $key, bool $open = false) use ($e): string {
    $rows = Tools::selectors()[$key] ?? [];
    if ($rows === []) {
        return '';
    }
    $out = '<details class="tool-css"' . ($open ? ' open' : '') . '><summary>Personalizzare con il CSS</summary><p class="help">Per cambiare quello che le opzioni non coprono, scrivi le regole in <strong>Stile del sito → CSS globale</strong> usando questi identificativi (restano gli stessi nelle prossime versioni).</p><table><tbody>';
    foreach ($rows as [$sel, $what]) {
        $out .= '<tr><td class="mono nowrap">' . $e($sel) . '</td><td>' . $e($what) . '</td></tr>';
    }
    return $out . '</tbody></table></details>';
};
?>
<nav class="crumbs" aria-label="Percorso"><a href="<?= $e($url('/admin/tools')) ?>">Strumenti</a> <span aria-hidden="true">›</span> <span><?= $e($group) ?></span> <span aria-hidden="true">›</span> <span aria-current="page"><?= $e($name) ?></span></nav>
<?php if ($maintenanceActive && $key === 'maintenance'): ?><div class="flash flash-warn">Il sito è in <strong>modalità manutenzione</strong>: i visitatori vedono la pagina di manutenzione.</div><?php endif; ?>

<form method="post" action="<?= $e($url('/admin/tools/' . $key)) ?>" class="tool-page<?= $s['enabled'] ? ' is-on' : '' ?>" id="<?= $e($key) ?>" data-dirty-guard>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="card tool-hero">
    <span class="tool-icon" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="<?= $e($icon) ?>"/></svg></span>
    <div class="tool-hero-text">
      <h1><?= $e($name) ?> <span class="badge"><?= $e($group) ?></span></h1>
      <p class="muted"><?= $e($description) ?></p>
    </div>
    <div class="tool-hero-side">
      <span class="tool-state tool-state-<?= $e($statusTone) ?>"><?= $e($statusText) ?></span>
      <label class="switch"><input type="checkbox" name="enabled" value="1" <?= $s['enabled'] ? 'checked' : '' ?>><span>Acceso</span></label>
    </div>
  </div>
  <?php if ($errors !== []): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

  <?php $previewable = in_array($key, Tools::PREVIEWABLE, true); ?>
  <div class="tool-layout<?= $previewable ? ' has-preview' : '' ?>">
  <div class="card tool-body">
  <?php if ($key === 'duplicate'): ?>
  <p class="help">Nessuna impostazione: acceso, compare "Duplica" nell'elenco delle pagine e nell'editor. La copia nasce in bozza con "(copia)" nel titolo e indirizzo "…-copia".</p>

  <?php elseif ($key === 'maintenance'): ?>
  <div class="field-row">
    <div><label for="m-title">Titolo</label><input type="text" id="m-title" name="title" value="<?= $e((string)$c['title']) ?>" maxlength="120" placeholder="Torniamo presto"></div>
    <div><label for="m-until">Fine prevista (facoltativa)</label><input type="datetime-local" id="m-until" name="until" value="<?= $e($time->input((string)$c['until'])) ?>"></div>
  </div>
  <label for="m-message">Messaggio</label>
  <textarea id="m-message" name="message" rows="3" maxlength="2000" placeholder="Stiamo lavorando al sito. Torna a trovarci tra poco."><?= $e((string)$c['message']) ?></textarea>
  <label for="m-page">Oppure mostra una pagina del sito</label>
  <select id="m-page" name="page_id">
    <option value="0">— no, usa titolo e messaggio qui sopra —</option>
    <?php foreach ($pages as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$c['page_id'] === (int)$p['id'] ? 'selected' : '' ?>><?= $e((string)$p['title']) ?> (/<?= $e((string)$p['slug']) ?>)</option><?php endforeach; ?>
  </select>
  <p class="help">La pagina scelta (anche in bozza) viene mostrata al posto di tutte le altre; disegnala come vuoi. Alla data di fine il sito torna visibile da solo. Chi è entrato nel pannello vede sempre il sito normale. I motori di ricerca ricevono "503, torna più tardi", che non danneggia il posizionamento.</p>
  <?= $selectorsHelp('maintenance') ?>

  <?php elseif ($key === 'contact'): ?>
  <section class="tool-pane" data-tab-label="Contatti"><h3 class="tool-sub tool-pane-title">Contatti</h3>
  <div class="field-row">
    <div><label for="c-wa">WhatsApp</label><input type="text" id="c-wa" name="whatsapp" value="<?= $c['whatsapp'] !== '' ? $e('+' . $c['whatsapp']) : '' ?>" maxlength="20" placeholder="+39 340 1234567"></div>
    <div><label for="c-msg">Messaggio precompilato (facoltativo)</label><input type="text" id="c-msg" name="message" value="<?= $e((string)$c['message']) ?>" maxlength="300" placeholder="Buongiorno, vorrei informazioni su…"></div>
  </div>
  <div class="field-row">
    <div><label for="c-tel">Telefono</label><input type="text" id="c-tel" name="phone" value="<?= $e((string)$c['phone']) ?>" maxlength="25" placeholder="+39 011 1234567"></div>
    <div><label for="c-mail">Email</label><input type="email" id="c-mail" name="email" value="<?= $e((string)$c['email']) ?>" maxlength="191"></div>
  </div>
  <p class="help">Compila solo i canali che vuoi mostrare: un pulsante tondo per ciascuno.</p>
  <div class="field-row">
    <div><label for="c-pos">Posizione</label><select id="c-pos" name="position"><option value="right">In basso a destra</option><option value="left" <?= $c['position'] === 'left' ? 'selected' : '' ?>>In basso a sinistra</option></select></div>
    <div><label for="c-after">Fuori orario</label><select id="c-after" name="after_hours"><option value="hide">Nascondi i pulsanti</option><option value="email" <?= $c['after_hours'] === 'email' ? 'selected' : '' ?>>Mostra solo l'email</option></select></div>
  </div>
  </section>
  <section class="tool-pane" data-tab-label="Orari"><h3 class="tool-sub tool-pane-title">Orari</h3>
  <label>Giorni (nessuno spuntato = tutti i giorni)</label>
  <div class="inline tool-days"><?php foreach (Tools::DAYS as $n => $d): ?><label class="check"><input type="checkbox" name="days[]" value="<?= $n ?>" <?= in_array($n, $c['days'], true) ? 'checked' : '' ?>> <?= $e($d) ?></label><?php endforeach; ?></div>
  <div class="field-row">
    <div><label for="c-from">Dalle (vuoto = sempre)</label><input type="time" id="c-from" name="from" value="<?= $e((string)$c['from']) ?>"></div>
    <div><label for="c-to">Alle</label><input type="time" id="c-to" name="to" value="<?= $e((string)$c['to']) ?>"></div>
  </div>
  <p class="help">Gli orari seguono il fuso orario del sito (<?= $e($time->zoneName()) ?>), non quello del visitatore. Colore: il primario dello Stile del sito (WhatsApp resta verde).</p>
  </section>
  <section class="tool-pane" data-tab-label="Pagine"><h3 class="tool-sub tool-pane-title">Pagine</h3>
  <p class="help">Spunta le pagine in cui i pulsanti non devono comparire (es. la pagina dei contatti o quella di ringraziamento).</p>
  <?= $pagePicker('excluded', $c['excluded']) ?>
  </section>
  <section class="tool-pane" data-tab-label="Aspetto"><h3 class="tool-sub tool-pane-title">Aspetto</h3>
  <div class="tool-colors">
    <?= $color('color_wa', 'c-cwa', 'Colore WhatsApp', (string)$c['color_wa'], 'verde WhatsApp', '#25d366') ?>
    <?= $color('color_tel', 'c-ctel', 'Colore telefono (e pulsante unico)', (string)$c['color_tel'], 'colore primario', $primary) ?>
    <?= $color('color_mail', 'c-cmail', 'Colore email', (string)$c['color_mail'], 'colore primario', $primary) ?>
    <?= $color('color_icon', 'c-cicon', 'Colore di icone e testi', (string)$c['color_icon'], 'bianco', '#ffffff') ?>
  </div>
  <p class="help">Lascia vuoto un colore per usare quello predefinito.</p>
  <div class="field-row">
    <div><label for="c-size">Dimensione</label><select id="c-size" name="size"><?php foreach (['small' => 'Piccoli', 'medium' => 'Medi', 'large' => 'Grandi'] as $v => $l): ?><option value="<?= $v ?>" <?= $c['size'] === $v ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
    <div><label for="c-shape">Forma</label><select id="c-shape" name="shape"><option value="round">Tondi</option><option value="rounded" <?= $c['shape'] === 'rounded' ? 'selected' : '' ?>>Quadrati con angoli arrotondati</option></select></div>
  </div>
  <div class="tool-colors">
    <div><label for="c-lwa">Etichetta WhatsApp</label><input type="text" id="c-lwa" name="label_wa" value="<?= $e((string)$c['label_wa']) ?>" maxlength="40" placeholder="es. Scrivici"></div>
    <div><label for="c-ltel">Etichetta telefono</label><input type="text" id="c-ltel" name="label_tel" value="<?= $e((string)$c['label_tel']) ?>" maxlength="40" placeholder="es. Chiamaci"></div>
    <div><label for="c-lmail">Etichetta email</label><input type="text" id="c-lmail" name="label_mail" value="<?= $e((string)$c['label_mail']) ?>" maxlength="40" placeholder="es. Email"></div>
  </div>
  <p class="help">Con un'etichetta il pulsante mostra anche il testo accanto all'icona; vuota, solo l'icona.</p>
  <label class="check"><input type="checkbox" name="grouped" value="1" <?= $c['grouped'] ? 'checked' : '' ?>> Un solo pulsante che, cliccato, mostra i canali</label>
  <div class="field-row">
    <div><label for="c-glabel">Etichetta del pulsante unico</label><input type="text" id="c-glabel" name="group_label" value="<?= $e((string)$c['group_label']) ?>" maxlength="40" placeholder="es. Contattaci (vuoto: solo icona)"></div>
    <div class="field-row">
      <div><label for="c-ox">Distanza dal lato (px)</label><input type="number" id="c-ox" name="offset_x" value="<?= (int)$c['offset_x'] ?>" min="0" max="200"></div>
      <div><label for="c-oy">Distanza dal fondo (px)</label><input type="number" id="c-oy" name="offset_y" value="<?= (int)$c['offset_y'] ?>" min="0" max="200"></div>
    </div>
  </div>
  <p class="help">Aumenta le distanze se nell'angolo c'è già qualcos'altro (es. il pulsante "Preferenze cookie" o una chat).</p>
  </section>
  <section class="tool-pane" data-tab-label="CSS avanzato"><h3 class="tool-sub tool-pane-title">CSS avanzato</h3>
  <?= $selectorsHelp('contact', true) ?>
  </section>

  <?php elseif ($key === 'notice'): ?>
  <section class="tool-pane" data-tab-label="Contenuto"><h3 class="tool-sub tool-pane-title">Contenuto</h3>
  <label for="n-text">Testo dell'avviso</label>
  <input type="text" id="n-text" name="text" value="<?= $e((string)$c['text']) ?>" maxlength="300" placeholder="Chiusi per ferie dal 10 al 24 agosto">
  <div class="field-row">
    <div><label for="n-link">Link (facoltativo)</label><input type="text" id="n-link" name="link" value="<?= $e((string)$c['link']) ?>" maxlength="300" placeholder="/contatti oppure https://…" class="mono"></div>
    <div><label for="n-label">Testo del link</label><input type="text" id="n-label" name="link_label" value="<?= $e((string)$c['link_label']) ?>" maxlength="60" placeholder="Scopri di più"></div>
  </div>
  <div class="field-row">
    <div><label for="n-mode">Forma</label><select id="n-mode" name="mode"><option value="bar">Barra in cima alla pagina</option><option value="popup" <?= $c['mode'] === 'popup' ? 'selected' : '' ?>>Finestra al centro (popup)</option></select></div>
    <div><label for="n-title">Titolo (solo popup)</label><input type="text" id="n-title" name="title" value="<?= $e((string)$c['title']) ?>" maxlength="120" placeholder="es. Avviso importante"></div>
  </div>
  </section>
  <section class="tool-pane" data-tab-label="Quando e dove"><h3 class="tool-sub tool-pane-title">Quando e dove</h3>
  <div class="field-row">
    <div><label for="n-pages">Dove</label><select id="n-pages" name="pages"><option value="all">In tutto il sito</option><option value="selected" <?= $c['pages'] === 'selected' ? 'selected' : '' ?>>Solo nelle pagine scelte qui sotto</option></select></div>
    <div></div>
  </div>
  <div class="field-row">
    <div><label for="n-start">Dal (facoltativo)</label><input type="datetime-local" id="n-start" name="start" value="<?= $e($time->input((string)$c['start'])) ?>"></div>
    <div><label for="n-end">Al (facoltativo)</label><input type="datetime-local" id="n-end" name="end" value="<?= $e($time->input((string)$c['end'])) ?>"></div>
  </div>
  <label class="check"><input type="checkbox" name="dismissible" value="1" <?= $c['dismissible'] ? 'checked' : '' ?>> Il visitatore può chiuderlo e non rivederlo (finché non cambi il testo)</label>
  <p class="help">La barra usa il colore primario dello Stile del sito. Il popup si chiude sempre; senza la casella qui sopra ricompare alla visita successiva.</p>
  <details><summary>Pagine scelte</summary><?= $pagePicker('page_ids', $c['page_ids']) ?></details>
  </section>
  <section class="tool-pane" data-tab-label="Aspetto"><h3 class="tool-sub tool-pane-title">Aspetto</h3>
  <div class="field-row">
    <div><label for="n-lstyle">Link mostrato come</label><select id="n-lstyle" name="link_style"><option value="link">Link nel testo</option><option value="button" <?= $c['link_style'] === 'button' ? 'selected' : '' ?>>Pulsante</option></select></div>
    <div></div>
  </div>
  <div class="tool-colors">
    <?= $color('bg', 'n-bg', 'Colore di sfondo', (string)$c['bg'], 'primario (barra) / bianco (popup)', $c['mode'] === 'popup' ? '#ffffff' : $primary) ?>
    <?= $color('fg', 'n-fg', 'Colore del testo', (string)$c['fg'], 'bianco (barra) / scuro (popup)', $c['mode'] === 'popup' ? '#1d1d1f' : '#ffffff') ?>
  </div>
  <div class="field-row">
    <div><label for="n-align">Allineamento del testo</label><select id="n-align" name="align"><option value="center">Centrato</option><option value="left" <?= $c['align'] === 'left' ? 'selected' : '' ?>>A sinistra</option></select></div>
    <div><label for="n-delay">Popup: mostra dopo (secondi)</label><input type="number" id="n-delay" name="delay" value="<?= (int)$c['delay'] ?>" min="0" max="120"></div>
  </div>
  <label class="check"><input type="checkbox" name="sticky" value="1" <?= $c['sticky'] ? 'checked' : '' ?>> Barra: resta in cima mentre si scorre la pagina</label>
  </section>
  <section class="tool-pane" data-tab-label="CSS avanzato"><h3 class="tool-sub tool-pane-title">CSS avanzato</h3>
  <?= $selectorsHelp('notice', true) ?>
  </section>

  <?php elseif ($key === 'toc'): ?>
  <p class="help">Scrivi <code>&lt;!--strumento:indice--&gt;</code> nell'HTML della pagina, nel punto in cui vuoi l'indice. I titoli ricevono un'ancora da soli; l'indice compare solo se la pagina ha almeno un titolo.</p>
  <div class="field-row">
    <div><label for="t-title">Titolo dell'indice</label><input type="text" id="t-title" name="title" value="<?= $e((string)$c['title']) ?>" maxlength="60" placeholder="Indice"></div>
    <div><label for="t-levels">Titoli inclusi</label><select id="t-levels" name="levels"><option value="h2">Solo H2</option><option value="h2h3" <?= $c['levels'] === 'h2h3' ? 'selected' : '' ?>>H2 e H3</option></select></div>
  </div>
  <label class="check"><input type="checkbox" name="collapsible" value="1" <?= $c['collapsible'] ? 'checked' : '' ?>> Si può chiudere con un clic sul titolo</label>
  <label class="check"><input type="checkbox" name="numbered" value="1" <?= $c['numbered'] ? 'checked' : '' ?>> Voci numerate</label>
  <?= $selectorsHelp('toc') ?>

  <?php elseif ($key === 'gallery'): ?>
  <p class="help">Nell'HTML della pagina metti le immagini (caricate in Media) dentro un contenitore con <code>data-aktora-galleria</code>. Il testo alternativo diventa la didascalia; un link attorno all'immagine apre la versione più grande.</p>
  <pre class="json-preview tool-example">&lt;div data-aktora-galleria&gt;
  &lt;img src="/media/12/foto-1.jpg" alt="La sala"&gt;
  &lt;img src="/media/13/foto-2.jpg" alt="Il giardino"&gt;
  &lt;a href="/media/15/foto-3-grande.jpg"&gt;&lt;img src="/media/14/foto-3.jpg" alt="La terrazza"&gt;&lt;/a&gt;
&lt;/div&gt;</pre>
  <div class="tool-colors">
    <div><label for="g-cols">Colonne</label><input type="number" id="g-cols" name="columns" value="<?= (int)$c['columns'] ?>" min="1" max="6"></div>
    <div><label for="g-gap">Spazio tra le immagini (px)</label><input type="number" id="g-gap" name="gap" value="<?= (int)$c['gap'] ?>" min="0" max="48"></div>
  </div>
  <p class="help">Sul telefono le colonne scendono a 2.</p>
  <label class="check"><input type="checkbox" name="rounded" value="1" <?= $c['rounded'] ? 'checked' : '' ?>> Angoli arrotondati</label>
  <label class="check"><input type="checkbox" name="captions" value="1" <?= $c['captions'] ? 'checked' : '' ?>> Didascalia a schermo intero (dal testo alternativo)</label>
  <?= $selectorsHelp('gallery') ?>

  <?php elseif ($key === 'slider'): ?>
  <p class="help">Nell'HTML della pagina metti le slide dentro un contenitore con <code>data-aktora-slider</code>: ogni elemento direttamente dentro (un'immagine, un blocco di testo) è una slide. Con <code>data-autoplay="5"</code> quel carosello scorre ogni 5 secondi, qualunque sia l'impostazione qui sotto.</p>
  <pre class="json-preview tool-example">&lt;div data-aktora-slider&gt;
  &lt;img src="/media/12/slide-1.jpg" alt="Prima slide"&gt;
  &lt;img src="/media/13/slide-2.jpg" alt="Seconda slide"&gt;
  &lt;div class="mia-slide"&gt;&lt;h2&gt;Anche testo&lt;/h2&gt;&lt;p&gt;…&lt;/p&gt;&lt;/div&gt;
&lt;/div&gt;</pre>
  <div class="tool-colors">
    <div><label for="s-auto">Scorrimento automatico (secondi, 0 = no)</label><input type="number" id="s-auto" name="autoplay" value="<?= (int)$c['autoplay'] ?>" min="0" max="30"></div>
  </div>
  <label class="check"><input type="checkbox" name="arrows" value="1" <?= $c['arrows'] ? 'checked' : '' ?>> Frecce</label>
  <label class="check"><input type="checkbox" name="dots" value="1" <?= $c['dots'] ? 'checked' : '' ?>> Punti</label>
  <p class="help">Lo scorrimento automatico si ferma quando il mouse è sopra o il carosello ha il focus, e non parte per chi ha chiesto al sistema di ridurre le animazioni. Si scorre anche col dito.</p>
  <?= $selectorsHelp('slider') ?>

  <?php elseif ($key === 'embeds'): ?>
  <p class="help">Incolla normalmente nelle pagine il codice di incorporamento (iframe) di YouTube, Vimeo o Google Maps: al visitatore <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> mostra un riquadro con "Carica il video" / "Mostra la mappa", e solo dopo il clic il servizio riceve la richiesta. YouTube viene caricato dal dominio senza cookie (youtube-nocookie.com).</p>
  <label>Servizi da trattenere</label>
  <div class="inline tool-days"><?php foreach (Tools::PROVIDERS as $prov => [$plabel]): ?><label class="check"><input type="checkbox" name="<?= $e($prov) ?>" value="1" <?= !empty($c[$prov]) ? 'checked' : '' ?>> <?= $e($plabel) ?></label><?php endforeach; ?></div>
  <label for="e-text">Testo nel riquadro (facoltativo)</label>
  <input type="text" id="e-text" name="text" value="<?= $e((string)$c['text']) ?>" maxlength="300" placeholder="Caricando il video, YouTube riceve il tuo indirizzo IP e può usare cookie.">
  <label class="check"><input type="checkbox" name="remember" value="1" <?= $c['remember'] ? 'checked' : '' ?>> Offri "Carica sempre i contenuti di …" (scelta ricordata nel browser del visitatore)</label>
  <p class="help">Se il visitatore ha accettato il marketing nel banner di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> (Monitoraggio e pixel), i contenuti si caricano da soli.</p>
  <?= $selectorsHelp('embeds') ?>

  <?php elseif ($key === 'search'): ?>
  <p class="help">Scrivi <code>&lt;!--strumento:ricerca--&gt;</code> dove vuoi il campo di ricerca: in una pagina o, per averlo ovunque, nel frammento dell'intestazione. Mentre si scrive compaiono i primi risultati; con Invio si apre <a href="<?= $e($url('/cerca')) ?>" target="_blank" rel="noopener">/cerca</a> con tutti i risultati, dentro intestazione e footer del sito. Senza JavaScript il campo porta comunque a /cerca.</p>
  <?php if ($searchPageClash): ?><div class="flash flash-warn">Esiste una pagina con indirizzo <code>/cerca</code>: con lo strumento acceso quell'indirizzo mostra i risultati della ricerca al posto della pagina.</div><?php endif; ?>
  <div class="field-row">
    <div><label for="r-max">Risultati veloci mostrati mentre si scrive</label><input type="number" id="r-max" name="quick_max" value="<?= (int)$c['quick_max'] ?>" min="1" max="10"></div>
    <div><label for="r-ph">Testo nel campo</label><input type="text" id="r-ph" name="placeholder" value="<?= $e((string)$c['placeholder']) ?>" maxlength="80" placeholder="Cerca nel sito…"></div>
  </div>
  <p class="help">Si cercano titolo, descrizione e testo delle pagine pubblicate (non quello di frammenti e moduli), senza distinguere maiuscole e accenti; ogni parola scritta deve comparire nella pagina, anche come inizio di una parola più lunga ("serviz" trova "servizi"). I risultati sono in ordine di pertinenza: conta di più una parola nel titolo, e una parola rara più di una comune. Restano fuori le pagine escluse dai motori di ricerca (noindex), quelle protette da password e quelle scelte qui sotto.</p>
  <div class="search-index-status">
    <?php if ($searchEngine !== null && $searchStatus !== null): ?>
    <p class="m-0"><strong>Indice di ricerca:</strong> <?= (int)$searchStatus['indexed'] ?> di <?= (int)$searchStatus['pages'] ?> pagine <span class="muted">(<?= $searchEngine === 'fts5' ? 'SQLite FTS5' : 'MySQL/MariaDB FULLTEXT' ?>)</span>. Si aggiorna da solo dopo ogni modifica al sito.</p>
    <button class="btn btn-ghost btn-sm" type="submit" formaction="<?= $e($url('/admin/tools/search/reindex')) ?>" formnovalidate>Ricostruisci l'indice</button>
    <?php else: ?>
    <p class="m-0 muted">Questo database non ha la ricerca a testo completo: la ricerca usa il motore di riserva, che funziona allo stesso modo ma legge al massimo 20 MB di pagine.</p>
    <?php endif; ?>
  </div>
  <details><summary>Pagine da non mostrare nei risultati</summary><?= $pagePicker('excluded', $c['excluded']) ?></details>
  <?= $selectorsHelp('search') ?>

  <?php elseif ($key === 'protected'): ?>
  <p class="help">Acceso, nell'editor di ogni pagina compare il riquadro <strong>Password della pagina</strong>. Chi apre una pagina protetta vede una richiesta di password (con i colori del sito, senza titolo né contenuto della pagina); con quella giusta la vede per 30 giorni su quel browser. Cambiando o togliendo la password, chi era già entrato deve rimetterla. Dopo troppi tentativi sbagliati lo stesso indirizzo deve aspettare 15 minuti. Chi è entrato nel pannello vede sempre le pagine.</p>
  <p class="help">È una protezione per contenuti riservati ma non segreti (listini, materiali per clienti, pagine in anteprima): la password è una sola per tutti quelli che la conoscono. Immagini e file caricati in Media restano raggiungibili da chi ha il loro indirizzo.</p>
  <?php if ($protectedSlugs !== []): ?><p>Pagine protette ora: <?php foreach ($protectedSlugs as $ps): ?><code>/<?= $e($ps) ?></code> <?php endforeach; ?></p><?php endif; ?>
  <?= $selectorsHelp('protected') ?>

  <?php elseif ($key === 'languages'):
    $builtIn = \Aktora\I18n\SiteText::BUILT_IN;
    $others = is_array($c['others'] ?? null) ? $c['others'] : [];
    $customNames = is_array($c['names'] ?? null) ? $c['names'] : [];
    $extraLines = [];
    foreach (array_merge([(string)$c['main']], $others) as $code) {
        if (!isset($builtIn[$code])) { $extraLines[] = $code . '=' . ($customNames[$code] ?? ''); }
    }
    $allLangs = array_values(array_unique(array_merge([(string)$c['main']], $others)));
    $homes = is_array($c['homes'] ?? null) ? $c['homes'] : [];
  ?>
  <p class="help">Per ogni lingua crea le pagine e collegale come traduzioni (editor della pagina → "È la traduzione di…"): <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> aggiunge gli <code>hreflang</code>. Scrivi <code>&lt;!--strumento:lingue--&gt;</code> dove vuoi il selettore, di solito nel frammento del menu. La radice del sito (<code>/</code>) mostra sempre la lingua principale; nei frammenti e nei moduli, "In tutto il sito" si può limitare a una lingua.</p>
  <div class="field-row">
    <div><label for="lg-main">Lingua principale</label><select id="lg-main" name="main"><?php foreach ($builtIn as $code => $nm): ?><option value="<?= $e($code) ?>" <?= $c['main'] === $code ? 'selected' : '' ?>><?= $e($nm) ?> (<?= $e($code) ?>)</option><?php endforeach; ?><?php if (!isset($builtIn[(string)$c['main']])): ?><option value="<?= $e((string)$c['main']) ?>" selected><?= $e((string)$c['main']) ?></option><?php endif; ?></select></div>
    <div><label for="lg-style">Selettore di lingua</label><select id="lg-style" name="style"><?php foreach (\Aktora\I18n\Languages::STYLES as $v => $l): ?><option value="<?= $e($v) ?>" <?= ($c['style'] ?? 'code') === $v ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></div>
  </div>
  <label>Altre lingue</label>
  <div class="inline tool-days"><?php foreach ($builtIn as $code => $nm): if ($code === (string)$c['main']) { continue; } ?><label class="check"><input type="checkbox" name="others[]" value="<?= $e($code) ?>" <?= in_array($code, $others, true) ? 'checked' : '' ?>> <?= $e($nm) ?></label><?php endforeach; ?></div>
  <label for="lg-extra">Lingue in più <span class="muted">(una per riga, codice=nome: es. <code>pt=Português</code>)</span></label>
  <textarea id="lg-extra" name="extra" rows="2" class="mono"><?= $e(implode("\n", $extraLines)) ?></textarea>
  <p class="help">Italiano, inglese, tedesco, francese e spagnolo hanno già tutti i testi per il visitatore; per le lingue in più si parte dall'inglese e si traduce qui sotto.</p>
  <?php if (count($allLangs) > 1): ?>
  <h3 class="tool-sub">Home di ogni lingua</h3>
  <p class="help">Il selettore porta qui quando una pagina non ha la traduzione in quella lingua. La home della lingua principale è la "Pagina iniziale" delle Impostazioni.</p>
  <div class="field-row">
    <?php foreach (array_slice($allLangs, 1) as $code): ?>
    <div><label for="lg-home-<?= $e($code) ?>">Home in <?= $e($builtIn[$code] ?? ($customNames[$code] ?? $code)) ?></label><select id="lg-home-<?= $e($code) ?>" name="homes[<?= $e($code) ?>]"><option value="0">— nessuna (la lingua sparisce dal selettore dove manca la traduzione) —</option><?php foreach ($pages as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)($homes[$code] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= $e((string)$p['title']) ?> (/<?= $e((string)$p['slug']) ?>, <?= $e((string)($p['lang'] ?? '')) ?>)</option><?php endforeach; ?></select></div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <p class="help">I testi per il visitatore si cambiano nel riquadro <a href="#texts">Testi per il visitatore</a>, sotto, una lingua alla volta<?= $s['enabled'] ? '' : ' (compare quando lo strumento è acceso)' ?>.</p>

  <?php elseif ($key === 'links'): ?>
  <p class="help">Controlla i link delle pagine pubblicate e dei frammenti: quelli verso il sito (pagine, file in Media, ancore <code>#sezione</code>, redirect) e quelli verso altri siti. I risultati sono nella pagina <a href="<?= $e($url('/admin/links')) ?>">Link rotti</a> (menu Visibilità), dove c'è anche "Controlla ora". Una volta a settimana il controllo riparte da solo, a piccoli passi dopo le visite al pannello (oppure con <code>php bin/aktora links:check --auto</code> da un cron).</p>
  <label class="check"><input type="checkbox" name="email" value="1" <?= !empty($c['email']) ? 'checked' : '' ?>> Avvisa gli amministratori via email quando il controllo settimanale trova link rotti nuovi</label>
  <p class="help">Un link già segnalato non viene ripetuto; i link "ignorati" non vengono mai segnalati. Per i siti esterni <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> chiede solo se la pagina esiste (non scarica il contenuto) e non contatta mai indirizzi interni o riservati.<?php if ($linkState['finished_at'] !== null): ?> Ultimo controllo completo: <?= $e($time->format($linkState['finished_at'])) ?>.<?php endif; ?></p>

  <?php elseif ($key === 'reviews'): ?>
  <section class="tool-pane" data-tab-label="Collegamento a Google"><h3 class="tool-sub tool-pane-title">Collegamento a Google</h3>
  <p class="help">Scrivi <code>&lt;!--strumento:recensioni--&gt;</code> dove vuoi le recensioni, oppure con l'impaginazione: <code>&lt;!--strumento:recensioni:griglia--&gt;</code>, <code>:carosello</code>, <code>:elenco</code>, <code>:badge</code>. I dati arrivano dalla <strong>Places API (New)</strong> di Google con la tua chiave (Google Cloud, fatturazione attiva: 1.000 richieste al mese gratuite, il sito ne usa una al giorno). Google ne fornisce al massimo 5, scelte da Google.</p>
  <div class="field-row">
    <div><label for="rv-key">Chiave API di Google <?= $reviewsKeySet ? '<span class="badge badge-ok">salvata</span>' : '' ?></label><input type="password" id="rv-key" name="api_key" autocomplete="off" maxlength="100" placeholder="<?= $reviewsKeySet ? 'Lascia vuoto per non cambiarla' : 'AIza…' ?>" class="mono"></div>
    <div><label for="rv-query">Trova la tua attività</label><div class="inline"><input type="text" id="rv-query" name="query" value="<?= $e((string)($placeSearch['query'] ?? '')) ?>" maxlength="200" placeholder="Nome e città, es. Studio Rossi Torino"><button class="btn btn-ghost btn-sm" type="submit" formaction="<?= $e($url('/admin/tools/reviews/search')) ?>" formnovalidate <?= $reviewsKeySet ? '' : 'disabled title="Salva prima la chiave API"' ?>>Cerca</button></div></div>
  </div>
  <?php if ($reviewsKeySet): ?><label class="check"><input type="checkbox" name="api_key_remove" value="1"> Cancella la chiave salvata</label><?php endif; ?>
  <?php if (!empty($placeSearch['found'])): ?>
  <fieldset class="place-results"><legend>Scegli l'attività e salva</legend>
    <?php foreach ($placeSearch['found'] as $pl): ?><label class="check"><input type="radio" name="place_pick" value="<?= $e($pl['id']) ?>" data-place-name="<?= $e($pl['name']) ?>"> <span><strong><?= $e($pl['name']) ?></strong> <small class="muted"><?= $e($pl['address']) ?></small></span></label><?php endforeach; ?>
  </fieldset>
  <?php endif; ?>
  <div class="field-row">
    <div><label for="rv-place">Place ID</label><input type="text" id="rv-place" name="place_id" value="<?= $e((string)$c['place_id']) ?>" maxlength="300" class="mono" placeholder="si compila scegliendo l'attività qui sopra"></div>
    <div><label for="rv-name">Attività</label><input type="text" id="rv-name" name="place_name" value="<?= $e((string)$c['place_name']) ?>" maxlength="200" readonly></div>
  </div>
  <?php if ($reviewsData !== null): ?>
  <p class="help"><strong><?= $e($reviewsData['name']) ?></strong>: <?= $e(number_format($reviewsData['rating'], 1, ',', '')) ?> su 5, <?= (int)$reviewsData['count'] ?> recensioni (<?= count($reviewsData['reviews']) ?> ricevute). Aggiornate il <?= $e($time->format(gmdate('Y-m-d H:i:s', (int)$reviewsCache['fetched_at']))) ?>.</p>
  <?php endif; ?>
  <?php if ($reviewsCache['error'] !== ''): ?><div class="flash flash-warn">Ultimo aggiornamento non riuscito: <?= $e($reviewsCache['error']) ?></div><?php endif; ?>
  <?php if ($s['enabled'] && $reviewsKeySet && $c['place_id'] !== ''): ?><button class="btn btn-ghost btn-sm" type="submit" formaction="<?= $e($url('/admin/tools/reviews/refresh')) ?>" formnovalidate>Aggiorna ora da Google</button><?php endif; ?>
  </section>
  <section class="tool-pane" data-tab-label="Impaginazione"><h3 class="tool-sub tool-pane-title">Impaginazione</h3>
  <div class="field-row field-row-3">
    <div><label for="rv-layout">Impaginazione predefinita</label><select id="rv-layout" name="layout"><?php foreach (\Aktora\Tools\Reviews::LAYOUTS as $v => $l): ?><option value="<?= $e($v) ?>" <?= $c['layout'] === $v ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></div>
    <div><label for="rv-limit">Recensioni mostrate</label><input type="number" id="rv-limit" name="limit" value="<?= (int)$c['limit'] ?>" min="1" max="5"></div>
    <div><label for="rv-min">Solo con almeno</label><select id="rv-min" name="min_rating"><?php for ($i = 1; $i <= 5; $i++): ?><option value="<?= $i ?>" <?= (int)$c['min_rating'] === $i ? 'selected' : '' ?>><?= $i ?> stell<?= $i === 1 ? 'a' : 'e' ?></option><?php endfor; ?></select></div>
  </div>
  <p class="help">Al posto delle foto di chi ha scritto la recensione c'è l'iniziale: il browser del visitatore non contatta Google. Il logo Google e il link alla scheda sono obbligatori per le condizioni di Google; testi e voti non si possono modificare. Non aggiungere dati strutturati con queste recensioni: Google non li accetta per le recensioni della propria attività.</p>
  </section>
  <section class="tool-pane" data-tab-label="CSS avanzato"><h3 class="tool-sub tool-pane-title">CSS avanzato</h3>
  <?= $selectorsHelp('reviews', true) ?>
  </section>

  <?php elseif ($key === 'stats'): ?>
  <p class="help">Conta visite, visitatori, pagine più viste, provenienza, campagne (link con <code>utm_source</code> / <code>utm_campaign</code>), dispositivi, browser e il tempo passato sulle pagine. Niente cookie né dati nel browser del visitatore e nessun indirizzo IP salvato: le visite della stessa persona sono collegate solo all'interno della stessa giornata, con un codice anonimo che cambia ogni giorno. Per questo non serve il banner del consenso. I numeri sono nella pagina <a href="<?= $e($url('/admin/stats')) ?>">Statistiche</a> (menu Visibilità).</p>
  <div class="field-row">
    <div><label for="st-ret">Conserva i totali per</label><select id="st-ret" name="retention"><?php foreach (\Aktora\Tools\Stats::RETENTION as $m => $l): ?><option value="<?= $m ?>" <?= (int)$c['retention'] === $m ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></div>
    <div></div>
  </div>
  <label class="check"><input type="checkbox" name="email_monthly" value="1" <?= !empty($c['email_monthly']) ? 'checked' : '' ?>> Ogni mese, invia agli amministratori il rapporto del mese prima (PDF con i grafici e CSV)</label>
  <p class="help">Parte alla prima visita del sito o del pannello del nuovo mese; il primo rapporto arriva all'inizio del mese prossimo. Serve l'invio delle email configurato (Impostazioni → Email). Lo stesso PDF e lo stesso CSV si scaricano quando vuoi dalla pagina Statistiche.</p>
  <p class="help">Le singole visite (percorso e tempi, sempre anonime) restano <?= \Aktora\Tools\Stats::VISIT_DAYS ?> giorni e poi si cancellano da sole; i totali per giorno restano per il periodo scelto. Spegnendo lo strumento i dati raccolti restano finché non li azzeri. Se hai impostato una CSP per il sito, deve permettere <code>connect-src 'self'</code>.</p>
  <?php endif; ?>

  </div>
  <?php if ($previewable): ?>
  <aside class="card tool-preview" aria-label="Anteprima" data-no-dirty data-preview-url="<?= $e($url('/admin/tools/' . $key . '/preview')) ?>">
    <div class="tool-preview-head">
      <h2>Anteprima dal vivo</h2>
      <div class="seg" role="group" aria-label="Dispositivo">
        <button type="button" data-preview-device="desktop" aria-pressed="true">Computer</button>
        <button type="button" data-preview-device="phone" aria-pressed="false">Telefono</button>
      </div>
    </div>
    <label for="preview-page" class="sr-only">Pagina mostrata nell'anteprima</label>
    <select id="preview-page" name="preview_page">
      <?php foreach ($pages as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (string)$p['slug'] === $homeSlug ? 'selected' : '' ?>><?= $e((string)$p['title']) ?> (/<?= $e((string)$p['slug'] === $homeSlug ? '' : (string)$p['slug']) ?>)<?= ($p['status'] ?? '') !== 'published' ? ' · bozza' : '' ?></option><?php endforeach; ?>
    </select>
    <div class="tool-preview-frame"><iframe name="tool-preview-<?= $e($key) ?>" title="Anteprima della pagina con le impostazioni non salvate" sandbox="allow-scripts"></iframe></div>
    <p class="help">Si aggiorna mentre modifichi, prima di salvare. <?= $key === 'contact' ? 'Qui i pulsanti si vedono sempre, anche fuori dai giorni e dagli orari scelti e nelle pagine escluse.' : 'Qui l\'avviso si vede sempre, anche fuori dalle date scelte e nelle pagine non scelte, e il popup compare subito.' ?></p>
  </aside>
  <?php endif; ?>
  </div>

  <div class="tool-savebar">
    <span class="tool-dirty" hidden>Modifiche non salvate</span>
    <a class="btn btn-ghost" href="<?= $e($url('/admin/tools')) ?>">Torna agli strumenti</a>
    <button class="btn" type="submit">Salva</button>
  </div>
</form>
<?php if ($key === 'languages' && $s['enabled']):
    $langNames = $siteLanguages; $allTexts = $languageTexts; ?>
<div class="card tool-body tool-texts" id="texts">
  <h2>Testi per il visitatore</h2>
  <p class="help">Le frasi che <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> scrive nelle pagine (ricerca, moduli, banner dei cookie, pagina protetta, pulsanti, date…). Lascia vuoto per usare quella pronta, mostrata in grigio. I segnaposto tra graffe (<code>{n}</code>, <code>{q}</code>…) vanno lasciati. I testi scritti nelle schede degli altri strumenti (titolo dell'indice, testo dei video…) valgono per la lingua principale.</p>
  <?php foreach ($langNames as $code => $langName): ?>
  <form method="post" action="<?= $e($url('/admin/tools/languages/texts/' . $code)) ?>" class="lang-texts-form" id="texts-<?= $e($code) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <details class="lang-texts"><summary>Testi in <?= $e($langName) ?> <span class="muted">(<?= count($allTexts[$code] ?? []) ?> modificati)</span></summary>
      <div class="lang-texts-grid">
      <?php foreach (\Aktora\I18n\SiteText::TEXTS as $tk => $_): $mine = (string)($allTexts[$code][$tk] ?? ''); ?>
        <label for="lt-<?= $e($code . '-' . $tk) ?>" class="mono"><?= $e($tk) ?></label>
        <input type="text" id="lt-<?= $e($code . '-' . $tk) ?>" name="texts[<?= $e($tk) ?>]" value="<?= $e($mine) ?>" placeholder="<?= $e(\Aktora\I18n\SiteText::builtIn($tk, $code)) ?>" maxlength="600">
      <?php endforeach; ?>
      </div>
      <div class="actions"><button class="btn btn-sm" type="submit">Salva i testi in <?= $e($langName) ?></button></div>
    </details>
  </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
