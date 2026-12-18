<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php
/**
 * "Modifica permessi" box, shared by personal tokens and connected apps.
 * @var string $action @var list<string> $held @var list<string> $allowed @var bool $own @var string $kind 'token'|'grant'
 * @var int $itemId @var callable $t @var callable $th @var array{kind:string,id:int,scopes:list<string>}|null $scopeDraft @var callable $scopeLabel
 */
// After a failed save (missing or wrong password) the selection comes back as it was.
$draft = $scopeDraft !== null && $scopeDraft['kind'] === $kind && (int)$scopeDraft['id'] === $itemId;
$checked = $draft ? $scopeDraft['scopes'] : $held;
// Someone else's item (admin view): only what it already has, so permissions can only be removed.
$editable = $own ? $allowed : array_values(array_intersect($allowed, $held));
$pwId = 'scope-pw-' . $kind . '-' . $itemId;
?>
<details class="scope-edit"<?= $draft ? ' open' : '' ?>>
  <summary><?= $e($t('Modifica permessi')) ?></summary>
  <form method="post" action="<?= $e($url($action)) ?>">
    <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
    <?php foreach ($editable as $s): ?>
      <label class="check"><input type="checkbox" name="scopes[]" value="<?= $e($s) ?>" <?= in_array($s, $checked, true) ? 'checked' : '' ?>> <span><code><?= $e($s) ?></code> · <?= $e($scopeLabel($s)) ?></span></label>
    <?php endforeach; ?>
    <?php if ($own): ?>
    <label for="<?= $e($pwId) ?>"><?= $th('La tua password {muted}(serve solo se aggiungi permessi){/muted}', ['muted' => '<span class="muted">', '/muted' => '</span>']) ?></label>
    <input type="password" id="<?= $e($pwId) ?>" name="password" autocomplete="current-password"<?= $draft ? ' autofocus' : '' ?>>
    <p class="help"><?= $e($t('Togliere un permesso vale subito, senza password.')) ?></p>
    <?php else: ?>
    <p class="help"><?= $e($t('Per un altro utente puoi solo togliere permessi.')) ?></p>
    <?php endif; ?>
    <div class="actions"><button class="btn btn-sm" type="submit"><?= $e($t('Salva permessi')) ?></button></div>
  </form>
</details>
