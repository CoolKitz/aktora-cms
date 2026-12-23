<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Cambio di dominio'); $currentPath = '/admin/settings'; ob_start(); ?>
<h1><?= $e($t('Cambio di dominio')) ?></h1>
<p class="lead"><?= $e($t('Per spostare il sito su un altro indirizzo: prima vedi cosa dipende dal vecchio, poi {brand} cambia tutto insieme. Link nelle pagine e nei frammenti diventano revisioni, che si possono annullare una per una.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>

<?php if ($result !== null): $r = $result; ?>
<div class="card">
  <h2 class="mt-0"><?= $th('Fatto: il sito ora è su {address}', ['address' => '<span class="mono">' . $e($r['to']) . '</span>']) ?></h2>
  <ul class="checklist">
    <li><span class="dot ok" aria-hidden="true"></span><div><?= $e($t('Link riscritti in {pages} pagine e {snippets} frammenti{style}{other}.', ['pages' => count($r['pages']), 'snippets' => count($r['snippets']), 'style' => $r['style'] ? $t(', nello Stile del sito') : '', 'other' => $r['other'] > 0 ? $t(' e in altre {n} impostazioni, moduli o redirect', ['n' => (int)$r['other']]) : ''])) ?></div></li>
    <?php if ($r['grants'] > 0 || $r['tokens'] > 0): ?><li><span class="dot ok" aria-hidden="true"></span><div><?= $e($t('Revocate {grants} app collegate e {tokens} token del vecchio indirizzo.', ['grants' => (int)$r['grants'], 'tokens' => (int)$r['tokens']])) ?></div></li><?php endif; ?>
    <?php if ($r['panel'] !== null): ?><li><span class="dot ok" aria-hidden="true"></span><div><?= $e($t('Spento l\'indirizzo separato del pannello ({address}).', ['address' => $r['panel']])) ?></div></li><?php endif; ?>
    <li><span class="dot ok" aria-hidden="true"></span><div><?= $e($r['indexnow'] ? $t('Cache svuotata, chiave IndexNow rinnovata.') : $t('Cache svuotata.')) ?></div></li>
  </ul>
  <h3><?= $e($t('Cosa resta da fare')) ?></h3>
  <ol><?php foreach ($r['todo'] as $todoItem): ?><li><?= $e($todoItem) ?></li><?php endforeach; ?></ol>
  <h3><?= $e($t('.htaccess per il vecchio hosting')) ?></h3>
  <textarea class="code" rows="9" readonly spellcheck="false" aria-label="<?= $e($t('.htaccess per il vecchio hosting')) ?>"><?= $e($r['htaccess']) ?></textarea>
  <div class="inline mt-s"><button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($r['htaccess']) ?>"><?= $e($t('Copia')) ?></button></div>
</div>
<?php else: ?>

<form method="get" action="<?= $e($url('/admin/domain')) ?>" class="card">
  <div class="field-row">
    <div><label for="attuale"><?= $e($t('Indirizzo attuale')) ?></label><input type="text" id="attuale" value=""<?= $e($from ?? '') ?>" readonly class="mono"><p class="help"><?= $e($t('Si cambia solo da qui o in Impostazioni.')) ?></p></div>
    <div><label for="verso"><?= $e($t('Nuovo indirizzo')) ?></label><input type="text" id="verso" name="verso" value="<?= $e($asked !== '' ? $asked : ($to ?? '')) ?>" placeholder="<?= $e($t('https://www.nuovodominio.it')) ?>" class="mono" spellcheck="false" autocapitalize="off">
      <p class="help"><?= $here !== null ? $e($t('Ora stai usando {address}.', ['address' => $here])) : '' ?> <?= $e($t('Scrivilo con https:// e senza la barra finale.')) ?></p></div>
  </div>
  <?php if ($error !== null): ?><p class="help warn"><?= $e($error) ?></p><?php endif; ?>
  <button class="btn btn-ghost" type="submit"><?= $e($t('Mostra cosa cambia')) ?></button>
</form>
<?php if ($from === null): ?>
  <div class="flash flash-warn"><?= $e($t('L\'indirizzo pubblico del sito non è impostato: scrivilo prima in Impostazioni.')) ?></div>
<?php endif; ?>

<?php if ($preview !== null): $p = $preview; ?>
<div class="card">
  <h2 class="mt-0"><?= $th('Da {from} a {to}', ['from' => '<span class="mono">' . $e($p['from']) . '</span>', 'to' => '<span class="mono">' . $e($p['to']) . '</span>']) ?></h2>
  <?php if (!empty($elsewhere)): ?><div class="flash flash-warn"><?= $th('Attenzione: {to} non è quello da cui stai usando il pannello ({here}). Controlla che sia proprio il nuovo indirizzo del tuo sito: dopo il cambio, link, sitemap e connessioni punteranno lì.', ['to' => '<strong>' . $e($p['to']) . '</strong>', 'here' => $e((string)$here)]) ?></div><?php endif; ?>
  <ul class="checklist">
    <li><span class="dot <?= $p['pages'] || $p['snippets'] || $p['style'] || $p['other'] ? 'warn' : 'ok' ?>" aria-hidden="true"></span><div><strong><?= $e($t('Link al vecchio indirizzo')) ?></strong><br>
      <small><?= $e($t('{pages} pagine, {snippets} frammenti{style}{other}. Diventano link al nuovo; per pagine e frammenti resta una revisione.', ['pages' => count($p['pages']), 'snippets' => count($p['snippets']), 'style' => $p['style'] ? $t(', lo Stile del sito') : '', 'other' => $p['other'] > 0 ? $t(', {n} tra impostazioni, moduli e redirect', ['n' => (int)$p['other']]) : ''])) ?></small>
      <?php if ($p['pages'] !== []): ?><br><small class="muted"><?= $e(implode(', ', array_map(static fn(array $x): string => $x['title'], array_slice($p['pages'], 0, 12)))) ?><?= count($p['pages']) > 12 ? '…' : '' ?></small><?php endif; ?></div></li>
    <li><span class="dot <?= $p['passkeys'] > 0 ? 'warn' : 'ok' ?>" aria-hidden="true"></span><div><strong><?= $e($t('Passkey')) ?></strong><br><small><?= $e($t('{n} legate al vecchio dominio: lì restano valide, qui no. Per {days} giorni gli amministratori entreranno con password e verifica in due passaggi, e il pannello chiederà di aggiungerne una nuova.', ['n' => (int)$p['passkeys'], 'days' => \Aktora\Core\DomainChange::GRACE_DAYS])) ?></small></div></li>
    <li><span class="dot <?= $p['grants'] + $p['tokens'] > 0 ? 'warn' : 'ok' ?>" aria-hidden="true"></span><div><strong><?= $e($t('Assistenti AI')) ?></strong><br><small><?= $e($t('{grants} app collegate con OAuth e {tokens} token legati al vecchio indirizzo: verranno revocati, andranno ricollegati.', ['grants' => (int)$p['grants'], 'tokens' => (int)$p['tokens']])) ?></small></div></li>
    <?php if ($p['panel'] !== null): ?><li><span class="dot warn" aria-hidden="true"></span><div><strong><?= $e($t('Indirizzo del pannello')) ?></strong><br><small><?= $e($t('{address} sta sul vecchio dominio: verrà spento, il pannello tornerà sull\'indirizzo del sito.', ['address' => $p['panel']])) ?></small></div></li><?php endif; ?>
    <?php if ($p['google']): ?><li><span class="dot warn" aria-hidden="true"></span><div><strong><?= $e($t('Accesso con Google')) ?></strong><br><small><?= $e($t('Dopo il cambio va aggiunto il nuovo indirizzo di ritorno nella console Google.')) ?></small></div></li><?php endif; ?>
    <?php if ($p['turnstile']): ?><li><span class="dot warn" aria-hidden="true"></span><div><strong>Turnstile</strong><br><small><?= $e($t('Dopo il cambio va aggiunto il nuovo dominio al widget in Cloudflare.')) ?></small></div></li><?php endif; ?>
  </ul>
  <form method="post" action="<?= $e($url('/admin/domain')) ?>" class="mt-m">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="from" value="<?= $e($p['from']) ?>">
    <input type="hidden" name="to" value="<?= $e($p['to']) ?>">
    <button class="btn" type="submit" data-confirm="<?= $e($t('Conferma: sposta il sito su {address}', ['address' => $p['to']])) ?>"><?= $e($t('Applica il cambio di dominio')) ?></button>
    <p class="help"><?= $e($t('Prima di applicare conviene un backup (Sistema → Backup). Il vecchio dominio non viene toccato.')) ?></p>
  </form>
</div>
<?php endif; ?>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
