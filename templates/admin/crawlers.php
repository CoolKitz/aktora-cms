<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Crawler e AI'; $currentPath = '/admin/crawlers'; ob_start();
$editable = $can('manage_settings');
$off = $editable ? '' : ' disabled';
$blockedSet = array_flip($values['blocked']);
$purposeHelp = [
    'training' => 'Raccolgono pagine per addestrare i modelli. Bloccarli non toglie il sito dalle risposte delle AI che cercano sul web.',
    'search' => 'Indicizzano il sito per le risposte con fonti (ricerca di ChatGPT, Claude, Perplexity). Bloccarli può togliere il sito da quelle risposte.',
    'user' => 'Aprono una pagina perché un utente l\'ha chiesto in quel momento in una chat. Bloccarli impedisce di leggere il sito anche a chi lo cita apposta.',
];
?>
<div class="toolbar">
  <h1>Crawler e AI</h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/seo')) ?>">SEO e condivisione</a>
</div>
<p class="lead">Quali bot possono leggere il sito, cosa trovano in <code>robots.txt</code> e <code>llms.txt</code>, e chi è passato davvero.</p>
<?php if (!$editable): ?><div class="flash flash-warn">Puoi consultare il registro; per cambiare le impostazioni serve un amministratore.</div><?php endif; ?>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<form method="post" action="<?= $e($url('/admin/crawlers')) ?>">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="flow">

  <div class="card">
    <h2>Bot AI</h2>
    <p class="help">Un bot bloccato riceve in <code>robots.txt</code> l'indicazione di non leggere il sito. È una richiesta, non un divieto: OpenAI, Anthropic, Google, Apple e gli altri grandi dichiarano di rispettarla; i bot scorretti no. Di default sono tutti permessi.</p>
    <?php foreach (['training', 'search', 'user'] as $purpose): ?>
    <h3 class="bot-group"><?= $e(\Aktora\Seo\Crawlers::PURPOSES[$purpose]) ?></h3>
    <p class="help"><?= $e($purposeHelp[$purpose]) ?></p>
    <div class="bot-list">
      <?php foreach (\Aktora\Seo\Crawlers::blockable() as $id => $bot): if ($bot[2] !== $purpose) { continue; } ?>
      <label class="check bot-item">
        <input type="checkbox" name="block[]" value="<?= $e($id) ?>" <?= isset($blockedSet[$id]) ? 'checked' : '' ?><?= $off ?>>
        <span><strong><?= $e($bot[0]) ?></strong> <small><?= $e($bot[1]) ?><?= $bot[3] === null ? ' · solo robots.txt' : '' ?></small></span>
      </label>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
    <p class="help">"Solo robots.txt": Google-Extended e Applebot-Extended non sono bot che visitano il sito, ma indicazioni lette da Googlebot e Applebot per decidere se usare le pagine per l'AI. Non compaiono nel registro e il blocco con 403 non li riguarda (bloccherebbe la ricerca normale).</p>
    <?php if ($editable): ?><div class="actions"><button class="btn btn-ghost btn-sm" type="submit" name="preset" value="training">Blocca solo l'addestramento e salva</button></div><?php endif; ?>

    <h2>Blocco reale</h2>
    <label class="check"><input type="checkbox" name="ai_bots_enforce" value="1" <?= $values['ai_bots_enforce'] === '1' ? 'checked' : '' ?><?= $off ?>> Rispondi "accesso negato" (403) ai bot bloccati che chiedono comunque una pagina</label>
    <p class="help">Funziona solo con i bot che si presentano con il loro nome: chi si finge un browser passa lo stesso. <code>robots.txt</code> resta sempre leggibile, così il bot può scoprire di essere bloccato. Se il sito è dietro una CDN (per esempio Cloudflare) con la cache delle pagine attiva, un bot può ricevere la copia salvata dalla CDN senza passare da <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>: in quel caso il blocco va impostato anche nella CDN.</p>
  </div>

  <div class="card">
    <h2>robots.txt</h2>
    <label for="robots_extra">Righe aggiuntive</label>
    <textarea id="robots_extra" name="robots_extra" class="mono" rows="6" maxlength="<?= \Aktora\Seo\Crawlers::ROBOTS_EXTRA_MAX ?>" placeholder="User-agent: *&#10;Disallow: /area-riservata"<?= $off ?>><?= $e($values['robots_extra']) ?></textarea>
    <p class="help">Aggiunte dopo le regole fisse di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> (pannello, moduli) e i bot bloccati sopra. Se non inizi con una riga <code>User-agent:</code>, <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> aggiunge <code>User-agent: *</code> davanti, così le regole valgono per tutti e non si mescolano con quelle dei bot bloccati. Per escludere una pagina dai motori di ricerca è meglio "Escludi dai motori di ricerca" nell'editor della pagina: <code>robots.txt</code> impedisce di leggerla, ma non di elencarla.</p>
    <details class="robots-preview">
      <summary>robots.txt attuale</summary>
      <pre class="json-preview"><?= $e($robotsPreview) ?></pre>
    </details>
  </div>

  <div class="card">
    <h2>llms.txt <span class="badge badge-warn">sperimentale</span></h2>
    <label class="check"><input type="checkbox" name="llms_enabled" value="1" <?= $values['llms_enabled'] === '1' ? 'checked' : '' ?><?= $off ?>> Pubblica <code>/llms.txt</code> e <code>/llms-full.txt</code></label>
    <p class="help"><code>llms.txt</code> è una proposta (<a href="https://llmstxt.org/" target="_blank" rel="noopener">llmstxt.org</a>), <strong>non uno standard</strong>: nessuna grande azienda AI si è impegnata a leggerlo. È un indice in Markdown delle pagine con la loro descrizione; <code>llms-full.txt</code> contiene anche il testo di ogni pagina, così un assistente che lo apre (per esempio quando un utente gli passa il link) legge tutto il sito in una volta, senza menu, script e moduli. Restano fuori le pagine escluse dai motori di ricerca o dalla sitemap, il testo creato da JavaScript e quello di frammenti e moduli (menu e footer si ripeterebbero in ogni pagina). Con i plugin WordPress attivi, le pagine che contengono shortcode compaiono senza testo.</p>
    <div class="field-row">
      <div><label for="llms_summary">Presentazione breve</label>
        <input type="text" id="llms_summary" name="llms_summary" value="<?= $e($values['llms_summary']) ?>" maxlength="<?= \Aktora\Seo\LlmsText::SUMMARY_MAX ?>" placeholder="Studio di architettura a Torino: progetti residenziali e ristrutturazioni."<?= $off ?>>
        <p class="help">Una frase: chi siete e cosa fate.</p></div>
      <div><label for="llms_details">Informazioni utili (facoltative)</label>
        <textarea id="llms_details" name="llms_details" rows="3" maxlength="<?= \Aktora\Seo\LlmsText::DETAILS_MAX ?>"<?= $off ?>><?= $e($values['llms_details']) ?></textarea>
        <p class="help">Testo libero in Markdown: zona servita, orari, come contattarvi.</p></div>
    </div>
    <?php if ($values['llms_enabled'] === '1' && $siteUrl !== ''): ?>
    <p class="help">Online: <a href="<?= $e($siteUrl . '/llms.txt') ?>" target="_blank" rel="noopener">llms.txt</a> · <a href="<?= $e($siteUrl . '/llms-full.txt') ?>" target="_blank" rel="noopener">llms-full.txt</a></p>
    <?php endif; ?>
  </div>

  <div class="card">
    <h2>Registro</h2>
    <label class="check"><input type="checkbox" name="crawler_log_enabled" value="1" <?= $values['crawler_log_enabled'] === '1' ? 'checked' : '' ?><?= $off ?>> Conta le visite dei bot conosciuti</label>
    <p class="help">Solo i bot dell'elenco, riconosciuti dal nome con cui si presentano (che chiunque può imitare: i numeri sono indicativi). Niente indirizzi IP. Si tengono 90 giorni.</p>
  </div>
  </div>

  <?php if ($editable): ?><div class="actions"><button class="btn" type="submit">Salva</button></div><?php endif; ?>
</form>

<div class="card">
  <div class="toolbar">
    <h2 class="flush">Visite degli ultimi 30 giorni</h2>
    <?php if ($editable && $report !== []): ?>
    <form method="post" action="<?= $e($url('/admin/crawlers/clear-log')) ?>">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <button class="btn btn-ghost btn-sm" type="submit" data-confirm="Svuotare il registro dei crawler?">Svuota il registro</button>
    </form>
    <?php endif; ?>
  </div>
  <?php if ($report === []): ?>
  <p class="muted">Nessuna visita registrata<?= $values['crawler_log_enabled'] === '1' ? ' finora' : ': il registro è spento' ?>.</p>
  <?php else: ?>
  <table>
    <thead><tr><th>Bot</th><th>Tipo</th><th>Stato</th><th class="num">Pagine</th><th class="num">robots.txt</th><th>Ultima visita</th></tr></thead>
    <tbody>
    <?php foreach ($report as $r): $bot = \Aktora\Seo\Crawlers::BOTS[$r['id']]; $isBlocked = isset($blockedSince[$r['id']]); ?>
      <tr>
        <td><strong><?= $e($bot[0]) ?></strong><br><small class="muted"><?= $e($bot[1]) ?></small></td>
        <td><?= $e(\Aktora\Seo\Crawlers::PURPOSES[$bot[2]]) ?></td>
        <td>
          <?php if ($bot[2] === 'search_engine'): ?><span class="badge">non gestito qui</span>
          <?php elseif ($isBlocked): ?><span class="badge badge-err">bloccato</span>
          <?php else: ?><span class="badge badge-ok">permesso</span><?php endif; ?>
          <?php if ($r['ignores_block']): ?><br><span class="badge badge-warn" title="Ha chiesto pagine più di un giorno dopo il blocco">ignora il blocco</span><?php endif; ?>
          <?php if ($r['refused'] > 0): ?><br><small class="muted">respinte con 403: <?= (int)$r['refused'] ?></small><?php endif; ?>
        </td>
        <td class="num"><?= (int)$r['hits'] ?></td>
        <td class="num"><?= (int)$r['robots_reads'] ?></td>
        <td><?php if ($r['last_seen'] !== null): ?><?= $e($time->format($r['last_seen'])) ?><br><small class="mono muted"><?= $e((string)$r['last_path']) ?></small><?php else: ?><span class="muted">solo robots.txt</span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
