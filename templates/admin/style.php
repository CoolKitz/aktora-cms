<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Stile del sito'); $currentPath = '/admin/style'; ob_start();
use Aktora\Style\SiteStyle;
$familyLabel = static fn(string $f): string => SiteStyle::familyLabel($f);
?>
<div class="toolbar">
  <h1><?= $e($t('Stile del sito')) ?></h1>
</div>
<p class="lead"><?= $th('Colori e font validi in tutte le pagine, nei frammenti e nei moduli, come variabili CSS (es. {code}). Ogni pagina può sempre cambiarli con il suo CSS, o rinunciare allo stile del sito dall\'editor della pagina.', ['code' => '<code>color: var(--colore-primario)</code>']) ?></p>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<form method="post" action="<?= $e($url('/admin/style')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="flow">

  <div class="card">
    <h2><?= $e($t('Colori')) ?></h2>
    <div class="style-colors">
      <?php foreach (array_keys(SiteStyle::COLORS) as $key): $v = $style['colors'][$key]; $label = SiteStyle::colorLabel($key); ?>
      <div class="style-color">
        <label for="color-<?= $e($key) ?>"><?= $e($label) ?> <code>--colore-<?= $e($key) ?></code></label>
        <div class="inline">
          <input type="color" value="<?= $e($v !== '' ? $v : '#000000') ?>" data-color-for="color-<?= $e($key) ?>" aria-label="<?= $e($t('Scegli il colore {name}', ['name' => $label])) ?>">
          <input type="text" id="color-<?= $e($key) ?>" name="colors[<?= $e($key) ?>]" value="<?= $e($v) ?>" placeholder="<?= $e($t('non impostato')) ?>" maxlength="7" pattern="#[0-9a-fA-F]{6}" class="mono">
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <p class="help"><?= $e($t('Lascia vuoto un colore per non impostarlo.')) ?></p>
  </div>

  <div class="card">
    <h2><?= $e($t('File dei font')) ?></h2>
    <?php if ($fontFiles === []): ?>
    <p class="muted"><?= $th('Nessun font caricato. Carica i file {woff2} (o {woff}) da {a}Media{/a}: uno per ogni peso e stile (es. normale, grassetto, corsivo).', ['woff2' => '<code>.woff2</code>', 'woff' => '<code>.woff</code>', 'a' => '<a href="' . $e($url('/admin/media')) . '">', '/a' => '</a>']) ?></p>
    <?php else: ?>
    <p class="help"><?= $e($t('Per ogni file indica la famiglia (lo stesso nome per tutti i file dello stesso font), il peso e lo stile. Lascia vuota la famiglia per non usare il file. I font sono ospitati sul sito: niente richieste a servizi esterni, niente problemi di privacy.')) ?></p>
    <table>
      <thead><tr><th><?= $e($t('File')) ?></th><th><?= $e($t('Famiglia')) ?></th><th><?= $e($t('Peso')) ?></th><th><?= $e($t('Stile')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($fontFiles as $i => $f): $cur = $fontByMedia[(int)$f['id']] ?? ['family' => '', 'weight' => '400', 'style' => 'normal']; ?>
        <tr>
          <td class="mono"><?= $e((string)$f['original_name']) ?><?php if ($f['visibility'] !== 'public'): ?><br><span class="badge badge-warn"><?= $e($t('privato: i visitatori non lo scaricano')) ?></span><?php endif; ?>
            <input type="hidden" name="fonts[<?= (int)$i ?>][media]" value="<?= (int)$f['id'] ?>"></td>
          <td><input type="text" name="fonts[<?= (int)$i ?>][family]" value="<?= $e($cur['family']) ?>" maxlength="60" placeholder="<?= $e($t('es. {example}', ['example' => 'Montserrat'])) ?>" aria-label="<?= $e($t('Famiglia di {file}', ['file' => (string)$f['original_name']])) ?>"></td>
          <td><select name="fonts[<?= (int)$i ?>][weight]" aria-label="<?= $e($t('Peso')) ?>"><?php foreach (SiteStyle::WEIGHTS as $w): ?><option value="<?= $e($w) ?>" <?= $cur['weight'] === $w ? 'selected' : '' ?>><?= $e($w) ?><?= $w === '400' ? ' (' . $e($t('normale')) . ')' : ($w === '700' ? ' (' . $e($t('grassetto')) . ')' : '') ?></option><?php endforeach; ?></select></td>
          <td><select name="fonts[<?= (int)$i ?>][style]" aria-label="<?= $e($t('Stile')) ?>"><option value="normal"><?= $e($t('normale')) ?></option><option value="italic" <?= $cur['style'] === 'italic' ? 'selected' : '' ?>><?= $e($t('corsivo')) ?></option></select></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="help"><?= $e($t('Dopo aver dato un nome alle famiglie, salva: compariranno nell\'elenco qui sotto.')) ?></p>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2><?= $e($t('Testo e titoli')) ?></h2>
    <table>
      <thead><tr><th><?= $e($t('Livello')) ?></th><th><?= $e($t('Font')) ?></th><th><?= $e($t('Peso')) ?></th><th><?= $e($t('Dimensione')) ?></th></tr></thead>
      <tbody>
      <?php foreach (array_keys(SiteStyle::LEVELS) as $key): $l = $style['levels'][$key]; $label = SiteStyle::levelLabel($key); ?>
        <tr>
          <td><?= $e($label) ?><br><small class="mono muted">--font-<?= $e($key) ?></small></td>
          <td><select name="levels[<?= $e($key) ?>][family]" aria-label="<?= $e($t('Font di {name}', ['name' => $label])) ?>">
            <option value="">— <?= $e($t('non impostato')) ?> —</option>
            <?php foreach ($families as $fam): ?><option value="<?= $e($fam) ?>" <?= $l['family'] === $fam ? 'selected' : '' ?>><?= $e($familyLabel($fam)) ?></option><?php endforeach; ?>
          </select></td>
          <td><select name="levels[<?= $e($key) ?>][weight]" aria-label="<?= $e($t('Peso di {name}', ['name' => $label])) ?>">
            <option value="">—</option>
            <?php foreach (SiteStyle::WEIGHTS as $w): ?><option value="<?= $e($w) ?>" <?= $l['weight'] === $w ? 'selected' : '' ?>><?= $e($w) ?></option><?php endforeach; ?>
          </select></td>
          <td><input type="text" name="levels[<?= $e($key) ?>][size]" value="<?= $e($l['size']) ?>" maxlength="12" placeholder="<?= $e($t('es. {example}', ['example' => $key === 'testo' ? '18px' : ($key === 'h1' ? '2.5rem' : '1.2rem')])) ?>" class="mono" aria-label="<?= $e($t('Dimensione di {name}', ['name' => $label])) ?>"></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <label class="check"><input type="checkbox" name="base" value="1" <?= $style['base'] ? 'checked' : '' ?>> <?= $e($t('Applica lo stile di base')) ?></label>
    <p class="help"><?= $e($t('Spento: i valori sono solo variabili, che usi tu nel CSS delle pagine. Acceso: {brand} li applica da solo (sfondo e colore del testo, font e dimensioni di testo e titoli, colore dei link, colore dei pulsanti), solo per quello che hai impostato.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  </div>

  <div class="card">
    <h2><?= $e($t('CSS globale')) ?></h2>
    <textarea name="css" class="code" data-lang="css" aria-label="<?= $e($t('CSS globale')) ?>"><?= $e($style['css']) ?></textarea>
    <p class="help"><?= $e($t('Caricato dopo colori, font e stile di base, prima del CSS di frammenti, moduli e pagina.')) ?></p>
    <h2><?= $e($t('JavaScript globale')) ?></h2>
    <textarea name="js" class="code" data-lang="js" aria-label="<?= $e($t('JavaScript globale')) ?>"><?= $e($style['js']) ?></textarea>
    <p class="help"><?= $e($t('Eseguito in tutte le pagine, prima del JavaScript della pagina. Per pixel e strumenti di statistica serve il consenso dei visitatori: non incollarli qui.')) ?></p>
  </div>

  <div class="card">
    <h2><?= $e($t('Anteprima')) ?></h2>
    <div class="inline">
      <select name="preview_page" aria-label="<?= $e($t('Pagina per l\'anteprima')) ?>">
        <option value="0"><?= $e($t('Pagina di esempio (titoli, testo, pulsante)')) ?></option>
        <?php foreach ($pages as $p): ?><option value="<?= (int)$p['id'] ?>"><?= $e((string)$p['title']) ?> (/<?= $e((string)$p['slug']) ?>)</option><?php endforeach; ?>
      </select>
      <button class="btn btn-ghost" type="submit" formaction="<?= $e($url('/admin/style/preview')) ?>" formtarget="_blank"><?= $e($t('Anteprima senza salvare')) ?></button>
    </div>
    <details class="robots-preview">
      <summary><?= $e($t('CSS generato da colori e font')) ?></summary>
      <pre class="json-preview"><?= $e($generated !== '' ? $generated : $t('(niente: nessun colore o font impostato)')) ?></pre>
    </details>
  </div>
  </div>

  <div class="actions save-bar"><span class="help"><?= $e($t('Salva colori, font, CSS e JavaScript.')) ?></span><button class="btn" type="submit"><?= $e($t('Salva lo stile')) ?></button></div>
</form>

<?php if (count($history) > 1): ?>
<div class="card">
  <h2><?= $e($t('Versioni salvate')) ?></h2>
  <table>
    <thead><tr><th><?= $e($t('Data')) ?></th><th><?= $e($t('Utente')) ?></th><th><?= $e($t('Nota')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($history as $n => $h): ?>
      <tr>
        <td class="nowrap"><?= $e($time->format((string)$h['created_at'])) ?></td>
        <td><?= $e((string)($h['username'] ?? '—')) ?></td>
        <td><?= $n === 0 ? '<span class="badge badge-ok">' . $e($t('in uso')) . '</span> ' : '' ?><?= $e(SiteStyle::noteLabel((string)($h['note'] ?? ''))) ?></td>
        <td><?php if ($n > 0): ?>
          <form method="post" action="<?= $e($url('/admin/style/' . (int)$h['id'] . '/restore')) ?>">
            <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
            <button class="btn btn-ghost btn-sm" type="submit" data-confirm="<?= $e($t('Ripristinare questa versione?')) ?>"><?= $e($t('Ripristina')) ?></button>
          </form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
