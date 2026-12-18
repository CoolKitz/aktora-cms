<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Statistiche'); $currentPath = '/admin/stats'; ob_start();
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
$num = static fn(int $n): string => \Aktora\I18n\PanelText::number($n);
$dayLabel = static function (string $day) use ($t): string {
    $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
    if ($d === false) {
        return $day;
    }
    $n = ['d' => $d->format('j')];
    return match ((int)$d->format('n')) {
        1 => $t('{d} gen', $n), 2 => $t('{d} feb', $n), 3 => $t('{d} mar', $n), 4 => $t('{d} apr', $n),
        5 => $t('{d} mag', $n), 6 => $t('{d} giu', $n), 7 => $t('{d} lug', $n), 8 => $t('{d} ago', $n),
        9 => $t('{d} set', $n), 10 => $t('{d} ott', $n), 11 => $t('{d} nov', $n), default => $t('{d} dic', $n),
    };
};
// Labels of constants shared with the exports (StatsController::PERIODS, Stats::DEVICES, RETENTION, the bands),
// translated here by key; anything not listed shows as it is.
$periodLabels = [7 => $t('Ultimi 7 giorni'), 30 => $t('Ultimi 30 giorni'), 90 => $t('Ultimi 90 giorni'), 365 => $t('Ultimo anno')];
$deviceLabels = ['desktop' => $t('Computer'), 'mobile' => $t('Telefono'), 'tablet' => $t('Tablet')];
$retentionLabels = ['3 mesi' => $t('3 mesi'), '6 mesi' => $t('6 mesi'), '13 mesi' => $t('13 mesi'), '25 mesi' => $t('25 mesi'), 'per sempre' => $t('per sempre')];
$bandLabels = ['meno di 10 s' => $t('meno di 10 s'), 'oltre 10 min' => $t('oltre 10 min')];
$tot = $report['totals'];
$series = $report['series'];
?>
<div class="toolbar">
  <h1><?= $e($t('Statistiche')) ?></h1>
  <form method="get" action="<?= $e($url('/admin/stats')) ?>" class="inline">
    <select id="st-days" name="giorni" aria-label="<?= $e($t('Periodo')) ?>">
      <?php foreach (\Aktora\Http\Controllers\StatsController::PERIODS as $d => $l): ?><option value="<?= $d ?>" <?= $d === $days ? 'selected' : '' ?>><?= $e($periodLabels[$d] ?? $l) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-ghost btn-sm" type="submit"><?= $e($t('Mostra')) ?></button>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/stats/export.csv?giorni=' . $days)) ?>" download><?= $e($t('Scarica CSV')) ?></a>
    <a class="btn btn-sm" href="<?= $e($url('/admin/stats/export.pdf?giorni=' . $days)) ?>" download><?= $e($t('Scarica PDF')) ?></a>
  </form>
</div>
<p class="lead"><?= $e($t('Contate senza cookie e senza salvare indirizzi IP. Non sono contati i bot, chi è entrato nel pannello e le anteprime. Le singole visite restano {days} giorni, i totali {retention}.', ['days' => Stats::VISIT_DAYS, 'retention' => $retentionLabels[$retention] ?? $retention])) ?></p>
<?php if (!$enabled): ?><div class="flash flash-warn"><?= $e($t('Lo strumento è spento: le visite non vengono contate.')) ?><?php if ($can('manage_settings')): ?> <a href="<?= $e($url('/admin/tools/stats')) ?>"><?= $e($t('Accendilo in Strumenti')) ?></a>.<?php endif; ?></div><?php endif; ?>

<div class="grid grid-4">
  <div class="stat"><b><?= $num($tot['views']) ?></b><span><?= $e($t('pagine viste')) ?></span></div>
  <div class="stat"><b><?= $num($tot['visits']) ?></b><span><?= $e($tot['visits'] > 0 ? $t('visite · {n} pagine a visita', ['n' => \Aktora\I18n\PanelText::number($tot['views'] / $tot['visits'], 1)]) : $t('visite')) ?></span></div>
  <div class="stat"><b><?= $num($tot['visitors']) ?></b><span><?= $e($t('visitatori unici (somma dei giorni)')) ?></span></div>
  <div class="stat"><b><?= $tot['visits'] > 0 ? $e($dur(intdiv($tot['seconds'], $tot['visits']))) : '—' ?></b><span><?= $e($t('durata media di una visita')) ?></span></div>
</div>

<div class="card">
  <h2><?= $e($t('Pagine viste al giorno')) ?></h2>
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
  <svg class="stats-chart" viewBox="0 0 <?= $w ?> <?= $h ?>" role="img" aria-label="<?= $e($t('Pagine viste al giorno, dal {from} al {to}', ['from' => $dayLabel($report['from']), 'to' => $dayLabel($report['to'])])) ?>">
    <?php foreach ([0, 0.5, 1] as $f): $y = 8 + $plotH * (1 - $f); ?>
      <line x1="<?= $left ?>" x2="<?= $w - 8 ?>" y1="<?= $y ?>" y2="<?= $y ?>" class="sc-grid"/>
      <text x="<?= $left - 6 ?>" y="<?= $y + 4 ?>" class="sc-tick" text-anchor="end"><?= $e($num((int)round($top * $f))) ?></text>
    <?php endforeach; ?>
    <?php foreach ($keys as $i => $day): $v = $series[$day]['views']; $bh = $v > 0 ? max(2.0, $plotH * $v / $top) : 0; $x = $left + $i * $slot + 1; $y = 8 + $plotH - $bh; $r = min(4.0, $barW / 2, $bh); ?>
      <g class="sc-col"><rect x="<?= $left + $i * $slot ?>" y="8" width="<?= $slot ?>" height="<?= $plotH ?>" class="sc-hit"/>
      <?php if ($v > 0): ?><path class="sc-bar" d="M<?= round($x, 2) ?> <?= round($y + $bh, 2) ?>V<?= round($y + $r, 2) ?>q0 -<?= round($r, 2) ?> <?= round($r, 2) ?> -<?= round($r, 2) ?>h<?= round($barW - 2 * $r, 2) ?>q<?= round($r, 2) ?> 0 <?= round($r, 2) ?> <?= round($r, 2) ?>V<?= round($y + $bh, 2) ?>z"/><?php endif; ?>
      <title><?= $e($t('{day}: {views} pagine viste, {visits} visite, {visitors} visitatori', ['day' => $dayLabel($day), 'views' => $num($v), 'visits' => $num($series[$day]['visits']), 'visitors' => $num($series[$day]['visitors'])])) ?></title></g>
    <?php endforeach; ?>
    <?php foreach (array_unique([0, intdiv($n - 1, 2), $n - 1]) as $i): ?>
      <text x="<?= $left + $i * $slot + $slot / 2 ?>" y="<?= $h - 6 ?>" class="sc-tick" text-anchor="<?= $i === 0 ? 'start' : ($i === $n - 1 ? 'end' : 'middle') ?>"><?= $e($dayLabel($keys[$i])) ?></text>
    <?php endforeach; ?>
  </svg>
  <details>
    <summary><?= $e($t('I numeri giorno per giorno')) ?></summary>
    <table>
      <thead><tr><th><?= $e($t('Giorno')) ?></th><th class="num"><?= $e($t('Pagine viste')) ?></th><th class="num"><?= $e($t('Visite')) ?></th><th class="num"><?= $e($t('Visitatori')) ?></th><th class="num"><?= $e($t('Durata media')) ?></th></tr></thead>
      <tbody>
      <?php foreach (array_reverse($series, true) as $day => $d): ?>
        <tr><td><?= $e($dayLabel($day)) ?></td><td class="num"><?= $num($d['views']) ?></td><td class="num"><?= $num($d['visits']) ?></td><td class="num"><?= $num($d['visitors']) ?></td><td class="num"><?= $d['visits'] > 0 ? $e($dur(intdiv($d['seconds'], $d['visits']))) : '—' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </details>
</div>

<div class="card">
  <h2><?= $e($t('Pagine')) ?></h2>
  <?php if ($report['pages'] === []): ?><p class="muted"><?= $e($t('Ancora nessuna pagina vista in questo periodo.')) ?></p><?php else: ?>
  <table>
    <thead><tr><th><?= $e($t('Pagina')) ?></th><th class="num"><?= $e($t('Viste')) ?></th><th class="num"><?= $e($t('Visitatori')) ?></th><th class="num"><?= $e($t('Tempo medio sulla pagina')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($report['pages'] as $p): ?>
      <tr>
        <td><?php if ((int)$p['page_id'] === Stats::SEARCH_PAGE): ?><strong><?= $e($t('Ricerca nel sito')) ?></strong> <small class="mono muted">/cerca</small><?php elseif ($p['slug'] !== null): ?><strong><?= $e((string)$p['title']) ?></strong> <small class="mono muted">/<?= $e((string)$p['slug']) ?></small><?php else: ?><span class="muted"><?= $e($t('pagina eliminata (#{id})', ['id' => (int)$p['page_id']])) ?></span><?php endif; ?></td>
        <td class="num"><?= $num((int)$p['views']) ?></td>
        <td class="num"><?= $num((int)$p['visitors']) ?></td>
        <td class="num"><?= (int)$p['timed'] > 0 ? $e($dur(intdiv((int)$p['seconds'], (int)$p['timed']))) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="help"><?= $e($t('Il tempo conta solo i momenti in cui la pagina era davanti agli occhi (non le schede in secondo piano), fino a 30 minuti per pagina.')) ?></p>
  <?php endif; ?>
</div>

<div class="grid grid-2">
  <?php foreach (['ref' => $t('Provenienza'), 'utm_campaign' => $t('Campagne'), 'device' => $t('Dispositivi'), 'browser' => $t('Browser')] as $dim => $label): $rows = $report['dims'][$dim]; $sum = array_sum(array_map(static fn(array $r): int => (int)$r['visits'], $rows)); ?>
  <div class="card">
    <h2><?= $e($label) ?></h2>
    <?php if ($rows === []): ?><p class="muted"><?= $e($dim === 'utm_campaign' ? $t('Nessuna visita da link con utm_campaign.') : $t('Nessun dato in questo periodo.')) ?></p><?php else: ?>
    <table class="stats-dim">
      <tbody>
      <?php foreach ($rows as $r): $v = (int)$r['visits']; $value = (string)$r['value']; ?>
        <tr>
          <td><?= $e($dim === 'device' ? ($deviceLabels[$value] ?? Stats::DEVICES[$value] ?? $value) : ($value === Stats::DIRECT ? $t('Diretto (link salvati, app, digitato)') : ($value === Stats::OTHERS ? $t('(altri)') : $value))) ?>
            <svg class="stats-meter" viewBox="0 0 100 4" preserveAspectRatio="none" aria-hidden="true"><rect width="100" height="4" class="sm-track"/><rect width="<?= $sum > 0 ? round(100 * $v / $sum, 1) : 0 ?>" height="4"/></svg></td>
          <td class="num"><?= $num($v) ?></td>
          <td class="num muted"><?= $sum > 0 ? round(100 * $v / $sum) : 0 ?>%</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
    <?php if ($dim === 'ref'): ?><p class="help"><?= $e($t('Il dominio del sito da cui arriva la visita. Molte app e alcuni browser non lo dicono: quelle visite risultano dirette.')) ?></p><?php endif; ?>
    <?php if ($dim === 'utm_campaign' && ($report['dims']['utm_source'] !== [])): ?><p class="help"><?= $e($t('Fonti indicate nei link (utm_source): {list}.', ['list' => implode(', ', array_map(static fn(array $r): string => $r['value'] . ' (' . (int)$r['visits'] . ')', array_slice($report['dims']['utm_source'], 0, 8)))])) ?></p><?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>

<?php if ($report['dims']['search'] !== [] || $searchOn): ?>
<div class="grid grid-2">
  <?php foreach (['search' => $t('Parole cercate'), 'search_none' => $t('Ricerche senza risultati')] as $dim => $label): $rows = $report['dims'][$dim]; ?>
  <div class="card">
    <h2><?= $e($label) ?></h2>
    <?php if ($rows === []): ?><p class="muted"><?= $e($dim === 'search' ? $t('Nessuna ricerca in questo periodo.') : $t('Tutte le ricerche hanno trovato qualcosa.')) ?></p><?php else: ?>
    <table class="stats-dim"><tbody>
      <?php foreach ($rows as $r): ?><tr><td><?= $e((string)$r['value']) ?></td><td class="num"><?= $num((int)$r['visits']) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <p class="help"><?= $e($dim === 'search' ? $t('Le parole come le legge la ricerca (minuscole, senza accenti), dalla pagina /cerca; non quello che si scrive nel menu dei risultati veloci. Solo totali per giorno, mai legati a una visita; le ricerche con una @ o un numero lungo (email, telefoni) non vengono registrate.') : $t('Utili per capire che cosa manca nel sito, o quali parole usano i visitatori al posto delle tue.')) ?></p>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card">
  <h2><?= $e($t('Durata delle visite')) ?> <span class="muted"><?= $e($t('— ultimi {n} giorni', ['n' => Stats::VISIT_DAYS])) ?></span></h2>
  <?php $bandSum = array_sum($report['bands']); ?>
  <?php if ($bandSum === 0): ?><p class="muted"><?= $e($t('Nessuna visita negli ultimi {n} giorni.', ['n' => Stats::VISIT_DAYS])) ?></p><?php else: ?>
  <table class="stats-dim">
    <tbody>
    <?php foreach ($report['bands'] as $band => $count): ?>
      <tr><td><?= $e($bandLabels[$band] ?? $band) ?><svg class="stats-meter" viewBox="0 0 100 4" preserveAspectRatio="none" aria-hidden="true"><rect width="100" height="4" class="sm-track"/><rect width="<?= round(100 * $count / $bandSum, 1) ?>" height="4"/></svg></td><td class="num"><?= $num($count) ?></td><td class="num muted"><?= round(100 * $count / $bandSum) ?>%</td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<div class="card" id="visite">
  <h2><?= $e($t('Visite recenti')) ?> <span class="muted"><?= $e($t('— ultimi {n} giorni, poi cancellate', ['n' => Stats::VISIT_DAYS])) ?></span></h2>
  <p class="help"><?= $e($t('Ogni riga è una visita anonima: non c\'è modo di sapere chi l\'ha fatta, né di collegarla a visite di altri giorni.')) ?></p>
  <?php if ($visits['visits'] === []): ?><p class="muted"><?= $e($t('Nessuna visita.')) ?></p><?php else: ?>
  <table>
    <thead><tr><th><?= $e($t('Inizio')) ?></th><th><?= $e($t('Pagine e tempo su ciascuna')) ?></th><th class="num"><?= $e($t('Durata')) ?></th><th><?= $e($t('Provenienza')) ?></th><th><?= $e($t('Dispositivo')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($visits['visits'] as $v): ?>
      <tr>
        <td class="nowrap"><?= $e($time->format((string)$v['started_at'])) ?></td>
        <td><ol class="stats-path"><?php foreach ($v['pages'] as $pv): ?><li><?= (int)$pv['page_id'] === Stats::SEARCH_PAGE ? $e($t('Ricerca nel sito')) : ($pv['slug'] !== null ? $e((string)$pv['title']) : '<span class="muted">' . $e($t('pagina eliminata')) . '</span>') ?> <small class="muted"><?= $pv['seconds'] !== null ? $e($dur((int)$pv['seconds'])) : '—' ?></small></li><?php endforeach; ?></ol></td>
        <td class="num nowrap"><?= (int)$v['seconds'] > 0 ? $e($dur((int)$v['seconds'])) : '—' ?></td>
        <td><?= $e((string)$v['source'] === Stats::DIRECT ? $t('diretto') : (string)$v['source']) ?><?= !empty($v['campaign']) ? '<br><small class="muted">' . $e((string)$v['campaign']) . '</small>' : '' ?></td>
        <td><?= $e($deviceLabels[(string)$v['device']] ?? Stats::DEVICES[(string)$v['device']] ?? (string)$v['device']) ?><br><small class="muted"><?= $e((string)$v['browser']) ?></small></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php $pages = max(1, (int)ceil($visits['total'] / 50)); if ($pages > 1): ?>
  <div class="pager">
    <?php if ($visitPage > 1): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/stats?giorni=' . $days . '&pagina=' . ($visitPage - 1) . '#visite')) ?>"><?= $e($t('← Più recenti')) ?></a><?php endif; ?>
    <span class="muted"><?= $e($t('Pagina {n} di {total}', ['n' => (int)$visitPage, 'total' => $pages])) ?></span>
    <?php if ($visitPage < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/stats?giorni=' . $days . '&pagina=' . ($visitPage + 1) . '#visite')) ?>"><?= $e($t('Più vecchie →')) ?></a><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<?php if ($can('manage_settings')): ?>
<form method="post" action="<?= $e($url('/admin/stats/clear')) ?>" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <h2><?= $e($t('Azzera')) ?></h2>
  <p class="help"><?= $e($t('Cancella tutti i conteggi e le visite registrate. Lo strumento resta acceso e ricomincia a contare da zero.')) ?></p>
  <div class="actions"><button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Conferma: cancella tutto')) ?>"><?= $e($t('Azzera le statistiche')) ?></button></div>
</form>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
