<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Cambio di dominio'; $currentPath = '/admin/settings'; ob_start(); ?>
<h1>Cambio di dominio</h1>
<p class="lead">Per spostare il sito su un altro indirizzo: prima vedi cosa dipende dal vecchio, poi <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> cambia tutto insieme. Link nelle pagine e nei frammenti diventano revisioni, che si possono annullare una per una.</p>

<?php if ($result !== null): $r = $result; ?>
<div class="card">
  <h2 class="mt-0">Fatto: il sito ora è su <span class="mono"><?= $e($r['to']) ?></span></h2>
  <ul class="checklist">
    <li><span class="dot ok" aria-hidden="true"></span><div>Link riscritti in <?= count($r['pages']) ?> pagine e <?= count($r['snippets']) ?> frammenti<?= $r['style'] ? ', nello Stile del sito' : '' ?><?= $r['other'] > 0 ? ' e in altre ' . (int)$r['other'] . ' impostazioni, moduli o redirect' : '' ?>.</div></li>
    <?php if ($r['grants'] > 0 || $r['tokens'] > 0): ?><li><span class="dot ok" aria-hidden="true"></span><div>Revocate <?= (int)$r['grants'] ?> app collegate e <?= (int)$r['tokens'] ?> token del vecchio indirizzo.</div></li><?php endif; ?>
    <?php if ($r['panel'] !== null): ?><li><span class="dot ok" aria-hidden="true"></span><div>Spento l'indirizzo separato del pannello (<?= $e($r['panel']) ?>).</div></li><?php endif; ?>
    <li><span class="dot ok" aria-hidden="true"></span><div>Cache svuotata<?= $r['indexnow'] ? ', chiave IndexNow rinnovata' : '' ?>.</div></li>
  </ul>
  <h3>Cosa resta da fare</h3>
  <ol><?php foreach ($r['todo'] as $t): ?><li><?= $e($t) ?></li><?php endforeach; ?></ol>
  <h3>.htaccess per il vecchio hosting</h3>
  <textarea class="code" rows="9" readonly spellcheck="false" aria-label=".htaccess per il vecchio hosting"><?= $e($r['htaccess']) ?></textarea>
  <div class="inline mt-s"><button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($r['htaccess']) ?>">Copia</button></div>
</div>
<?php else: ?>

<form method="get" action="<?= $e($url('/admin/domain')) ?>" class="card">
  <div class="field-row">
    <div><label>Indirizzo attuale</label><input type="text" value="<?= $e($from ?? '') ?>" readonly class="mono"><p class="help">Si cambia solo da qui o in Impostazioni.</p></div>
    <div><label for="verso">Nuovo indirizzo</label><input type="text" id="verso" name="verso" value="<?= $e($asked !== '' ? $asked : ($to ?? '')) ?>" placeholder="https://www.nuovodominio.it" class="mono" spellcheck="false" autocapitalize="off">
      <p class="help"><?= $here !== null ? 'Ora stai usando ' . $e($here) . '.' : '' ?> Scrivilo con https:// e senza la barra finale.</p></div>
  </div>
  <?php if ($error !== null): ?><p class="help warn"><?= $e($error) ?></p><?php endif; ?>
  <button class="btn btn-ghost" type="submit">Mostra cosa cambia</button>
</form>
<?php if ($from === null): ?>
  <div class="flash flash-warn">L'indirizzo pubblico del sito non è impostato: scrivilo prima in Impostazioni.</div>
<?php endif; ?>

<?php if ($preview !== null): $p = $preview; ?>
<div class="card">
  <h2 class="mt-0">Da <span class="mono"><?= $e($p['from']) ?></span> a <span class="mono"><?= $e($p['to']) ?></span></h2>
  <?php if (!empty($elsewhere)): ?><div class="flash flash-warn">Attenzione: <strong><?= $e($p['to']) ?></strong> non è quello da cui stai usando il pannello (<?= $e((string)$here) ?>). Controlla che sia proprio il nuovo indirizzo del tuo sito: dopo il cambio, link, sitemap e connessioni punteranno lì.</div><?php endif; ?>
  <ul class="checklist">
    <li><span class="dot <?= $p['pages'] || $p['snippets'] || $p['style'] || $p['other'] ? 'warn' : 'ok' ?>" aria-hidden="true"></span><div><strong>Link al vecchio indirizzo</strong><br>
      <small><?= count($p['pages']) ?> pagine, <?= count($p['snippets']) ?> frammenti<?= $p['style'] ? ', lo Stile del sito' : '' ?><?= $p['other'] > 0 ? ', ' . (int)$p['other'] . ' tra impostazioni, moduli e redirect' : '' ?>. Diventano link al nuovo; per pagine e frammenti resta una revisione.</small>
      <?php if ($p['pages'] !== []): ?><br><small class="muted"><?= $e(implode(', ', array_map(static fn(array $x): string => $x['title'], array_slice($p['pages'], 0, 12)))) ?><?= count($p['pages']) > 12 ? '…' : '' ?></small><?php endif; ?></div></li>
    <li><span class="dot <?= $p['passkeys'] > 0 ? 'warn' : 'ok' ?>" aria-hidden="true"></span><div><strong>Passkey</strong><br><small><?= (int)$p['passkeys'] ?> legate al vecchio dominio: lì restano valide, qui no. Per <?= \Aktora\Core\DomainChange::GRACE_DAYS ?> giorni gli amministratori entreranno con password e verifica in due passaggi, e il pannello chiederà di aggiungerne una nuova.</small></div></li>
    <li><span class="dot <?= $p['grants'] + $p['tokens'] > 0 ? 'warn' : 'ok' ?>" aria-hidden="true"></span><div><strong>Assistenti AI</strong><br><small><?= (int)$p['grants'] ?> app collegate con OAuth e <?= (int)$p['tokens'] ?> token legati al vecchio indirizzo: verranno revocati, andranno ricollegati.</small></div></li>
    <?php if ($p['panel'] !== null): ?><li><span class="dot warn" aria-hidden="true"></span><div><strong>Indirizzo del pannello</strong><br><small><?= $e($p['panel']) ?> sta sul vecchio dominio: verrà spento, il pannello tornerà sull'indirizzo del sito.</small></div></li><?php endif; ?>
    <?php if ($p['google']): ?><li><span class="dot warn" aria-hidden="true"></span><div><strong>Accesso con Google</strong><br><small>Dopo il cambio va aggiunto il nuovo indirizzo di ritorno nella console Google.</small></div></li><?php endif; ?>
    <?php if ($p['turnstile']): ?><li><span class="dot warn" aria-hidden="true"></span><div><strong>Turnstile</strong><br><small>Dopo il cambio va aggiunto il nuovo dominio al widget in Cloudflare.</small></div></li><?php endif; ?>
  </ul>
  <form method="post" action="<?= $e($url('/admin/domain')) ?>" class="mt-m">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="from" value="<?= $e($p['from']) ?>">
    <input type="hidden" name="to" value="<?= $e($p['to']) ?>">
    <button class="btn" type="submit" data-confirm="Conferma: sposta il sito su <?= $e($p['to']) ?>">Applica il cambio di dominio</button>
    <p class="help">Prima di applicare conviene un backup (Sistema → Backup). Il vecchio dominio non viene toccato.</p>
  </form>
</div>
<?php endif; ?>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
