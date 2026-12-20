<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<!DOCTYPE html>
<html lang="<?= $e(\Aktora\I18n\PanelText::lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $e($t('Installazione completata')) ?> · <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?></title>
<link rel="icon" href="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/favicon.svg?v=' . ($assetVersion ?? ''))) ?>" type="image/svg+xml">
<link rel="icon" href="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/favicon.ico?v=' . ($assetVersion ?? ''))) ?>" sizes="48x48">
<link rel="apple-touch-icon" href="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/apple-touch-icon-180.png?v=' . ($assetVersion ?? ''))) ?>">
<meta name="theme-color" content="#F5F2FE">
<link rel="stylesheet" href="<?= $e($url('/assets/admin.css')) ?>">
</head>
<body class="bare">
<main class="auth-wrap">
  <div class="auth-card">
    <div class="brand"><img src="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/aktora-logo.svg?v=' . ($assetVersion ?? ''))) ?>" alt="<?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>" width="203" height="46"></div>
    <?php if (!empty($restored)): ?>
    <h1><?= $e($t('Sito ripristinato')) ?></h1>
    <p><?= $e($t('Il backup è stato ripristinato su questo hosting. Accedi con un utente del backup: password e verifica in due passaggi sono quelle di prima.')) ?></p>
    <?php if (!empty($moved)): ?><p><?= $th('Il backup veniva da {from} e il sito ora risponde da {to}: dopo l\'accesso il pannello ti proporrà il {b}cambio di dominio{/b}, che sistema link, connessioni e passkey.', ['from' => '<strong>' . $e($moved['from']) . '</strong>', 'to' => '<strong>' . $e($moved['to']) . '</strong>', 'b' => '<strong>', '/b' => '</strong>']) ?></p><?php endif; ?>
    <p><?= $e($t('Le app e i token degli assistenti AI vanno ricollegati. Per sicurezza:')) ?></p>
    <?php else: ?>
    <h1><?= $e($t('Installazione completata')) ?></h1>
    <p><?= $e($t('{brand} {version} è pronto. Per sicurezza:', ['brand' => \Aktora\Core\Brand::NAME, 'version' => (string)$version])) ?></p>
    <?php endif; ?>
    <ul>
      <li><?= $th('verifica che {file} non sia leggibile dal web;', ['file' => '<code>config/config.php</code>']) ?></li>
      <li><?= $th('se possibile, imposta la document root del dominio sulla cartella {dir};', ['dir' => '<code>public/</code>']) ?></li>
      <li><?= $e($t('attiva HTTPS sul dominio.')) ?></li>
    </ul>
    <a class="btn btn-block" href="<?= $e($url('/admin/login')) ?>"><?= $e($t('Vai al login')) ?></a>
  </div>
</main>
</body>
</html>
