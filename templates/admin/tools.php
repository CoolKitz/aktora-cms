<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Strumenti'); $currentPath = '/admin/tools'; ob_start();
/** @var list<array{name: string, label: string, tools: list<array{key: string, name: string, short: string, icon: string, on: bool, status: string, tone: string}>}> $groups */
$all = array_merge(...array_column($groups, 'tools'));
$onCount = count(array_filter($all, static fn(array $tool): bool => $tool['on']));
?>
<div class="toolbar tools-top">
  <div>
    <h1><?= $e($t('Strumenti')) ?></h1>
    <p class="lead"><?= $e($t('Funzioni da accendere quando servono, al posto dei plugin: sono tutte di {brand}, senza codice di terzi. Uno strumento spento non lascia nulla sul sito.', ['brand' => \Aktora\Core\Brand::NAME])) ?></p>
  </div>
  <div class="tools-count">
    <div><strong class="ok-text"><?= $onCount ?></strong><span><?= $e($t('accesi')) ?></span></div>
    <div><strong><?= count($all) ?></strong><span><?= $e($t('disponibili')) ?></span></div>
  </div>
</div>
<?php if ($maintenanceActive): ?><div class="flash flash-warn"><?= $th('Il sito è in {b}modalità manutenzione{/b}: i visitatori vedono la pagina di manutenzione.', ['b' => '<strong>', '/b' => '</strong>']) ?> <a href="<?= $e($url('/admin/tools/maintenance')) ?>"><?= $e($t('Impostazioni')) ?></a></div><?php endif; ?>

<div class="tools-filter card" data-tools-filter hidden>
  <label class="tools-search"><span class="sr-only"><?= $e($t('Cerca uno strumento')) ?></span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.3-4.3"/></svg><input type="search" placeholder="<?= $e($t('Cerca uno strumento (es. password, WhatsApp, mappe)')) ?>" data-tools-q></label>
  <div class="seg" role="group" aria-label="<?= $e($t('Filtra per stato')) ?>">
    <button type="button" data-tools-state="all" aria-pressed="true"><?= $e($t('Tutti {n}', ['n' => count($all)])) ?></button>
    <button type="button" data-tools-state="on" aria-pressed="false"><?= $e($t('Accesi {n}', ['n' => $onCount])) ?></button>
    <button type="button" data-tools-state="off" aria-pressed="false"><?= $e($t('Spenti {n}', ['n' => count($all) - $onCount])) ?></button>
  </div>
  <div class="chips" role="group" aria-label="<?= $e($t('Filtra per gruppo')) ?>">
    <button type="button" data-tools-group="" aria-pressed="true"><?= $e($t('Tutti i gruppi')) ?></button>
    <?php foreach ($groups as $g): ?><button type="button" data-tools-group="<?= $e($g['name']) ?>" aria-pressed="false"><?= $e($g['label']) ?></button><?php endforeach; ?>
  </div>
</div>

<?php foreach ($groups as $g): $on = count(array_filter($g['tools'], static fn(array $tool): bool => $tool['on'])); ?>
<section class="tools-group" data-group="<?= $e($g['name']) ?>">
  <h2><?= $e($g['label']) ?> <span class="muted"><?= $e($on === 1 ? $t('1 acceso su {total}', ['total' => count($g['tools'])]) : $t('{n} accesi su {total}', ['n' => $on, 'total' => count($g['tools'])])) ?></span></h2>
  <div class="tools-grid">
    <?php foreach ($g['tools'] as $tool): ?>
    <article class="tool-tile<?= $tool['on'] ? ' is-on' : '' ?>" id="<?= $e($tool['key']) ?>" data-on="<?= $tool['on'] ? '1' : '0' ?>" data-search="<?= $e(mb_strtolower($tool['name'] . ' ' . $tool['short'] . ' ' . $g['label'])) ?>">
      <div class="tool-tile-head">
        <span class="tool-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="<?= $e($tool['icon']) ?>"/></svg></span>
        <div class="tool-tile-text">
          <h3><a href="<?= $e($url('/admin/tools/' . $tool['key'])) ?>"><?= $e($tool['name']) ?></a></h3>
          <p><?= $e($tool['short']) ?></p>
        </div>
        <form method="post" action="<?= $e($url('/admin/tools/' . $tool['key'] . '/toggle')) ?>">
          <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
          <input type="hidden" name="enabled" value="<?= $tool['on'] ? '0' : '1' ?>">
          <button type="submit" class="switch-btn" role="switch" aria-checked="<?= $tool['on'] ? 'true' : 'false' ?>" aria-label="<?= $e($tool['on'] ? $t('Spegni {name}', ['name' => $tool['name']]) : $t('Accendi {name}', ['name' => $tool['name']])) ?>"><span></span></button>
        </form>
      </div>
      <div class="tool-tile-foot">
        <span class="tool-state tool-state-<?= $e($tool['tone']) ?>"><?= $e($tool['status']) ?></span>
        <a href="<?= $e($url('/admin/tools/' . $tool['key'])) ?>"><?= $e($tool['on'] ? $t('Impostazioni') : $t('Scopri e configura')) ?> <span aria-hidden="true">›</span></a>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>
<p class="tools-empty muted" hidden><?= $e($t('Nessuno strumento corrisponde. Prova un\'altra parola o togli i filtri.')) ?></p>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
