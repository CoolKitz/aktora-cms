<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Siti collegati'); $currentPath = '/admin/hub'; ob_start();
$when = static fn(int $ts): string => $ts > 0 ? $time->format(gmdate('Y-m-d H:i:s', $ts)) : '';
// Short date with the full one on hover; "mai" when there is none.
$short = static fn(int $ts, ?string $none = null): string => $ts > 0
    ? '<time datetime="' . $e(gmdate('c', $ts)) . '" title="' . $e($time->format(gmdate('Y-m-d H:i:s', $ts))) . '">' . $e($time->short(gmdate('Y-m-d H:i:s', $ts), $now)) . '</time>'
    : '<span class="muted">' . $e($none ?? $t('mai')) . '</span>';
$badge = ['ok' => 'badge-ok', 'warn' => 'badge-warn', 'err' => 'badge-err', 'off' => ''];
$results = ['ok' => $t('riuscito'), 'failed' => $t('non riuscito'), 'rolledback' => $t('tornato indietro')];
// A small form with one button for an action on a site.
$button = static function (string $id, string $action, string $label, array $fields = [], string $class = 'btn-ghost') use ($e, $url, $csrf): string {
    $out = '<form method="post" action="' . $e($url('/admin/hub/' . $id . '/' . $action)) . '"><input type="hidden" name="_token" value="' . $e($csrf) . '">';
    foreach ($fields as $k => $v) {
        $out .= '<input type="hidden" name="' . $e($k) . '" value="' . $e($v) . '">';
    }
    return $out . '<button class="btn btn-sm ' . $e($class) . '" type="submit">' . $e($label) . '</button></form>';
};
?>
<div class="toolbar">
  <h1><?= $e($t('Siti collegati')) ?></h1>
  <form method="post" action="<?= $e($url('/admin/hub/refresh')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost" type="submit"><?= $e($t('Aggiorna l\'elenco')) ?></button></form>
</div>
<p class="lead"><?= $th('I siti che prendono gli aggiornamenti da {server}. Ogni sito manda il suo stato a ogni controllo delle versioni (ogni 12 ore, con "Controlla ora" e dopo un aggiornamento) e chiede al massimo ogni mezz\'ora se c\'è un comando per lui.', ['server' => '<span class="mono">' . $e($server) . '</span>']) ?></p>
<?php if ($reading): ?><div class="flash flash-update" data-hub-reading><div class="flash-text"><?= $e($overview['fetched'] > 0 ? $t('Sto rileggendo l\'elenco dal server: ricarica la pagina fra qualche secondo per vedere i dati nuovi.') : $t('Sto leggendo l\'elenco dal server: ricarica la pagina fra qualche secondo.')) ?></div></div><?php endif; ?>
<?php if ($overview['error'] !== ''): ?><div class="flash flash-error"><?= $e($overview['error']) ?><?= $overview['fetched'] > 0 ? ' ' . $e($t('Qui sotto l\'ultimo elenco letto, del {time}.', ['time' => $when($overview['fetched'])])) : '' ?></div><?php endif; ?>

<div class="grid grid-4">
  <div class="stat"><b><?= (int)$counts['err'] ?></b><span><?= $e($t('con problemi')) ?></span></div>
  <div class="stat"><b><?= (int)$counts['warn'] ?></b><span><?= $e($t('da aggiornare o da controllare')) ?></span></div>
  <div class="stat"><b><?= (int)$counts['ok'] ?></b><span><?= $e($t('aggiornati')) ?></span></div>
  <div class="stat"><b><?= count($rows) ?></b><span><?= $e($counts['off'] > 0 ? ($counts['off'] === 1 ? $t('siti (1 disattivato)') : $t('siti ({n} disattivati)', ['n' => (int)$counts['off']])) : $t('siti')) ?></span></div>
</div>

<div class="hub-tools">
  <details class="card hub-tool">
    <summary><strong><?= $e($t('Nuovo sito')) ?></strong> <span class="muted">— <?= $e($t('crea la chiave di aggiornamento')) ?></span></summary>
    <form method="post" action="<?= $e($url('/admin/hub/keys')) ?>" class="mt-m">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <div class="field-row">
        <div><label for="hub-name"><?= $e($t('Nome')) ?></label><input type="text" id="hub-name" name="name" maxlength="120" required placeholder="Studio Rossi"></div>
        <div><label for="hub-domain"><?= $e($t('Dominio')) ?></label><input type="text" id="hub-domain" name="domain" maxlength="253" placeholder="studiorossi.it"></div>
      </div>
      <div class="field-row">
        <div><label for="hub-id"><?= $e($t('Identificativo')) ?></label><input type="text" id="hub-id" name="id" maxlength="41" pattern="[a-z0-9][a-z0-9-]{1,40}" class="mono" placeholder="<?= $e($t('si ricava dal nome')) ?>"></div>
        <div><label class="check mt-l"><input type="checkbox" name="preview" value="1"> <?= $e($t('Può ricevere il canale Anteprima (solo siti di prova)')) ?></label></div>
      </div>
      <p class="help"><?= $e($t('La chiave si vede una volta sola, nella pagina che segue: al server va solo la sua impronta. Il dominio serve a segnalare se il sito dichiara un indirizzo diverso.')) ?></p>
      <div class="actions"><button class="btn" type="submit"><?= $e($t('Crea la chiave')) ?></button></div>
    </form>
  </details>
  <?php if ($behind !== []): ?>
  <details class="card hub-tool">
    <summary><strong><?= $e($t('Aggiorna tutti quelli da aggiornare ({n})', ['n' => count($behind)])) ?></strong></summary>
    <form method="post" action="<?= $e($url('/admin/hub/update-all')) ?>" class="mt-m">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <input type="hidden" name="ids" value="<?= $e(implode(',', array_map(static fn(array $r): string => (string)$r['site']['id'], $behind))) ?>">
      <ul class="hub-list">
        <?php foreach ($behind as ['site' => $s, 'status' => $st]): ?><li><strong><?= $e($s['name']) ?></strong> <span class="muted"><?= $e($st['version']) ?> → <?= $e($st['newest']) ?></span></li><?php endforeach; ?>
      </ul>
      <label class="check"><input type="checkbox" name="confirm" value="1" required> <?= $e($t('Confermo: questi siti si aggiornano al prossimo controllo, anche fuori dalla loro finestra notturna')) ?></label>
      <div class="actions"><button class="btn" type="submit"><?= $e(count($behind) === 1 ? $t('Aggiorna il sito') : $t('Aggiorna i {n} siti', ['n' => count($behind)])) ?></button></div>
    </form>
  </details>
  <?php endif; ?>
</div>

<?php if ($rows === []): ?>
<div class="card"><p class="muted m-0"><?= $e($overview['fetched'] > 0 ? $t('Nessun sito ha ancora una chiave di aggiornamento.') : $t('Elenco non ancora letto dal server.')) ?></p></div>
<?php endif; ?>
<div class="hub-sites">
<?php foreach ($rows as ['site' => $s, 'status' => $st, 'can_update' => $canUpdate]): $r = $s['report']; $id = (string)$s['id']; ?>
  <article class="card hub-site hub-<?= $e($st['level']) ?>">
    <header class="hub-site-head">
      <div class="hub-site-name">
        <h2><?= $e($s['name']) ?></h2>
        <?php if ($r !== null && $r['site_url'] !== '' && $st['domain_ok']): ?><a href="<?= $e($r['site_url']) ?>" target="_blank" rel="noopener noreferrer" class="hub-url"><?= $e(preg_replace('#^https?://#', '', $r['site_url'])) ?> ↗</a>
        <?php elseif ($r !== null && $r['site_url'] !== ''): ?><span class="hub-url hub-url-bad" title="<?= $e($t('Il dominio registrato con la chiave è {domain}', ['domain' => $s['domain']])) ?>"><?= $e(preg_replace('#^https?://#', '', $r['site_url'])) ?> · <?= $e($t('non è {domain}', ['domain' => $s['domain']])) ?></span>
        <?php else: ?><span class="hub-url muted mono"><?= $e($s['domain'] !== '' ? $s['domain'] : $id) ?></span><?php endif; ?>
      </div>
      <div class="hub-site-badges">
        <?php if ($st['channel'] === 'preview'): ?><span class="badge"><?= $e($t('anteprima')) ?></span><?php endif; ?>
        <?php if ($st['held']): ?><span class="badge badge-warn"><?= $e($t('Sospeso')) ?></span><?php endif; ?>
        <span class="badge <?= $e($badge[$st['level']]) ?>"><?= $e($st['label']) ?></span>
      </div>
    </header>
    <?php if ($st['command'] !== null):
        // Tried and gone wrong since it was asked: say so (the server keeps it until the version is there).
        $tried = $r !== null && $r['last_update'] !== null && $r['last_update']['result'] !== 'ok' && $r['last_update']['at'] >= (int)$st['command']['at']; ?>
    <p class="hub-site-note"><?= $th('Aggiornamento alla {version} richiesto {when}:', ['version' => '<strong>' . $e($st['command']['version']) . '</strong>', 'when' => $short((int)$st['command']['at'])]) ?>
      <?= $tried ? '<span class="hub-warn-text">' . $e($t('il sito ci ha provato ma non è riuscito ({result}). Annulla la richiesta, controlla il sito e richiedi di nuovo.', ['result' => $results[$r['last_update']['result']]])) . '</span>' : $e($t('in attesa che il sito si faccia vivo.')) ?>
      <?= $r !== null && !$r['accepts_commands'] ? ' <span class="hub-warn-text">' . $e($t('Questo sito non accetta "Aggiorna ora" (impostazione nella sua pagina Aggiornamenti).')) . '</span>' : '' ?></p>
    <?php endif; ?>
    <?php if ($st['level'] !== 'off' && $r === null && $st['contact'] === 0): ?>
    <p class="hub-site-note muted"><?= $e($t('Non si è ancora collegato: inserisci la chiave di aggiornamento nella pagina Aggiornamenti del sito e premi "Controlla ora".')) ?></p>
    <?php elseif ($st['level'] !== 'off'): ?>
    <dl class="hub-facts">
      <div>
        <dt><?= $e($t('Versione')) ?></dt>
        <dd><?= $st['version'] !== '' ? $e($st['version']) : '<span class="muted">' . $e($t('sconosciuta')) . '</span>' ?>
          <?php if ($r !== null && $r['php'] !== ''): ?><small>PHP <?= $e($r['php']) ?><?= $r['db'] !== '' ? ' · ' . $e($r['db'] === 'mysql' ? (stripos($r['db_version'], 'mariadb') !== false ? 'MariaDB' : 'MySQL') : 'SQLite') : '' ?></small><?php endif; ?>
        </dd>
      </div>
      <div><dt><?= $e($t('Ultimo contatto')) ?></dt><dd><?= $short($st['contact']) ?></dd></div>
      <div><dt><?= $e($t('Ultimo backup')) ?></dt><dd><?= $r === null ? '<span class="muted">—</span>' : $short($r['backup_last']) ?></dd></div>
      <div>
        <dt><?= $e($t('Ultimo aggiornamento')) ?></dt>
        <dd><?php if ($r === null || $r['last_update'] === null): ?><span class="muted">—</span><?php else: $lu = $r['last_update']; ?>
          <?= $lu['version'] !== '' ? $e($lu['version']) . ' · ' : '' ?><span class="hub-result-<?= $e($lu['result']) ?>"><?= $e($results[$lu['result']]) ?></span>
          <?php if ($lu['at'] > 0): ?><small><?= $short($lu['at']) ?></small><?php endif; ?>
        <?php endif; ?></dd>
      </div>
      <div><dt><?= $e($t('Automatici')) ?></dt><dd><?= $r === null ? '<span class="muted">—</span>' : ($r['auto'] ? $e($t('Sì')) . ($r['window'] !== null ? sprintf(', %02d:00–%02d:00', $r['window'][0], $r['window'][1]) : '') : $e($t('No'))) ?></dd></div>
      <div><dt><?= $e($t('Cron web')) ?></dt><dd><?= $r === null ? '<span class="muted">—</span>' : $short($r['cron_last'], $t('mai chiamato')) ?></dd></div>
    </dl>
    <?php endif; ?>
    <div class="hub-actions">
      <?php if ($canUpdate): ?><?= $button($id, 'update', $t('Aggiorna ora alla {version}', ['version' => $st['newest']]), [], '') ?><?php endif; ?>
      <?php if ($st['command'] !== null): ?><?= $button($id, 'cancel', $t('Annulla la richiesta')) ?><?php endif; ?>
      <?php if (!empty($s['active'])): ?><?= $st['held'] ? $button($id, 'hold', $t('Riprendi gli aggiornamenti'), ['hold' => '0']) : $button($id, 'hold', $t('Sospendi'), ['hold' => '1']) ?><?php endif; ?>
      <?= !empty($s['active']) ? $button($id, 'active', $t('Disattiva la chiave'), ['active' => '0'], 'btn-danger') : $button($id, 'active', $t('Riattiva la chiave'), ['active' => '1']) ?>
      <details class="hub-edit">
        <summary class="btn btn-ghost btn-sm"><?= $e($t('Modifica')) ?></summary>
        <form method="post" action="<?= $e($url('/admin/hub/' . $id . '/edit')) ?>">
          <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
          <div class="field-row">
            <div><label for="hub-n-<?= $e($id) ?>"><?= $e($t('Nome')) ?></label><input type="text" id="hub-n-<?= $e($id) ?>" name="name" maxlength="120" required value="<?= $e($s['name']) ?>"></div>
            <div><label for="hub-d-<?= $e($id) ?>"><?= $e($t('Dominio')) ?></label><input type="text" id="hub-d-<?= $e($id) ?>" name="domain" maxlength="253" value="<?= $e($s['domain']) ?>" placeholder="studiorossi.it"></div>
          </div>
          <label class="check"><input type="checkbox" name="preview" value="1" <?= !empty($s['preview']) ? 'checked' : '' ?>> <?= $e($t('Può ricevere il canale Anteprima')) ?></label>
          <p class="help"><?= $th('Identificativo: {id}', ['id' => '<span class="mono">' . $e($id) . '</span>']) ?><?= $s['created'] !== '' ? ' · ' . $e($t('creato il {date}', ['date' => $s['created']])) : '' ?>.</p>
          <div class="actions"><button class="btn btn-sm" type="submit"><?= $e($t('Salva')) ?></button></div>
        </form>
      </details>
    </div>
  </article>
<?php endforeach; ?>
</div>
<p class="help">
  <?= $th('Versioni più recenti: stabile {stable}, anteprima {preview}.', ['stable' => '<strong>' . $e($overview['latest']['stable'] ?? '' ?: '—') . '</strong>', 'preview' => '<strong>' . $e($overview['latest']['preview'] ?? '' ?: '—') . '</strong>']) ?>
  <?= $e($t('Un sito che non si fa sentire da più di due giorni, o il cui ultimo aggiornamento non è riuscito, è un problema: ogni giorno, se ce n\'è almeno uno, arriva un\'email agli indirizzi degli avvisi degli aggiornamenti.')) ?>
  <?= $e($t('"Aggiorna ora" arriva al sito al suo prossimo controllo (al massimo un\'ora, se ha visite o il cron) e installa la versione più recente del suo canale, anche fuori dalla finestra notturna. "Sospendi" ferma ogni aggiornamento del sito, anche a mano; "Disattiva la chiave" gli toglie l\'accesso al server.')) ?>
  <?php if ($overview['fetched'] > 0): ?><?= $th('Elenco letto dal server {when}.', ['when' => $short($overview['fetched'])]) ?><?php endif; ?>
</p>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
