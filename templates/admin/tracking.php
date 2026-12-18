<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Monitoraggio e pixel'); $currentPath = '/admin/tracking'; ob_start();
use Aktora\Tracking\Tracking;
$iubenda = Tracking::mode($tracking) === 'iubenda';
$categorySelect = static function (string $name, string $value, string $label) use ($e, $t): string {
    $out = '<select name="' . $e($name) . '" aria-label="' . $e($t('Categoria di {name}', ['name' => $label])) . '">';
    foreach (array_keys(Tracking::CATEGORIES) as $key) {
        $out .= '<option value="' . $e($key) . '"' . ($value === $key ? ' selected' : '') . '>' . $e(Tracking::categoryLabel($key)) . '</option>';
    }
    return $out . '</select>';
};
$custom = $tracking['custom'];
$custom[] = ['name' => '', 'position' => 'head', 'category' => 'statistiche', 'code' => ''];
?>
<div class="toolbar">
  <h1><?= $e($t('Monitoraggio e pixel')) ?></h1>
</div>
<p class="lead"><?= $e($t('Statistiche e pixel pubblicitari per tutte le pagine. I codici di statistiche e marketing restano bloccati finché il visitatore non dà il consenso a quella categoria; quelli "necessari" partono sempre.')) ?></p>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if ($cspGaps !== []): ?>
<div class="flash flash-warn"><?= $e($t('La Content-Security-Policy delle pagine pubbliche (Impostazioni) bloccherebbe questi codici. Aggiungi:')) ?>
  <ul><?php foreach ($cspGaps as $directive => $sources): ?><li><code><?= $e($directive) ?></code>: <code><?= $e(implode(' ', $sources)) ?></code></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<form method="post" action="<?= $e($url('/admin/tracking')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="flow">

  <div class="card">
    <h2><?= $e($t('Servizi')) ?></h2>
    <p class="help"><?= $e($t('Basta l\'ID: {brand} controlla il formato e scrive il codice ufficiale. Lascia vuoto per non usare un servizio.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
    <table>
      <thead><tr><th><?= $e($t('Servizio')) ?></th><th>ID</th><th><?= $e($t('Categoria')) ?></th></tr></thead>
      <tbody>
      <?php foreach (Tracking::SERVICES as $key => [$label, , , , $example]): $s = $tracking['services'][$key]; $idLabel = Tracking::idLabel($key); ?>
        <tr>
          <td><?= $e($label) ?><br><small class="muted"><?= $e($idLabel) ?></small></td>
          <td><input type="text" name="services[<?= $e($key) ?>][id]" value="<?= $e($s['id']) ?>" placeholder="<?= $e($t('es. {example}', ['example' => $example])) ?>" maxlength="24" class="mono" aria-label="<?= $e($t('{id} di {service}', ['id' => $idLabel, 'service' => $label])) ?>"></td>
          <td><?= $categorySelect('services[' . $key . '][category]', $s['category'], $label) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="help"><?= $th('Google Tag Manager: {brand} non inserisce la parte {noscript}, perché senza JavaScript non si può chiedere il consenso. I tag che configuri dentro GTM partono con la categoria scelta qui.', ['brand' => $e(\Aktora\Core\Brand::NAME), 'noscript' => '<code>&lt;noscript&gt;</code>']) ?></p>
  </div>

  <div class="card">
    <h2><?= $e($t('Codici personalizzati')) ?></h2>
    <p class="help"><?= $e($t('Per gli strumenti che non sono nell\'elenco: incolla il codice che ti danno (script, pixel). Per eliminare un codice, svuotalo e salva.')) ?></p>
    <?php foreach ($custom as $i => $c): $isNew = $c['code'] === ''; ?>
    <div class="tracking-code">
      <h3><?= $e($isNew ? $t('Nuovo codice') : ($c['name'] !== '' ? $c['name'] : $t('Codice {n}', ['n' => $i + 1]))) ?></h3>
      <div class="field-row">
        <div><label for="custom-<?= (int)$i ?>-name"><?= $e($t('Nome')) ?></label><input type="text" id="custom-<?= (int)$i ?>-name" name="custom[<?= (int)$i ?>][name]" value="<?= $e($c['name']) ?>" maxlength="80" placeholder="<?= $e($t('es. {example}', ['example' => 'Hotjar'])) ?>"></div>
        <div class="field-row">
          <div><label for="custom-<?= (int)$i ?>-position"><?= $e($t('Posizione')) ?></label><select id="custom-<?= (int)$i ?>-position" name="custom[<?= (int)$i ?>][position]"><?php foreach (array_keys(Tracking::POSITIONS) as $key): ?><option value="<?= $e($key) ?>" <?= $c['position'] === $key ? 'selected' : '' ?>><?= $e(Tracking::positionLabel($key)) ?></option><?php endforeach; ?></select></div>
          <div><label><?= $e($t('Categoria')) ?></label><?= $categorySelect('custom[' . $i . '][category]', $c['category'], $c['name'] !== '' ? $c['name'] : $t('codice {n}', ['n' => $i + 1])) ?></div>
        </div>
      </div>
      <textarea name="custom[<?= (int)$i ?>][code]" class="code <?= $isNew ? 'h-120' : 'h-180' ?>" data-lang="html" aria-label="<?= $e($t('Codice')) ?>" spellcheck="false"><?= $e($c['code']) ?></textarea>
    </div>
    <?php endforeach; ?>
  </div>

  <div class="card">
    <h2><?= $e($t('Consenso')) ?></h2>
    <label for="iubenda"><?= $e($t('Codice di iubenda (Cookie Solution, facoltativo)')) ?></label>
    <textarea id="iubenda" name="iubenda" class="code h-120" data-lang="html" spellcheck="false"><?= $e($tracking['iubenda']) ?></textarea>
    <p class="help"><?= $th('{b}Con iubenda{/b}: incolla qui il codice della Cookie Solution (dalla sezione "Incorpora" di iubenda). Banner e registro dei consensi li gestisce iubenda; {brand} marca i codici per il suo blocco preventivo (statistiche = finalità 4 "Misurazione", marketing = finalità 5). In iubenda attiva il consenso per categoria. Nei codici di statistiche e marketing {brand} accetta solo script, immagini e iframe (più semplici div, span, p, a): quello che iubenda non saprebbe trattenere (fogli di stile esterni, {srcset}, attributi {onload}, video…) viene rifiutato al salvataggio. {b}Senza iubenda{/b}: {brand} mostra un suo banner leggero (Accetta, Rifiuta, Personalizza) e ricorda la scelta nel browser del visitatore, senza cookie; non tiene un registro dei consensi sul server.', ['b' => '<strong>', '/b' => '</strong>', 'brand' => $e(\Aktora\Core\Brand::NAME), 'srcset' => '<code>srcset</code>', 'onload' => '<code>onload</code>']) ?></p>
    <p class="help"><?= $th('In tutti e due i casi, un link con indirizzo {link} (per esempio nel footer: {example}) riapre la scelta. Ritirare un consenso ferma gli strumenti dalla pagina successiva, ma non cancella i cookie che avevano già scritto (per esempio {ga}).', ['link' => '<code>' . $e(Tracking::PREFERENCES_LINK) . '</code>', 'example' => '<code>&lt;a href="' . $e(Tracking::PREFERENCES_LINK) . '"&gt;Preferenze cookie&lt;/a&gt;</code>', 'ga' => '<code>_ga</code>']) ?></p>

    <h2><?= $e($t('Banner di {brand}', ['brand' => \Aktora\Core\Brand::NAME])) ?><?= $iubenda ? ' <span class="badge">' . $e($t('non usato: c\'è iubenda')) . '</span>' : '' ?></h2>
    <label for="banner_text"><?= $e($t('Testo del banner')) ?></label>
    <textarea id="banner_text" name="banner_text" rows="3" maxlength="600" placeholder="<?= $e(Tracking::BANNER_TEXT) ?>"><?= $e($tracking['banner_text']) ?></textarea>
    <p class="help"><?= $e($t('Vuoto: il testo predefinito che vedi in grigio.')) ?></p>
    <label for="privacy_url"><?= $e($t('Informativa sui cookie')) ?></label>
    <input type="text" id="privacy_url" name="privacy_url" value="<?= $e($tracking['privacy_url']) ?>" maxlength="300" placeholder="<?= $e($t('es. /privacy oppure https://www.iubenda.com/privacy-policy/…')) ?>" class="mono">
    <label class="check"><input type="checkbox" name="button" value="1" <?= $tracking['button'] ? 'checked' : '' ?>> <?= $e($t('Mostra il pulsante fisso "Preferenze cookie" in basso a sinistra')) ?></label>
    <p class="help"><?= $e($t('Utile se nel footer non c\'è il link alle preferenze: chi ha già scelto deve poter cambiare idea.')) ?></p>
  </div>

  <div class="card">
    <h2><?= $e($t('Pagine escluse')) ?></h2>
    <?php if ($pages === []): ?>
      <p class="muted"><?= $e($t('Non ci sono ancora pagine.')) ?></p>
    <?php else: ?>
    <div class="page-picker">
      <?php foreach ($pages as $p): ?>
        <label class="check"><input type="checkbox" name="excluded[]" value="<?= (int)$p['id'] ?>" <?= in_array((int)$p['id'], $tracking['excluded'], true) ? 'checked' : '' ?>> <span><?= $e($p['title']) ?> <small class="mono">/<?= $e($p['slug']) ?></small><?php if ($p['status'] !== 'published'): ?> <span class="badge"><?= $e($t('bozza')) ?></span><?php endif; ?></span></label>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <p class="help"><?= $e($t('Nelle pagine escluse (per esempio l\'informativa privacy o la pagina di ringraziamento) non parte nessun codice di questa pagina. La scelta del consenso resta raggiungibile: il banner non si apre da solo, ma il link "Preferenze cookie" funziona.')) ?></p>
  </div>
  </div>

  <div class="actions"><button class="btn" type="submit"><?= $e($t('Salva')) ?></button></div>
  <p class="help"><?= $th('Le pagine si aggiornano subito; se in {a}Cache{/a} hai impostato una durata per browser e CDN, chi ha già visto una pagina vede le modifiche allo scadere di quella durata.', ['a' => '<a href="' . $e($url('/admin/cache')) . '">', '/a' => '</a>']) ?></p>
</form>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
