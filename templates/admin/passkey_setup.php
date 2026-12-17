<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Passkey'; $bare = true; ob_start(); $passkeysUnavailable = $unavailable; ?>
<h1>Aggiungi una passkey</h1>
<?php if ($required): ?>
<p class="muted">Il tuo ruolo richiede una <strong>passkey</strong> per entrare nel pannello. È una chiave salvata nel tuo dispositivo (Portachiavi iCloud, Google, Windows Hello, un gestore di password o una chiavetta): si usa con l'impronta, il volto o il PIN, non si può rubare con una pagina falsa e d'ora in poi ti fa entrare senza password né codice.</p>
<?php else: ?>
<p class="muted">Una passkey ti fa entrare con l'impronta, il volto o il PIN del dispositivo, senza password né codice.</p>
<?php endif; ?>
<?= $view->render('admin/_passkey_add', get_defined_vars()) ?>
<?php if ($required && !empty($unavailable) && $can('manage_settings')): ?><p class="help">Se l'indirizzo pubblico del sito è sbagliato, <a href="<?= $e($url('/admin/passkey/site-url')) ?>">correggilo qui</a>. Se questa copia del sito non può essere aperta in https (per esempio un backup ripristinato su un server di prova), chi ha accesso ai file può sospendere l'obbligo su questa copia con <code>'require_passkey_roles' => []</code> nella sezione <code>security</code> di <code>config/config.php</code>.</p><?php endif; ?>
<p class="help">Password, codice dell'app e accesso con Google restano validi: servono se perdi il dispositivo.</p>
<div class="auth-foot"><?php if ($required): ?><form method="post" action="<?= $e($url('/admin/logout')) ?>" class="d-inline"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost btn-sm" type="submit">Esci</button></form><?php else: ?><a href="<?= $e($url('/admin/profile#passkey')) ?>">Torna al profilo</a><?php endif; ?></div>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
