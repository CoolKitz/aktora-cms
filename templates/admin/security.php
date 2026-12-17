<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Sicurezza del sito'; $currentPath = '/admin/security'; ob_start();
use Aktora\Security\PublicCsp;
/** @var string $mode @var array{script: list<string>, connect: list<string>, frame: list<string>, form: list<string>} $extra */
$modeHelp = [
    'off' => 'Nessuna protezione aggiuntiva: il sito funziona come prima.',
    'report' => ('Niente viene bloccato: i browser dei visitatori segnalano ad ' . \Aktora\Core\Brand::NAME . ' cosa sarebbe bloccato, e lo vedi qui sotto. Il modo giusto per cominciare.'),
    'enforce' => 'I browser bloccano tutto quello che non è ammesso. Attivala quando le segnalazioni sono pulite.',
];
$fields = [
    'script' => ['Altri siti per gli script', 'https://cdn.esempio.it', 'Ammessi anche per le connessioni (fetch).'],
    'connect' => ['Altri siti solo per le connessioni', 'https://api.esempio.it', 'Servizi che le pagine chiamano con fetch, senza caricarne script.'],
    'frame' => ['Altri siti per i riquadri (iframe)', 'https://www.openstreetmap.org', 'Mappe, video, prenotazioni e altri contenuti incorporati.'],
    'form' => ['Altri siti a cui inviare i moduli', 'https://esempio.us1.list-manage.com', ('Moduli che inviano fuori dal sito (Mailchimp, PayPal, Brevo…). Le pagine di ringraziamento esterne dei moduli di ' . \Aktora\Core\Brand::NAME . ' sono già ammesse.')],
];
$allowForm = static function (string $kind, string $origin) use ($e, $url, $csrf): string {
    $open = in_array($kind, ['script', 'connect'], true) && PublicCsp::isOpenHost($origin);
    return '<form method="post" action="' . $e($url('/admin/security/allow')) . '" class="csp-allow"><input type="hidden" name="_token" value="' . $e($csrf) . '">'
        . '<input type="hidden" name="kind" value="' . $e($kind) . '"><input type="hidden" name="origin" value="' . $e($origin) . '">'
        . ($open ? '<label class="check csp-open"><input type="checkbox" name="confirm_open" value="1" required> <span>Qui chiunque pubblica file: lo ammetto lo stesso</span></label>' : '')
        . '<button class="btn btn-ghost btn-sm" type="submit">Ammetti</button></form>';
};
?>
<div class="toolbar">
  <h1>Sicurezza del sito</h1>
  <span class="badge<?= $mode === 'enforce' ? ' badge-ok' : '' ?>"><?= $e(PublicCsp::MODES[$mode]) ?></span>
</div>
<p class="lead">Una regola (Content-Security-Policy) che dice al browser di chi visita il sito quali script e quali siti esterni le pagine possono usare. Blocca il codice nascosto negli attributi (<code>onclick=</code>, <code>onerror=</code>), i link <code>javascript:</code>, gli script e i riquadri da siti non ammessi ed <code>eval()</code>: le vie più comuni con cui codice estraneo prova a girare in una pagina.</p>
<?php if ($manual !== ''): ?><div class="flash flash-warn">In <a href="<?= $e($url('/admin/settings')) ?>">Impostazioni</a> (o in <code>config.php</code>) c'è una CSP scritta a mano: è quella che il sito usa, e le impostazioni di questa pagina non vengono applicate finché non la togli.</div><?php endif; ?>
<?php if ($baseLength > PublicCsp::HEADER_WARN): ?><div class="flash flash-warn">La regola è lunga (<?= (int)$baseLength ?> caratteri prima delle impronte degli script): alcuni server rifiutano risposte con intestazioni oltre gli 8.000 caratteri. Togli i siti che non servono.</div><?php endif; ?>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<form method="post" action="<?= $e($url('/admin/security')) ?>" class="card">
  <h2>Protezione</h2>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="csp-modes">
    <?php foreach (PublicCsp::MODES as $value => $label): ?>
    <label class="check csp-mode"><input type="radio" name="mode" value="<?= $e($value) ?>" <?= $mode === $value ? 'checked' : '' ?>> <span><strong><?= $e($label) ?></strong><small class="muted"><?= $e($modeHelp[$value]) ?></small></span></label>
    <?php endforeach; ?>
  </div>
  <h3 class="tool-sub">Cosa ammette già da sola</h3>
  <ul class="help csp-auto">
    <li>Gli script scritti nelle pagine, nei frammenti, nello Stile del sito e quelli degli Strumenti: ognuno è riconosciuto dalla sua impronta, pagina per pagina.</li>
    <li>I servizi di <a href="<?= $e($url('/admin/tracking')) ?>">Monitoraggio e pixel</a> (Google Analytics, Tag Manager, Meta, LinkedIn, Clarity, iubenda) e i siti da cui i codici personalizzati caricano script e riquadri.</li>
    <li>YouTube, Vimeo e Google Maps se "Video e mappe con consenso" è acceso; la verifica anti-bot (Turnstile) se è configurata; le pagine di ringraziamento esterne dei moduli.</li>
    <li>Immagini, fogli di stile, font e media da qualsiasi sito https: non possono eseguire codice.</li>
  </ul>
  <p class="help"><strong>Cosa non può fare:</strong> le pagine sono in cache, quindi le impronte si calcolano sulla pagina finita, e un intero <code>&lt;script&gt;</code> che ci finisse dentro per un errore verrebbe ammesso. Non limita neanche immagini e stili, che restano liberi. Resta un'ottima protezione in più, non una garanzia.</p>
  <p class="help"><strong>Codici che caricano altri script da soli</strong> (chat, mappe di calore, HubSpot, Hotjar, TikTok…): <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> vede solo il primo sito. Gli altri compaiono nelle segnalazioni in "Solo segnalazione" e si ammettono da lì.<?php if ($gtm): ?> <strong>Google Tag Manager:</strong> i siti dei tag che aggiungi lì vanno elencati qui; i tag "HTML personalizzato" e le variabili "JavaScript personalizzato" non funzionano con la protezione attiva.<?php endif; ?></p>

  <div class="field-row">
    <?php foreach ($fields as $kind => [$label, $placeholder, $help]): ?>
    <div>
      <label for="csp-<?= $e($kind) ?>"><?= $e($label) ?></label>
      <textarea id="csp-<?= $e($kind) ?>" name="extra_<?= $e($kind) ?>" rows="3" class="mono" placeholder="<?= $e($placeholder) ?>"><?= $e(implode("\n", $extra[$kind])) ?></textarea>
      <p class="help"><?= $e($help) ?></p>
    </div>
    <?php endforeach; ?>
  </div>
  <p class="help">Uno per riga, solo siti https. Per tutti i sottodomini: <code>https://*.esempio.it</code> (non su domini condivisi come <code>*.github.io</code> o <code>*.co.uk</code>). Attenzione ai siti dove chiunque pubblica file (jsdelivr, unpkg, github.io…): ammetterli per gli script ammette il codice di tutti.</p>
  <div class="actions"><button class="btn" type="submit">Salva</button></div>
</form>

<?php if ($suggestions['script'] !== [] || $suggestions['frame'] !== [] || $suggestions['form'] !== []): ?>
<div class="card">
  <h2>Trovati nelle tue pagine</h2>
  <p class="help">Le pagine pubblicate e i frammenti usano questi siti, che non sono ancora ammessi: con la protezione attiva non funzionerebbero. Ammettili se li riconosci.</p>
  <table>
    <thead><tr><th>Sito</th><th>Usato per</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($suggestions as $kind => $origins): foreach ($origins as $origin): ?>
      <tr><td class="mono"><?= $e($origin) ?></td><td><?= $e(PublicCsp::KINDS[$kind]) ?></td><td class="row-actions-cell"><?= $allowForm($kind, $origin) ?></td></tr>
    <?php endforeach; endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if ($handlers !== []): ?>
<div class="card">
  <h2>Da sistemare prima di attivarla</h2>
  <p class="help">Questi contenuti usano attributi come <code>onclick=</code> o link <code>javascript:</code>: con la protezione attiva smettono di funzionare. Sposta il codice nel campo JS (per esempio <code>document.querySelector('#bottone').addEventListener('click', …)</code>).</p>
  <ul>
    <?php foreach ($handlers as $h): ?>
    <li><a href="<?= $e($url($h['kind'] === 'page' ? '/admin/pages/' . $h['id'] . '/edit' : '/admin/snippets/' . $h['id'] . '/edit')) ?>"><?= $e($h['title']) ?></a> <span class="muted">(<?= $h['kind'] === 'page' ? 'pagina' : 'frammento' ?>, <?= (int)$h['count'] ?>)</span></li>
    <?php endforeach; ?>
  </ul>
</div>
<?php endif; ?>

<div class="card">
  <div class="toolbar">
    <h2 class="flush">Segnalazioni dei browser</h2>
    <?php if ($reports !== []): ?><form method="post" action="<?= $e($url('/admin/security/clear')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost btn-sm" type="submit">Svuota</button></form><?php endif; ?>
  </div>
  <?php if ($reports === []): ?>
  <p class="muted"><?= $mode === 'off' ? 'Con la protezione spenta non arrivano segnalazioni.' : 'Nessuna segnalazione: i browser non hanno trovato niente da bloccare.' ?></p>
  <?php else: ?>
  <p class="help">Cosa i browser hanno bloccato (o avrebbero bloccato, in "Solo segnalazione"). <strong>inline</strong> = codice scritto nell'HTML (di solito un <code>onclick=</code>); <strong>eval</strong> = una libreria che costruisce codice al volo. Nessun dato dei visitatori viene salvato.</p>
  <div class="flash flash-warn">Le segnalazioni arrivano a un indirizzo pubblico: chiunque può inventarne. Ammetti solo siti che riconosci come usati dalle tue pagine.</div>
  <table>
    <thead><tr><th>Pagina</th><th>Regola</th><th>Bloccato</th><th>Volte</th><th>Ultima</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($reports as $r): $origin = PublicCsp::origin((string)$r['blocked']); $kind = PublicCsp::reportKind((string)$r['directive']); ?>
      <tr>
        <td class="mono"><?= $e((string)$r['path']) ?></td>
        <td class="mono"><?= $e((string)$r['directive']) ?></td>
        <td class="mono"><?= $e((string)$r['blocked']) ?></td>
        <td><?= (int)$r['hits'] ?></td>
        <td class="nowrap"><?= $e($time->format((string)$r['last_seen'])) ?></td>
        <td class="row-actions-cell"><?php if ($origin !== null && $kind !== null && str_starts_with((string)$r['blocked'], 'https://')): ?><?= $allowForm($kind, $origin) ?><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<details class="card robots-preview">
  <summary>La regola che il sito invia</summary>
  <pre class="json-preview"><?= $e(implode("\n", $policyLines)) ?></pre>
  <p class="help"><code>'sha256-…'</code> sta per le impronte degli script di ciascuna pagina, calcolate a ogni visita. Una pagina con più di <?= PublicCsp::HASHES_MAX ?> script ammette gli script nell'HTML in blocco (protezione ridotta, segnalata in "Controllo pagine").</p>
</details>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
