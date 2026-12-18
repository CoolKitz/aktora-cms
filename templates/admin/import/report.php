<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php
/**
 * The migration report of an import read from the site. Everything in $migration comes from the old site: always
 * printed escaped. $editable: the summary before the import (checkboxes); otherwise the results.
 * @var array<string,mixed> $migration
 * @var array<string,mixed> $job
 * @var bool $editable
 */
$m = $migration;
$a = $m['analysis'];
$typeLabel = ['php' => 'PHP', 'js' => 'JavaScript', 'css' => 'CSS', 'html' => 'HTML', 'cond' => $t('Condizione')];
$sourceLabel = ['code-snippets' => $t('plugin Code Snippets'), 'page' => $t('trovato nella pagina pubblica'), 'customizer' => $t('Personalizza → CSS aggiuntivo'), 'site-editor' => $t('Editor del sito → Stili → CSS aggiuntivo')];
$pluginStatus = ['active' => [$t('attivo'), 'badge-ok'], 'network-active' => [$t('attivo in rete'), 'badge-ok'], 'inactive' => [$t('non attivo'), ''], 'seen' => [$t('visto nelle pagine'), 'badge-warn']];
$snippets = $m['snippets'];
$rules = $m['rules'];
$importableRules = count(array_filter($rules, static fn(array $r): bool => ($r['meta']['reason'] ?? null) === null));
$lines = static fn(string $code): int => substr_count($code, "\n") + 1;
?>
<div class="card import-report">
  <div class="import-report-head">
    <h2><?= $e($t('Rapporto di migrazione')) ?></h2>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/import/' . (int)$job['id'] . '/report.pdf')) ?>"><?= $e($t('Scarica in PDF')) ?></a>
  </div>
  <p class="help"><?= $e($t('Cosa fa il sito WordPress oltre alle pagine, e cosa usare al suo posto in {brand}. Il codice letto dal vecchio sito è mostrato come testo: {brand} non lo esegue mai.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <?php if ($m['auth']): ?>
  <p><?= $th('Letto con la password per le applicazioni dell\'utente {user}.', ['user' => '<strong>' . $e((string)$m['wp_user']) . '</strong>']) ?></p>
  <?php else: ?>
  <p class="help warn"><?= $e($t('Letto senza password per le applicazioni: plugin, snippet e redirect non si possono leggere. I plugin qui sotto sono dedotti dai file che le pagine caricano.')) ?></p>
  <?php endif; ?>
  <?php foreach ($m['notes'] as $note): ?><p class="help warn"><?= $e($note) ?></p><?php endforeach; ?>
</div>

<div class="card">
  <h2><?= $e($t('Plugin')) ?></h2>
  <?php if ($m['plugins'] === []): ?>
  <p class="muted"><?= $e($t('Nessun plugin trovato.')) ?></p>
  <?php else: ?>
  <table class="import-plugins">
    <thead><tr><th><?= $e($t('Plugin')) ?></th><th><?= $e($t('Stato')) ?></th><th><?= $e($t('In {brand}', ['brand' => \Aktora\Core\Brand::NAME])) ?></th></tr></thead>
    <tbody>
    <?php foreach ($m['plugins'] as $p): $st = $pluginStatus[$p['status']] ?? [$p['status'], '']; ?>
      <tr>
        <td><div><strong><?= $e($p['name']) ?></strong><?php if ($p['what'] !== '' || $p['version'] !== ''): ?><br><small class="muted"><?= $e(implode(' · ', array_filter([$p['what'], $p['version'] !== '' ? $t('versione {version}', ['version' => $p['version']]) : '']))) ?></small><?php endif; ?></div></td>
        <td><span class="badge <?= $e($st[1]) ?>"><?= $e($st[0]) ?></span></td>
        <td><div><?= $e($p['aktora']) ?><?php if ($p['path'] !== null): ?> <a class="nowrap" href="<?= $e($url($p['path'])) ?>"><?= $e($t('Apri')) ?></a><?php endif; ?></div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<?php if ($snippets !== []): ?>
<div class="card">
  <h2><?= $e($t('Codice personalizzato')) ?></h2>
  <p class="help mt-0"><?= $th('Dal plugin Code Snippets e dalle pagine pubbliche (script scritti a mano, CSS aggiuntivo del tema). JavaScript, CSS e HTML possono diventare {b}frammenti{/b}: nascono in bozza, non inseriti in nessuna pagina, finché non li richiami tu con {tag} o non attivi l\'inserimento automatico. Il PHP non può girare in {brand}: per ognuno trovi cosa sembra fare.', ['b' => '<strong>', '/b' => '</strong>', 'tag' => '<code>&lt;!--snippet:' . $e($t('chiave')) . '--&gt;</code>', 'brand' => htmlspecialchars(\Aktora\Core\Brand::NAME)]) ?></p>
  <?php foreach ($snippets as $s): $meta = $s['meta']; $type = (string)($meta['type'] ?? ''); ?>
  <div class="import-code">
    <div class="import-code-head">
      <strong><?= $e((string)$s['title']) ?></strong>
      <span class="badge"><?= $e($typeLabel[$type] ?? $type) ?></span>
      <?php if (($meta['source'] ?? '') === 'code-snippets'): ?><span class="badge <?= $s['wp_status'] === 'active' ? 'badge-ok' : '' ?>"><?= $e($s['wp_status'] === 'active' ? $t('attivo') : $t('non attivo')) ?></span><?php endif; ?>
    </div>
    <p class="help mt-0"><?= $e($sourceLabel[$meta['source'] ?? ''] ?? '') ?><?php if (($meta['scope'] ?? '') !== ''): ?> · <?= $th('ambito {scope}', ['scope' => '<span class="mono">' . $e((string)$meta['scope']) . '</span>']) ?><?php endif; ?><?php if ((string)$s['link'] !== '' && ($meta['source'] ?? '') !== 'code-snippets'): ?> · <span class="mono"><?= $e((string)$s['link']) ?></span><?php endif; ?></p>
    <?php if (($meta['desc'] ?? '') !== ''): ?><p class="help"><?= $e((string)$meta['desc']) ?></p><?php endif; ?>
    <?php $notes = array_merge((array)($meta['hints'] ?? []), (array)($meta['warnings'] ?? [])); if ($notes !== [] || !empty($meta['cut'])): ?>
    <ul class="import-notes">
      <?php foreach ($notes as $n): ?><li><?= $e((string)$n) ?></li><?php endforeach; ?>
      <?php if (!empty($meta['cut'])): ?><li><?= $e($t('Troppo lungo: mostrato solo l\'inizio, non importabile.')) ?></li><?php endif; ?>
    </ul>
    <?php endif; ?>
    <?php if ($editable && !empty($meta['importable'])): ?>
    <label class="check"><input type="checkbox" name="snippets[]" value="<?= (int)$s['id'] ?>" <?= (int)$s['selected'] === 1 ? 'checked' : '' ?>> <?= $e($t('Importa come frammento')) ?></label>
    <?php elseif (!$editable && (int)$s['selected'] === 1): ?>
      <?php if ($s['result_id'] !== null): ?>
      <p class="ok-text"><?= $th('Frammento creato: {link}', ['link' => '<a href="' . $e($url('/admin/snippets/' . (int)$s['result_id'] . '/edit')) . '" class="mono">' . $e((string)$s['slug']) . '</a>']) ?></p>
      <?php elseif ((int)$s['done'] === 1): ?>
      <p class="help warn"><?= $e($s['note'] !== null ? $t('Frammento non creato: {note}.', ['note' => (string)$s['note']]) : $t('Frammento non creato.')) ?></p>
      <?php endif; ?>
    <?php endif; ?>
    <details class="import-code-src">
      <summary><?= $e(($n = (int)$lines((string)$s['content'])) === 1 ? $t('Mostra il codice (1 riga)') : $t('Mostra il codice ({n} righe)', ['n' => $n])) ?></summary>
      <pre class="import-pre"><code><?= $e((string)$s['content']) ?></code></pre>
    </details>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($rules !== []): ?>
<div class="card">
  <h2><?= $e($t('Redirect del plugin Redirection')) ?></h2>
  <p class="help mt-0"><?= $e($t('{n} redirect, {ok} importabili. Quelli verso una pagina importata seguono la pagina al suo nuovo indirizzo. {brand} ha solo redirect esatti e per prefisso, 301, 302 e 410.', ['n' => count($rules), 'ok' => (int)$importableRules, 'brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <table class="<?= $editable ? 'import-table ' : '' ?>import-rules">
    <thead><tr><?php if ($editable): ?><th><input type="checkbox" data-check-all="rules[]" aria-label="<?= $e($t('Seleziona tutti i redirect')) ?>"></th><?php endif; ?><th><?= $e($t('Da')) ?></th><th><?= $e($t('A')) ?></th><th><?= $e($t('Codice')) ?></th><th><?= $e($t('Da sapere')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($rules as $r): $reason = $r['meta']['reason'] ?? null; ?>
      <tr>
        <?php if ($editable): ?><td><?php if ($reason === null): ?><input type="checkbox" name="rules[]" value="<?= (int)$r['id'] ?>" <?= (int)$r['selected'] === 1 ? 'checked' : '' ?> aria-label="<?= $e($t('Importa il redirect da {link}', ['link' => (string)$r['link']])) ?>"><?php endif; ?></td><?php endif; ?>
        <td class="mono import-break"><?= $e((string)$r['link']) ?></td>
        <td class="mono import-break"><?= (int)($r['meta']['code'] ?? 301) === 410 ? '—' : $e((string)$r['content']) ?></td>
        <td class="nowrap"><?php $code = (int)($r['meta']['code'] ?? 301); $aktoraCode = $code === 410 ? 410 : (in_array($code, [302, 303, 307], true) ? 302 : 301); ?><?= $code ?><?= $reason === null && $aktoraCode !== $code ? ' → ' . $aktoraCode : '' ?></td>
        <td><?php ob_start(); ?>
          <?php if ($reason !== null): ?><span class="badge"><?= $e($t('non importabile')) ?></span> <small class="muted"><?= $e((string)$reason) ?></small>
          <?php elseif ($r['wp_status'] === 'disabled'): ?><span class="badge"><?= $e($t('disattivato su WordPress')) ?></span><?php endif; ?>
          <?php if (!$editable && (int)$r['selected'] === 1): ?>
            <?php if ($r['result_id'] !== null): ?><span class="badge badge-ok"><?= $e($t('importato')) ?></span><?php elseif ((int)$r['done'] === 1): ?><span class="badge badge-err"><?= $e($t('non importato')) ?></span> <small class="muted"><?= $e((string)$r['note']) ?></small><?php endif; ?>
          <?php endif; ?>
          <?php if ($reason === null && str_starts_with(strtolower((string)$r['content']), 'http://')): ?><small class="muted"><?= $e($t('diventa https')) ?></small><?php endif; ?>
        <?php $cell = trim((string)ob_get_clean()); echo $cell !== '' ? '<div>' . $cell . '</div>' : ''; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<div class="card import-public">
  <h2><?= $e($t('Cosa mostrano le pagine pubbliche')) ?></h2>
  <?php if ($a['sampled'] === []): ?>
  <p class="help warn mt-0"><?= $e($a['failed'] !== [] ? $t('Nessuna pagina pubblica letta: {error}.', ['error' => (string)($a['failed'][0]['error'] ?? '')]) : $t('Nessuna pagina pubblica letta.')) ?></p>
  <?php else: ?>
  <p class="help mt-0"><?= $e($t('Analizzate {n} pagine: la home e un campione di pagine pubblicate. Qui si vedono anche gli effetti del PHP del tema e dei plugin.', ['n' => count($a['sampled'])])) ?><?php if ($a['failed'] !== []): ?> <?= $e($t('Non lette: {n}.', ['n' => count($a['failed'])])) ?><?php endif; ?></p>

  <h3><?= $e($t('Verifica del sito')) ?></h3>
  <?php if ($a['verification'] === []): ?><p class="muted"><?= $e($t('Nessun tag di verifica.')) ?></p><?php else: ?>
  <ul class="import-findings">
    <?php foreach ($a['verification'] as $v): ?>
    <li><strong><?= $e((string)$v['service']) ?></strong>: <code class="import-break">&lt;meta name="<?= $e((string)$v['name']) ?>" content="<?= $e((string)$v['content']) ?>"&gt;</code></li>
    <?php endforeach; ?>
  </ul>
  <p class="help"><?= $th('Copia questi tag nel campo {b}head{/b} della home, così la verifica resta valida dopo il passaggio.', ['b' => '<strong>', '/b' => '</strong>']) ?><?php if ($m['home_id'] !== null): ?> <a href="<?= $e($url('/admin/pages/' . (int)$m['home_id'] . '/edit')) ?>"><?= $e($t('Apri la home')) ?></a><?php endif; ?></p>
  <?php endif; ?>

  <h3><?= $e($t('Statistiche e pixel')) ?></h3>
  <?php if ($a['tracking'] === [] && $a['consent'] === []): ?><p class="muted"><?= $e($t('Nessuno strumento di tracciamento riconosciuto.')) ?></p><?php else: ?>
  <ul class="import-findings">
    <?php foreach ($a['tracking'] as $trk): ?>
    <li><strong><?= $e((string)$trk['label']) ?></strong> <span class="mono"><?= $e((string)$trk['id']) ?></span> — <?= $e($trk['todo'] === 'aktora' ? $t('c\'è già in {brand}: inserisci l\'ID.', ['brand' => \Aktora\Core\Brand::NAME]) : (string)$trk['todo']) ?></li>
    <?php endforeach; ?>
    <?php foreach ($a['consent'] as $c): ?><li><?= $th('{b}Banner del consenso{/b}: {what} — in {brand} il consenso si imposta nella stessa pagina.', ['b' => '<strong>', '/b' => '</strong>', 'what' => $e((string)$c), 'brand' => htmlspecialchars(\Aktora\Core\Brand::NAME)]) ?></li><?php endforeach; ?>
  </ul>
  <p class="help"><?= $th('{a}Apri Monitoraggio e pixel{/a} · ricorda che gli strumenti di marketing e statistica richiedono il consenso dei visitatori.', ['a' => '<a href="' . $e($url('/admin/tracking')) . '">', '/a' => '</a>']) ?></p>
  <?php endif; ?>

  <h3><?= $e($t('Dati strutturati')) ?></h3>
  <?php if ((int)$a['jsonld']['count'] === 0): ?><p class="muted"><?= $e($t('Nessun dato strutturato (JSON-LD).')) ?></p><?php else: ?>
  <p><?= $e((int)$a['jsonld']['count'] === 1 ? $t('1 blocco JSON-LD') : $t('{n} blocchi JSON-LD', ['n' => (int)$a['jsonld']['count']])) ?><?= $a['jsonld']['sources'] !== [] ? $e($t(', da {list}', ['list' => implode(', ', $a['jsonld']['sources'])])) : '' ?><?= $a['jsonld']['types'] !== [] ? ': ' . $e(implode(', ', array_slice($a['jsonld']['types'], 0, 12))) : '' ?>.</p>
  <p class="help"><?= $th('{brand} genera i dati strutturati del sito (attività, orari, area servita) e delle pagine da {a}SEO e condivisione{/a}.', ['brand' => htmlspecialchars(\Aktora\Core\Brand::NAME), 'a' => '<a href="' . $e($url('/admin/seo')) . '">', '/a' => '</a>']) ?></p>
  <?php endif; ?>

  <h3><?= $e($t('Tema e costruttori di pagine')) ?></h3>
  <?php if ($a['themes'] === [] && $a['generators'] === []): ?><p class="muted"><?= $e($t('Nessuna informazione sul tema.')) ?></p><?php else: ?>
  <ul class="import-findings">
    <?php if ($a['themes'] !== []): ?><li><strong><?= $e($t('Tema')) ?></strong>: <?= $e(implode(', ', $a['themes'])) ?><?= count($a['themes']) > 1 ? ' — ' . $th('più di un tema: di solito un {b}tema figlio{/b}, il cui functions.php contiene personalizzazioni invisibili all\'API (ne vedi qui sopra solo gli effetti).', ['b' => '<strong>', '/b' => '</strong>']) : '' ?></li><?php endif; ?>
    <?php foreach ($a['generators'] as $g): ?><li><strong><?= $e($t('Generato da')) ?></strong>: <?= $e((string)$g) ?></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if ($a['theme_files'] !== []): ?>
  <p class="help"><?= $e($t('File JavaScript del tema, da aprire se contengono personalizzazioni da portare in un frammento:')) ?></p>
  <ul class="import-findings">
    <?php foreach ($a['theme_files'] as $f): ?><li class="mono import-break"><?= $e((string)$f) ?></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if ($a['external'] !== []): ?>
  <h3><?= $e($t('Script da altri siti')) ?></h3>
  <p class="help mt-0"><?= $th('Script caricati da siti esterni non riconosciuti: se servono ancora, il sito va ammesso in {a}Sicurezza del sito{/a}.', ['a' => '<a href="' . $e($url('/admin/security')) . '">', '/a' => '</a>']) ?></p>
  <ul class="import-findings">
    <?php foreach ($a['external'] as $o): ?><li class="mono import-break"><?= $e((string)$o) ?></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php endif; ?>
</div>

<div class="card">
  <h2><?= $e($t('Cosa resta invisibile')) ?></h2>
  <ul class="import-findings">
    <?php foreach (\Aktora\Import\MigrationReport::invisible() as $line): ?><li><?= $e($line) ?></li><?php endforeach; ?>
    <?php if (!$m['auth']): ?><li><?= $e($t('Senza password per le applicazioni: bozze, elenco completo dei plugin, snippet e redirect dei plugin.')) ?></li><?php endif; ?>
  </ul>
</div>
