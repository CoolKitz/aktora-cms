<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Statistiche'; $currentPath = '/admin/stats'; ob_start();
use Aktora\Tools\Stats;
$dur = static function (int $s): string {
    if ($s < 60) {
        return $s . ' s';
    }
    if ($s < 3600) {
        return intdiv($s, 60) . ' min' . ($s % 60 > 0 ? ' ' . ($s % 60) . ' s' : '');
    }
    return intdiv($s, 3600) . ' h ' . intdiv($s % 3600, 60) . ' min';
};
$num = static fn(int $n): string => number_format($n, 0, ',', '.');
$dayLabel = static function (string $day): string {
    $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
    return $d === false ? $day : $d->format('j') . ' ' . ['gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'][(int)$d->format('n') - 1];
};
$t = $report['totals'];
$series = $report['series'];
?>
<div class="toolbar">
  <h1>Statistiche</h1>
  <form method="get" action="<?= $e($url('/admin/stats')) ?>" class="inline">
    <select id="st-days" name="giorni" aria-label="Periodo">
      <?php foreach (\Aktora\Http\Controllers\StatsController::PERIODS as $d => $l): ?><option value="<?= $d ?>" <?= $d === $days ? 'selected' : '' ?>><?= $e($l) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-ghost btn-sm" type="submit">Mostra</button>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/stats/export.csv?giorni=' . $days)) ?>" download>Scarica CSV</a>
    <a class="btn btn-sm" href="<?= $e($url('/admin/stats/export.pdf?giorni=' . $days)) ?>" download>Scarica PDF</a>
  </form>
</div>
<p class="lead">Contate senza cookie e senza salvare indirizzi IP. Non sono contati i bot, chi è entrato nel pannello e le anteprime. Le singole visite restano <?= Stats::VISIT_DAYS ?> giorni, i totali <?= $e($retention) ?>.</p>
<?php if (!$enabled): ?><div class="flash flash-warn">Lo strumento è spento: le visite non vengono contate.<?php if ($can('manage_settings')): ?> <a href="<?= $e($url('/admin/tools/stats')) ?>">Accendilo in Strumenti</a>.<?php endif; ?></div><?php endif; ?>

<div class="grid grid-4">
  <div class="stat"><b><?= $num($t['views']) ?></b><span>pagine viste</span></div>
  <div class="stat"><b><?= $num($t['visits']) ?></b><span>visite<?= $t['visits'] > 0 ? ' · ' . number_format($t['views'] / $t['visits'], 1, ',', '') . ' pagine a visita' : '' ?></span></div>
  <div class="stat"><b><?= $num($t['visitors']) ?></b><span>visitatori unici (somma dei giorni)</span></div>
  <div class="stat"><b><?= $t['visits'] > 0 ? $e($dur(intdiv($t['seconds'], $t['visits']))) : '—' ?></b><span>durata media di una visita</span></div>
</div>

<div class="card">
  <h2>Pagine viste al giorno</h2>
  <?php
    $max = max(1, ...array_map(static fn(array $d): int => $d['views'], array_values($series)));
    // A round top for the axis: 1, 2 or 5 times a power of ten.
    $pow = 10 ** (int)floor(log10($max));
    $top = $max <= $pow ? $pow : ($max <= 2 * $pow ? 2 * $pow : ($max <= 5 * $pow ? 5 * $pow : 10 * $pow));
    $n = count($series);
    $w = 760; $h = 200; $left = 40; $bottom = 24; $plotW = $w - $left - 8; $plotH = $h - $bottom - 8;
    $slot = $plotW / $n; $barW = max(1.0, $slot - 2);
    $keys = array_keys($series);
  ?>
  <svg class="stats-chart" viewBox="0 0 <?= $w ?> <?= $h ?>" role="img" aria-label="Pagine viste al giorno, dal <?= $e($dayLabel($report['from'])) ?> al <?= $e($dayLabel($report['to'])) ?>">
    <?php foreach ([0, 0.5, 1] as $f): $y = 8 + $plotH * (1 - $f); ?>
      <line x1="<?= $left ?>" x2="<?= $w - 8 ?>" y1="<?= $y ?>" y2="<?= $y ?>" class="sc-grid"/>
      <text x="<?= $left - 6 ?>" y="<?= $y + 4 ?>" class="sc-tick" text-anchor="end"><?= $e($num((int)round($top * $f))) ?></text>
    <?php endforeach; ?>
    <?php foreach ($keys as $i => $day): $v = $series[$day]['views']; $bh = $v > 0 ? max(2.0, $plotH * $v / $top) : 0; $x = $left + $i * $slot + 1; $y = 8 + $plotH - $bh; $r = min(4.0, $barW / 2, $bh); ?>
      <g class="sc-col"><rect x="<?= $left + $i * $slot ?>" y="8" width="<?= $slot ?>" height="<?= $plotH ?>" class="sc-hit"/>
      <?php if ($v > 0): ?><path class="sc-bar" d="M<?= round($x, 2) ?> <?= round($y + $bh, 2) ?>V<?= round($y + $r, 2) ?>q0 -<?= round($r, 2) ?> <?= round($r, 2) ?> -<?= round($r, 2) ?>h<?= round($barW - 2 * $r, 2) ?>q<?= round($r, 2) ?> 0 <?= round($r, 2) ?> <?= round($r, 2) ?>V<?= round($y + $bh, 2) ?>z"/><?php endif; ?>
      <title><?= $e($dayLabel($day) . ': ' . $num($v) . ' pagine viste, ' . $num($series[$day]['visits']) . ' visite, ' . $num($series[$day]['visitors']) . ' visitatori') ?></title></g>
    <?php endforeach; ?>
    <?php foreach (array_unique([0, intdiv($n - 1, 2), $n - 1]) as $i): ?>
      <text x="<?= $left + $i * $slot + $slot / 2 ?>" y="<?= $h - 6 ?>" class="sc-tick" text-anchor="<?= $i === 0 ? 'start' : ($i === $n - 1 ? 'end' : 'middle') ?>"><?= $e($dayLabel($keys[$i])) ?></text>
    <?php endforeach; ?>
  </svg>
  <details>
    <summary>I numeri giorno per giorno</summary>
    <table>
      <thead><tr><th>Giorno</th><th class="num">Pagine viste</th><th class="num">Visite</th><th class="num">Visitatori</th><th class="num">Durata media</th></tr></thead>
      <tbody>
      <?php foreach (array_reverse($series, true) as $day => $d): ?>
        <tr><td><?= $e($dayLabel($day)) ?></td><td class="num"><?= $num($d['views']) ?></td><td class="num"><?= $num($d['visits']) ?></td><td class="num"><?= $num($d['visitors']) ?></td><td class="num"><?= $d['visits'] > 0 ? $e($dur(intdiv($d['seconds'], $d['visits']))) : '—' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </details>
</div>

<div class="card">
  <h2>Pagine</h2>
  <?php if ($report['pages'] === []): ?><p class="muted">Ancora nessuna pagina vista in questo periodo.</p><?php else: ?>
  <table>
    <thead><tr><th>Pagina</th><th class="num">Viste</th><th class="num">Visitatori</th><th class="num">Tempo medio sulla pagina</th></tr></thead>
    <tbody>
    <?php foreach ($report['pages'] as $p): ?>
      <tr>
        <td><?php if ((int)$p['page_id'] === Stats::SEARCH_PAGE): ?><strong>Ricerca nel sito</strong> <small class="mono muted">/cerca</small><?php elseif ($p['slug'] !== null): ?><strong><?= $e((string)$p['title']) ?></strong> <small class="mono muted">/<?= $e((string)$p['slug']) ?></small><?php else: ?><span class="muted">pagina eliminata (#<?= (int)$p['page_id'] ?>)</span><?php endif; ?></td>
        <td class="num"><?= $num((int)$p['views']) ?></td>
        <td class="num"><?= $num((int)$p['visitors']) ?></td>
        <td class="num"><?= (int)$p['timed'] > 0 ? $e($dur(intdiv((int)$p['seconds'], (int)$p['timed']))) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="help">Il tempo conta solo i momenti in cui la pagina era davanti agli occhi (non le schede in secondo piano), fino a 30 minuti per pagina.</p>
  <?php endif; ?>
</div>

<div class="grid grid-2">
  <?php foreach (['ref' => 'Provenienza', 'utm_campaign' => 'Campagne', 'device' => 'Dispositivi', 'browser' => 'Browser'] as $dim => $label): $rows = $report['dims'][$dim]; $sum = array_sum(array_map(static fn(array $r): int => (int)$r['visits'], $rows)); ?>
  <div class="card">
    <h2><?= $e($label) ?></h2>
    <?php if ($rows === []): ?><p class="muted"><?= $dim === 'utm_campaign' ? 'Nessuna visita da link con utm_campaign.' : 'Nessun dato in questo periodo.' ?></p><?php else: ?>
    <table class="stats-dim">
      <tbody>
      <?php foreach ($rows as $r): $v = (int)$r['visits']; $value = (string)$r['value']; ?>
        <tr>
          <td><?= $e($dim === 'device' ? (Stats::DEVICES[$value] ?? $value) : ($value === Stats::DIRECT ? 'Diretto (link salvati, app, digitato)' : $value)) ?>
            <svg class="stats-meter" viewBox="0 0 100 4" preserveAspectRatio="none" aria-hidden="true"><rect width="100" height="4" class="sm-track"/><rect width="<?= $sum > 0 ? round(100 * $v / $sum, 1) : 0 ?>" height="4"/></svg></td>
          <td class="num"><?= $num($v) ?></td>
          <td class="num muted"><?= $sum > 0 ? round(100 * $v / $sum) : 0 ?>%</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
    <?php if ($dim === 'ref'): ?><p class="help">Il dominio del sito da cui arriva la visita. Molte app e alcuni browser non lo dicono: quelle visite risultano dirette.</p><?php endif; ?>
    <?php if ($dim === 'utm_campaign' && ($report['dims']['utm_source'] !== [])): ?><p class="help">Fonti indicate nei link (utm_source): <?= $e(implode(', ', array_map(static fn(array $r): string => $r['value'] . ' (' . (int)$r['visits'] . ')', array_slice($report['dims']['utm_source'], 0, 8)))) ?>.</p><?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>

<?php if ($report['dims']['search'] !== [] || $searchOn): ?>
<div class="grid grid-2">
  <?php foreach (['search' => 'Parole cercate', 'search_none' => 'Ricerche senza risultati'] as $dim => $label): $rows = $report['dims'][$dim]; ?>
  <div class="card">
    <h2><?= $e($label) ?></h2>
    <?php if ($rows === []): ?><p class="muted"><?= $dim === 'search' ? 'Nessuna ricerca in questo periodo.' : 'Tutte le ricerche hanno trovato qualcosa.' ?></p><?php else: ?>
    <table class="stats-dim"><tbody>
      <?php foreach ($rows as $r): ?><tr><td><?= $e((string)$r['value']) ?></td><td class="num"><?= $num((int)$r['visits']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <p class="help"><?= $dim === 'search' ? 'Le parole come le legge la ricerca (minuscole, senza accenti), dalla pagina /cerca; non quello che si scrive nel menu dei risultati veloci. Solo totali per giorno, mai legati a una visita; le ricerche con una @ o un numero lungo (email, telefoni) non vengono registrate.' : 'Utili per capire che cosa manca nel sito, o quali parole usano i visitatori al posto delle tue.' ?></p>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card">
  <h2>Durata delle visite <span class="muted">— ultimi <?= Stats::VISIT_DAYS ?> giorni</span></h2>
  <?php $bandSum = array_sum($report['bands']); ?>
  <?php if ($bandSum === 0): ?><p class="muted">Nessuna visita negli ultimi <?= Stats::VISIT_DAYS ?> giorni.</p><?php else: ?>
  <table class="stats-dim">
    <tbody>
    <?php foreach ($report['bands'] as $band => $count): ?>
      <tr><td><?= $e($band) ?><svg class="stats-meter" viewBox="0 0 100 4" preserveAspectRatio="none" aria-hidden="true"><rect width="100" height="4" class="sm-track"/><rect width="<?= round(100 * $count / $bandSum, 1) ?>" height="4"/></svg></td><td class="num"><?= $num($count) ?></td><td class="num muted"><?= round(100 * $count / $bandSum) ?>%</td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<div class="card" id="visite">
  <h2>Visite recenti <span class="muted">— ultimi <?= Stats::VISIT_DAYS ?> giorni, poi cancellate</span></h2>
  <p class="help">Ogni riga è una visita anonima: non c'è modo di sapere chi l'ha fatta, né di collegarla a visite di altri giorni.</p>
  <?php if ($visits['visits'] === []): ?><p class="muted">Nessuna visita.</p><?php else: ?>
  <table>
    <thead><tr><th>Inizio</th><th>Pagine e tempo su ciascuna</th><th class="num">Durata</th><th>Provenienza</th><th>Dispositivo</th></tr></thead>
    <tbody>
    <?php foreach ($visits['visits'] as $v): ?>
      <tr>
        <td class="nowrap"><?= $e($time->format((string)$v['started_at'])) ?></td>
        <td><ol class="stats-path"><?php foreach ($v['pages'] as $pv): ?><li><?= (int)$pv['page_id'] === Stats::SEARCH_PAGE ? 'Ricerca nel sito' : ($pv['slug'] !== null ? $e((string)$pv['title']) : '<span class="muted">pagina eliminata</span>') ?> <small class="muted"><?= $pv['seconds'] !== null ? $e($dur((int)$pv['seconds'])) : '—' ?></small></li><?php endforeach; ?></ol></td>
        <td class="num nowrap"><?= (int)$v['seconds'] > 0 ? $e($dur((int)$v['seconds'])) : '—' ?></td>
        <td><?= $e((string)$v['source'] === Stats::DIRECT ? 'diretto' : (string)$v['source']) ?><?= !empty($v['campaign']) ? '<br><small class="muted">' . $e((string)$v['campaign']) . '</small>' : '' ?></td>
        <td><?= $e(Stats::DEVICES[(string)$v['device']] ?? (string)$v['device']) ?><br><small class="muted"><?= $e((string)$v['browser']) ?></small></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php $pages = max(1, (int)ceil($visits['total'] / 50)); if ($pages > 1): ?>
  <div class="pager">
    <?php if ($visitPage > 1): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/stats?giorni=' . $days . '&pagina=' . ($visitPage - 1) . '#visite')) ?>">← Più recenti</a><?php endif; ?>
    <span class="muted">Pagina <?= (int)$visitPage ?> di <?= $pages ?></span>
    <?php if ($visitPage < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/stats?giorni=' . $days . '&pagina=' . ($visitPage + 1) . '#visite')) ?>">Più vecchie →</a><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<?php if ($can('manage_settings')): ?>
<form method="post" action="<?= $e($url('/admin/stats/clear')) ?>" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <h2>Azzera</h2>
  <p class="help">Cancella tutti i conteggi e le visite registrate. Lo strumento resta acceso e ricomincia a contare da zero.</p>
  <div class="actions"><button class="btn btn-danger btn-sm" type="submit" data-confirm="Conferma: cancella tutto">Azzera le statistiche</button></div>
</form>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
