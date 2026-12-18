<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Messaggi: {name}', ['name' => $form['name']]); $currentPath = '/admin/forms'; ob_start();
// The fields that identify the sender go in the heading; the others are listed below it.
$nameField = null; $emailField = null; $phoneField = null;
foreach ($fields as $f) {
    if ($nameField === null && $f['type'] === 'text') { $nameField = $f['name']; }
    if ($f['type'] === 'email' && ($emailField === null || $f['reply_to'])) { $emailField = $f['name']; }
    if ($phoneField === null && $f['type'] === 'tel') { $phoneField = $f['name']; }
}
$known = array_column($fields, 'name');
?>
<div class="toolbar">
  <h1><?= $e($t('Messaggi · {name}', ['name' => $form['name']])) ?> <small class="muted">(<?= (int)$total ?>)</small></h1>
  <div class="inline">
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/forms/' . $form['id'] . '/export')) ?>"><?= $e($t('Esporta CSV')) ?></a>
    <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/forms/' . $form['id'] . '/edit')) ?>"><?= $e($t('Modifica modulo')) ?></a>
  </div>
</div>
<?php if (!$rows): ?><div class="card"><p class="muted"><?= $e($t('Nessun messaggio ricevuto.')) ?></p></div><?php else: ?>
  <?php foreach ($rows as $r):
      $data = $r['fields'];
      $get = static fn(?string $n): string => $n === null ? '' : trim((string)($data[$n] ?? ''));
      $name = $get($nameField);
      $email = $get($emailField);
      $email = filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '';
      $phone = $get($phoneField);
      $dial = preg_replace('/[^0-9+]/', '', $phone) ?? '';
      $inHead = array_filter([$name !== '' ? $nameField : null, $email !== '' ? $emailField : null, $phone !== '' ? $phoneField : null]);
      $short = []; $long = [];
      foreach ($fields as $f) {
          $v = $get($f['name']);
          if ($v === '' || in_array($f['name'], $inHead, true)) { continue; }
          if ($f['type'] === 'checkbox') { $v = $t('✓ Sì'); }
          if ($f['type'] === 'textarea' || mb_strlen($v) > 120 || str_contains($v, "\n")) { $long[] = [$f['label'], $v]; } else { $short[] = [$f['label'], $v]; }
      }
      // Answers to fields removed from the form since: still shown, under their technical name.
      foreach ($data as $k => $v) {
          if (!in_array((string)$k, $known, true) && is_scalar($v) && trim((string)$v) !== '') { $short[] = [(string)$k, (string)$v]; }
      }
  ?>
    <article class="msg<?= $r['status'] === 'new' ? ' is-new' : '' ?>">
      <header class="msg-head">
        <div class="msg-who">
          <h2><?= $e($name !== '' ? $name : $t('Messaggio #{id}', ['id' => $r['id']])) ?><?php if ($r['status'] === 'new'): ?> <span class="badge badge-ok"><?= $e($t('Nuovo')) ?></span><?php endif; ?></h2>
          <?php if ($email !== '' || $phone !== ''): ?>
            <div class="msg-contacts">
              <?php if ($email !== ''): ?><a href="<?= $e('mailto:' . $email) ?>"><?= $e($email) ?></a><?php endif; ?>
              <?php if ($phone !== ''): ?><a href="<?= $e('tel:' . $dial) ?>"><?= $e($phone) ?></a><?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
        <div class="msg-side">
          <time datetime="<?= $e($r['created_at']) ?>Z"><?= $e($time->format((string)$r['created_at'])) ?></time>
          <div class="inline">
            <?php if ($email !== ''): ?><a class="btn btn-ghost btn-sm" href="<?= $e('mailto:' . $email . '?subject=' . rawurlencode('Re: ' . $form['name'])) ?>"><?= $e($t('Rispondi')) ?></a><?php endif; ?>
            <form method="post" action="<?= $e($url('/admin/forms/' . $form['id'] . '/submissions/' . $r['id'] . '/delete')) ?>">
              <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
              <button class="btn btn-danger btn-sm" type="submit" data-confirm="<?= $e($t('Eliminare questo messaggio?')) ?>"><?= $e($t('Elimina')) ?></button>
            </form>
          </div>
        </div>
      </header>
      <?php if ($short): ?>
        <dl class="msg-fields">
          <?php foreach ($short as [$label, $v]): ?><div><dt><?= $e($label) ?></dt><dd><?= $e($v) ?></dd></div><?php endforeach; ?>
        </dl>
      <?php endif; ?>
      <?php foreach ($long as [$label, $v]): ?>
        <div class="msg-text"><div class="msg-label"><?= $e($label) ?></div><p><?= $e($v) ?></p></div>
      <?php endforeach; ?>
      <footer class="msg-meta">#<?= (int)$r['id'] ?> · IP <?= $e($r['ip']) ?></footer>
    </article>
  <?php endforeach; ?>
  <div class="pager">
    <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/forms/' . $form['id'] . '/submissions?p=' . ($page - 1))) ?>">← <?= $e($t('Più recenti')) ?></a><?php endif; ?>
    <span class="muted"><?= $e($t('Pagina {page} di {pages}', ['page' => (int)$page, 'pages' => (int)$pages])) ?></span>
    <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/forms/' . $form['id'] . '/submissions?p=' . ($page + 1))) ?>"><?= $e($t('Più vecchi')) ?> →</a><?php endif; ?>
  </div>
<?php endif; ?>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
