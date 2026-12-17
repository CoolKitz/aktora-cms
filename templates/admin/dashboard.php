<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Dashboard'; $currentPath = '/admin'; ob_start(); ?>
<h1>Dashboard</h1>
<?php if (!empty($updateNotice)): $n = $updateNotice; $hours = sprintf('tra le %02d:00 e le %02d:00', $n['from'], $n['to']); ?>
<div class="flash flash-update">
  <div class="flash-text">
    <?php if ($n['kind'] === 'failed'): ?>
      <span class="todo-dot" aria-hidden="true"></span>L'aggiornamento automatico ad <strong><?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> <?= $e($n['version']) ?></strong> non è riuscito ed è stato annullato: il sito è rimasto alla <?= $e($n['current']) ?>. Puoi riprovare dalla pagina Aggiornamenti.
    <?php elseif ($n['kind'] === 'held'): ?>
      È disponibile <strong><?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> <?= $e($n['version']) ?></strong>, ma gli aggiornamenti di questo sito sono <strong>sospesi da chi gestisce gli aggiornamenti</strong>.
    <?php elseif ($n['kind'] === 'auto'): ?>
      È disponibile <strong><?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> <?= $e($n['version']) ?></strong> (installata: <?= $e($n['current']) ?>). <span class="flash-update-auto">È una versione di correzione: verrà installata da sola <?= $e($hours) ?><?= $n['after'] > 0 ? $e(', non prima del ' . $time->format(gmdate('Y-m-d H:i:s', $n['after']))) : '' ?>.</span>
    <?php else: ?>
      <span class="todo-dot" aria-hidden="true"></span>È disponibile <strong><?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> <?= $e($n['version']) ?></strong> (installata: <?= $e($n['current']) ?>).
    <?php endif; ?>
  </div>
  <a class="btn btn-sm<?= in_array($n['kind'], ['auto', 'held'], true) ? ' btn-ghost' : '' ?>" href="<?= $e($url('/admin/updates')) ?>"><?= in_array($n['kind'], ['auto', 'held'], true) ? 'Dettagli' : 'Vai agli aggiornamenti' ?></a>
</div>
<?php endif; ?>
<?php if (!empty($brokenLinks)): ?><div class="flash flash-warn"><?= $brokenLinks === 1 ? 'C\'è <strong>1 link rotto</strong>' : 'Ci sono <strong>' . (int)$brokenLinks . ' link rotti</strong>' ?> nelle pagine del sito. <a href="<?= $e($url('/admin/links')) ?>">Vedi dove</a></div><?php endif; ?>
<?php if (!empty($pluginAttention)): ?><div class="flash flash-warn"><?= $pluginAttention === 1 ? 'Un plugin attivo ha' : (int)$pluginAttention . ' plugin attivi hanno' ?> <strong>permessi da rivedere</strong> (permessi nuovi, azioni bloccate o file cambiati). <a href="<?= $e($url('/admin/plugins')) ?>">Vai ai plugin</a></div><?php endif; ?>
<?php if (!empty($maintenance)): ?><div class="flash flash-warn">Il sito è in <strong>modalità manutenzione</strong>: i visitatori vedono la pagina di manutenzione. <?php if ($can('manage_settings')): ?><a href="<?= $e($url('/admin/tools/maintenance')) ?>">Strumenti</a><?php endif; ?></div><?php endif; ?>
<?php if (!empty($homeProblem)): ?>
<div class="flash flash-error"><?= $e($homeProblem) ?>
  <?php if ($can('manage_settings')): ?><a href="<?= $e($url('/admin/settings')) ?>">Scegli la pagina iniziale</a> oppure<?php endif; ?>
  <a href="<?= $e($url('/admin/pages')) ?>">vai alle pagine</a>.</div>
<?php endif; ?>
<div class="grid grid-4">
  <div class="stat"><b><?= (int)$counts['pages'] ?></b><span><?= (int)$counts['pages'] === 1 ? 'pagina' : 'pagine' ?> (<?= (int)$counts['published'] ?> <?= (int)$counts['published'] === 1 ? 'pubblicata' : 'pubblicate' ?>)</span></div>
  <div class="stat"><b><?= (int)$counts['media'] ?></b><span>file media</span></div>
  <div class="stat"><b><?= (int)$counts['users'] ?></b><span><?= (int)$counts['users'] === 1 ? 'utente' : 'utenti' ?></span></div>
  <div class="stat stat-text"><b title="<?= $e($siteName) ?>"><?= $e($siteName) ?></b><span>sito</span></div>
</div>
<div class="grid grid-2">
  <div class="card">
    <h2>Stato sicurezza</h2>
    <ul class="checklist">
      <?php foreach ($security as $s): ?>
        <li><span class="dot <?= $s['ok'] ? 'ok' : 'warn' ?>"></span><div><?= $e($s['label']) ?><?php if (!$s['ok']): ?><br><small><?= $e($s['hint']) ?></small><?php endif; ?></div></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <div class="card">
    <h2>Attività recente</h2>
    <?php if (!$recent): ?><p class="muted">Nessuna attività registrata.</p><?php else: ?>
    <table>
      <?php foreach ($recent as $r): ?>
        <tr><td class="nowrap"><?= $e($time->format($r['created_at'])) ?></td><td><?= $e($r['username'] ?? '—') ?></td><td><?= $e($r['action']) ?></td></tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
