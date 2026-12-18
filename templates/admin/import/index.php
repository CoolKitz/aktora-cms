<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Importa da WordPress'); $currentPath = '/admin/pages'; ob_start();
$statusLabel = ['reading' => [$t('lettura in corso'), 'badge-warn'], 'ready' => [$t('da avviare'), 'badge-warn'], 'running' => [$t('in corso'), 'badge-warn'], 'done' => [$t('completata'), 'badge-ok'], 'failed' => [$t('non riuscita'), 'badge-err']];
?>
<div class="toolbar">
  <h1><?= $e($t('Importa da WordPress')) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/pages')) ?>"><?= $e($t('Torna alle pagine')) ?></a>
</div>
<p class="lead"><?= $e($t('Porta in {brand} pagine e articoli di un sito WordPress, con le immagini. Tutto arriva in bozza: niente va online finché non lo pubblichi.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>

<form method="post" action="<?= $e($url('/admin/import/connect')) ?>" class="card" autocomplete="off">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <h2><?= $e($t('Collega il sito WordPress')) ?></h2>
  <p class="help mt-0"><?= $e($t('{brand} legge il sito dall\'API REST di WordPress: non serve esportare nulla. Si collega solo in https.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <label for="wp-site"><?= $e($t('Indirizzo del sito')) ?></label>
  <input type="text" id="wp-site" name="site" inputmode="url" placeholder="<?= $e($t('https://www.esempio.it')) ?>" required maxlength="250" autocapitalize="off" spellcheck="false">
  <details class="import-auth">
    <summary><?= $e($t('Anche bozze, plugin, snippet e redirect (facoltativo)')) ?></summary>
    <p class="help"><?= $th('Senza credenziali {brand} legge solo i contenuti pubblicati e analizza le pagine pubbliche. Con una {b}password per le applicazioni{/b} di un amministratore legge anche bozze e pagine private, l\'elenco dei plugin, il codice del plugin Code Snippets e i redirect del plugin Redirection. In WordPress: {b}Utenti → Profilo → Password per le applicazioni{/b}, scrivi un nome (es. "{brand}") e copia la password che appare. Non è la password con cui accedi.', ['brand' => htmlspecialchars(\Aktora\Core\Brand::NAME), 'b' => '<strong>', '/b' => '</strong>']) ?></p>
    <div class="field-row">
      <div>
        <label for="wp-user"><?= $e($t('Nome utente WordPress')) ?></label>
        <input type="text" id="wp-user" name="wp_user" maxlength="100" autocapitalize="off" spellcheck="false" autocomplete="off">
      </div>
      <div>
        <label for="wp-password"><?= $e($t('Password per le applicazioni')) ?></label>
        <input type="password" id="wp-password" name="wp_password" maxlength="200" autocomplete="new-password" placeholder="xxxx xxxx xxxx xxxx xxxx xxxx">
      </div>
    </div>
    <p class="help"><?= $e($t('{brand} la tiene solo mentre legge il sito, cifrata nella tua sessione: non la salva e non la scrive nei registri. Finita l\'importazione puoi revocarla dal profilo di WordPress.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  </details>
  <div class="actions"><button class="btn" type="submit"><?= $e($t('Collega e leggi il sito')) ?></button></div>
  <p class="help"><?= $e($t('Dopo la lettura vedrai l\'elenco di cosa verrà creato e il rapporto di migrazione (plugin, codice, tracciamento), e potrai scegliere prima di importare.')) ?></p>
</form>

<form method="post" action="<?= $e($url('/admin/import')) ?>" enctype="multipart/form-data" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <h2><?= $e($t('Oppure carica il file di esportazione')) ?></h2>
  <p class="help mt-0"><?= $th('Utile se il sito blocca l\'API REST o non è più online. In WordPress: {b}Strumenti → Esporta → Tutti i contenuti → Scarica il file di esportazione{/b}. Ottieni un file {code}: caricalo qui.', ['b' => '<strong>', '/b' => '</strong>', 'code' => '<code>.xml</code>']) ?> <?= $e($uploadMb < $maxMb ? $t('Al massimo {mb} MB su questo server (limite dell\'hosting).', ['mb' => (int)$uploadMb]) : $t('Al massimo {mb} MB su questo server.', ['mb' => (int)$uploadMb])) ?></p>
  <label for="wxr"><?= $e($t('File di esportazione (.xml)')) ?></label>
  <input type="file" id="wxr" name="wxr" accept=".xml,text/xml,application/xml" required>
  <div class="actions"><button class="btn btn-ghost" type="submit"><?= $e($t('Leggi il file')) ?></button></div>
</form>

<?php if ($imports !== []): ?>
<div class="card">
  <h2><?= $e($t('Importazioni')) ?></h2>
  <table>
    <thead><tr><th><?= $e($t('Sito')) ?></th><th><?= $e($t('Origine')) ?></th><th><?= $e($t('Stato')) ?></th><th><?= $e($t('Data')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($imports as $i): $st = $statusLabel[$i['status']] ?? [$i['status'], '']; ?>
      <tr>
        <td><a href="<?= $e($url('/admin/import/' . (int)$i['id'])) ?>"><?= $e($i['site_title'] ?: $i['base_url']) ?></a><br><small class="muted"><?= $e($i['base_url']) ?></small></td>
        <td><?= $i['original_name'] === \Aktora\Import\WpRestImport::SOURCE_LABEL ? $e($t('Collegamento al sito')) : '<span class="mono">' . $e($i['original_name']) . '</span>' ?></td>
        <td><span class="badge <?= $e($st[1]) ?>"><?= $e($st[0]) ?></span></td>
        <td class="nowrap"><?= $e($time->format($i['updated_at'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
