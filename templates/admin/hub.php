<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Siti collegati'; $currentPath = '/admin/hub'; ob_start();
$when = static fn(int $ts): string => $ts > 0 ? $time->format(gmdate('Y-m-d H:i:s', $ts)) : '';
// Short date with the full one on hover; "mai" when there is none.
$short = static fn(int $ts, string $none = 'mai'): string => $ts > 0
    ? '<time datetime="' . $e(gmdate('c', $ts)) . '" title="' . $e($time->format(gmdate('Y-m-d H:i:s', $ts))) . '">' . $e($time->short(gmdate('Y-m-d H:i:s', $ts), $now)) . '</time>'
    : '<span class="muted">' . $e($none) . '</span>';
$badge = ['ok' => 'badge-ok', 'warn' => 'badge-warn', 'err' => 'badge-err', 'off' => ''];
$results = ['ok' => 'riuscito', 'failed' => 'non riuscito', 'rolledback' => 'tornato indietro'];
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
  <h1>Siti collegati</h1>
  <form method="post" action="<?= $e($url('/admin/hub/refresh')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost" type="submit">Aggiorna l'elenco</button></form>
</div>
<p class="lead">I siti che prendono gli aggiornamenti da <span class="mono"><?= $e($server) ?></span>. Ogni sito manda il suo stato a ogni controllo delle versioni (ogni 12 ore, con "Controlla ora" e dopo un aggiornamento) e chiede al massimo ogni mezz'ora se c'è un comando per lui.</p>
<?php if ($reading): ?><div class="flash flash-update" data-hub-reading><div class="flash-text"><?= $overview['fetched'] > 0 ? 'Sto rileggendo l\'elenco dal server: ricarica la pagina fra qualche secondo per vedere i dati nuovi.' : 'Sto leggendo l\'elenco dal server: ricarica la pagina fra qualche secondo.' ?></div></div><?php endif; ?>
<?php if ($overview['error'] !== ''): ?><div class="flash flash-error"><?= $e($overview['error']) ?><?= $overview['fetched'] > 0 ? ' Qui sotto l\'ultimo elenco letto, del ' . $e($when($overview['fetched'])) . '.' : '' ?></div><?php endif; ?>

<div class="grid grid-4">
  <div class="stat"><b><?= (int)$counts['err'] ?></b><span>con problemi</span></div>
  <div class="stat"><b><?= (int)$counts['warn'] ?></b><span>da aggiornare o da controllare</span></div>
  <div class="stat"><b><?= (int)$counts['ok'] ?></b><span>aggiornati</span></div>
  <div class="stat"><b><?= count($rows) ?></b><span>siti<?= $counts['off'] > 0 ? ' (' . (int)$counts['off'] . ($counts['off'] === 1 ? ' disattivato)' : ' disattivati)') : '' ?></span></div>
</div>

<div class="hub-tools">
  <details class="card hub-tool">
    <summary><strong>Nuovo sito</strong> <span class="muted">— crea la chiave di aggiornamento</span></summary>
    <form method="post" action="<?= $e($url('/admin/hub/keys')) ?>" class="mt-m">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <div class="field-row">
        <div><label for="hub-name">Nome</label><input type="text" id="hub-name" name="name" maxlength="120" required placeholder="Studio Rossi"></div>
        <div><label for="hub-domain">Dominio</label><input type="text" id="hub-domain" name="domain" maxlength="253" placeholder="studiorossi.it"></div>
      </div>
      <div class="field-row">
        <div><label for="hub-id">Identificativo</label><input type="text" id="hub-id" name="id" maxlength="41" pattern="[a-z0-9][a-z0-9-]{1,40}" class="mono" placeholder="si ricava dal nome"></div>
        <div><label class="check mt-l"><input type="checkbox" name="preview" value="1"> Può ricevere il canale Anteprima (solo siti di prova)</label></div>
      </div>
      <p class="help">La chiave si vede una volta sola, nella pagina che segue: al server va solo la sua impronta. Il dominio serve a segnalare se il sito dichiara un indirizzo diverso.</p>
      <div class="actions"><button class="btn" type="submit">Crea la chiave</button></div>
    </form>
  </details>
  <?php if ($behind !== []): ?>
  <details class="card hub-tool">
    <summary><strong>Aggiorna tutti quelli da aggiornare (<?= count($behind) ?>)</strong></summary>
    <form method="post" action="<?= $e($url('/admin/hub/update-all')) ?>" class="mt-m">
      <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
      <input type="hidden" name="ids" value="<?= $e(implode(',', array_map(static fn(array $r): string => (string)$r['site']['id'], $behind))) ?>">
      <ul class="hub-list">
        <?php foreach ($behind as ['site' => $s, 'status' => $st]): ?><li><strong><?= $e($s['name']) ?></strong> <span class="muted"><?= $e($st['version']) ?> → <?= $e($st['newest']) ?></span></li><?php endforeach; ?>
      </ul>
      <label class="check"><input type="checkbox" name="confirm" value="1" required> Confermo: questi siti si aggiornano al prossimo controllo, anche fuori dalla loro finestra notturna</label>
      <div class="actions"><button class="btn" type="submit">Aggiorna <?= count($behind) === 1 ? 'il sito' : 'i ' . count($behind) . ' siti' ?></button></div>
    </form>
  </details>
  <?php endif; ?>
</div>

<?php if ($rows === []): ?>
<div class="card"><p class="muted m-0"><?= $overview['fetched'] > 0 ? 'Nessun sito ha ancora una chiave di aggiornamento.' : 'Elenco non ancora letto dal server.' ?></p></div>
<?php endif; ?>
<div class="hub-sites">
<?php foreach ($rows as ['site' => $s, 'status' => $st, 'can_update' => $canUpdate]): $r = $s['report']; $id = (string)$s['id']; ?>
  <article class="card hub-site hub-<?= $e($st['level']) ?>">
    <header class="hub-site-head">
      <div class="hub-site-name">
        <h2><?= $e($s['name']) ?></h2>
        <?php if ($r !== null && $r['site_url'] !== '' && $st['domain_ok']): ?><a href="<?= $e($r['site_url']) ?>" target="_blank" rel="noopener noreferrer" class="hub-url"><?= $e(preg_replace('#^https?://#', '', $r['site_url'])) ?> ↗</a>
        <?php elseif ($r !== null && $r['site_url'] !== ''): ?><span class="hub-url hub-url-bad" title="Il dominio registrato con la chiave è <?= $e($s['domain']) ?>"><?= $e(preg_replace('#^https?://#', '', $r['site_url'])) ?> · non è <?= $e($s['domain']) ?></span>
        <?php else: ?><span class="hub-url muted mono"><?= $e($s['domain'] !== '' ? $s['domain'] : $id) ?></span><?php endif; ?>
      </div>
      <div class="hub-site-badges">
        <?php if ($st['channel'] === 'preview'): ?><span class="badge">anteprima</span><?php endif; ?>
        <?php if ($st['held']): ?><span class="badge badge-warn">Sospeso</span><?php endif; ?>
        <span class="badge <?= $e($badge[$st['level']]) ?>"><?= $e($st['label']) ?></span>
      </div>
    </header>
    <?php if ($st['command'] !== null):
        // Tried and gone wrong since it was asked: say so (the server keeps it until the version is there).
        $tried = $r !== null && $r['last_update'] !== null && $r['last_update']['result'] !== 'ok' && $r['last_update']['at'] >= (int)$st['command']['at']; ?>
    <p class="hub-site-note">Aggiornamento alla <strong><?= $e($st['command']['version']) ?></strong> richiesto <?= $short((int)$st['command']['at']) ?>:
      <?= $tried ? '<span class="hub-warn-text">il sito ci ha provato ma non è riuscito (' . $e($results[$r['last_update']['result']]) . '). Annulla la richiesta, controlla il sito e richiedi di nuovo.</span>' : 'in attesa che il sito si faccia vivo.' ?>
      <?= $r !== null && !$r['accepts_commands'] ? ' <span class="hub-warn-text">Questo sito non accetta "Aggiorna ora" (impostazione nella sua pagina Aggiornamenti).</span>' : '' ?></p>
    <?php endif; ?>
    <?php if ($st['level'] !== 'off' && $r === null && $st['contact'] === 0): ?>
    <p class="hub-site-note muted">Non si è ancora collegato: inserisci la chiave di aggiornamento nella pagina Aggiornamenti del sito e premi "Controlla ora".</p>
    <?php elseif ($st['level'] !== 'off'): ?>
    <dl class="hub-facts">
      <div>
        <dt>Versione</dt>
        <dd><?= $st['version'] !== '' ? $e($st['version']) : '<span class="muted">sconosciuta</span>' ?>
          <?php if ($r !== null && $r['php'] !== ''): ?><small>PHP <?= $e($r['php']) ?><?= $r['db'] !== '' ? ' · ' . $e($r['db'] === 'mysql' ? (stripos($r['db_version'], 'mariadb') !== false ? 'MariaDB' : 'MySQL') : 'SQLite') : '' ?></small><?php endif; ?>
        </dd>
      </div>
      <div><dt>Ultimo contatto</dt><dd><?= $short($st['contact']) ?></dd></div>
      <div><dt>Ultimo backup</dt><dd><?= $r === null ? '<span class="muted">—</span>' : $short($r['backup_last']) ?></dd></div>
      <div>
        <dt>Ultimo aggiornamento</dt>
        <dd><?php if ($r === null || $r['last_update'] === null): ?><span class="muted">—</span><?php else: $lu = $r['last_update']; ?>
          <?= $lu['version'] !== '' ? $e($lu['version']) . ' · ' : '' ?><span class="hub-result-<?= $e($lu['result']) ?>"><?= $e($results[$lu['result']]) ?></span>
          <?php if ($lu['at'] > 0): ?><small><?= $short($lu['at']) ?></small><?php endif; ?>
        <?php endif; ?></dd>
      </div>
      <div><dt>Automatici</dt><dd><?= $r === null ? '<span class="muted">—</span>' : ($r['auto'] ? 'Sì' . ($r['window'] !== null ? sprintf(', %02d:00–%02d:00', $r['window'][0], $r['window'][1]) : '') : 'No') ?></dd></div>
      <div><dt>Cron web</dt><dd><?= $r === null ? '<span class="muted">—</span>' : $short($r['cron_last'], 'mai chiamato') ?></dd></div>
    </dl>
    <?php endif; ?>
    <div class="hub-actions">
      <?php if ($canUpdate): ?><?= $button($id, 'update', 'Aggiorna ora alla ' . $st['newest'], [], '') ?><?php endif; ?>
      <?php if ($st['command'] !== null): ?><?= $button($id, 'cancel', 'Annulla la richiesta') ?><?php endif; ?>
      <?php if (!empty($s['active'])): ?><?= $st['held'] ? $button($id, 'hold', 'Riprendi gli aggiornamenti', ['hold' => '0']) : $button($id, 'hold', 'Sospendi', ['hold' => '1']) ?><?php endif; ?>
      <?= !empty($s['active']) ? $button($id, 'active', 'Disattiva la chiave', ['active' => '0'], 'btn-danger') : $button($id, 'active', 'Riattiva la chiave', ['active' => '1']) ?>
      <details class="hub-edit">
        <summary class="btn btn-ghost btn-sm">Modifica</summary>
        <form method="post" action="<?= $e($url('/admin/hub/' . $id . '/edit')) ?>">
          <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
          <div class="field-row">
            <div><label for="hub-n-<?= $e($id) ?>">Nome</label><input type="text" id="hub-n-<?= $e($id) ?>" name="name" maxlength="120" required value="<?= $e($s['name']) ?>"></div>
            <div><label for="hub-d-<?= $e($id) ?>">Dominio</label><input type="text" id="hub-d-<?= $e($id) ?>" name="domain" maxlength="253" value="<?= $e($s['domain']) ?>" placeholder="studiorossi.it"></div>
          </div>
          <label class="check"><input type="checkbox" name="preview" value="1" <?= !empty($s['preview']) ? 'checked' : '' ?>> Può ricevere il canale Anteprima</label>
          <p class="help">Identificativo: <span class="mono"><?= $e($id) ?></span><?= $s['created'] !== '' ? ' · creato il ' . $e($s['created']) : '' ?>.</p>
          <div class="actions"><button class="btn btn-sm" type="submit">Salva</button></div>
        </form>
      </details>
    </div>
  </article>
<?php endforeach; ?>
</div>
<p class="help">
  Versioni più recenti: stabile <strong><?= $e($overview['latest']['stable'] ?? '' ?: '—') ?></strong>, anteprima <strong><?= $e($overview['latest']['preview'] ?? '' ?: '—') ?></strong>.
  Un sito che non si fa sentire da più di due giorni, o il cui ultimo aggiornamento non è riuscito, è un problema: ogni giorno, se ce n'è almeno uno, arriva un'email agli indirizzi degli avvisi degli aggiornamenti.
  "Aggiorna ora" arriva al sito al suo prossimo controllo (al massimo un'ora, se ha visite o il cron) e installa la versione più recente del suo canale, anche fuori dalla finestra notturna. "Sospendi" ferma ogni aggiornamento del sito, anche a mano; "Disattiva la chiave" gli toglie l'accesso al server.
  <?php if ($overview['fetched'] > 0): ?>Elenco letto dal server <?= $short($overview['fetched']) ?>.<?php endif; ?>
</p>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
