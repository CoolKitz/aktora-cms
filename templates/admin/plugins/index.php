<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Plugin WordPress'; $currentPath = '/admin/plugins'; ob_start(); ?>
<h1>Plugin WordPress <small class="muted">(compatibilità sandbox)</small></h1>
<?php if ($legacyTables): ?>
<div class="flash flash-warn">
  Nel database c'è anche un WordPress: le sue tabelle <code>wp_*</code> sono rimaste dove sono e i plugin in sandbox non le vedono più. Se alcune erano dei tuoi plugin in sandbox, i loro dati sono lì e vanno ripresi a mano: <?= implode(', ', array_map(fn($t) => '<code>' . $e($t) . '</code>', $legacyTables)) ?>.
  <form method="post" action="<?= $e($url('/admin/plugins/legacy-tables')) ?>" class="mt-xs"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost btn-sm" type="submit">Ho capito</button></form>
</div>
<?php endif; ?>
<?php foreach ($loadErrors as $err): ?><div class="flash flash-error">Errore di caricamento: <?= $e($err) ?></div><?php endforeach; ?>
<div class="card">
  <p><strong>Come funziona.</strong> Carica un plugin (zip) o copia la sua cartella via FTP in <code><?= $e($pluginsDir) ?>/</code>. <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> lo <em>scansiona</em>: le funzioni pericolose (shell, eval, rete a basso livello, scrittura file fuori dalla cartella dati) bloccano l'attivazione; gli <em>avvisi</em> vanno letti e confermati. Prima di attivarlo vedi i <em>permessi</em> che chiede (rete, email, database, pagine pubbliche…) e li approvi: quello che non è approvato viene bloccato. Il codice viene eseguito da una copia riscritta in cui le chiamate rischiose sono sostituite da versioni controllate, le query SQL possono toccare solo le tabelle dei plugin (con un prefisso tutto loro, da scrivere sempre con <code>$wpdb->prefix</code>) e gli include sono confinati alla cartella del plugin.</p>
  <p class="muted">Sono supportati plugin "semplici": hook, shortcode, opzioni e Settings API, pagine admin, $wpdb su tabelle proprie, wp_remote_*, wp_mail, asset. Non sono supportati post/tassonomie/widget/blocchi/REST/cron.</p>
  <?php if ($zipAvailable): ?>
  <form method="post" action="<?= $e($url('/admin/plugins/upload')) ?>" enctype="multipart/form-data" class="inline mt-m">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input class="grow" type="file" name="file" accept=".zip" required>
    <button class="btn" type="submit">Carica zip</button>
  </form>
  <?php endif; ?>
</div>

<?php if ($pluginPages): ?>
<div class="card">
  <strong>Pagine dei plugin attivi</strong>
  <div class="inline mt-xs">
    <?php foreach ($pluginPages as $pp): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/plugins/page/' . $pp['slug'])) ?>"><?= $e($pp['title']) ?> <small class="muted">(<?= $e($pp['plugin']) ?>)</small></a><?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php if (!$plugins): ?>
<div class="card"><p class="muted">Nessun plugin trovato in <code><?= $e($pluginsDir) ?></code>.</p></div>
<?php endif; ?>
<?php
// Permission list (labels from the catalogue) and the approval form shared by activation and later approvals.
$permList = function (array $keys, string $badge = '', array $attempted = []) use ($e, $permissionCatalog): string {
    $out = '<ul class="checklist perm-list">';
    foreach ($keys as $k) {
        $c = $permissionCatalog[$k] ?? null;
        if ($c === null) {
            continue;
        }
        $note = in_array($k, $attempted, true) ? ' <span class="badge badge-warn">tentato, non trovato nel codice</span>' : '';
        $out .= '<li><span class="dot ' . ($badge !== '' ? $badge : 'ok') . '" aria-hidden="true"></span><div><strong>' . $e($c['label']) . '</strong>' . $note . '<br><small>' . $e($c['help']) . '</small></div></li>';
    }
    return $out . '</ul>';
};
$revokeButton = fn(array $p, bool $inForm): string => '<button class="btn btn-ghost btn-sm" type="submit"'
    . ($inForm ? ' formaction="' . $e($url('/admin/plugins/' . $p['slug'] . '/revoke')) . '" formnovalidate' : '')
    . ' data-confirm="Conferma: revoca e disattiva">Revoca i permessi</button>';
$approveForm = function (array $p, array $scan, array $perms, array $checked, array $unchecked, string $button, bool $withRevoke = false, array $attempted = []) use ($e, $url, $csrf, $revokeButton, $permissionCatalog): string {
    $out = '<form method="post" action="' . $e($url('/admin/plugins/' . $p['slug'] . '/enable')) . '" class="perm-form mt-s">'
        . '<input type="hidden" name="_token" value="' . $e($csrf) . '"><input type="hidden" name="hosts_form" value="1">';
    if (in_array('network', $perms, true)) {
        $out .= '<fieldset class="perm-hosts"><legend>Domini a cui può collegarsi</legend>';
        if ($checked === [] && $unchecked === []) {
            $out .= '<p class="muted m-0">Nel codice non ci sono indirizzi: aggiungi tu quelli che servono, altrimenti ogni richiesta verrà bloccata.</p>';
        }
        foreach ($checked as $h) {
            $out .= '<label class="check"><input type="checkbox" name="hosts[]" value="' . $e($h) . '" checked> <span class="mono">' . $e($h) . '</span></label>';
        }
        foreach ($unchecked as $h) {
            $out .= '<label class="check"><input type="checkbox" name="hosts[]" value="' . $e($h) . '"> <span class="mono">' . $e($h) . '</span> <small class="muted">(tentato, non trovato nel codice)</small></label>';
        }
        $out .= '<label class="mt-s">Altri domini <small class="muted">(uno per riga; *.esempio.it vale per tutti i sottodomini)</small><textarea name="hosts_extra" rows="2" spellcheck="false" autocapitalize="off"></textarea></label></fieldset>';
    }
    if ($attempted !== []) {
        $labels = array_map(fn($k) => $permissionCatalog[$k]['label'] ?? $k, $attempted);
        $out .= '<label class="check"><input type="checkbox" name="grant_attempted" value="1"> Concedi anche i permessi tentati che non sono nel codice (' . $e(implode(', ', $labels)) . ')</label>'
            . '<p class="muted m-0"><small>Se non spunti, restano bloccati e l\'avviso sparisce.</small></p>';
    }
    if (!empty($scan['warnings'])) {
        $out .= '<label class="check"><input type="checkbox" name="acknowledge" value="1" required> Ho letto gli avvisi della scansione</label>';
    } else {
        $out .= '<input type="hidden" name="acknowledge" value="1">';
    }
    return $out . '<div class="inline mt-s"><button class="btn btn-sm" type="submit">' . $e($button) . '</button>' . ($withRevoke ? $revokeButton($p, true) : '') . '</div></form>';
};
?>
<?php foreach ($plugins as $p): $scan = $p['scanResult']; $stale = $p['status'] === null; $st = $p['perm']; ?>
<div class="card plugin-card">
  <div class="toolbar">
    <div>
      <strong><?= $e($p['name']) ?></strong> <span class="muted">v<?= $e($p['version'] ?: '?') ?> · <?= $e($p['author']) ?></span>
      <?php if ($p['enabled']): ?> <span class="badge badge-ok">attivo</span><?php endif; ?>
      <?php if ($st !== null && $st['attention']): ?> <span class="badge badge-warn">permessi da rivedere</span><?php endif; ?>
      <br><small class="muted"><?= $e($p['description']) ?></small>
      <br><small class="mono muted"><?= $e($p['slug']) ?>/<?= $e($p['file']) ?></small>
    </div>
    <div class="inline">
      <form method="post" action="<?= $e($url('/admin/plugins/' . $p['slug'] . '/scan')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost btn-sm" type="submit"><?= $stale ? 'Scansiona' : 'Ripeti scansione' ?></button></form>
      <?php if ($p['enabled']): ?>
        <form method="post" action="<?= $e($url('/admin/plugins/' . $p['slug'] . '/disable')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost btn-sm" type="submit">Disattiva</button></form>
      <?php endif; ?>
      <?php $d = $p['data']; $hasData = $d['options'] > 0 || $d['tables'] !== []; ?>
      <form method="post" action="<?= $e($url('/admin/plugins/' . $p['slug'] . '/delete')) ?>" class="inline"><input type="hidden" name="_token" value="<?= $e($csrf) ?>">
        <?php if ($hasData): ?><label class="check plugin-data" title="<?= $e(implode(', ', $d['tables'])) ?>"><input type="checkbox" name="with_data" value="1" checked> <small>anche i dati (<?= $e(implode(', ', array_filter([$d['options'] === 0 ? '' : ($d['options'] === 1 ? '1 opzione' : $d['options'] . ' opzioni'), $d['tables'] === [] ? '' : (count($d['tables']) === 1 ? '1 tabella' : count($d['tables']) . ' tabelle')]))) ?>)</small></label><?php endif; ?>
        <button class="btn btn-danger btn-sm" type="submit" data-confirm="Conferma: elimina">Elimina</button></form>
    </div>
  </div>
  <?php if ($scan !== null): ?>
    <p class="mt-s">
      <span class="badge"><?= (int)$scan['files'] ?> file PHP</span>
      <span class="badge <?= $scan['blocked'] ? 'badge-err' : 'badge-ok' ?>"><?= count($scan['blocked']) ?> bloccanti</span>
      <span class="badge <?= $scan['warnings'] ? 'badge-warn' : '' ?>"><?= count($scan['warnings']) ?> avvisi</span>
      <?php if ($scan['replaced']): ?><span class="badge" title="<?= $e(implode(', ', array_map(fn($k, $v) => "{$k}×{$v}", array_keys($scan['replaced']), $scan['replaced']))) ?>"><?= array_sum($scan['replaced']) ?> chiamate reindirizzate</span><?php endif; ?>
    </p>
    <?php if ($scan['blocked'] || $scan['warnings']): ?>
    <details><summary class="muted">Dettagli scansione</summary>
      <table class="mt-xs">
        <?php foreach ($scan['blocked'] as $b): ?><tr><td><span class="badge badge-err"><?= $e($b['type']) ?></span></td><td class="mono"><?= $e($b['file']) ?><?= $b['line'] ? ':' . (int)$b['line'] : '' ?></td><td><?= $e($b['message']) ?></td></tr><?php endforeach; ?>
        <?php foreach ($scan['warnings'] as $w): ?><tr><td><span class="badge badge-warn"><?= $e($w['type']) ?></span></td><td class="mono"><?= $e($w['file']) ?>:<?= (int)$w['line'] ?></td><td><?= $e($w['message']) ?></td></tr><?php endforeach; ?>
      </table>
    </details>
    <?php endif; ?>

    <?php foreach ($pluginRoutes[$p['slug']] ?? [] as $route): ?>
      <p class="mt-s"><small class="muted">Indirizzo del plugin:</small> <?php if ($p['enabled'] && $route['taken'] === [] && $route['link']): ?><a class="mono" href="<?= $e($url($route['address'])) ?>" target="_blank" rel="noopener"><?= $e($route['address']) ?></a><?php else: ?><span class="mono"><?= $e($route['address']) ?></span><?php endif; ?>
      <?php if ($route['taken'] !== []): ?><br><small class="perm-route-taken">Occupato da <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> (<?= $e(implode(', ', $route['taken'])) ?>): lì risponde <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>, non il plugin.</small><?php endif; ?></p>
    <?php endforeach; ?>
    <?php if (!isset($scan['permissions'])): ?>
      <p class="muted mt-s">Ripeti la scansione per vedere i permessi che il plugin chiede.</p>
    <?php elseif (!$p['enabled'] && !$scan['blocked']): ?>
      <div class="perm-box">
        <h3>Permessi che il plugin chiede</h3>
        <?php if ($scan['permissions'] === []): ?>
          <p class="muted">Nessuno: il plugin esegue solo il proprio codice e legge le proprie opzioni.</p>
        <?php else: ?>
          <?= $permList($scan['permissions'], 'neutral') ?>
          <p class="muted mt-xs"><small>Si approvano tutti insieme. Quello che non è approvato viene bloccato mentre il plugin gira.</small></p>
        <?php endif; ?>
        <?= $approveForm($p, $scan, $scan['permissions'], $scan['hosts'], [], 'Approva e attiva') ?>
      </div>
    <?php elseif ($p['enabled'] && $st !== null): $g = $st['granted'] ?? ['permissions' => [], 'hosts' => []]; ?>
      <?php if ($st['review']): ?><div class="flash flash-warn mt-s">Il plugin era già attivo prima dei permessi: <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> gli ha concesso quelli trovati nel codice. Controllali e conferma.</div><?php endif; ?>
      <?php if ($st['changed']): ?><div class="flash flash-warn mt-s">I file del plugin sono cambiati dopo la scansione. <strong>Ripeti la scansione</strong> per vedere se chiede permessi nuovi: fino ad allora può usare solo quelli già approvati.</div><?php endif; ?>
      <?php $attempted = array_values(array_diff($st['denied']['permissions'], $g['permissions'], $st['requested'])); ?>
      <?php $pendingPerms = array_values(array_unique(array_merge($st['new'], array_diff($st['denied']['permissions'], $g['permissions'])))); ?>
      <?php $pendingHosts = array_values(array_diff($st['denied']['hosts'], $g['hosts'], $st['newHosts'])); ?>
      <?php if ($st['new'] !== [] || $st['newHosts'] !== []): ?>
        <div class="flash flash-warn mt-s">La nuova versione del plugin chiede permessi in più: finché non li approvi restano bloccati.</div>
      <?php endif; ?>
      <?php if ($st['denied']['permissions'] !== [] || $st['denied']['hosts'] !== []): ?>
        <div class="flash flash-warn mt-s">Il plugin ha provato a fare cose non approvate (sono state bloccate)<?= $pendingHosts !== [] ? ', anche collegarsi a ' . $e(implode(', ', $pendingHosts)) : '' ?>.</div>
      <?php endif; ?>
      <div class="perm-box">
        <h3>Permessi approvati</h3>
        <?php if ($g['permissions'] === []): ?><p class="muted">Nessuno.</p><?php else: ?><?= $permList($g['permissions']) ?><?php endif; ?>
        <?php if (in_array('network', $g['permissions'], true)): ?>
          <p class="mt-xs"><small class="muted">Domini:</small> <?= $g['hosts'] === [] ? '<small class="muted">nessuno</small>' : implode(' ', array_map(fn($h) => '<span class="badge mono">' . $e($h) . '</span>', $g['hosts'])) ?></p>
        <?php endif; ?>
        <?php if ($pendingPerms !== []): ?>
          <h3 class="mt-m">Da approvare</h3>
          <?= $permList($pendingPerms, 'warn', $attempted) ?>
        <?php endif; ?>
        <?php $allPerms = array_values(array_unique(array_merge($g['permissions'], $pendingPerms))); ?>
        <?php $revokeForm = '<form method="post" action="' . $e($url('/admin/plugins/' . $p['slug'] . '/revoke')) . '" class="mt-s"><input type="hidden" name="_token" value="' . $e($csrf) . '">' . $revokeButton($p, false) . '</form>'; ?>
        <?php if ($st['changed']): ?>
          <?= $revokeForm ?>
        <?php elseif ($pendingPerms !== [] || $st['newHosts'] !== [] || $pendingHosts !== [] || $st['review']): ?>
          <?= $approveForm($p, $scan, $allPerms, array_values(array_unique(array_merge($g['hosts'], $st['newHosts']))), $pendingHosts, $st['review'] && $pendingPerms === [] ? 'Conferma i permessi' : 'Approva i permessi', true, $attempted) ?>
        <?php elseif (in_array('network', $g['permissions'], true)): ?>
          <details class="mt-s"><summary class="muted">Cambia i domini</summary><?= $approveForm($p, $scan, $allPerms, $g['hosts'], [], 'Salva i domini') ?></details>
          <?= $revokeForm ?>
        <?php else: ?>
          <?= $revokeForm ?>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  <?php else: ?>
    <p class="muted mt-s">Non ancora scansionato.</p>
  <?php endif; ?>
</div>
<?php endforeach; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
