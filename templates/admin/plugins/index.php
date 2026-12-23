<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Plugin WordPress'); $currentPath = '/admin/plugins'; ob_start(); ?>
<h1><?= $e($t('Plugin WordPress')) ?> <small class="muted"><?= $e($t('(compatibilità sandbox)')) ?></small></h1>
<?php if ($legacyTables): ?>
<div class="flash flash-warn">
  <?= $th('Nel database c\'è anche un WordPress: le sue tabelle {code} sono rimaste dove sono e i plugin in sandbox non le vedono più. Se alcune erano dei tuoi plugin in sandbox, i loro dati sono lì e vanno ripresi a mano: {tables}.', ['code' => '<code>wp_*</code>', 'tables' => implode(', ', array_map(fn($tbl) => '<code>' . $e($tbl) . '</code>', $legacyTables))]) ?>
  <form method="post" action="<?= $e($url('/admin/plugins/legacy-tables')) ?>" class="mt-xs"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Ho capito')) ?></button></form>
</div>
<?php endif; ?>
<?php foreach ($loadErrors as $err): ?><div class="flash flash-error"><?= $e($t('Errore di caricamento: {error}', ['error' => $err])) ?></div><?php endforeach; ?>
<div class="card">
  <p><?= $th('{b}Come funziona.{/b} Carica un plugin (zip) o copia la sua cartella via FTP in {dir}. {brand} lo {em}scansiona{/em}: le funzioni pericolose (shell, eval, rete a basso livello, scrittura file fuori dalla cartella dati) bloccano l\'attivazione; gli {em}avvisi{/em} vanno letti e confermati. Prima di attivarlo vedi i {em}permessi{/em} che chiede (rete, email, database, pagine pubbliche…) e li approvi: quello che non è approvato viene bloccato. Il codice viene eseguito da una copia riscritta in cui le chiamate rischiose sono sostituite da versioni controllate, le query SQL possono toccare solo le tabelle dei plugin (con un prefisso tutto loro, da scrivere sempre con {prefix}) e gli include sono confinati alla cartella del plugin.', ['b' => '<strong>', '/b' => '</strong>', 'em' => '<em>', '/em' => '</em>', 'dir' => '<code>' . $e($pluginsDir) . '/</code>', 'brand' => htmlspecialchars(\Aktora\Core\Brand::NAME), 'prefix' => '<code>$wpdb->prefix</code>']) ?></p>
  <p class="muted"><?= $e($t('Sono supportati plugin "semplici": hook, shortcode, opzioni e Settings API, pagine admin, $wpdb su tabelle proprie, wp_remote_*, wp_mail, asset. Non sono supportati post/tassonomie/widget/blocchi/REST/cron.')) ?></p>
  <?php if ($zipAvailable): ?>
  <form method="post" action="<?= $e($url('/admin/plugins/upload')) ?>" enctype="multipart/form-data" class="inline mt-m">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <input class="grow" type="file" name="file" accept=".zip" required aria-label="<?= $e($t('Pacchetto del plugin (.zip)')) ?>">
    <button class="btn" type="submit"><?= $e($t('Carica zip')) ?></button>
  </form>
  <?php endif; ?>
</div>

<?php if ($pluginPages): ?>
<div class="card">
  <strong><?= $e($t('Pagine dei plugin attivi')) ?></strong>
  <div class="inline mt-xs">
    <?php foreach ($pluginPages as $pp): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/plugins/page/' . $pp['slug'])) ?>"><?= $e($pp['title']) ?> <small class="muted">(<?= $e($pp['plugin']) ?>)</small></a><?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php if (!$plugins): ?>
<div class="card"><p class="muted"><?= $th('Nessun plugin trovato in {dir}.', ['dir' => '<code>' . $e($pluginsDir) . '</code>']) ?></p></div>
<?php endif; ?>
<?php
// Permission list (labels from the catalogue) and the approval form shared by activation and later approvals.
$permList = function (array $keys, string $badge = '', array $attempted = []) use ($e, $t, $permissionCatalog): string {
    $out = '<ul class="checklist perm-list">';
    foreach ($keys as $k) {
        $c = $permissionCatalog[$k] ?? null;
        if ($c === null) {
            continue;
        }
        $note = in_array($k, $attempted, true) ? ' <span class="badge badge-warn">' . $e($t('tentato, non trovato nel codice')) . '</span>' : '';
        $out .= '<li><span class="dot ' . ($badge !== '' ? $badge : 'ok') . '" aria-hidden="true"></span><div><strong>' . $e($c['label']) . '</strong>' . $note . '<br><small>' . $e($c['help']) . '</small></div></li>';
    }
    return $out . '</ul>';
};
$revokeButton = fn(array $p, bool $inForm): string => '<button class="btn btn-ghost btn-sm" type="submit"'
    . ($inForm ? ' formaction="' . $e($url('/admin/plugins/' . $p['slug'] . '/revoke')) . '" formnovalidate' : '')
    . ' data-confirm="' . $e($t('Conferma: revoca e disattiva')) . '">' . $e($t('Revoca i permessi')) . '</button>';
$approveForm = function (array $p, array $scan, array $perms, array $checked, array $unchecked, string $button, bool $withRevoke = false, array $attempted = []) use ($e, $t, $url, $csrf, $revokeButton, $permissionCatalog): string {
    $out = '<form method="post" action="' . $e($url('/admin/plugins/' . $p['slug'] . '/enable')) . '" class="perm-form mt-s">'
        . '<input type="hidden" name="_token" value="' . $e($csrf) . '"><input type="hidden" name="hosts_form" value="1">';
    if (in_array('network', $perms, true)) {
        $out .= '<fieldset class="perm-hosts"><legend>' . $e($t('Domini a cui può collegarsi')) . '</legend>';
        if ($checked === [] && $unchecked === []) {
            $out .= '<p class="muted m-0">' . $e($t('Nel codice non ci sono indirizzi: aggiungi tu quelli che servono, altrimenti ogni richiesta verrà bloccata.')) . '</p>';
        }
        foreach ($checked as $h) {
            $out .= '<label class="check"><input type="checkbox" name="hosts[]" value="' . $e($h) . '" checked> <span class="mono">' . $e($h) . '</span></label>';
        }
        foreach ($unchecked as $h) {
            $out .= '<label class="check"><input type="checkbox" name="hosts[]" value="' . $e($h) . '"> <span class="mono">' . $e($h) . '</span> <small class="muted">(' . $e($t('tentato, non trovato nel codice')) . ')</small></label>';
        }
        $out .= '<label class="mt-s">' . $e($t('Altri domini')) . ' <small class="muted">' . $e($t('(uno per riga; *.esempio.it vale per tutti i sottodomini)')) . '</small><textarea name="hosts_extra" rows="2" spellcheck="false" autocapitalize="off"></textarea></label></fieldset>';
    }
    if ($attempted !== []) {
        $labels = array_map(fn($k) => $permissionCatalog[$k]['label'] ?? $k, $attempted);
        $out .= '<label class="check"><input type="checkbox" name="grant_attempted" value="1"> ' . $e($t('Concedi anche i permessi tentati che non sono nel codice ({permissions})', ['permissions' => implode(', ', $labels)])) . '</label>'
            . '<p class="muted m-0"><small>' . $e($t('Se non spunti, restano bloccati e l\'avviso sparisce.')) . '</small></p>';
    }
    if (!empty($scan['warnings'])) {
        $out .= '<label class="check"><input type="checkbox" name="acknowledge" value="1" required> ' . $e($t('Ho letto gli avvisi della scansione')) . '</label>';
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
      <?php if ($p['enabled']): ?> <span class="badge badge-ok"><?= $e($t('attivo')) ?></span><?php endif; ?>
      <?php if ($st !== null && $st['attention']): ?> <span class="badge badge-warn"><?= $e($t('permessi da rivedere')) ?></span><?php endif; ?>
      <br><small class="muted"><?= $e($p['description']) ?></small>
      <br><small class="mono muted"><?= $e($p['slug']) ?>/<?= $e($p['file']) ?></small>
    </div>
    <div class="inline">
      <form method="post" action="<?= $e($url('/admin/plugins/' . $p['slug'] . '/scan')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost btn-sm" type="submit"><?= $e($stale ? $t('Scansiona') : $t('Ripeti scansione')) ?></button></form>
      <?php if ($p['enabled']): ?>
        <form method="post" action="<?= $e($url('/admin/plugins/' . $p['slug'] . '/disable')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Disattiva')) ?></button></form>
      <?php endif; ?>
      <?php $d = $p['data']; $hasData = $d['options'] > 0 || $d['tables'] !== []; ?>
      <form method="post" action="<?= $e($url('/admin/plugins/' . $p['slug'] . '/delete')) ?>" class="inline"><input type="hidden" name="_token" value="<?= $e($csrf) ?>">
        <?php if ($hasData): ?><label class="check plugin-data" title="<?= $e(implode(', ', $d['tables'])) ?>"><input type="checkbox" name="with_data" value="1" checked> <small><?= $e($t('anche i dati ({what})', ['what' => implode(', ', array_filter([$d['options'] === 0 ? '' : ($d['options'] === 1 ? $t('1 opzione') : $t('{n} opzioni', ['n' => $d['options']])), $d['tables'] === [] ? '' : (count($d['tables']) === 1 ? $t('1 tabella') : $t('{n} tabelle', ['n' => count($d['tables'])]))]))])) ?></small></label><?php endif; ?>
        <button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Conferma: elimina')) ?>"><?= $e($t('Elimina')) ?></button></form>
    </div>
  </div>
  <?php if ($scan !== null): ?>
    <p class="mt-s">
      <span class="badge"><?= $e($t('{n} file PHP', ['n' => (int)$scan['files']])) ?></span>
      <span class="badge <?= $scan['blocked'] ? 'badge-err' : 'badge-ok' ?>"><?= $e($t('{n} bloccanti', ['n' => count($scan['blocked'])])) ?></span>
      <span class="badge <?= $scan['warnings'] ? 'badge-warn' : '' ?>"><?= $e($t('{n} avvisi', ['n' => count($scan['warnings'])])) ?></span>
      <?php if ($scan['replaced']): ?><span class="badge" title="<?= $e(implode(', ', array_map(fn($k, $v) => "{$k}×{$v}", array_keys($scan['replaced']), $scan['replaced']))) ?>"><?= $e($t('{n} chiamate reindirizzate', ['n' => array_sum($scan['replaced'])])) ?></span><?php endif; ?>
    </p>
    <?php if ($scan['blocked'] || $scan['warnings']): ?>
    <details><summary class="muted"><?= $e($t('Dettagli scansione')) ?></summary>
      <table class="mt-xs">
        <?php foreach ($scan['blocked'] as $b): ?><tr><td><span class="badge badge-err"><?= $e($b['type']) ?></span></td><td class="mono"><?= $e($b['file']) ?><?= $b['line'] ? ':' . (int)$b['line'] : '' ?></td><td><?= $e($b['message']) ?></td></tr><?php endforeach; ?>
        <?php foreach ($scan['warnings'] as $w): ?><tr><td><span class="badge badge-warn"><?= $e($w['type']) ?></span></td><td class="mono"><?= $e($w['file']) ?>:<?= (int)$w['line'] ?></td><td><?= $e($w['message']) ?></td></tr><?php endforeach; ?>
      </table>
    </details>
    <?php endif; ?>

    <?php foreach ($pluginRoutes[$p['slug']] ?? [] as $route): ?>
      <p class="mt-s"><small class="muted"><?= $e($t('Indirizzo del plugin:')) ?></small> <?php if ($p['enabled'] && $route['taken'] === [] && $route['link']): ?><a class="mono" href="<?= $e($url($route['address'])) ?>" target="_blank" rel="noopener"><?= $e($route['address']) ?></a><?php else: ?><span class="mono"><?= $e($route['address']) ?></span><?php endif; ?>
      <?php if ($route['taken'] !== []): ?><br><small class="perm-route-taken"><?= $e($t('Occupato da {brand} ({routes}): lì risponde {brand}, non il plugin.', ['brand' => \Aktora\Core\Brand::NAME, 'routes' => implode(', ', $route['taken'])])) ?></small><?php endif; ?></p>
    <?php endforeach; ?>
    <?php if (!isset($scan['permissions'])): ?>
      <p class="muted mt-s"><?= $e($t('Ripeti la scansione per vedere i permessi che il plugin chiede.')) ?></p>
    <?php elseif (!$p['enabled'] && !$scan['blocked']): ?>
      <div class="perm-box">
        <h2 class="sub-head"><?= $e($t('Permessi che il plugin chiede')) ?></h2>
        <?php if ($scan['permissions'] === []): ?>
          <p class="muted"><?= $e($t('Nessuno: il plugin esegue solo il proprio codice e legge le proprie opzioni.')) ?></p>
        <?php else: ?>
          <?= $permList($scan['permissions'], 'neutral') ?>
          <p class="muted mt-xs"><small><?= $e($t('Si approvano tutti insieme. Quello che non è approvato viene bloccato mentre il plugin gira.')) ?></small></p>
        <?php endif; ?>
        <?= $approveForm($p, $scan, $scan['permissions'], $scan['hosts'], [], $t('Approva e attiva')) ?>
      </div>
    <?php elseif ($p['enabled'] && $st !== null): $g = $st['granted'] ?? ['permissions' => [], 'hosts' => []]; ?>
      <?php if ($st['review']): ?><div class="flash flash-warn mt-s"><?= $e($t('Il plugin era già attivo prima dei permessi: {brand} gli ha concesso quelli trovati nel codice. Controllali e conferma.', ['brand' => \Aktora\Core\Brand::NAME])) ?></div><?php endif; ?>
      <?php if ($st['changed']): ?><div class="flash flash-warn mt-s"><?= $th('I file del plugin sono cambiati dopo la scansione. {b}Ripeti la scansione{/b} per vedere se chiede permessi nuovi: fino ad allora può usare solo quelli già approvati.', ['b' => '<strong>', '/b' => '</strong>']) ?></div><?php endif; ?>
      <?php $attempted = array_values(array_diff($st['denied']['permissions'], $g['permissions'], $st['requested'])); ?>
      <?php $pendingPerms = array_values(array_unique(array_merge($st['new'], array_diff($st['denied']['permissions'], $g['permissions'])))); ?>
      <?php $pendingHosts = array_values(array_diff($st['denied']['hosts'], $g['hosts'], $st['newHosts'])); ?>
      <?php if ($st['new'] !== [] || $st['newHosts'] !== []): ?>
        <div class="flash flash-warn mt-s"><?= $e($t('La nuova versione del plugin chiede permessi in più: finché non li approvi restano bloccati.')) ?></div>
      <?php endif; ?>
      <?php if ($st['denied']['permissions'] !== [] || $st['denied']['hosts'] !== []): ?>
        <div class="flash flash-warn mt-s"><?= $e($pendingHosts !== [] ? $t('Il plugin ha provato a fare cose non approvate (sono state bloccate), anche collegarsi a {hosts}.', ['hosts' => implode(', ', $pendingHosts)]) : $t('Il plugin ha provato a fare cose non approvate (sono state bloccate).')) ?></div>
      <?php endif; ?>
      <div class="perm-box">
        <h2 class="sub-head"><?= $e($t('Permessi approvati')) ?></h2>
        <?php if ($g['permissions'] === []): ?><p class="muted"><?= $e($t('Nessuno.')) ?></p><?php else: ?><?= $permList($g['permissions']) ?><?php endif; ?>
        <?php if (in_array('network', $g['permissions'], true)): ?>
          <p class="mt-xs"><small class="muted"><?= $e($t('Domini:')) ?></small> <?= $g['hosts'] === [] ? '<small class="muted">' . $e($t('nessuno')) . '</small>' : implode(' ', array_map(fn($h) => '<span class="badge mono">' . $e($h) . '</span>', $g['hosts'])) ?></p>
        <?php endif; ?>
        <?php if ($pendingPerms !== []): ?>
          <h2 class="sub-head mt-m"><?= $e($t('Da approvare')) ?></h2>
          <?= $permList($pendingPerms, 'warn', $attempted) ?>
        <?php endif; ?>
        <?php $allPerms = array_values(array_unique(array_merge($g['permissions'], $pendingPerms))); ?>
        <?php $revokeForm = '<form method="post" action="' . $e($url('/admin/plugins/' . $p['slug'] . '/revoke')) . '" class="mt-s"><input type="hidden" name="_token" value="' . $e($csrf) . '">' . $revokeButton($p, false) . '</form>'; ?>
        <?php if ($st['changed']): ?>
          <?= $revokeForm ?>
        <?php elseif ($pendingPerms !== [] || $st['newHosts'] !== [] || $pendingHosts !== [] || $st['review']): ?>
          <?= $approveForm($p, $scan, $allPerms, array_values(array_unique(array_merge($g['hosts'], $st['newHosts']))), $pendingHosts, $st['review'] && $pendingPerms === [] ? $t('Conferma i permessi') : $t('Approva i permessi'), true, $attempted) ?>
        <?php elseif (in_array('network', $g['permissions'], true)): ?>
          <details class="mt-s"><summary class="muted"><?= $e($t('Cambia i domini')) ?></summary><?= $approveForm($p, $scan, $allPerms, $g['hosts'], [], $t('Salva i domini')) ?></details>
          <?= $revokeForm ?>
        <?php else: ?>
          <?= $revokeForm ?>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  <?php else: ?>
    <p class="muted mt-s"><?= $e($t('Non ancora scansionato.')) ?></p>
  <?php endif; ?>
</div>
<?php endforeach; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
