<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'SEO e condivisione'; $currentPath = '/admin/seo'; ob_start();
$imageOptions = static function (string $selected) use ($imageGroups, $e): string {
    $out = '<option value="0">— nessuna —</option>';
    foreach ($imageGroups as $label => $group) {
        $out .= $label !== '' ? '<optgroup label="' . $e((string)$label) . '">' : '';
        foreach ($group as $m) {
            $out .= '<option value="' . (int)$m['id'] . '"' . ((string)(int)$m['id'] === $selected ? ' selected' : '') . '>'
                . $e((string)$m['original_name']) . (!empty($m['width']) ? ' · ' . (int)$m['width'] . '×' . (int)$m['height'] : '') . '</option>';
        }
        $out .= $label !== '' ? '</optgroup>' : '';
    }
    return $out;
};
?>
<div class="toolbar">
  <h1>SEO e condivisione</h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/seo/check')) ?>">Controllo pagine</a>
</div>
<p class="lead">Valori di tutto il sito. Ogni pagina può avere titolo, descrizione e immagine propri (editor di pagina → Condivisione e SEO).</p>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" action="<?= $e($url('/admin/seo')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="flow">
  <div class="card">
    <h2 class="mt-0">Condivisione</h2>
    <div class="field-row">
      <div><label for="seo_default_image">Immagine predefinita</label>
        <select id="seo_default_image" name="seo_default_image"><?= $imageOptions($values['seo_default_image']) ?></select>
        <p class="help">Usata quando una pagina non ne ha una propria. Consigliata 1200×630.</p></div>
      <div><label for="site_icon">Icona del sito (favicon)</label>
        <select id="site_icon" name="site_icon"><?= $imageOptions($values['site_icon']) ?></select>
        <p class="help">L'icona nella scheda del browser e sulla schermata del telefono. Un'immagine quadrata di almeno 512×512 px (PNG con lo sfondo trasparente, se vuoi): <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> ne ricava da solo le misure per i browser, per iPhone e per Android. Le immagini si caricano in Media.</p></div>
      <div><label for="seo_twitter">Account X (facoltativo)</label>
        <input type="text" id="seo_twitter" name="seo_twitter" value="<?= $e($values['seo_twitter']) ?>" maxlength="16" placeholder="@nomeaccount"></div>
    </div>
  </div>

  <div class="card">
    <h2 class="mt-0">Indicizzazione</h2>
    <label class="check"><input type="checkbox" name="indexnow_enabled" value="1" <?= $values['indexnow_enabled'] === '1' ? 'checked' : '' ?>> Avvisa Bing e gli altri con IndexNow quando pubblichi o modifichi una pagina</label>
    <p class="help">Un avviso automatico: la pagina viene ricontrollata prima, invece di aspettare la prossima visita del motore di ricerca. Riguarda <strong>Bing, Yandex</strong> e gli altri siti che partecipano a IndexNow (<a href="https://www.indexnow.org/" target="_blank" rel="noopener">indexnow.org</a>); <strong>Google non ne fa parte</strong> e non offre più, dal 2023, un modo automatico equivalente — continua a usare la sitemap <code>sitemap.xml</code> da sola, con i suoi tempi.</p>
    <?php if ($indexNowKeyUrl !== ''): ?><p class="help">File di verifica: <a href="<?= $e($indexNowKeyUrl) ?>" target="_blank" rel="noopener"><?= $e($indexNowKeyUrl) ?></a> — se lo apri deve mostrare solo una stringa di lettere e numeri.</p>
    <button class="btn btn-ghost btn-sm" type="submit" form="indexnow-rotate" data-confirm="Generare una nuova chiave?">Genera una nuova chiave</button><?php endif; ?>
  </div>

  <div class="card">
    <h2 class="mt-0">Chi gestisce il sito</h2>
    <p class="help">Diventa il JSON-LD della home: aiuta Google a mostrare nome, logo, contatti e, per un'attività locale, indirizzo e orari.</p>
    <div class="field-row">
      <div><label for="org_type">Tipo</label>
        <select id="org_type" name="org_type">
          <?php foreach (\Aktora\Seo\Seo::ORG_TYPES as $k => $l): ?><option value="<?= $e($k) ?>" <?= $values['org_type'] === $k ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
        </select></div>
      <div><label for="org_name">Nome</label>
        <input type="text" id="org_name" name="org_name" value="<?= $e($values['org_name']) ?>" maxlength="150" placeholder="Se vuoto: nome del sito"></div>
    </div>
    <div data-org-show="Organization LocalBusiness Person">
      <div class="field-row">
        <div><label for="org_logo">Logo (o foto, per una persona)</label>
          <select id="org_logo" name="org_logo"><?= $imageOptions($values['org_logo']) ?></select></div>
        <div><label for="org_email">Email</label>
          <input type="email" id="org_email" name="org_email" value="<?= $e($values['org_email']) ?>" maxlength="191"></div>
      </div>
      <div class="field-row">
        <div><label for="org_phone">Telefono</label>
          <input type="text" id="org_phone" name="org_phone" value="<?= $e($values['org_phone']) ?>" maxlength="40" placeholder="+39 011 1234567"></div>
        <div><label for="org_same_as">Profili social (uno per riga)</label>
          <textarea id="org_same_as" name="org_same_as" rows="3" placeholder="https://www.facebook.com/…&#10;https://www.instagram.com/…"><?= $e($values['org_same_as']) ?></textarea></div>
      </div>
    </div>
  </div>

  <div class="card" data-org-show="LocalBusiness">
    <h2 class="mt-0">Attività locale</h2>
    <label for="org_business_type">Tipo di attività</label>
    <select id="org_business_type" name="org_business_type">
      <?php foreach (\Aktora\Seo\Seo::BUSINESS_TYPES as $k => $l): ?><option value="<?= $e($k) ?>" <?= $values['org_business_type'] === $k ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
    </select>
    <div class="field-row">
      <div><label for="org_street">Indirizzo</label><input type="text" id="org_street" name="org_street" value="<?= $e($values['org_street']) ?>" maxlength="150" placeholder="Via Roma 1"></div>
      <div><label for="org_city">Città</label><input type="text" id="org_city" name="org_city" value="<?= $e($values['org_city']) ?>" maxlength="100"></div>
    </div>
    <div class="field-row field-row-3">
      <div><label for="org_postal">CAP</label><input type="text" id="org_postal" name="org_postal" value="<?= $e($values['org_postal']) ?>" maxlength="20"></div>
      <div><label for="org_region">Provincia / regione</label><input type="text" id="org_region" name="org_region" value="<?= $e($values['org_region']) ?>" maxlength="100" placeholder="TO"></div>
      <div><label for="org_country">Paese</label><input type="text" id="org_country" name="org_country" value="<?= $e($values['org_country']) ?>" maxlength="2" placeholder="IT"></div>
    </div>
    <label for="org_area">Area servita</label>
    <input type="text" id="org_area" name="org_area" value="<?= $e($values['org_area']) ?>" maxlength="1000" placeholder="Torino, Moncalieri, Chieri (separate da virgole)">

    <h3>Orari di apertura</h3>
    <p class="help">Fino a due fasce al giorno (es. mattina e pomeriggio). Lascia vuoto il giorno di chiusura.</p>
    <table class="hours-table">
      <thead><tr><th>Giorno</th><th>Prima fascia</th><th>Seconda fascia</th></tr></thead>
      <tbody>
      <?php foreach (\Aktora\Seo\Seo::DAYS as $day => $label): ?>
        <tr>
          <th scope="row"><?= $e($label) ?></th>
          <?php for ($i = 0; $i < 2; $i++): $slot = $hours[$day][$i] ?? ['', '']; ?>
          <td><div class="hours-slot">
            <input type="time" name="hours[<?= $e($day) ?>][<?= $i ?>][open]" value="<?= $e($slot[0]) ?>" aria-label="<?= $e($label) ?>, apertura">
            <span class="muted">–</span>
            <input type="time" name="hours[<?= $e($day) ?>][<?= $i ?>][close]" value="<?= $e($slot[1]) ?>" aria-label="<?= $e($label) ?>, chiusura">
          </div></td>
          <?php endfor; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  </div>

  <div class="actions"><button class="btn" type="submit">Salva</button></div>
</form>

<?php if ($indexNowKeyUrl !== ''): ?>
<form id="indexnow-rotate" method="post" action="<?= $e($url('/admin/seo/indexnow-key')) ?>" hidden>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
</form>
<?php endif; ?>
<?php if ($jsonPreview !== ''): ?>
<div class="card">
  <strong>Dati strutturati della home</strong>
  <p class="help">Questo è il JSON-LD che <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> aggiunge alla home.<?php if ($siteUrl !== ''): ?> Puoi verificarlo con il <a href="<?= $e('https://search.google.com/test/rich-results?url=' . rawurlencode($siteUrl . '/')) ?>" target="_blank" rel="noopener">Test dei risultati avanzati di Google</a>.<?php endif; ?></p>
  <pre class="json-preview"><?= $e($jsonPreview) ?></pre>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
