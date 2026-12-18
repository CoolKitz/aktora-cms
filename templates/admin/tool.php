<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $name = \Aktora\Tools\Catalog::name($key); $description = \Aktora\Tools\Catalog::description($key); $group = \Aktora\Tools\Catalog::group($group);
$title = $t('{name} · Strumenti', ['name' => $name]); $currentPath = '/admin/tools'; ob_start();
use Aktora\Tools\Tools;
/** @var string $key @var array{enabled: bool, config: array<string,mixed>} $s */
$c = $s['config'];
$pagePicker = static function (string $name, array $selected) use ($pages, $e, $t): string {
    if ($pages === []) {
        return '<p class="muted">' . $e($t('Non ci sono ancora pagine.')) . '</p>';
    }
    $out = '<div class="page-picker">';
    foreach ($pages as $p) {
        $out .= '<label class="check"><input type="checkbox" name="' . $e($name) . '[]" value="' . (int)$p['id'] . '"' . (in_array((int)$p['id'], $selected, true) ? ' checked' : '') . '> <span>'
            . $e((string)$p['title']) . ' <small class="mono">/' . $e((string)$p['slug']) . '</small></span></label>';
    }
    return $out . '</div>';
};
$color = static function (string $name, string $id, string $label, string $value, string $placeholder, string $default = '#000000') use ($e, $t): string {
    return '<div><label for="' . $e($id) . '">' . $e($label) . '</label><div class="inline"><input type="color" value="' . $e($value !== '' ? $value : $default) . '" data-color-for="' . $e($id) . '" aria-label="' . $e($t('Scegli: {label}', ['label' => $label])) . '">'
        . '<input type="text" id="' . $e($id) . '" name="' . $e($name) . '" value="' . $e($value) . '" placeholder="' . $e($placeholder) . '" maxlength="7" pattern="#[0-9a-fA-F]{6}" class="mono"></div></div>';
};
$selectorsHelp = static function (string $key, bool $open = false) use ($e, $t, $th): string {
    $rows = Tools::selectors()[$key] ?? [];
    if ($rows === []) {
        return '';
    }
    $out = '<details class="tool-css"' . ($open ? ' open' : '') . '><summary>' . $e($t('Personalizzare con il CSS')) . '</summary><p class="help">' . $th('Per cambiare quello che le opzioni non coprono, scrivi le regole in {b}Stile del sito → CSS globale{/b} usando questi identificativi (restano gli stessi nelle prossime versioni).', ['b' => '<strong>', '/b' => '</strong>']) . '</p><table><tbody>';
    foreach ($rows as [$sel, $what]) {
        $out .= '<tr><td class="mono nowrap">' . $e($sel) . '</td><td>' . $e($what) . '</td></tr>';
    }
    return $out . '</tbody></table></details>';
};
?>
<nav class="crumbs" aria-label="<?= $e($t('Percorso')) ?>"><a href="<?= $e($url('/admin/tools')) ?>"><?= $e($t('Strumenti')) ?></a> <span aria-hidden="true">›</span> <span><?= $e($group) ?></span> <span aria-hidden="true">›</span> <span aria-current="page"><?= $e($name) ?></span></nav>
<?php if ($maintenanceActive && $key === 'maintenance'): ?><div class="flash flash-warn"><?= $th('Il sito è in {b}modalità manutenzione{/b}: i visitatori vedono la pagina di manutenzione.', ['b' => '<strong>', '/b' => '</strong>']) ?></div><?php endif; ?>

<form method="post" action="<?= $e($url('/admin/tools/' . $key)) ?>" class="tool-page<?= $s['enabled'] ? ' is-on' : '' ?>" id="<?= $e($key) ?>" data-dirty-guard>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="card tool-hero">
    <span class="tool-icon" aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="<?= $e($icon) ?>"/></svg></span>
    <div class="tool-hero-text">
      <h1><?= $e($name) ?> <span class="badge"><?= $e($group) ?></span></h1>
      <p class="muted"><?= $e($description) ?></p>
    </div>
    <div class="tool-hero-side">
      <span class="tool-state tool-state-<?= $e($statusTone) ?>"><?= $e($statusTone === 'off' ? $t('Spento') : $statusText) ?></span>
      <label class="switch"><input type="checkbox" name="enabled" value="1" <?= $s['enabled'] ? 'checked' : '' ?>><span><?= $e($t('Acceso')) ?></span></label>
    </div>
  </div>
  <?php if ($errors !== []): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

  <?php $previewable = in_array($key, Tools::PREVIEWABLE, true); ?>
  <div class="tool-layout<?= $previewable ? ' has-preview' : '' ?>">
  <div class="card tool-body">
  <?php if ($key === 'duplicate'): ?>
  <p class="help"><?= $e($t('Nessuna impostazione: acceso, compare "Duplica" nell\'elenco delle pagine e nell\'editor. La copia nasce in bozza con "(copia)" nel titolo e indirizzo "…-copia".')) ?></p>

  <?php elseif ($key === 'maintenance'): ?>
  <div class="field-row">
    <div><label for="m-title"><?= $e($t('Titolo')) ?></label><input type="text" id="m-title" name="title" value="<?= $e((string)$c['title']) ?>" maxlength="120" placeholder="<?= $e($siteText('maintenance.title')) ?>"></div>
    <div><label for="m-until"><?= $e($t('Fine prevista (facoltativa)')) ?></label><input type="datetime-local" id="m-until" name="until" value="<?= $e($time->input((string)$c['until'])) ?>"></div>
  </div>
  <label for="m-message"><?= $e($t('Messaggio')) ?></label>
  <textarea id="m-message" name="message" rows="3" maxlength="2000" placeholder="<?= $e($siteText('maintenance.message')) ?>"><?= $e((string)$c['message']) ?></textarea>
  <label for="m-page"><?= $e($t('Oppure mostra una pagina del sito')) ?></label>
  <select id="m-page" name="page_id">
    <option value="0"><?= $e($t('— no, usa titolo e messaggio qui sopra —')) ?></option>
    <?php foreach ($pages as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$c['page_id'] === (int)$p['id'] ? 'selected' : '' ?>><?= $e((string)$p['title']) ?> (/<?= $e((string)$p['slug']) ?>)</option><?php endforeach; ?>
  </select>
  <p class="help"><?= $e($t('La pagina scelta (anche in bozza) viene mostrata al posto di tutte le altre; disegnala come vuoi. Alla data di fine il sito torna visibile da solo. Chi è entrato nel pannello vede sempre il sito normale. I motori di ricerca ricevono "503, torna più tardi", che non danneggia il posizionamento.')) ?></p>
  <?= $selectorsHelp('maintenance') ?>

  <?php elseif ($key === 'contact'): ?>
  <section class="tool-pane" data-tab-label="<?= $e($t('Contatti')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('Contatti')) ?></h3>
  <div class="field-row">
    <div><label for="c-wa">WhatsApp</label><input type="text" id="c-wa" name="whatsapp" value="<?= $c['whatsapp'] !== '' ? $e('+' . $c['whatsapp']) : '' ?>" maxlength="20" placeholder="+39 340 1234567"></div>
    <div><label for="c-msg"><?= $e($t('Messaggio precompilato (facoltativo)')) ?></label><input type="text" id="c-msg" name="message" value="<?= $e((string)$c['message']) ?>" maxlength="300" placeholder="<?= $e($t('Buongiorno, vorrei informazioni su…')) ?>"></div>
  </div>
  <div class="field-row">
    <div><label for="c-tel"><?= $e($t('Telefono')) ?></label><input type="text" id="c-tel" name="phone" value="<?= $e((string)$c['phone']) ?>" maxlength="25" placeholder="+39 011 1234567"></div>
    <div><label for="c-mail"><?= $e($t('Email')) ?></label><input type="email" id="c-mail" name="email" value="<?= $e((string)$c['email']) ?>" maxlength="191"></div>
  </div>
  <p class="help"><?= $e($t('Compila solo i canali che vuoi mostrare: un pulsante tondo per ciascuno.')) ?></p>
  <div class="field-row">
    <div><label for="c-pos"><?= $e($t('Posizione')) ?></label><select id="c-pos" name="position"><option value="right"><?= $e($t('In basso a destra')) ?></option><option value="left" <?= $c['position'] === 'left' ? 'selected' : '' ?>><?= $e($t('In basso a sinistra')) ?></option></select></div>
    <div><label for="c-after"><?= $e($t('Fuori orario')) ?></label><select id="c-after" name="after_hours"><option value="hide"><?= $e($t('Nascondi i pulsanti')) ?></option><option value="email" <?= $c['after_hours'] === 'email' ? 'selected' : '' ?>><?= $e($t('Mostra solo l\'email')) ?></option></select></div>
  </div>
  </section>
  <section class="tool-pane" data-tab-label="<?= $e($t('Orari')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('Orari')) ?></h3>
  <label><?= $e($t('Giorni (nessuno spuntato = tutti i giorni)')) ?></label>
  <div class="inline tool-days"><?php $dayLabels = [1 => $t('lun'), 2 => $t('mar'), 3 => $t('mer'), 4 => $t('gio'), 5 => $t('ven'), 6 => $t('sab'), 7 => $t('dom')]; foreach (Tools::DAYS as $n => $d): ?><label class="check"><input type="checkbox" name="days[]" value="<?= $n ?>" <?= in_array($n, $c['days'], true) ? 'checked' : '' ?>> <?= $e($dayLabels[$n] ?? $d) ?></label><?php endforeach; ?></div>
  <div class="field-row">
    <div><label for="c-from"><?= $e($t('Dalle (vuoto = sempre)')) ?></label><input type="time" id="c-from" name="from" value="<?= $e((string)$c['from']) ?>"></div>
    <div><label for="c-to"><?= $e($t('Alle')) ?></label><input type="time" id="c-to" name="to" value="<?= $e((string)$c['to']) ?>"></div>
  </div>
  <p class="help"><?= $e($t('Gli orari seguono il fuso orario del sito ({zone}), non quello del visitatore. Colore: il primario dello Stile del sito (WhatsApp resta verde).', ['zone' => $time->zoneName()])) ?></p>
  </section>
  <section class="tool-pane" data-tab-label="<?= $e($t('Pagine')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('Pagine')) ?></h3>
  <p class="help"><?= $e($t('Spunta le pagine in cui i pulsanti non devono comparire (es. la pagina dei contatti o quella di ringraziamento).')) ?></p>
  <?= $pagePicker('excluded', $c['excluded']) ?>
  </section>
  <section class="tool-pane" data-tab-label="<?= $e($t('Aspetto')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('Aspetto')) ?></h3>
  <div class="tool-colors">
    <?= $color('color_wa', 'c-cwa', $t('Colore WhatsApp'), (string)$c['color_wa'], $t('verde WhatsApp'), '#25d366') ?>
    <?= $color('color_tel', 'c-ctel', $t('Colore telefono (e pulsante unico)'), (string)$c['color_tel'], $t('colore primario'), $primary) ?>
    <?= $color('color_mail', 'c-cmail', $t('Colore email'), (string)$c['color_mail'], $t('colore primario'), $primary) ?>
    <?= $color('color_icon', 'c-cicon', $t('Colore di icone e testi'), (string)$c['color_icon'], $t('bianco'), '#ffffff') ?>
  </div>
  <p class="help"><?= $e($t('Lascia vuoto un colore per usare quello predefinito.')) ?></p>
  <div class="field-row">
    <div><label for="c-size"><?= $e($t('Dimensione')) ?></label><select id="c-size" name="size"><?php foreach (['small' => $t('Piccoli'), 'medium' => $t('Medi'), 'large' => $t('Grandi')] as $v => $l): ?><option value="<?= $v ?>" <?= $c['size'] === $v ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></div>
    <div><label for="c-shape"><?= $e($t('Forma')) ?></label><select id="c-shape" name="shape"><option value="round"><?= $e($t('Tondi')) ?></option><option value="rounded" <?= $c['shape'] === 'rounded' ? 'selected' : '' ?>><?= $e($t('Quadrati con angoli arrotondati')) ?></option></select></div>
  </div>
  <div class="tool-colors">
    <div><label for="c-lwa"><?= $e($t('Etichetta WhatsApp')) ?></label><input type="text" id="c-lwa" name="label_wa" value="<?= $e((string)$c['label_wa']) ?>" maxlength="40" placeholder="<?= $e($t('es. Scrivici')) ?>"></div>
    <div><label for="c-ltel"><?= $e($t('Etichetta telefono')) ?></label><input type="text" id="c-ltel" name="label_tel" value="<?= $e((string)$c['label_tel']) ?>" maxlength="40" placeholder="<?= $e($t('es. Chiamaci')) ?>"></div>
    <div><label for="c-lmail"><?= $e($t('Etichetta email')) ?></label><input type="text" id="c-lmail" name="label_mail" value="<?= $e((string)$c['label_mail']) ?>" maxlength="40" placeholder="<?= $e($t('es. Email')) ?>"></div>
  </div>
  <p class="help"><?= $e($t('Con un\'etichetta il pulsante mostra anche il testo accanto all\'icona; vuota, solo l\'icona.')) ?></p>
  <label class="check"><input type="checkbox" name="grouped" value="1" <?= $c['grouped'] ? 'checked' : '' ?>> <?= $e($t('Un solo pulsante che, cliccato, mostra i canali')) ?></label>
  <div class="field-row">
    <div><label for="c-glabel"><?= $e($t('Etichetta del pulsante unico')) ?></label><input type="text" id="c-glabel" name="group_label" value="<?= $e((string)$c['group_label']) ?>" maxlength="40" placeholder="<?= $e($t('es. Contattaci (vuoto: solo icona)')) ?>"></div>
    <div class="field-row">
      <div><label for="c-ox"><?= $e($t('Distanza dal lato (px)')) ?></label><input type="number" id="c-ox" name="offset_x" value="<?= (int)$c['offset_x'] ?>" min="0" max="200"></div>
      <div><label for="c-oy"><?= $e($t('Distanza dal fondo (px)')) ?></label><input type="number" id="c-oy" name="offset_y" value="<?= (int)$c['offset_y'] ?>" min="0" max="200"></div>
    </div>
  </div>
  <p class="help"><?= $e($t('Aumenta le distanze se nell\'angolo c\'è già qualcos\'altro (es. il pulsante "Preferenze cookie" o una chat).')) ?></p>
  </section>
  <section class="tool-pane" data-tab-label="<?= $e($t('CSS avanzato')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('CSS avanzato')) ?></h3>
  <?= $selectorsHelp('contact', true) ?>
  </section>

  <?php elseif ($key === 'notice'): ?>
  <section class="tool-pane" data-tab-label="<?= $e($t('Contenuto')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('Contenuto')) ?></h3>
  <label for="n-text"><?= $e($t('Testo dell\'avviso')) ?></label>
  <input type="text" id="n-text" name="text" value="<?= $e((string)$c['text']) ?>" maxlength="300" placeholder="<?= $e($t('Chiusi per ferie dal 10 al 24 agosto')) ?>">
  <div class="field-row">
    <div><label for="n-link"><?= $e($t('Link (facoltativo)')) ?></label><input type="text" id="n-link" name="link" value="<?= $e((string)$c['link']) ?>" maxlength="300" placeholder="<?= $e($t('/contatti oppure https://…')) ?>" class="mono"></div>
    <div><label for="n-label"><?= $e($t('Testo del link')) ?></label><input type="text" id="n-label" name="link_label" value="<?= $e((string)$c['link_label']) ?>" maxlength="60" placeholder="<?= $e($siteText('notice.more')) ?>"></div>
  </div>
  <div class="field-row">
    <div><label for="n-mode"><?= $e($t('Forma')) ?></label><select id="n-mode" name="mode"><option value="bar"><?= $e($t('Barra in cima alla pagina')) ?></option><option value="popup" <?= $c['mode'] === 'popup' ? 'selected' : '' ?>><?= $e($t('Finestra al centro (popup)')) ?></option></select></div>
    <div><label for="n-title"><?= $e($t('Titolo (solo popup)')) ?></label><input type="text" id="n-title" name="title" value="<?= $e((string)$c['title']) ?>" maxlength="120" placeholder="<?= $e($t('es. Avviso importante')) ?>"></div>
  </div>
  </section>
  <section class="tool-pane" data-tab-label="<?= $e($t('Quando e dove')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('Quando e dove')) ?></h3>
  <div class="field-row">
    <div><label for="n-pages"><?= $e($t('Dove')) ?></label><select id="n-pages" name="pages"><option value="all"><?= $e($t('In tutto il sito')) ?></option><option value="selected" <?= $c['pages'] === 'selected' ? 'selected' : '' ?>><?= $e($t('Solo nelle pagine scelte qui sotto')) ?></option></select></div>
    <div></div>
  </div>
  <div class="field-row">
    <div><label for="n-start"><?= $e($t('Dal (facoltativo)')) ?></label><input type="datetime-local" id="n-start" name="start" value="<?= $e($time->input((string)$c['start'])) ?>"></div>
    <div><label for="n-end"><?= $e($t('Al (facoltativo)')) ?></label><input type="datetime-local" id="n-end" name="end" value="<?= $e($time->input((string)$c['end'])) ?>"></div>
  </div>
  <label class="check"><input type="checkbox" name="dismissible" value="1" <?= $c['dismissible'] ? 'checked' : '' ?>> <?= $e($t('Il visitatore può chiuderlo e non rivederlo (finché non cambi il testo)')) ?></label>
  <p class="help"><?= $e($t('La barra usa il colore primario dello Stile del sito. Il popup si chiude sempre; senza la casella qui sopra ricompare alla visita successiva.')) ?></p>
  <details><summary><?= $e($t('Pagine scelte')) ?></summary><?= $pagePicker('page_ids', $c['page_ids']) ?></details>
  </section>
  <section class="tool-pane" data-tab-label="<?= $e($t('Aspetto')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('Aspetto')) ?></h3>
  <div class="field-row">
    <div><label for="n-lstyle"><?= $e($t('Link mostrato come')) ?></label><select id="n-lstyle" name="link_style"><option value="link"><?= $e($t('Link nel testo')) ?></option><option value="button" <?= $c['link_style'] === 'button' ? 'selected' : '' ?>><?= $e($t('Pulsante')) ?></option></select></div>
    <div></div>
  </div>
  <div class="tool-colors">
    <?= $color('bg', 'n-bg', $t('Colore di sfondo'), (string)$c['bg'], $t('primario (barra) / bianco (popup)'), $c['mode'] === 'popup' ? '#ffffff' : $primary) ?>
    <?= $color('fg', 'n-fg', $t('Colore del testo'), (string)$c['fg'], $t('bianco (barra) / scuro (popup)'), $c['mode'] === 'popup' ? '#1d1d1f' : '#ffffff') ?>
  </div>
  <div class="field-row">
    <div><label for="n-align"><?= $e($t('Allineamento del testo')) ?></label><select id="n-align" name="align"><option value="center"><?= $e($t('Centrato')) ?></option><option value="left" <?= $c['align'] === 'left' ? 'selected' : '' ?>><?= $e($t('A sinistra')) ?></option></select></div>
    <div><label for="n-delay"><?= $e($t('Popup: mostra dopo (secondi)')) ?></label><input type="number" id="n-delay" name="delay" value="<?= (int)$c['delay'] ?>" min="0" max="120"></div>
  </div>
  <label class="check"><input type="checkbox" name="sticky" value="1" <?= $c['sticky'] ? 'checked' : '' ?>> <?= $e($t('Barra: resta in cima mentre si scorre la pagina')) ?></label>
  </section>
  <section class="tool-pane" data-tab-label="<?= $e($t('CSS avanzato')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('CSS avanzato')) ?></h3>
  <?= $selectorsHelp('notice', true) ?>
  </section>

  <?php elseif ($key === 'toc'): ?>
  <p class="help"><?= $th('Scrivi {tag} nell\'HTML della pagina, nel punto in cui vuoi l\'indice. I titoli ricevono un\'ancora da soli; l\'indice compare solo se la pagina ha almeno un titolo.', ['tag' => '<code>&lt;!--strumento:indice--&gt;</code>']) ?></p>
  <div class="field-row">
    <div><label for="t-title"><?= $e($t('Titolo dell\'indice')) ?></label><input type="text" id="t-title" name="title" value="<?= $e((string)$c['title']) ?>" maxlength="60" placeholder="<?= $e($siteText('toc.title')) ?>"></div>
    <div><label for="t-levels"><?= $e($t('Titoli inclusi')) ?></label><select id="t-levels" name="levels"><option value="h2"><?= $e($t('Solo H2')) ?></option><option value="h2h3" <?= $c['levels'] === 'h2h3' ? 'selected' : '' ?>><?= $e($t('H2 e H3')) ?></option></select></div>
  </div>
  <label class="check"><input type="checkbox" name="collapsible" value="1" <?= $c['collapsible'] ? 'checked' : '' ?>> <?= $e($t('Si può chiudere con un clic sul titolo')) ?></label>
  <label class="check"><input type="checkbox" name="numbered" value="1" <?= $c['numbered'] ? 'checked' : '' ?>> <?= $e($t('Voci numerate')) ?></label>
  <?= $selectorsHelp('toc') ?>

  <?php elseif ($key === 'gallery'): ?>
  <p class="help"><?= $th('Nell\'HTML della pagina metti le immagini (caricate in Media) dentro un contenitore con {attr}. Il testo alternativo diventa la didascalia; un link attorno all\'immagine apre la versione più grande.', ['attr' => '<code>data-aktora-galleria</code>']) ?></p>
  <pre class="json-preview tool-example">&lt;div data-aktora-galleria&gt;
  &lt;img src="/media/12/foto-1.jpg" alt="La sala"&gt;
  &lt;img src="/media/13/foto-2.jpg" alt="Il giardino"&gt;
  &lt;a href="/media/15/foto-3-grande.jpg"&gt;&lt;img src="/media/14/foto-3.jpg" alt="La terrazza"&gt;&lt;/a&gt;
&lt;/div&gt;</pre>
  <div class="tool-colors">
    <div><label for="g-cols"><?= $e($t('Colonne')) ?></label><input type="number" id="g-cols" name="columns" value="<?= (int)$c['columns'] ?>" min="1" max="6"></div>
    <div><label for="g-gap"><?= $e($t('Spazio tra le immagini (px)')) ?></label><input type="number" id="g-gap" name="gap" value="<?= (int)$c['gap'] ?>" min="0" max="48"></div>
  </div>
  <p class="help"><?= $e($t('Sul telefono le colonne scendono a 2.')) ?></p>
  <label class="check"><input type="checkbox" name="rounded" value="1" <?= $c['rounded'] ? 'checked' : '' ?>> <?= $e($t('Angoli arrotondati')) ?></label>
  <label class="check"><input type="checkbox" name="captions" value="1" <?= $c['captions'] ? 'checked' : '' ?>> <?= $e($t('Didascalia a schermo intero (dal testo alternativo)')) ?></label>
  <?= $selectorsHelp('gallery') ?>

  <?php elseif ($key === 'slider'): ?>
  <p class="help"><?= $th('Nell\'HTML della pagina metti le slide dentro un contenitore con {attr}: ogni elemento direttamente dentro (un\'immagine, un blocco di testo) è una slide. Con {autoplay} quel carosello scorre ogni 5 secondi, qualunque sia l\'impostazione qui sotto.', ['attr' => '<code>data-aktora-slider</code>', 'autoplay' => '<code>data-autoplay="5"</code>']) ?></p>
  <pre class="json-preview tool-example">&lt;div data-aktora-slider&gt;
  &lt;img src="/media/12/slide-1.jpg" alt="Prima slide"&gt;
  &lt;img src="/media/13/slide-2.jpg" alt="Seconda slide"&gt;
  &lt;div class="mia-slide"&gt;&lt;h2&gt;Anche testo&lt;/h2&gt;&lt;p&gt;…&lt;/p&gt;&lt;/div&gt;
&lt;/div&gt;</pre>
  <div class="tool-colors">
    <div><label for="s-auto"><?= $e($t('Scorrimento automatico (secondi, 0 = no)')) ?></label><input type="number" id="s-auto" name="autoplay" value="<?= (int)$c['autoplay'] ?>" min="0" max="30"></div>
  </div>
  <label class="check"><input type="checkbox" name="arrows" value="1" <?= $c['arrows'] ? 'checked' : '' ?>> <?= $e($t('Frecce')) ?></label>
  <label class="check"><input type="checkbox" name="dots" value="1" <?= $c['dots'] ? 'checked' : '' ?>> <?= $e($t('Punti')) ?></label>
  <p class="help"><?= $e($t('Lo scorrimento automatico si ferma quando il mouse è sopra o il carosello ha il focus, e non parte per chi ha chiesto al sistema di ridurre le animazioni. Si scorre anche col dito.')) ?></p>
  <?= $selectorsHelp('slider') ?>

  <?php elseif ($key === 'embeds'): ?>
  <p class="help"><?= $e($t('Incolla normalmente nelle pagine il codice di incorporamento (iframe) di YouTube, Vimeo o Google Maps: al visitatore {brand} mostra un riquadro con "Carica il video" / "Mostra la mappa", e solo dopo il clic il servizio riceve la richiesta. YouTube viene caricato dal dominio senza cookie (youtube-nocookie.com).', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <label><?= $e($t('Servizi da trattenere')) ?></label>
  <div class="inline tool-days"><?php foreach (Tools::PROVIDERS as $prov => [$plabel]): ?><label class="check"><input type="checkbox" name="<?= $e($prov) ?>" value="1" <?= !empty($c[$prov]) ? 'checked' : '' ?>> <?= $e($plabel) ?></label><?php endforeach; ?></div>
  <label for="e-text"><?= $e($t('Testo nel riquadro (facoltativo)')) ?></label>
  <input type="text" id="e-text" name="text" value="<?= $e((string)$c['text']) ?>" maxlength="300" placeholder="<?= $e($siteText('embed.video_text', ['p' => 'YouTube'])) ?>">
  <label class="check"><input type="checkbox" name="remember" value="1" <?= $c['remember'] ? 'checked' : '' ?>> <?= $e($t('Offri "Carica sempre i contenuti di …" (scelta ricordata nel browser del visitatore)')) ?></label>
  <p class="help"><?= $e($t('Se il visitatore ha accettato il marketing nel banner di {brand} (Monitoraggio e pixel), i contenuti si caricano da soli.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <?= $selectorsHelp('embeds') ?>

  <?php elseif ($key === 'search'): ?>
  <p class="help"><?= $th('Scrivi {tag} dove vuoi il campo di ricerca: in una pagina o, per averlo ovunque, nel frammento dell\'intestazione. Mentre si scrive compaiono i primi risultati; con Invio si apre {a}/cerca{/a} con tutti i risultati, dentro intestazione e footer del sito. Senza JavaScript il campo porta comunque a /cerca.', ['tag' => '<code>&lt;!--strumento:ricerca--&gt;</code>', 'a' => '<a href="' . $e($url('/cerca')) . '" target="_blank" rel="noopener">', '/a' => '</a>']) ?></p>
  <?php if ($searchPageClash): ?><div class="flash flash-warn"><?= $th('Esiste una pagina con indirizzo {path}: con lo strumento acceso quell\'indirizzo mostra i risultati della ricerca al posto della pagina.', ['path' => '<code>/cerca</code>']) ?></div><?php endif; ?>
  <div class="field-row">
    <div><label for="r-max"><?= $e($t('Risultati veloci mostrati mentre si scrive')) ?></label><input type="number" id="r-max" name="quick_max" value="<?= (int)$c['quick_max'] ?>" min="1" max="10"></div>
    <div><label for="r-ph"><?= $e($t('Testo nel campo')) ?></label><input type="text" id="r-ph" name="placeholder" value="<?= $e((string)$c['placeholder']) ?>" maxlength="80" placeholder="<?= $e($siteText('search.placeholder')) ?>"></div>
  </div>
  <p class="help"><?= $e($t('Si cercano titolo, descrizione e testo delle pagine pubblicate (non quello di frammenti e moduli), senza distinguere maiuscole e accenti; ogni parola scritta deve comparire nella pagina, anche come inizio di una parola più lunga ("serviz" trova "servizi"). I risultati sono in ordine di pertinenza: conta di più una parola nel titolo, e una parola rara più di una comune. Restano fuori le pagine escluse dai motori di ricerca (noindex), quelle protette da password e quelle scelte qui sotto.')) ?></p>
  <div class="search-index-status">
    <?php if ($searchEngine !== null && $searchStatus !== null): ?>
    <p class="m-0"><?= $th('{b}Indice di ricerca:{/b} {indexed} di {pages} pagine {engine}. Si aggiorna da solo dopo ogni modifica al sito.', ['b' => '<strong>', '/b' => '</strong>', 'indexed' => (string)(int)$searchStatus['indexed'], 'pages' => (string)(int)$searchStatus['pages'], 'engine' => '<span class="muted">(' . ($searchEngine === 'fts5' ? 'SQLite FTS5' : 'MySQL/MariaDB FULLTEXT') . ')</span>']) ?></p>
    <button class="btn btn-ghost btn-sm" type="submit" formaction="<?= $e($url('/admin/tools/search/reindex')) ?>" formnovalidate><?= $e($t('Ricostruisci l\'indice')) ?></button>
    <?php else: ?>
    <p class="m-0 muted"><?= $e($t('Questo database non ha la ricerca a testo completo: la ricerca usa il motore di riserva, che funziona allo stesso modo ma legge al massimo 20 MB di pagine.')) ?></p>
    <?php endif; ?>
  </div>
  <details><summary><?= $e($t('Pagine da non mostrare nei risultati')) ?></summary><?= $pagePicker('excluded', $c['excluded']) ?></details>
  <?= $selectorsHelp('search') ?>

  <?php elseif ($key === 'protected'): ?>
  <p class="help"><?= $th('Acceso, nell\'editor di ogni pagina compare il riquadro {b}Password della pagina{/b}. Chi apre una pagina protetta vede una richiesta di password (con i colori del sito, senza titolo né contenuto della pagina); con quella giusta la vede per 30 giorni su quel browser. Cambiando o togliendo la password, chi era già entrato deve rimetterla. Dopo troppi tentativi sbagliati lo stesso indirizzo deve aspettare 15 minuti. Chi è entrato nel pannello vede sempre le pagine.', ['b' => '<strong>', '/b' => '</strong>']) ?></p>
  <p class="help"><?= $e($t('È una protezione per contenuti riservati ma non segreti (listini, materiali per clienti, pagine in anteprima): la password è una sola per tutti quelli che la conoscono. Immagini e file caricati in Media restano raggiungibili da chi ha il loro indirizzo.')) ?></p>
  <?php if ($protectedSlugs !== []): ?><p><?= $e($t('Pagine protette ora:')) ?> <?php foreach ($protectedSlugs as $ps): ?><code>/<?= $e($ps) ?></code> <?php endforeach; ?></p><?php endif; ?>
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
  <p class="help"><?= $th('Per ogni lingua crea le pagine e collegale come traduzioni (editor della pagina → "È la traduzione di…"): {brand} aggiunge gli {hreflang}. Scrivi {tag} dove vuoi il selettore, di solito nel frammento del menu. La radice del sito ({root}) mostra sempre la lingua principale; nei frammenti e nei moduli, "In tutto il sito" si può limitare a una lingua.', ['brand' => $e(\Aktora\Core\Brand::NAME), 'hreflang' => '<code>hreflang</code>', 'tag' => '<code>&lt;!--strumento:lingue--&gt;</code>', 'root' => '<code>/</code>']) ?></p>
  <div class="field-row">
    <div><label for="lg-main"><?= $e($t('Lingua principale')) ?></label><select id="lg-main" name="main"><?php foreach ($builtIn as $code => $nm): ?><option value="<?= $e($code) ?>" <?= $c['main'] === $code ? 'selected' : '' ?>><?= $e($nm) ?> (<?= $e($code) ?>)</option><?php endforeach; ?><?php if (!isset($builtIn[(string)$c['main']])): ?><option value="<?= $e((string)$c['main']) ?>" selected><?= $e((string)$c['main']) ?></option><?php endif; ?></select></div>
    <div><label for="lg-style"><?= $e($t('Selettore di lingua')) ?></label><select id="lg-style" name="style"><?php $styleLabels = ['code' => $t('Sigla (IT · EN)'), 'name' => $t('Nome della lingua (Italiano · English)'), 'select' => $t('Menu a tendina')]; foreach (\Aktora\I18n\Languages::STYLES as $v => $l): ?><option value="<?= $e($v) ?>" <?= ($c['style'] ?? 'code') === $v ? 'selected' : '' ?>><?= $e($styleLabels[$v] ?? $l) ?></option><?php endforeach; ?></select></div>
  </div>
  <label><?= $e($t('Altre lingue')) ?></label>
  <div class="inline tool-days"><?php foreach ($builtIn as $code => $nm): if ($code === (string)$c['main']) { continue; } ?><label class="check"><input type="checkbox" name="others[]" value="<?= $e($code) ?>" <?= in_array($code, $others, true) ? 'checked' : '' ?>> <?= $e($nm) ?></label><?php endforeach; ?></div>
  <label for="lg-extra"><?= $e($t('Lingue in più')) ?> <span class="muted"><?= $th('(una per riga, codice=nome: es. {example})', ['example' => '<code>pt=Português</code>']) ?></span></label>
  <textarea id="lg-extra" name="extra" rows="2" class="mono"><?= $e(implode("\n", $extraLines)) ?></textarea>
  <p class="help"><?= $e($t('Italiano, inglese, tedesco, francese e spagnolo hanno già tutti i testi per il visitatore; per le lingue in più si parte dall\'inglese e si traduce qui sotto.')) ?></p>
  <?php if (count($allLangs) > 1): ?>
  <h3 class="tool-sub"><?= $e($t('Home di ogni lingua')) ?></h3>
  <p class="help"><?= $e($t('Il selettore porta qui quando una pagina non ha la traduzione in quella lingua. La home della lingua principale è la "Pagina iniziale" delle Impostazioni.')) ?></p>
  <div class="field-row">
    <?php foreach (array_slice($allLangs, 1) as $code): ?>
    <div><label for="lg-home-<?= $e($code) ?>"><?= $e($t('Home in {language}', ['language' => $builtIn[$code] ?? ($customNames[$code] ?? $code)])) ?></label><select id="lg-home-<?= $e($code) ?>" name="homes[<?= $e($code) ?>]"><option value="0"><?= $e($t('— nessuna (la lingua sparisce dal selettore dove manca la traduzione) —')) ?></option><?php foreach ($pages as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)($homes[$code] ?? 0) === (int)$p['id'] ? 'selected' : '' ?>><?= $e((string)$p['title']) ?> (/<?= $e((string)$p['slug']) ?>, <?= $e((string)($p['lang'] ?? '')) ?>)</option><?php endforeach; ?></select></div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <p class="help"><?= $s['enabled'] ? $th('I testi per il visitatore si cambiano nel riquadro {a}Testi per il visitatore{/a}, sotto, una lingua alla volta.', ['a' => '<a href="#texts">', '/a' => '</a>']) : $th('I testi per il visitatore si cambiano nel riquadro {a}Testi per il visitatore{/a}, sotto, una lingua alla volta (compare quando lo strumento è acceso).', ['a' => '<a href="#texts">', '/a' => '</a>']) ?></p>

  <?php elseif ($key === 'links'): ?>
  <p class="help"><?= $th('Controlla i link delle pagine pubblicate e dei frammenti: quelli verso il sito (pagine, file in Media, ancore {anchor}, redirect) e quelli verso altri siti. I risultati sono nella pagina {a}Link rotti{/a} (menu Visibilità), dove c\'è anche "Controlla ora". Una volta a settimana il controllo riparte da solo, a piccoli passi dopo le visite al pannello (oppure con {cmd} da un cron).', ['anchor' => '<code>#sezione</code>', 'a' => '<a href="' . $e($url('/admin/links')) . '">', '/a' => '</a>', 'cmd' => '<code>php bin/aktora links:check --auto</code>']) ?></p>
  <label class="check"><input type="checkbox" name="email" value="1" <?= !empty($c['email']) ? 'checked' : '' ?>> <?= $e($t('Avvisa gli amministratori via email quando il controllo settimanale trova link rotti nuovi')) ?></label>
  <p class="help"><?= $e($t('Un link già segnalato non viene ripetuto; i link "ignorati" non vengono mai segnalati. Per i siti esterni {brand} chiede solo se la pagina esiste (non scarica il contenuto) e non contatta mai indirizzi interni o riservati.', ['brand' => \Aktora\Core\Brand::NAME])) ?><?php if ($linkState['finished_at'] !== null): ?> <?= $e($t('Ultimo controllo completo: {date}.', ['date' => $time->format($linkState['finished_at'])])) ?><?php endif; ?></p>

  <?php elseif ($key === 'reviews'): ?>
  <section class="tool-pane" data-tab-label="<?= $e($t('Collegamento a Google')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('Collegamento a Google')) ?></h3>
  <p class="help"><?= $th('Scrivi {tag} dove vuoi le recensioni, oppure con l\'impaginazione: {layouts}. I dati arrivano dalla {b}Places API (New){/b} di Google con la tua chiave (Google Cloud, fatturazione attiva: 1.000 richieste al mese gratuite, il sito ne usa una al giorno). Google ne fornisce al massimo 5, scelte da Google.', ['tag' => '<code>&lt;!--strumento:recensioni--&gt;</code>', 'layouts' => '<code>&lt;!--strumento:recensioni:griglia--&gt;</code>, <code>:carosello</code>, <code>:elenco</code>, <code>:badge</code>', 'b' => '<strong>', '/b' => '</strong>']) ?></p>
  <div class="field-row">
    <div><label for="rv-key"><?= $e($t('Chiave API di Google')) ?> <?= $reviewsKeySet ? '<span class="badge badge-ok">' . $e($t('salvata')) . '</span>' : '' ?></label><input type="password" id="rv-key" name="api_key" autocomplete="off" maxlength="100" placeholder="<?= $e($reviewsKeySet ? $t('Lascia vuoto per non cambiarla') : 'AIza…') ?>" class="mono"></div>
    <div><label for="rv-query"><?= $e($t('Trova la tua attività')) ?></label><div class="inline"><input type="text" id="rv-query" name="query" value="<?= $e((string)($placeSearch['query'] ?? '')) ?>" maxlength="200" placeholder="<?= $e($t('Nome e città, es. Studio Rossi Torino')) ?>"><button class="btn btn-ghost btn-sm" type="submit" formaction="<?= $e($url('/admin/tools/reviews/search')) ?>" formnovalidate <?= $reviewsKeySet ? '' : 'disabled title="' . $e($t('Salva prima la chiave API')) . '"' ?>><?= $e($t('Cerca')) ?></button></div></div>
  </div>
  <?php if ($reviewsKeySet): ?><label class="check"><input type="checkbox" name="api_key_remove" value="1"> <?= $e($t('Cancella la chiave salvata')) ?></label><?php endif; ?>
  <?php if (!empty($placeSearch['found'])): ?>
  <fieldset class="place-results"><legend><?= $e($t('Scegli l\'attività e salva')) ?></legend>
    <?php foreach ($placeSearch['found'] as $pl): ?><label class="check"><input type="radio" name="place_pick" value="<?= $e($pl['id']) ?>" data-place-name="<?= $e($pl['name']) ?>"> <span><strong><?= $e($pl['name']) ?></strong> <small class="muted"><?= $e($pl['address']) ?></small></span></label><?php endforeach; ?>
  </fieldset>
  <?php endif; ?>
  <div class="field-row">
    <div><label for="rv-place">Place ID</label><input type="text" id="rv-place" name="place_id" value="<?= $e((string)$c['place_id']) ?>" maxlength="300" class="mono" placeholder="<?= $e($t('si compila scegliendo l\'attività qui sopra')) ?>"></div>
    <div><label for="rv-name"><?= $e($t('Attività')) ?></label><input type="text" id="rv-name" name="place_name" value="<?= $e((string)$c['place_name']) ?>" maxlength="200" readonly></div>
  </div>
  <?php if ($reviewsData !== null): ?>
  <p class="help"><?= $th('{name}: {rating} su 5, {count} recensioni ({received} ricevute). Aggiornate il {date}.', ['name' => '<strong>' . $e($reviewsData['name']) . '</strong>', 'rating' => $e(\Aktora\I18n\PanelText::number((float)$reviewsData['rating'], 1)), 'count' => \Aktora\I18n\PanelText::number((int)$reviewsData['count']), 'received' => (string)count($reviewsData['reviews']), 'date' => $e($time->format(gmdate('Y-m-d H:i:s', (int)$reviewsCache['fetched_at'])))]) ?></p>
  <?php endif; ?>
  <?php if ($reviewsCache['error'] !== ''): ?><div class="flash flash-warn"><?= $e($t('Ultimo aggiornamento non riuscito: {error}', ['error' => $reviewsCache['error']])) ?></div><?php endif; ?>
  <?php if ($s['enabled'] && $reviewsKeySet && $c['place_id'] !== ''): ?><button class="btn btn-ghost btn-sm" type="submit" formaction="<?= $e($url('/admin/tools/reviews/refresh')) ?>" formnovalidate><?= $e($t('Aggiorna ora da Google')) ?></button><?php endif; ?>
  </section>
  <section class="tool-pane" data-tab-label="<?= $e($t('Impaginazione')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('Impaginazione')) ?></h3>
  <div class="field-row field-row-3">
    <div><label for="rv-layout"><?= $e($t('Impaginazione predefinita')) ?></label><select id="rv-layout" name="layout"><?php $layoutLabels = ['carousel' => $t('Carosello'), 'grid' => $t('Griglia'), 'list' => $t('Elenco'), 'badge' => $t('Badge (solo voto)')]; foreach (\Aktora\Tools\Reviews::LAYOUTS as $v => $l): ?><option value="<?= $e($v) ?>" <?= $c['layout'] === $v ? 'selected' : '' ?>><?= $e($layoutLabels[$v] ?? $l) ?></option><?php endforeach; ?></select></div>
    <div><label for="rv-limit"><?= $e($t('Recensioni mostrate')) ?></label><input type="number" id="rv-limit" name="limit" value="<?= (int)$c['limit'] ?>" min="1" max="5"></div>
    <div><label for="rv-min"><?= $e($t('Solo con almeno')) ?></label><select id="rv-min" name="min_rating"><?php for ($i = 1; $i <= 5; $i++): ?><option value="<?= $i ?>" <?= (int)$c['min_rating'] === $i ? 'selected' : '' ?>><?= $e($i === 1 ? $t('1 stella') : $t('{n} stelle', ['n' => $i])) ?></option><?php endfor; ?></select></div>
  </div>
  <p class="help"><?= $e($t('Al posto delle foto di chi ha scritto la recensione c\'è l\'iniziale: il browser del visitatore non contatta Google. Il logo Google e il link alla scheda sono obbligatori per le condizioni di Google; testi e voti non si possono modificare. Non aggiungere dati strutturati con queste recensioni: Google non li accetta per le recensioni della propria attività.')) ?></p>
  </section>
  <section class="tool-pane" data-tab-label="<?= $e($t('CSS avanzato')) ?>"><h3 class="tool-sub tool-pane-title"><?= $e($t('CSS avanzato')) ?></h3>
  <?= $selectorsHelp('reviews', true) ?>
  </section>

  <?php elseif ($key === 'stats'): ?>
  <p class="help"><?= $th('Conta visite, visitatori, pagine più viste, provenienza, campagne (link con {source} / {campaign}), dispositivi, browser e il tempo passato sulle pagine. Niente cookie né dati nel browser del visitatore e nessun indirizzo IP salvato: le visite della stessa persona sono collegate solo all\'interno della stessa giornata, con un codice anonimo che cambia ogni giorno. Per questo non serve il banner del consenso. I numeri sono nella pagina {a}Statistiche{/a} (menu Visibilità).', ['source' => '<code>utm_source</code>', 'campaign' => '<code>utm_campaign</code>', 'a' => '<a href="' . $e($url('/admin/stats')) . '">', '/a' => '</a>']) ?></p>
  <div class="field-row">
    <div><label for="st-ret"><?= $e($t('Conserva i totali per')) ?></label><select id="st-ret" name="retention"><?php $retentionLabels = [3 => $t('3 mesi'), 6 => $t('6 mesi'), 13 => $t('13 mesi'), 25 => $t('25 mesi'), 0 => $t('per sempre')]; foreach (\Aktora\Tools\Stats::RETENTION as $m => $l): ?><option value="<?= $m ?>" <?= (int)$c['retention'] === $m ? 'selected' : '' ?>><?= $e($retentionLabels[$m] ?? $l) ?></option><?php endforeach; ?></select></div>
    <div></div>
  </div>
  <label class="check"><input type="checkbox" name="email_monthly" value="1" <?= !empty($c['email_monthly']) ? 'checked' : '' ?>> <?= $e($t('Ogni mese, invia agli amministratori il rapporto del mese prima (PDF con i grafici e CSV)')) ?></label>
  <p class="help"><?= $e($t('Parte alla prima visita del sito o del pannello del nuovo mese; il primo rapporto arriva all\'inizio del mese prossimo. Serve l\'invio delle email configurato (Impostazioni → Email). Lo stesso PDF e lo stesso CSV si scaricano quando vuoi dalla pagina Statistiche.')) ?></p>
  <p class="help"><?= $th('Le singole visite (percorso e tempi, sempre anonime) restano {days} giorni e poi si cancellano da sole; i totali per giorno restano per il periodo scelto. Spegnendo lo strumento i dati raccolti restano finché non li azzeri. Se hai impostato una CSP per il sito, deve permettere {csp}.', ['days' => (string)\Aktora\Tools\Stats::VISIT_DAYS, 'csp' => '<code>connect-src \'self\'</code>']) ?></p>
  <?php endif; ?>

  </div>
  <?php if ($previewable): ?>
  <aside class="card tool-preview" aria-label="<?= $e($t('Anteprima')) ?>" data-no-dirty data-preview-url="<?= $e($url('/admin/tools/' . $key . '/preview')) ?>">
    <div class="tool-preview-head">
      <h2><?= $e($t('Anteprima dal vivo')) ?></h2>
      <div class="seg" role="group" aria-label="<?= $e($t('Dispositivo')) ?>">
        <button type="button" data-preview-device="desktop" aria-pressed="true"><?= $e($t('Computer')) ?></button>
        <button type="button" data-preview-device="phone" aria-pressed="false"><?= $e($t('Telefono')) ?></button>
      </div>
    </div>
    <label for="preview-page" class="sr-only"><?= $e($t('Pagina mostrata nell\'anteprima')) ?></label>
    <select id="preview-page" name="preview_page">
      <?php foreach ($pages as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (string)$p['slug'] === $homeSlug ? 'selected' : '' ?>><?= $e((string)$p['title']) ?> (/<?= $e((string)$p['slug'] === $homeSlug ? '' : (string)$p['slug']) ?>)<?= ($p['status'] ?? '') !== 'published' ? $e(' · ' . $t('bozza')) : '' ?></option><?php endforeach; ?>
    </select>
    <div class="tool-preview-frame"><iframe name="tool-preview-<?= $e($key) ?>" title="<?= $e($t('Anteprima della pagina con le impostazioni non salvate')) ?>" sandbox="allow-scripts"></iframe></div>
    <p class="help"><?= $e($t('Si aggiorna mentre modifichi, prima di salvare.')) ?> <?= $e($key === 'contact' ? $t('Qui i pulsanti si vedono sempre, anche fuori dai giorni e dagli orari scelti e nelle pagine escluse.') : $t('Qui l\'avviso si vede sempre, anche fuori dalle date scelte e nelle pagine non scelte, e il popup compare subito.')) ?></p>
  </aside>
  <?php endif; ?>
  </div>

  <div class="tool-savebar">
    <span class="tool-dirty" hidden><?= $e($t('Modifiche non salvate')) ?></span>
    <a class="btn btn-ghost" href="<?= $e($url('/admin/tools')) ?>"><?= $e($t('Torna agli strumenti')) ?></a>
    <button class="btn" type="submit"><?= $e($t('Salva')) ?></button>
  </div>
</form>
<?php if ($key === 'languages' && $s['enabled']):
    $langNames = $siteLanguages; $allTexts = $languageTexts; ?>
<div class="card tool-body tool-texts" id="texts">
  <h2><?= $e($t('Testi per il visitatore')) ?></h2>
  <p class="help"><?= $th('Le frasi che {brand} scrive nelle pagine (ricerca, moduli, banner dei cookie, pagina protetta, pulsanti, date…). Lascia vuoto per usare quella pronta, mostrata in grigio. I segnaposto tra graffe ({examples}…) vanno lasciati. I testi scritti nelle schede degli altri strumenti (titolo dell\'indice, testo dei video…) valgono per la lingua principale.', ['brand' => $e(\Aktora\Core\Brand::NAME), 'examples' => '<code>{n}</code>, <code>{q}</code>']) ?></p>
  <?php foreach ($langNames as $code => $langName): ?>
  <form method="post" action="<?= $e($url('/admin/tools/languages/texts/' . $code)) ?>" class="lang-texts-form" id="texts-<?= $e($code) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <details class="lang-texts"><summary><?= $e($t('Testi in {language}', ['language' => $langName])) ?> <span class="muted"><?= $e($t('({n} modificati)', ['n' => count($allTexts[$code] ?? [])])) ?></span></summary>
      <div class="lang-texts-grid">
      <?php foreach (\Aktora\I18n\SiteText::TEXTS as $tk => $_): $mine = (string)($allTexts[$code][$tk] ?? ''); ?>
        <label for="lt-<?= $e($code . '-' . $tk) ?>" class="mono"><?= $e($tk) ?></label>
        <input type="text" id="lt-<?= $e($code . '-' . $tk) ?>" name="texts[<?= $e($tk) ?>]" value="<?= $e($mine) ?>" placeholder="<?= $e(\Aktora\I18n\SiteText::builtIn($tk, $code)) ?>" maxlength="600">
      <?php endforeach; ?>
      </div>
      <div class="actions"><button class="btn btn-sm" type="submit"><?= $e($t('Salva i testi in {language}', ['language' => $langName])) ?></button></div>
    </details>
  </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
