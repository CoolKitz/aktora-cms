<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Installazione completata · <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?></title>
<link rel="icon" href="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/favicon.svg?v=' . ($version ?? ''))) ?>" type="image/svg+xml">
<link rel="icon" href="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/favicon.ico?v=' . ($version ?? ''))) ?>" sizes="48x48">
<link rel="apple-touch-icon" href="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/apple-touch-icon-180.png?v=' . ($version ?? ''))) ?>">
<meta name="theme-color" content="#F5F2FE">
<link rel="stylesheet" href="<?= $e($url('/assets/admin.css')) ?>">
</head>
<body class="bare">
<main class="auth-wrap">
  <div class="auth-card">
    <div class="brand"><img src="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/aktora-logo.svg?v=' . ($version ?? ''))) ?>" alt="<?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>" width="203" height="46"></div>
    <?php if (!empty($restored)): ?>
    <h1>Sito ripristinato</h1>
    <p>Il backup è stato ripristinato su questo hosting. Accedi con un utente del backup: password e verifica in due passaggi sono quelle di prima.</p>
    <?php if (!empty($moved)): ?><p>Il backup veniva da <strong><?= $e($moved['from']) ?></strong> e il sito ora risponde da <strong><?= $e($moved['to']) ?></strong>: dopo l'accesso il pannello ti proporrà il <strong>cambio di dominio</strong>, che sistema link, connessioni e passkey.</p><?php endif; ?>
    <p>Le app e i token degli assistenti AI vanno ricollegati. Per sicurezza:</p>
    <?php else: ?>
    <h1>Installazione completata</h1>
    <p><?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> <?= $e($version) ?> è pronto. Per sicurezza:</p>
    <?php endif; ?>
    <ul>
      <li>verifica che <code>config/config.php</code> non sia leggibile dal web;</li>
      <li>se possibile, imposta la document root del dominio sulla cartella <code>public/</code>;</li>
      <li>attiva HTTPS sul dominio.</li>
    </ul>
    <a class="btn btn-block" href="<?= $e($url('/admin/login')) ?>">Vai al login</a>
  </div>
</main>
</body>
</html>
