<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = $t('Istruzioni per l\'AI'); $currentPath = '/admin/ai-access'; ob_start(); ?>
<h1><?= $e($t('Istruzioni per l\'AI')) ?></h1>
<p class="lead"><?= $th('La guida che spiega a un assistente AI come costruire pagine per questo sito: regole di {brand}, stile, frammenti, moduli e strumenti accesi, sempre aggiornati. Gli assistenti collegati via MCP la leggono da soli ({code}); per gli altri (ChatGPT, Claude senza connettore, Claude Code sui file) scaricala o copiala e incollala all\'inizio della conversazione.', ['brand' => $e(\Aktora\Core\Brand::NAME), 'code' => '<code>get_guide</code>']) ?></p>

<?php if ($canEditRules): ?>
<form method="post" action="<?= $e($url('/admin/ai-guide')) ?>" class="card">
  <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
  <h2 class="mt-0"><?= $e($t('Regole di questo sito')) ?></h2>
  <p class="help"><?= $e($t('Quello che l\'AI deve sapere in più: tono e pubblico, stile grafico, cose da non dire, pagine da non toccare. Finisce nella guida così com\'è.')) ?></p>
  <label for="rules" class="sr-only"><?= $e($t('Regole')) ?></label>
  <textarea id="rules" name="rules" rows="8" maxlength="<?= (int)$rulesMax ?>" placeholder="<?= $e($t('Esempio: tono cordiale, dai del tu. Non citare prezzi. Lo stile è sobrio: niente animazioni.')) ?>"><?= $e($rules) ?></textarea>
  <div class="actions"><button class="btn" type="submit"><?= $e($t('Salva le regole')) ?></button></div>
</form>
<?php elseif (trim($rules) !== ''): ?>
<div class="card"><h2 class="mt-0"><?= $e($t('Regole di questo sito')) ?></h2><p class="help"><?= $e($t('Le scrive un amministratore.')) ?></p><pre class="ai-guide-rules"><?= $e($rules) ?></pre></div>
<?php endif; ?>

<div class="card">
  <div class="toolbar">
    <h2 class="m-0"><?= $e($t('La guida')) ?></h2>
    <div class="inline">
      <button class="btn btn-ghost btn-sm" type="button" data-copy="<?= $e($guide) ?>"><?= $e($t('Copia')) ?></button>
      <a class="btn btn-sm" href="<?= $e($url('/admin/ai-guide.md')) ?>"><?= $e($t('Scarica (.md)')) ?></a>
    </div>
  </div>
  <p class="help mt-s ai-guide-topics"><span><?= $e($t('Solo una parte, per un lavoro preciso:')) ?></span>
    <?php foreach ($topics as $key => $label): ?><a class="badge" href="<?= $e($url('/admin/ai-guide.md?compito=' . $key)) ?>"><?= $e(\Aktora\Mcp\Guide::topicLabel((string)$key)) ?></a> <?php endforeach; ?>
  </p>
  <p class="help"><?= $e($t('Dentro non ci sono password, token né indirizzi email: solo come è fatto il sito.')) ?></p>
  <pre class="ai-guide" tabindex="0" aria-label="<?= $e($t('Istruzioni per l\'AI')) ?>"><?= $e($guide) ?></pre>
</div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
