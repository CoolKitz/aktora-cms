<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Dashboard'); $currentPath = '/admin'; ob_start(); ?>
<h1><?= $e($t('Dashboard')) ?></h1>
<?php if (!empty($updateNotice)): $n = $updateNotice; $hours = ['from' => sprintf('%02d', $n['from']), 'to' => sprintf('%02d', $n['to'])]; ?>
<div class="flash flash-update">
  <div class="flash-text">
    <?php if ($n['kind'] === 'failed'): ?>
      <span class="todo-dot" aria-hidden="true"></span><?= $th('L\'aggiornamento automatico ad {version} non è riuscito ed è stato annullato: il sito è rimasto alla {current}. Puoi riprovare dalla pagina Aggiornamenti.', ['version' => '<strong>' . $e(\Aktora\Core\Brand::NAME . ' ' . $n['version']) . '</strong>', 'current' => $e($n['current'])]) ?>
    <?php elseif ($n['kind'] === 'held'): ?>
      <?= $th('È disponibile {version}, ma gli aggiornamenti di questo sito sono {b}sospesi da chi gestisce gli aggiornamenti{/b}.', ['version' => '<strong>' . $e(\Aktora\Core\Brand::NAME . ' ' . $n['version']) . '</strong>', 'b' => '<strong>', '/b' => '</strong>']) ?>
    <?php elseif ($n['kind'] === 'auto'): ?>
      <?= $th('È disponibile {version} (installata: {current}).', ['version' => '<strong>' . $e(\Aktora\Core\Brand::NAME . ' ' . $n['version']) . '</strong>', 'current' => $e($n['current'])]) ?> <span class="flash-update-auto"><?= $e($n['after'] > 0 ? $t('È una versione di correzione: verrà installata da sola tra le {from}:00 e le {to}:00, non prima del {date}.', $hours + ['date' => $time->format(gmdate('Y-m-d H:i:s', $n['after']))]) : $t('È una versione di correzione: verrà installata da sola tra le {from}:00 e le {to}:00.', $hours)) ?></span>
    <?php else: ?>
      <span class="todo-dot" aria-hidden="true"></span><?= $th('È disponibile {version} (installata: {current}).', ['version' => '<strong>' . $e(\Aktora\Core\Brand::NAME . ' ' . $n['version']) . '</strong>', 'current' => $e($n['current'])]) ?>
    <?php endif; ?>
  </div>
  <a class="btn btn-sm<?= in_array($n['kind'], ['auto', 'held'], true) ? ' btn-ghost' : '' ?>" href="<?= $e($url('/admin/updates')) ?>"><?= $e(in_array($n['kind'], ['auto', 'held'], true) ? $t('Dettagli') : $t('Vai agli aggiornamenti')) ?></a>
</div>
<?php endif; ?>
<?php if (!empty($brokenLinks)): ?><div class="flash flash-warn"><?= $brokenLinks === 1 ? $th('C\'è {b}1 link rotto{/b} nelle pagine del sito.', ['b' => '<strong>', '/b' => '</strong>']) : $th('Ci sono {b}{n} link rotti{/b} nelle pagine del sito.', ['b' => '<strong>', '/b' => '</strong>', 'n' => (string)(int)$brokenLinks]) ?> <a href="<?= $e($url('/admin/links')) ?>"><?= $e($t('Vedi dove')) ?></a></div><?php endif; ?>
<?php if (!empty($pluginAttention)): ?><div class="flash flash-warn"><?= $pluginAttention === 1 ? $th('Un plugin attivo ha {b}permessi da rivedere{/b} (permessi nuovi, azioni bloccate o file cambiati).', ['b' => '<strong>', '/b' => '</strong>']) : $th('{n} plugin attivi hanno {b}permessi da rivedere{/b} (permessi nuovi, azioni bloccate o file cambiati).', ['b' => '<strong>', '/b' => '</strong>', 'n' => (string)(int)$pluginAttention]) ?> <a href="<?= $e($url('/admin/plugins')) ?>"><?= $e($t('Vai ai plugin')) ?></a></div><?php endif; ?>
<?php if (!empty($storedCode)): ?>
<div class="flash flash-warn">
  <?= $e(count($storedCode) === 1 ? $t('Un contenuto salvato contiene HTML che oggi verrebbe rifiutato a chi non può scrivere codice (salvato prima di un controllo più severo, versione 0.60.1). Aprilo e correggilo; le proposte si possono solo scartare. Nessuno lo ha cambiato da solo.') : $t('{n} contenuti salvati contengono HTML che oggi verrebbe rifiutato a chi non può scrivere codice (salvati prima di un controllo più severo, versione 0.60.1). Aprili e correggili; le proposte si possono solo scartare. Nessuno li ha cambiati da soli.', ['n' => count($storedCode)])) ?>
  <ul><?php foreach (array_slice($storedCode, 0, 20) as $c): ?><li><a href="<?= $e($url($c['url'])) ?>"><?= $e($c['label']) ?></a>: <?= $e($c['what']) ?></li><?php endforeach; ?></ul>
  <?php if (count($storedCode) > 20): ?><small><?= $e($t('e altri {n}', ['n' => count($storedCode) - 20])) ?></small><?php endif; ?>
</div>
<?php endif; ?>
<?php if (!empty($maintenance)): ?><div class="flash flash-warn"><?= $th('Il sito è in {b}modalità manutenzione{/b}: i visitatori vedono la pagina di manutenzione.', ['b' => '<strong>', '/b' => '</strong>']) ?> <?php if ($can('manage_settings')): ?><a href="<?= $e($url('/admin/tools/maintenance')) ?>"><?= $e($t('Strumenti')) ?></a><?php endif; ?></div><?php endif; ?>
<?php if (!empty($homeProblem)): ?>
<div class="flash flash-error"><?= $e($homeProblem) ?>
  <?php if ($can('manage_settings')): ?><?= $th('{a}Scegli la pagina iniziale{/a} oppure {b}vai alle pagine{/b}.', ['a' => '<a href="' . $e($url('/admin/settings')) . '">', '/a' => '</a>', 'b' => '<a href="' . $e($url('/admin/pages')) . '">', '/b' => '</a>']) ?><?php else: ?>
  <?= $th('{a}vai alle pagine{/a}.', ['a' => '<a href="' . $e($url('/admin/pages')) . '">', '/a' => '</a>']) ?><?php endif; ?></div>
<?php endif; ?>
<div class="grid grid-4">
  <div class="stat"><b><?= (int)$counts['pages'] ?></b><span><?= $e((int)$counts['pages'] === 1 ? $t('pagina') : $t('pagine')) ?> (<?= $e((int)$counts['published'] === 1 ? $t('{n} pubblicata', ['n' => (int)$counts['published']]) : $t('{n} pubblicate', ['n' => (int)$counts['published']])) ?>)</span></div>
  <div class="stat"><b><?= (int)$counts['media'] ?></b><span><?= $e($t('file media')) ?></span></div>
  <div class="stat"><b><?= (int)$counts['users'] ?></b><span><?= $e((int)$counts['users'] === 1 ? $t('utente') : $t('utenti')) ?></span></div>
  <div class="stat stat-text"><b title="<?= $e($siteName) ?>"><?= $e($siteName) ?></b><span><?= $e($t('sito')) ?></span></div>
</div>
<div class="grid grid-2">
  <div class="card">
    <h2><?= $e($t('Stato sicurezza')) ?></h2>
    <ul class="checklist">
      <?php foreach ($security as $s): ?>
        <li><span class="dot <?= $s['ok'] ? 'ok' : 'warn' ?>"></span><div><?= $e($s['label']) ?><?php if (!$s['ok']): ?><br><small><?= $e($s['hint']) ?></small><?php endif; ?></div></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <div class="card">
    <h2><?= $e($t('Attività recente')) ?></h2>
    <?php if (!$recent): ?><p class="muted"><?= $e($t('Nessuna attività registrata.')) ?></p><?php else: ?>
    <table>
      <?php foreach ($recent as $r): ?>
        <tr><td class="nowrap"><?= $e($time->format($r['created_at'])) ?></td><td><?= $e($r['username'] ?? '—') ?></td><td><?= $e(\Aktora\Audit\AuditLog::label($r['action'])) ?> <small class="muted mono"><?= $e($r['action']) ?></small></td></tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
