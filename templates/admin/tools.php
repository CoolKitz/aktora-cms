<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Strumenti'; $currentPath = '/admin/tools'; ob_start();
/** @var list<array{name: string, tools: list<array{key: string, name: string, short: string, icon: string, on: bool, status: string, tone: string}>}> $groups */
$all = array_merge(...array_column($groups, 'tools'));
$onCount = count(array_filter($all, static fn(array $t): bool => $t['on']));
?>
<div class="toolbar tools-top">
  <div>
    <h1>Strumenti</h1>
    <p class="lead">Funzioni da accendere quando servono, al posto dei plugin: sono tutte di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>, senza codice di terzi. Uno strumento spento non lascia nulla sul sito.</p>
  </div>
  <div class="tools-count">
    <div><strong class="ok-text"><?= $onCount ?></strong><span>accesi</span></div>
    <div><strong><?= count($all) ?></strong><span>disponibili</span></div>
  </div>
</div>
<?php if ($maintenanceActive): ?><div class="flash flash-warn">Il sito è in <strong>modalità manutenzione</strong>: i visitatori vedono la pagina di manutenzione. <a href="<?= $e($url('/admin/tools/maintenance')) ?>">Impostazioni</a></div><?php endif; ?>

<div class="tools-filter card" data-tools-filter hidden>
  <label class="tools-search"><span class="sr-only">Cerca uno strumento</span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.3-4.3"/></svg><input type="search" placeholder="Cerca uno strumento (es. password, WhatsApp, mappe)" data-tools-q></label>
  <div class="seg" role="group" aria-label="Filtra per stato">
    <button type="button" data-tools-state="all" aria-pressed="true">Tutti <?= count($all) ?></button>
    <button type="button" data-tools-state="on" aria-pressed="false">Accesi <?= $onCount ?></button>
    <button type="button" data-tools-state="off" aria-pressed="false">Spenti <?= count($all) - $onCount ?></button>
  </div>
  <div class="chips" role="group" aria-label="Filtra per gruppo">
    <button type="button" data-tools-group="" aria-pressed="true">Tutti i gruppi</button>
    <?php foreach ($groups as $g): ?><button type="button" data-tools-group="<?= $e($g['name']) ?>" aria-pressed="false"><?= $e($g['name']) ?></button><?php endforeach; ?>
  </div>
</div>

<?php foreach ($groups as $g): $on = count(array_filter($g['tools'], static fn(array $t): bool => $t['on'])); ?>
<section class="tools-group" data-group="<?= $e($g['name']) ?>">
  <h2><?= $e($g['name']) ?> <span class="muted"><?= $on ?> acces<?= $on === 1 ? 'o' : 'i' ?> su <?= count($g['tools']) ?></span></h2>
  <div class="tools-grid">
    <?php foreach ($g['tools'] as $t): ?>
    <article class="tool-tile<?= $t['on'] ? ' is-on' : '' ?>" id="<?= $e($t['key']) ?>" data-on="<?= $t['on'] ? '1' : '0' ?>" data-search="<?= $e(mb_strtolower($t['name'] . ' ' . $t['short'] . ' ' . $g['name'])) ?>">
      <div class="tool-tile-head">
        <span class="tool-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="<?= $e($t['icon']) ?>"/></svg></span>
        <div class="tool-tile-text">
          <h3><a href="<?= $e($url('/admin/tools/' . $t['key'])) ?>"><?= $e($t['name']) ?></a></h3>
          <p><?= $e($t['short']) ?></p>
        </div>
        <form method="post" action="<?= $e($url('/admin/tools/' . $t['key'] . '/toggle')) ?>">
          <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
          <input type="hidden" name="enabled" value="<?= $t['on'] ? '0' : '1' ?>">
          <button type="submit" class="switch-btn" role="switch" aria-checked="<?= $t['on'] ? 'true' : 'false' ?>" aria-label="<?= $e(($t['on'] ? 'Spegni ' : 'Accendi ') . $t['name']) ?>"><span></span></button>
        </form>
      </div>
      <div class="tool-tile-foot">
        <span class="tool-state tool-state-<?= $e($t['tone']) ?>"><?= $e($t['status']) ?></span>
        <a href="<?= $e($url('/admin/tools/' . $t['key'])) ?>"><?= $t['on'] ? 'Impostazioni' : 'Scopri e configura' ?> <span aria-hidden="true">›</span></a>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>
<p class="tools-empty muted" hidden>Nessuno strumento corrisponde. Prova un'altra parola o togli i filtri.</p>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
