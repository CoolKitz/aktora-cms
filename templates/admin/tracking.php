<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Monitoraggio e pixel'; $currentPath = '/admin/tracking'; ob_start();
use Aktora\Tracking\Tracking;
$iubenda = Tracking::mode($tracking) === 'iubenda';
$categorySelect = static function (string $name, string $value, string $label) use ($e): string {
    $out = '<select name="' . $e($name) . '" aria-label="' . $e('Categoria di ' . $label) . '">';
    foreach (Tracking::CATEGORIES as $key => $l) {
        $out .= '<option value="' . $e($key) . '"' . ($value === $key ? ' selected' : '') . '>' . $e($l) . '</option>';
    }
    return $out . '</select>';
};
$custom = $tracking['custom'];
$custom[] = ['name' => '', 'position' => 'head', 'category' => 'statistiche', 'code' => ''];
?>
<div class="toolbar">
  <h1>Monitoraggio e pixel</h1>
</div>
<p class="lead">Statistiche e pixel pubblicitari per tutte le pagine. I codici di statistiche e marketing restano bloccati finché il visitatore non dà il consenso a quella categoria; quelli "necessari" partono sempre.</p>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if ($cspGaps !== []): ?>
<div class="flash flash-warn">La Content-Security-Policy delle pagine pubbliche (Impostazioni) bloccherebbe questi codici. Aggiungi:
  <ul><?php foreach ($cspGaps as $directive => $sources): ?><li><code><?= $e($directive) ?></code>: <code><?= $e(implode(' ', $sources)) ?></code></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<form method="post" action="<?= $e($url('/admin/tracking')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="flow">

  <div class="card">
    <h2>Servizi</h2>
    <p class="help">Basta l'ID: <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> controlla il formato e scrive il codice ufficiale. Lascia vuoto per non usare un servizio.</p>
    <table>
      <thead><tr><th>Servizio</th><th>ID</th><th>Categoria</th></tr></thead>
      <tbody>
      <?php foreach (Tracking::SERVICES as $key => [$label, $idLabel, , , $example]): $s = $tracking['services'][$key]; ?>
        <tr>
          <td><?= $e($label) ?><br><small class="muted"><?= $e($idLabel) ?></small></td>
          <td><input type="text" name="services[<?= $e($key) ?>][id]" value="<?= $e($s['id']) ?>" placeholder="es. <?= $e($example) ?>" maxlength="24" class="mono" aria-label="<?= $e($idLabel . ' di ' . $label) ?>"></td>
          <td><?= $categorySelect('services[' . $key . '][category]', $s['category'], $label) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="help">Google Tag Manager: <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> non inserisce la parte <code>&lt;noscript&gt;</code>, perché senza JavaScript non si può chiedere il consenso. I tag che configuri dentro GTM partono con la categoria scelta qui.</p>
  </div>

  <div class="card">
    <h2>Codici personalizzati</h2>
    <p class="help">Per gli strumenti che non sono nell'elenco: incolla il codice che ti danno (script, pixel). Per eliminare un codice, svuotalo e salva.</p>
    <?php foreach ($custom as $i => $c): $isNew = $c['code'] === ''; ?>
    <div class="tracking-code">
      <h3><?= $isNew ? 'Nuovo codice' : $e($c['name'] !== '' ? $c['name'] : 'Codice ' . ($i + 1)) ?></h3>
      <div class="field-row">
        <div><label for="custom-<?= (int)$i ?>-name">Nome</label><input type="text" id="custom-<?= (int)$i ?>-name" name="custom[<?= (int)$i ?>][name]" value="<?= $e($c['name']) ?>" maxlength="80" placeholder="es. Hotjar"></div>
        <div class="field-row">
          <div><label for="custom-<?= (int)$i ?>-position">Posizione</label><select id="custom-<?= (int)$i ?>-position" name="custom[<?= (int)$i ?>][position]"><?php foreach (Tracking::POSITIONS as $key => $l): ?><option value="<?= $e($key) ?>" <?= $c['position'] === $key ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?></select></div>
          <div><label>Categoria</label><?= $categorySelect('custom[' . $i . '][category]', $c['category'], $c['name'] !== '' ? $c['name'] : 'codice ' . ($i + 1)) ?></div>
        </div>
      </div>
      <textarea name="custom[<?= (int)$i ?>][code]" class="code <?= $isNew ? 'h-120' : 'h-180' ?>" data-lang="html" aria-label="Codice" spellcheck="false"><?= $e($c['code']) ?></textarea>
    </div>
    <?php endforeach; ?>
  </div>

  <div class="card">
    <h2>Consenso</h2>
    <label for="iubenda">Codice di iubenda (Cookie Solution, facoltativo)</label>
    <textarea id="iubenda" name="iubenda" class="code h-120" data-lang="html" spellcheck="false"><?= $e($tracking['iubenda']) ?></textarea>
    <p class="help"><strong>Con iubenda</strong>: incolla qui il codice della Cookie Solution (dalla sezione "Incorpora" di iubenda). Banner e registro dei consensi li gestisce iubenda; <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> marca i codici per il suo blocco preventivo (statistiche = finalità 4 "Misurazione", marketing = finalità 5). In iubenda attiva il consenso per categoria. Nei codici di statistiche e marketing <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> accetta solo script, immagini e iframe (più semplici div, span, p, a): quello che iubenda non saprebbe trattenere (fogli di stile esterni, <code>srcset</code>, attributi <code>onload</code>, video…) viene rifiutato al salvataggio. <strong>Senza iubenda</strong>: <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> mostra un suo banner leggero (Accetta, Rifiuta, Personalizza) e ricorda la scelta nel browser del visitatore, senza cookie; non tiene un registro dei consensi sul server.</p>
    <p class="help">In tutti e due i casi, un link con indirizzo <code><?= $e(Tracking::PREFERENCES_LINK) ?></code> (per esempio nel footer: <code>&lt;a href="<?= $e(Tracking::PREFERENCES_LINK) ?>"&gt;Preferenze cookie&lt;/a&gt;</code>) riapre la scelta. Ritirare un consenso ferma gli strumenti dalla pagina successiva, ma non cancella i cookie che avevano già scritto (per esempio <code>_ga</code>).</p>

    <h2>Banner di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?><?= $iubenda ? ' <span class="badge">non usato: c\'è iubenda</span>' : '' ?></h2>
    <label for="banner_text">Testo del banner</label>
    <textarea id="banner_text" name="banner_text" rows="3" maxlength="600" placeholder="<?= $e(Tracking::BANNER_TEXT) ?>"><?= $e($tracking['banner_text']) ?></textarea>
    <p class="help">Vuoto: il testo predefinito che vedi in grigio.</p>
    <label for="privacy_url">Informativa sui cookie</label>
    <input type="text" id="privacy_url" name="privacy_url" value="<?= $e($tracking['privacy_url']) ?>" maxlength="300" placeholder="es. /privacy oppure https://www.iubenda.com/privacy-policy/…" class="mono">
    <label class="check"><input type="checkbox" name="button" value="1" <?= $tracking['button'] ? 'checked' : '' ?>> Mostra il pulsante fisso "Preferenze cookie" in basso a sinistra</label>
    <p class="help">Utile se nel footer non c'è il link alle preferenze: chi ha già scelto deve poter cambiare idea.</p>
  </div>

  <div class="card">
    <h2>Pagine escluse</h2>
    <?php if ($pages === []): ?>
      <p class="muted">Non ci sono ancora pagine.</p>
    <?php else: ?>
    <div class="page-picker">
      <?php foreach ($pages as $p): ?>
        <label class="check"><input type="checkbox" name="excluded[]" value="<?= (int)$p['id'] ?>" <?= in_array((int)$p['id'], $tracking['excluded'], true) ? 'checked' : '' ?>> <span><?= $e($p['title']) ?> <small class="mono">/<?= $e($p['slug']) ?></small><?php if ($p['status'] !== 'published'): ?> <span class="badge">bozza</span><?php endif; ?></span></label>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <p class="help">Nelle pagine escluse (per esempio l'informativa privacy o la pagina di ringraziamento) non parte nessun codice di questa pagina. La scelta del consenso resta raggiungibile: il banner non si apre da solo, ma il link "Preferenze cookie" funziona.</p>
  </div>
  </div>

  <div class="actions"><button class="btn" type="submit">Salva</button></div>
  <p class="help">Le pagine si aggiornano subito; se in <a href="<?= $e($url('/admin/cache')) ?>">Cache</a> hai impostato una durata per browser e CDN, chi ha già visto una pagina vede le modifiche allo scadere di quella durata.</p>
</form>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
