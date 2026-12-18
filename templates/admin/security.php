<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Sicurezza del sito'); $currentPath = '/admin/security'; ob_start();
use Aktora\Security\PublicCsp;
/** @var string $mode @var array{script: list<string>, connect: list<string>, frame: list<string>, form: list<string>} $extra */
$modeHelp = [
    'off' => $t('Nessuna protezione aggiuntiva: il sito funziona come prima.'),
    'report' => $t('Niente viene bloccato: i browser dei visitatori segnalano ad {brand} cosa sarebbe bloccato, e lo vedi qui sotto. Il modo giusto per cominciare.', ['brand' => \Aktora\Core\Brand::NAME]),
    'enforce' => $t('I browser bloccano tutto quello che non è ammesso. Attivala quando le segnalazioni sono pulite.'),
];
$fields = [
    'script' => [$t('Altri siti per gli script'), $t('https://cdn.esempio.it'), $t('Ammessi anche per le connessioni (fetch).')],
    'connect' => [$t('Altri siti solo per le connessioni'), $t('https://api.esempio.it'), $t('Servizi che le pagine chiamano con fetch, senza caricarne script.')],
    'frame' => [$t('Altri siti per i riquadri (iframe)'), 'https://www.openstreetmap.org', $t('Mappe, video, prenotazioni e altri contenuti incorporati.')],
    'form' => [$t('Altri siti a cui inviare i moduli'), $t('https://esempio.us1.list-manage.com'), $t('Moduli che inviano fuori dal sito (Mailchimp, PayPal, Brevo…). Le pagine di ringraziamento esterne dei moduli di {brand} sono già ammesse.', ['brand' => \Aktora\Core\Brand::NAME])],
];
$allowForm = static function (string $kind, string $origin) use ($e, $t, $url, $csrf): string {
    $open = in_array($kind, ['script', 'connect'], true) && PublicCsp::isOpenHost($origin);
    return '<form method="post" action="' . $e($url('/admin/security/allow')) . '" class="csp-allow"><input type="hidden" name="_token" value="' . $e($csrf) . '">'
        . '<input type="hidden" name="kind" value="' . $e($kind) . '"><input type="hidden" name="origin" value="' . $e($origin) . '">'
        . ($open ? '<label class="check csp-open"><input type="checkbox" name="confirm_open" value="1" required> <span>' . $e($t('Qui chiunque pubblica file: lo ammetto lo stesso')) . '</span></label>' : '')
        . '<button class="btn btn-ghost btn-sm" type="submit">' . $e($t('Ammetti')) . '</button></form>';
};
?>
<div class="toolbar">
  <h1><?= $e($t('Sicurezza del sito')) ?></h1>
  <span class="badge<?= $mode === 'enforce' ? ' badge-ok' : '' ?>"><?= $e(PublicCsp::modeLabel($mode)) ?></span>
</div>
<p class="lead"><?= $th('Una regola (Content-Security-Policy) che dice al browser di chi visita il sito quali script e quali siti esterni le pagine possono usare. Blocca il codice nascosto negli attributi ({onclick}, {onerror}), i link {js}, gli script e i riquadri da siti non ammessi ed {eval}: le vie più comuni con cui codice estraneo prova a girare in una pagina.', ['onclick' => '<code>onclick=</code>', 'onerror' => '<code>onerror=</code>', 'js' => '<code>javascript:</code>', 'eval' => '<code>eval()</code>']) ?></p>
<?php if ($manual !== ''): ?><div class="flash flash-warn"><?= $th('In {a}Impostazioni{/a} (o in {code}) c\'è una CSP scritta a mano: è quella che il sito usa, e le impostazioni di questa pagina non vengono applicate finché non la togli.', ['a' => '<a href="' . $e($url('/admin/settings')) . '">', '/a' => '</a>', 'code' => '<code>config.php</code>']) ?></div><?php endif; ?>
<?php if ($baseLength > PublicCsp::HEADER_WARN): ?><div class="flash flash-warn"><?= $e($t('La regola è lunga ({n} caratteri prima delle impronte degli script): alcuni server rifiutano risposte con intestazioni oltre gli 8.000 caratteri. Togli i siti che non servono.', ['n' => (int)$baseLength])) ?></div><?php endif; ?>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<form method="post" action="<?= $e($url('/admin/security')) ?>" class="card">
  <h2><?= $e($t('Protezione')) ?></h2>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="csp-modes">
    <?php foreach (array_keys(PublicCsp::MODES) as $value): ?>
    <label class="check csp-mode"><input type="radio" name="mode" value="<?= $e($value) ?>" <?= $mode === $value ? 'checked' : '' ?>> <span><strong><?= $e(PublicCsp::modeLabel($value)) ?></strong><small class="muted"><?= $e($modeHelp[$value]) ?></small></span></label>
    <?php endforeach; ?>
  </div>
  <h3 class="tool-sub"><?= $e($t('Cosa ammette già da sola')) ?></h3>
  <ul class="help csp-auto">
    <li><?= $e($t('Gli script scritti nelle pagine, nei frammenti, nello Stile del sito e quelli degli Strumenti: ognuno è riconosciuto dalla sua impronta, pagina per pagina.')) ?></li>
    <li><?= $th('I servizi di {a}Monitoraggio e pixel{/a} (Google Analytics, Tag Manager, Meta, LinkedIn, Clarity, iubenda) e i siti da cui i codici personalizzati caricano script e riquadri.', ['a' => '<a href="' . $e($url('/admin/tracking')) . '">', '/a' => '</a>']) ?></li>
    <li><?= $e($t('YouTube, Vimeo e Google Maps se "Video e mappe con consenso" è acceso; la verifica anti-bot (Turnstile) se è configurata; le pagine di ringraziamento esterne dei moduli.')) ?></li>
    <li><?= $e($t('Immagini, fogli di stile, font e media da qualsiasi sito https: non possono eseguire codice.')) ?></li>
  </ul>
  <p class="help"><?= $th('{b}Cosa non può fare:{/b} le pagine sono in cache, quindi le impronte si calcolano sulla pagina finita, e un intero {script} che ci finisse dentro per un errore verrebbe ammesso. Non limita neanche immagini e stili, che restano liberi. Resta un\'ottima protezione in più, non una garanzia.', ['b' => '<strong>', '/b' => '</strong>', 'script' => '<code>&lt;script&gt;</code>']) ?></p>
  <p class="help"><?= $th('{b}Codici che caricano altri script da soli{/b} (chat, mappe di calore, HubSpot, Hotjar, TikTok…): {brand} vede solo il primo sito. Gli altri compaiono nelle segnalazioni in "Solo segnalazione" e si ammettono da lì.', ['b' => '<strong>', '/b' => '</strong>', 'brand' => $e(\Aktora\Core\Brand::NAME)]) ?><?php if ($gtm): ?> <?= $th('{b}Google Tag Manager:{/b} i siti dei tag che aggiungi lì vanno elencati qui; i tag "HTML personalizzato" e le variabili "JavaScript personalizzato" non funzionano con la protezione attiva.', ['b' => '<strong>', '/b' => '</strong>']) ?><?php endif; ?></p>

  <div class="field-row">
    <?php foreach ($fields as $kind => [$label, $placeholder, $help]): ?>
    <div>
      <label for="csp-<?= $e($kind) ?>"><?= $e($label) ?></label>
      <textarea id="csp-<?= $e($kind) ?>" name="extra_<?= $e($kind) ?>" rows="3" class="mono" placeholder="<?= $e($placeholder) ?>"><?= $e(implode("\n", $extra[$kind])) ?></textarea>
      <p class="help"><?= $e($help) ?></p>
    </div>
    <?php endforeach; ?>
  </div>
  <p class="help"><?= $th('Uno per riga, solo siti https. Per tutti i sottodomini: {example} (non su domini condivisi come {github} o {couk}). Attenzione ai siti dove chiunque pubblica file (jsdelivr, unpkg, github.io…): ammetterli per gli script ammette il codice di tutti.', ['example' => '<code>' . $e($t('https://*.esempio.it')) . '</code>', 'github' => '<code>*.github.io</code>', 'couk' => '<code>*.co.uk</code>']) ?></p>
  <div class="actions"><button class="btn" type="submit"><?= $e($t('Salva')) ?></button></div>
</form>

<?php if ($suggestions['script'] !== [] || $suggestions['frame'] !== [] || $suggestions['form'] !== []): ?>
<div class="card">
  <h2><?= $e($t('Trovati nelle tue pagine')) ?></h2>
  <p class="help"><?= $e($t('Le pagine pubblicate e i frammenti usano questi siti, che non sono ancora ammessi: con la protezione attiva non funzionerebbero. Ammettili se li riconosci.')) ?></p>
  <table>
    <thead><tr><th><?= $e($t('Sito')) ?></th><th><?= $e($t('Usato per')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($suggestions as $kind => $origins): foreach ($origins as $origin): ?>
      <tr><td class="mono"><?= $e($origin) ?></td><td><?= $e(PublicCsp::kindLabel((string)$kind)) ?></td><td class="row-actions-cell"><?= $allowForm($kind, $origin) ?></td></tr>
    <?php endforeach; endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if ($handlers !== []): ?>
<div class="card">
  <h2><?= $e($t('Da sistemare prima di attivarla')) ?></h2>
  <p class="help"><?= $th('Questi contenuti usano attributi come {onclick} o link {js}: con la protezione attiva smettono di funzionare. Sposta il codice nel campo JS (per esempio {example}).', ['onclick' => '<code>onclick=</code>', 'js' => '<code>javascript:</code>', 'example' => '<code>' . $e($t('document.querySelector(\'#bottone\').addEventListener(\'click\', …)')) . '</code>']) ?></p>
  <ul>
    <?php foreach ($handlers as $h): ?>
    <li><a href="<?= $e($url($h['kind'] === 'page' ? '/admin/pages/' . $h['id'] . '/edit' : '/admin/snippets/' . $h['id'] . '/edit')) ?>"><?= $e($h['title']) ?></a> <span class="muted">(<?= $e($h['kind'] === 'page' ? $t('pagina') : $t('frammento')) ?>, <?= (int)$h['count'] ?>)</span></li>
    <?php endforeach; ?>
  </ul>
</div>
<?php endif; ?>

<div class="card">
  <div class="toolbar">
    <h2 class="flush"><?= $e($t('Segnalazioni dei browser')) ?></h2>
    <?php if ($reports !== []): ?><form method="post" action="<?= $e($url('/admin/security/clear')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Svuota')) ?></button></form><?php endif; ?>
  </div>
  <?php if ($reports === []): ?>
  <p class="muted"><?= $e($mode === 'off' ? $t('Con la protezione spenta non arrivano segnalazioni.') : $t('Nessuna segnalazione: i browser non hanno trovato niente da bloccare.')) ?></p>
  <?php else: ?>
  <p class="help"><?= $th('Cosa i browser hanno bloccato (o avrebbero bloccato, in "Solo segnalazione"). {inline} = codice scritto nell\'HTML (di solito un {onclick}); {eval} = una libreria che costruisce codice al volo. Nessun dato dei visitatori viene salvato.', ['inline' => '<strong>inline</strong>', 'eval' => '<strong>eval</strong>', 'onclick' => '<code>onclick=</code>']) ?></p>
  <div class="flash flash-warn"><?= $e($t('Le segnalazioni arrivano a un indirizzo pubblico: chiunque può inventarne. Ammetti solo siti che riconosci come usati dalle tue pagine.')) ?></div>
  <table>
    <thead><tr><th><?= $e($t('Pagina')) ?></th><th><?= $e($t('Regola')) ?></th><th><?= $e($t('Bloccato')) ?></th><th><?= $e($t('Volte')) ?></th><th><?= $e($t('Ultima')) ?></th><th></th></tr></thead>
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
  <summary><?= $e($t('La regola che il sito invia')) ?></summary>
  <pre class="json-preview"><?= $e(implode("\n", $policyLines)) ?></pre>
  <p class="help"><?= $th('{code} sta per le impronte degli script di ciascuna pagina, calcolate a ogni visita. Una pagina con più di {n} script ammette gli script nell\'HTML in blocco (protezione ridotta, segnalata in "Controllo pagine").', ['code' => '<code>\'sha256-…\'</code>', 'n' => (string)PublicCsp::HASHES_MAX]) ?></p>
</details>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
