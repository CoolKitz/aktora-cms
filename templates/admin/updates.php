<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Aggiornamenti'); $currentPath = '/admin/updates'; ob_start();
$mb = static fn(int $b): string => number_format($b / 1048576, 1, ',', '.') . ' MB';
$newest = $check['newest'] ?? null;
$step = (string)($state['step'] ?? '');
$steps = \Aktora\Update\Updater::STEPS;
$ready = array_filter($requirements, static fn(array $r): bool => !$r['ok']) === [];
$vp = explode('.', $version);
$brand = htmlspecialchars(\Aktora\Core\Brand::NAME);
?>
<h1><?= $e($t('Aggiornamenti')) ?></h1>
<p class="lead"><?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> <strong><?= $e($version) ?></strong> · <?= $e($t('canale {channel}', ['channel' => \Aktora\Update\Updater::channelLabel($channel)])) ?></p>

<?php if ($busy): ?>
<div class="card" data-update-step="<?= $e($url('/admin/updates/step')) ?>" data-update-page="<?= $e($url('/admin/updates')) ?>">
  <h2><?= $e($t('Aggiornamento alla versione {version}', ['version' => (string)$state['to']])) ?></h2>
  <ol class="update-steps">
    <?php $past = true; foreach ($steps as $key => $label): if ($key === $step) $past = false; ?>
      <li data-step="<?= $e($key) ?>" class="<?= $past ? 'is-done' : ($key === $step ? 'is-current' : '') ?>"><?= $e(\Aktora\Update\Updater::stepLabel($key)) ?></li>
    <?php endforeach; ?>
  </ol>
  <p data-update-message class="help"><?= $e($t('Tieni aperta questa pagina finché non finisce: ci vuole circa un minuto. Durante la sostituzione del codice i visitatori vedono per qualche secondo "aggiornamento in corso".')) ?></p>
  <form method="post" action="<?= $e($url('/admin/updates/step')) ?>" data-update-manual>
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Continua')) ?></button>
  </form>
</div>
<?php elseif (in_array($step, ['failed', 'rolledback', 'rescue', 'rescue-db', 'rollback'], true)): ?>
<div class="card card-warn">
  <h2><?= $e($step === 'failed' ? $t('Aggiornamento non riuscito') : ($step === 'rolledback' ? $t('Tornato alla versione precedente') : $t('Aggiornamento da annullare'))) ?></h2>
  <p><?= $e((string)($state['message'] ?? '')) ?></p>
  <?php if ($step === 'failed'): ?><p class="help"><?= $e($t('Il codice del sito non è stato toccato.')) ?></p><?php endif; ?>
  <?php if (in_array($step, ['rescue', 'rescue-db', 'rollback'], true)): ?><p class="help"><?= $e($t('La nuova versione non ha superato la verifica e il ritorno indietro non è stato completato (forse la pagina è stata chiusa). Usa "Torna alla versione precedente" qui sotto.')) ?></p><?php endif; ?>
  <?php if (in_array($step, ['failed', 'rolledback'], true)): ?>
  <form method="post" action="<?= $e($url('/admin/updates/dismiss')) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Ho capito')) ?></button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!$busy): ?>
<div class="card">
  <div class="toolbar"><h2 class="mt-0"><?= $e($t('Versione disponibile')) ?></h2>
    <?php if ($hasKey): ?>
    <form method="post" action="<?= $e($url('/admin/updates/check')) ?>">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Controlla ora')) ?></button>
    </form>
    <?php endif; ?>
  </div>
  <?php if (!$hasKey): ?>
    <p><?= $th('Per ricevere gli aggiornamenti serve la {b}chiave di aggiornamento{/b} di questo sito: inseriscila qui sotto.', ['b' => '<strong>', '/b' => '</strong>']) ?></p>
  <?php elseif (($check['error'] ?? '') !== ''): ?>
    <div class="flash flash-error"><?= $e($check['error']) ?></div>
  <?php elseif ($newest === null): ?>
    <p><span class="badge badge-ok"><?= $e($t('aggiornato')) ?></span> <?= $e($t('Questo sito ha la versione più recente del canale.')) ?></p>
  <?php else: ?>
    <p><strong><?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> <?= $e($newest['version']) ?></strong><?= $newest['released'] !== '' ? ' · ' . $e($newest['released']) : '' ?> · <?= $e($mb((int)$newest['size'])) ?></p>
    <?php foreach ($check['notes'] ?? [] as $n): ?>
      <div class="update-notes">
        <h3><?= $e($n['version']) ?></h3>
        <p><?= nl2br($e($n['notes'])) ?></p>
      </div>
    <?php endforeach; ?>
    <ul class="checklist update-req">
      <?php foreach ($requirements as $r): ?>
        <li class="<?= $r['ok'] ? 'ok' : 'err' ?>"><?= $r['ok'] ? '✓' : '✗' ?> <?= $e($r['label']) ?><?= $r['detail'] !== '' ? ' <small class="muted">' . $e($r['detail']) . '</small>' : '' ?></li>
      <?php endforeach; ?>
    </ul>
    <?php if ($held): ?>
    <div class="flash flash-warn"><?= $th('Gli aggiornamenti di questo sito sono {b}sospesi da chi gestisce gli aggiornamenti{/b}: per ora non si può aggiornare, né a mano né da solo.', ['b' => '<strong>', '/b' => '</strong>']) ?></div>
    <?php else: ?>
    <form method="post" action="<?= $e($url('/admin/updates/start')) ?>" class="actions">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <input type="hidden" name="version" value="<?= $e($newest['version']) ?>">
      <button class="btn" type="submit" <?= $ready ? '' : 'disabled' ?>><?= $e($t('Aggiorna alla {version}', ['version' => $newest['version']])) ?></button>
      <span class="help"><?= $e($t('Prima dell\'aggiornamento viene fatto un backup di database e file; se la nuova versione non supera la verifica, il sito torna da solo alla versione attuale.')) ?></span>
    </form>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($check !== null): ?><p class="help"><?= $e($t('Ultimo controllo: {time}.', ['time' => $time->format(gmdate('Y-m-d H:i:s', (int)$check['checked']))])) ?></p><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($canRollback): ?>
<div class="card">
  <h2 class="mt-0"><?= $e($t('Torna alla versione precedente')) ?></h2>
  <p><?= $th('Rimette {brand} {version} e il database com\'era {b}subito prima dell\'aggiornamento{/b}{when}: quello che è cambiato dopo (pagine, moduli ricevuti, utenti, impostazioni) va perso.', ['brand' => $brand, 'version' => $e((string)$state['from']), 'b' => '<strong>', '/b' => '</strong>', 'when' => isset($state['started']) ? ' (' . $e($time->format(gmdate('Y-m-d H:i:s', (int)$state['started']))) . ')' : '']) ?></p>
  <?php if ($step === 'done'): ?><p class="help"><?= $e($t('Come in ogni ripristino, i token dell\'accesso AI e le app collegate vengono revocati: andranno ricreati.')) ?></p><?php endif; ?>
  <form method="post" action="<?= $e($url('/admin/updates/rollback')) ?>" class="inline">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input class="maxw-240" type="text" name="confirm" placeholder="<?= $e($t('Scrivi {word}', ['word' => $t('TORNA INDIETRO')])) ?>" required autocomplete="off" aria-label="<?= $e($t('Conferma')) ?>">
    <button class="btn btn-danger btn-sm" type="submit"><?= $e($t('Torna alla versione precedente')) ?></button>
  </form>
</div>
<?php endif; ?>

<?php if (!$busy): ?>
<div class="flow">
<form method="post" action="<?= $e($url('/admin/updates/auto')) ?>" class="card">
  <h2><?= $e($t('Aggiornamenti automatici e avvisi')) ?></h2>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <label class="check"><input type="checkbox" name="update_auto" value="1" <?= $auto['enabled'] ? 'checked' : '' ?>> <?= $e($t('Installa da sola le versioni di correzione (per esempio dalla {version} alla {minor}.x)', ['version' => $version, 'minor' => $vp[0] . '.' . $vp[1]])) ?></label>
  <p class="help"><?= $e($t('Le versioni nuove (per esempio la {next}) non si installano mai da sole: arriva un\'email e si aggiorna da qui. Sul canale Stabile una correzione si installa solo 48 ore dopo la sua uscita. Ogni aggiornamento automatico fa il backup e, se la nuova versione non supera la verifica, torna da solo alla precedente.', ['next' => $vp[0] . '.' . ((int)$vp[1] + 1)])) ?></p>
  <div class="field-row">
    <div>
      <label for="window_from"><?= $e($t('Dalle (ora del sito)')) ?></label>
      <select id="window_from" name="window_from"><?php for ($h = 0; $h < 24; $h++): ?><option value="<?= $h ?>" <?= $h === $auto['window'][0] ? 'selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option><?php endfor; ?></select>
    </div>
    <div>
      <label for="window_to"><?= $e($t('Alle')) ?></label>
      <select id="window_to" name="window_to"><?php for ($h = 0; $h < 24; $h++): ?><option value="<?= $h ?>" <?= $h === $auto['window'][1] ? 'selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option><?php endfor; ?></select>
    </div>
  </div>
  <p class="help"><?= $e($t('Con la stessa ora di inizio e fine la finestra resta sempre aperta.')) ?></p>
  <fieldset class="m-0">
    <legend><?= $e($t('Avvisi via email (versione nuova, esito degli aggiornamenti automatici)')) ?></legend>
    <?php foreach (\Aktora\Update\AutoUpdater::NOTIFY_MODES as $k => $label): ?>
      <label class="check"><input type="radio" name="update_notify" value="<?= $e($k) ?>" <?= $k === $auto['notify'] ? 'checked' : '' ?>> <?= $e(\Aktora\Update\AutoUpdater::notifyLabel($k)) ?></label>
    <?php endforeach; ?>
    <label for="update_notify_email" class="mt-s"><?= $e($t('Indirizzo')) ?></label>
    <input type="email" id="update_notify_email" name="update_notify_email" value="<?= $e($auto['email']) ?>" autocomplete="off" class="maxw-320">
  </fieldset>
  <h3 class="mt-l"><?= $e($t('Cron')) ?></h3>
  <p class="help"><?= $e($t('Senza cron il lavoro avanza con le visite al sito (dopo aver risposto al visitatore), quindi di notte un sito poco visitato può aggiornarsi in ritardo. Un cron lo rende puntuale.')) ?></p>
  <p class="help"><?= $th('{b}Cron web{/b} (hosting che chiama un indirizzo, come Ionos: anche una volta al giorno basta, con la finestra qui sopra che comprende l\'orario della chiamata, per esempio 00:00–06:00). Indirizzo da chiamare con HTTP GET:', ['b' => '<strong>', '/b' => '</strong>']) ?></p>
  <input type="text" readonly class="mono" value="<?= $e($cronUrl) ?>" aria-label="<?= $e($t('Indirizzo del cron')) ?>" data-select-all>
  <p class="help"><?= $e($cronLast > 0 ? $t('Ultima chiamata: {time}.', ['time' => $time->format(gmdate('Y-m-d H:i:s', $cronLast))]) : $t('Non è ancora stato chiamato.')) ?> <?= $e($t('L\'indirizzo contiene una chiave segreta: chi lo conosce può solo far partire i lavori programmati.')) ?></p>
  <p class="help"><?= $th('{b}Cron da riga di comando{/b} (ogni 15 minuti, dove l\'hosting lo permette): {command}', ['b' => '<strong>', '/b' => '</strong>', 'command' => '<code>' . $e($cron) . '</code>']) ?></p>
  <?php if ($auto['candidate'] !== null): ?><p class="help"><?= $th('In attesa di installazione automatica: {version}.', ['version' => '<strong>' . $e($auto['candidate']) . '</strong>']) ?></p><?php endif; ?>
  <div class="actions"><button class="btn btn-ghost" type="submit"><?= $e($t('Salva')) ?></button> <button class="btn btn-ghost btn-sm" type="submit" form="cron-key-form" data-confirm="<?= $e($t('Il cron dell\'hosting dovrà usare il nuovo indirizzo. Cambiare?')) ?>"><?= $e($t('Cambia l\'indirizzo del cron')) ?></button></div>
</form>
<form method="post" action="<?= $e($url('/admin/updates/cron-key')) ?>" id="cron-key-form" hidden>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
</form>
<form method="post" action="<?= $e($url('/admin/updates/settings')) ?>" class="card">
  <h2><?= $e($t('Impostazioni')) ?></h2>
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <div class="field-row">
    <div>
      <label for="update_key"><?= $e($t('Chiave di aggiornamento')) ?></label>
      <input type="password" id="update_key" name="update_key" autocomplete="off" placeholder="<?= $e($hasKey ? $t('Impostata: lascia vuoto per non cambiarla') : $t('Incolla la chiave ricevuta')) ?>">
      <?php if ($hasKey): ?><label class="check"><input type="checkbox" name="remove_key" value="1"> <?= $e($t('Togli la chiave')) ?></label><?php endif; ?>
    </div>
    <div>
      <label for="update_channel"><?= $e($t('Canale')) ?></label>
      <select id="update_channel" name="update_channel">
        <?php foreach (\Aktora\Update\Updater::CHANNELS as $k => $label): ?>
          <option value="<?= $e($k) ?>" <?= $k === $channel ? 'selected' : '' ?>><?= $e(\Aktora\Update\Updater::channelLabel($k)) ?></option>
        <?php endforeach; ?>
      </select>
      <p class="help"><?= $e($t('"Anteprima" riceve per primo le versioni nuove: è per il sito di prova. I siti dei clienti restano su "Stabile".')) ?></p>
    </div>
  </div>
  <label class="check mt-l"><input type="checkbox" name="update_commands" value="1" <?= $acceptsCommands ? 'checked' : '' ?>> <?= $e($t('Accetta "Aggiorna ora" da chi gestisce gli aggiornamenti')) ?></label>
  <p class="help"><?= $e($t('Chi gestisce gli aggiornamenti può chiedere a questo sito di aggiornarsi subito a una versione nuova (sempre firmata, con backup e ritorno indietro come ogni aggiornamento). Il sito lo chiede al server al massimo ogni mezz\'ora, quando ha visite o il cron lo chiama. Spento, il sito si aggiorna solo da qui o con gli automatici.')) ?></p>
  <label class="check mt-l"><input type="checkbox" name="update_report" value="1" <?= $reports ? 'checked' : '' ?>> <?= $e($t('Manda lo stato del sito al server degli aggiornamenti')) ?></label>
  <p class="help"><?= $e($t('A ogni controllo delle versioni il sito dice a chi gli manda gli aggiornamenti: versione di {brand}, PHP (senza l\'ultimo numero), tipo e versione del database, nome e indirizzo del sito, canale, aggiornamenti automatici e orario, data dell\'ultimo backup, ultima chiamata del cron ed esito dell\'ultimo aggiornamento. Mai utenti, contenuti, email o chiavi. Serve per sapere quali siti hanno un problema; spento, chi gestisce gli aggiornamenti vede solo la versione e l\'ora dell\'ultimo controllo.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  <p class="help"><?= $th('Server degli aggiornamenti: {server}. Ogni pacchetto è firmato: il sito installa solo versioni firmate dalla chiave di {brand}, mai versioni più vecchie di quella attuale.', ['server' => '<span class="mono">' . $e($server) . '</span>', 'brand' => $brand]) ?></p>
  <div class="actions"><button class="btn btn-ghost" type="submit"><?= $e($t('Salva')) ?></button></div>
</form>
</div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
