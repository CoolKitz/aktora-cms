<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $isNew = (int)($rule['id'] ?? 0) === 0; $title = $isNew ? $t('Nuovo redirect') : $t('Modifica redirect'); $currentPath = '/admin/redirects'; ob_start();
$v = static fn(string $k, string $default = ''): string => is_scalar($rule[$k] ?? null) ? (string)$rule[$k] : $default;
$type = $v('code') === '410' ? 'gone' : $v('target_type', 'page');
$targetPath = $type === 'path' ? ($rule['target_path'] ?? $v('target')) : (string)($rule['target_path'] ?? '');
$targetUrl = $type === 'url' ? ($rule['target_url'] ?? $v('target')) : (string)($rule['target_url'] ?? '');
?>
<div class="toolbar">
  <h1><?= $e($title) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= $e($url('/admin/redirects')) ?>"><?= $e($t('Torna all\'elenco')) ?></a>
</div>
<?php if (!empty($errors)): ?><div class="errors"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<form method="post" action="<?= $e($url($isNew ? '/admin/redirects' : '/admin/redirects/' . (int)$rule['id'])) ?>" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <?php if ($v('from_404') === '1'): ?><input type="hidden" name="from_404" value="1"><?php endif; ?>

  <label for="source"><?= $e($t('Indirizzo vecchio')) ?></label>
  <input type="text" id="source" name="source" value="<?= $e($v('source')) ?>" required maxlength="500" placeholder="<?= $e($t('/vecchia-pagina oppure https://vecchiosito.it/vecchia-pagina/')) ?>">
  <p class="help"><?= $th('Va bene anche l\'indirizzo completo del vecchio sito: conta solo il percorso (con gli eventuali parametri, es. {code}). Maiuscole e barra finale non contano.', ['code' => '<code>/?p=123</code>']) ?></p>

  <div class="choice-list">
    <label><input type="radio" name="match_type" value="exact" <?= $v('match_type', 'exact') !== 'prefix' ? 'checked' : '' ?>>
      <span><?= $e($t('Solo questo indirizzo')) ?></span></label>
    <label><input type="radio" name="match_type" value="prefix" <?= $v('match_type') === 'prefix' ? 'checked' : '' ?>>
      <span><?= $e($t('Questo indirizzo e tutto ciò che sta sotto')) ?><small><?= $th('Es. {a} vale anche per {b}, {c}…', ['a' => '<code>/blog</code>', 'b' => '<code>/blog/articolo-1</code>', 'c' => '<code>/blog/2023/notizia</code>']) ?></small></span></label>
  </div>

  <label for="code"><?= $e($t('Cosa succede')) ?></label>
  <select id="code" name="code">
    <option value="301" <?= $v('code', '301') === '301' ? 'selected' : '' ?>><?= $e($t('301 — spostato per sempre (consigliato)')) ?></option>
    <option value="302" <?= $v('code') === '302' ? 'selected' : '' ?>><?= $e($t('302 — spostato temporaneamente')) ?></option>
    <option value="410" <?= $v('code') === '410' ? 'selected' : '' ?>><?= $e($t('410 — non più disponibile (contenuto eliminato di proposito)')) ?></option>
  </select>

  <div data-show-if="code:301 302">
    <label><?= $e($t('Destinazione')) ?></label>
    <div class="choice-list">
      <label><input type="radio" name="target_type" value="page" <?= $type === 'page' || $type === 'gone' ? 'checked' : '' ?>>
        <span><?= $e($t('Una pagina del sito')) ?><small><?= $e($t('Consigliato: se poi cambi lo slug della pagina, il redirect la segue.')) ?></small></span></label>
      <div class="dest-field" data-show-if="target_type:page">
        <select name="target_page_id" aria-label="<?= $e($t('Pagina di destinazione')) ?>">
          <?php foreach ($pages as $p): ?><option value="<?= (int)$p['id'] ?>" <?= (int)$p['id'] === (int)($rule['target_page_id'] ?? 0) ? 'selected' : '' ?>><?= $e($p['title']) ?> (/<?= $e($p['slug'] === $homeSlug ? '' : $p['slug']) ?>)<?= $p['status'] !== 'published' ? ' — ' . $e($t('bozza')) : '' ?></option><?php endforeach; ?>
        </select>
      </div>
      <label><input type="radio" name="target_type" value="path" <?= $type === 'path' ? 'checked' : '' ?>>
        <span><?= $e($t('Un altro indirizzo del sito')) ?><small><?= $th('Un percorso, es. {a} o {b}.', ['a' => '<code>/servizi/web</code>', 'b' => '<code>/notizie</code>']) ?></small></span></label>
      <div class="dest-field" data-show-if="target_type:path">
        <input type="text" name="target_path" value="<?= $e($targetPath) ?>" maxlength="1000" placeholder="<?= $e($t('/nuovo-indirizzo')) ?>" aria-label="<?= $e($t('Percorso di destinazione')) ?>">
      </div>
      <label><input type="radio" name="target_type" value="url" <?= $type === 'url' ? 'checked' : '' ?>>
        <span><?= $e($t('Un indirizzo esterno')) ?><small><?= $e($t('Un altro sito (solo https). I visitatori lasceranno il sito.')) ?></small></span></label>
      <div class="dest-field" data-show-if="target_type:url">
        <input type="text" name="target_url" value="<?= $e($targetUrl) ?>" maxlength="1000" placeholder="<?= $e($t('https://www.altrosito.it/pagina')) ?>" aria-label="<?= $e($t('Indirizzo esterno')) ?>">
        <label class="check"><input type="checkbox" name="external_ok" value="1" <?= ($rule['external_ok'] ?? '') === '1' || (!$isNew && $type === 'url') ? 'checked' : '' ?>> <?= $e($t('Confermo: questo redirect porta fuori dal sito')) ?></label>
      </div>
    </div>
    <div data-show-if="match_type:prefix">
      <label class="check mt-l"><input type="checkbox" name="append_rest" value="1" <?= $v('append_rest') === '1' ? 'checked' : '' ?>> <?= $e($t('Aggiungi alla destinazione il resto dell\'indirizzo')) ?></label>
      <p class="help"><?= $th('Es. con {a} → {b}: {c} porta a {d}. Senza, tutto va alla destinazione indicata. Non vale per le pagine.', ['a' => '<code>/blog</code>', 'b' => '<code>/notizie</code>', 'c' => '<code>/blog/articolo-1</code>', 'd' => '<code>/notizie/articolo-1</code>']) ?></p>
    </div>
  </div>

  <label for="note"><?= $e($t('Nota (facoltativa)')) ?></label>
  <input type="text" id="note" name="note" value="<?= $e($v('note')) ?>" maxlength="255" placeholder="<?= $e($t('es. vecchio sito WordPress')) ?>">

  <div class="actions"><button class="btn" type="submit"><?= $e($t('Salva')) ?></button></div>
</form>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
