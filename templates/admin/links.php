<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Link rotti'; $currentPath = '/admin/links'; ob_start();
$table = static function (array $rows, string $kind) use ($e, $url, $csrf, $time): string {
    $out = '<table class="links-table"><thead><tr><th>Link</th><th>Problema</th><th>Dove si trova</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $href = (int)$r['external'] === 1 ? (string)$r['url'] : $url((string)$r['url']);
        $where = '';
        foreach ($r['sources'] as $s) {
            $where .= '<a href="' . $e($url($s['edit'])) . '">' . $e($s['title']) . '</a><br>';
        }
        $out .= '<tr><td class="links-url"><a href="' . $e($href) . '" target="_blank" rel="noopener noreferrer nofollow" class="mono">' . $e(mb_strimwidth((string)$r['url'], 0, 90, '…')) . '</a>'
            . ((int)$r['external'] === 1 ? ' <span class="badge">esterno</span>' : '') . '</td>'
            . '<td>' . $e((string)$r['detail']) . ($kind === 'broken' && !empty($r['broken_since']) ? '<br><small class="muted">dal ' . $e($time->format((string)$r['broken_since'])) . '</small>' : '') . '</td>'
            . '<td>' . ($where !== '' ? $where : '<span class="muted">—</span>') . '</td>'
            . '<td class="nowrap"><form method="post" action="' . $e($url('/admin/links/' . (int)$r['id'] . '/ignore')) . '"><input type="hidden" name="_token" value="' . $e($csrf) . '">'
            . '<input type="hidden" name="ignored" value="' . ($kind === 'ignored' ? '0' : '1') . '"><button class="btn btn-ghost btn-sm" type="submit">' . ($kind === 'ignored' ? 'Segnala di nuovo' : 'Ignora') . '</button></form></td></tr>';
    }
    return $out . '</tbody></table>';
};
?>
<div class="toolbar">
  <h1>Link rotti</h1>
  <?php if ($enabled && !$state['running']): ?>
  <form method="post" action="<?= $e($url('/admin/links/start')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn" type="submit">Controlla ora</button></form>
  <?php endif; ?>
</div>
<p class="lead">I link delle pagine pubblicate e dei frammenti: quelli verso il sito si controllano nel database, quelli verso altri siti chiedendo a ciascun sito se la pagina esiste ancora.</p>
<?php if (!$enabled): ?><div class="flash flash-warn">Lo strumento è spento.<?php if ($can('manage_settings')): ?> <a href="<?= $e($url('/admin/tools/links')) ?>">Accendilo in Strumenti</a>.<?php endif; ?></div><?php endif; ?>

<?php if ($state['running']): ?>
<div class="card" data-links-step="<?= $e($url('/admin/links/step')) ?>">
  <h2>Controllo in corso</h2>
  <progress max="<?= max(1, (int)$state['total']) ?>" value="<?= (int)$state['done'] ?>" class="links-progress"></progress>
  <p data-links-progress><?= (int)$state['done'] ?> link controllati su <?= (int)$state['total'] ?><?= $state['trigger'] === 'auto' ? ' (controllo settimanale)' : '' ?>.</p>
  <form method="post" action="<?= $e($url('/admin/links/step')) ?>" data-links-manual><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost btn-sm" type="submit">Continua</button></form>
  <p class="help">I link verso altri siti richiedono qualche secondo ciascuno. Puoi lasciare la pagina: il controllo riprende dopo le prossime visite al pannello.</p>
</div>
<?php endif; ?>

<div class="grid grid-4">
  <div class="stat"><b><?= (int)$counts['broken'] ?></b><span>link rotti</span></div>
  <div class="stat"><b><?= (int)$counts['warning'] ?></b><span>da verificare a mano</span></div>
  <div class="stat"><b><?= (int)$counts['ok'] ?></b><span>funzionanti</span></div>
  <div class="stat stat-text"><b><?= $state['finished_at'] !== null ? $e($time->format($state['finished_at'])) : 'mai' ?></b><span>ultimo controllo completo</span></div>
</div>
<?php if ($state['truncated']): ?><div class="flash flash-warn">Il sito ha più di 5.000 link diversi: sono stati controllati i primi 5.000.</div><?php endif; ?>

<div class="card">
  <h2>Link rotti</h2>
  <?php if ($results['broken'] === []): ?><p class="muted"><?= $state['finished_at'] === null ? 'Nessun controllo ancora completato.' : 'Nessun link rotto. 🎉' ?></p><?php else: ?>
  <?= $table($results['broken'], 'broken') ?>
  <p class="help">Correggi il link nella pagina o nel frammento indicato (o crea un redirect dal vecchio indirizzo in <a href="<?= $e($url('/admin/redirects')) ?>">Redirect</a>). "Ignora" lo toglie dall'elenco e dalle email, se sai che va bene così.</p>
  <?php endif; ?>
</div>

<?php if ($results['warning'] !== []): ?>
<details class="card" open>
  <summary><strong>Da verificare a mano (<?= count($results['warning']) ?>)</strong> <span class="muted">— non è stato possibile dire se funzionano</span></summary>
  <?= $table($results['warning'], 'warning') ?>
  <p class="help">Alcuni siti (social, negozi, servizi protetti) non rispondono ai controlli automatici; i link a pagine che si sono spostate funzionano, ma è meglio aggiornarli al nuovo indirizzo; un'ancora (<code>#sezione</code>) può essere creata dal JavaScript della pagina. Aprili per controllare.</p>
</details>
<?php endif; ?>

<?php if ($results['ignored'] !== []): ?>
<details class="card">
  <summary><strong>Ignorati (<?= count($results['ignored']) ?>)</strong></summary>
  <?= $table($results['ignored'], 'ignored') ?>
</details>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
