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
<title><?= (int)$status ?> · <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?></title>
<style nonce="<?= $e($nonce) ?>">
body{font-family:ui-sans-serif,system-ui,sans-serif;background:#F5F2FE;color:#1A1440;display:grid;place-items:center;min-height:100vh;margin:0}
.box{max-width:520px;padding:2rem;text-align:center}
h1{font-size:3rem;margin:0;color:#3A1CA8}
pre{text-align:left;background:#FFFFFF;border:1px solid #E7E0FB;padding:1rem;border-radius:8px;overflow:auto;font-size:.8rem;white-space:pre-wrap}
a{color:#5B31E3}
.btn{display:inline-block;background:#6C3DF0;color:#fff;font-weight:600;padding:.65rem 1.2rem;border-radius:8px;text-decoration:none}
.btn:hover,.btn:focus-visible{background:#5B31E3;outline:none;box-shadow:0 0 0 3px rgba(108,61,240,.24)}
</style>
</head>
<body>
<main class="box">
  <h1><?= (int)$status ?></h1>
  <p><?= $e($message) ?></p>
  <?php if (!empty($detail)): ?><pre><?= $e($detail) ?></pre><?php endif; ?>
  <?php if (!empty($action)): ?><p><a class="btn" href="<?= $e($action['url']) ?>"><?= $e($action['label']) ?></a></p><?php endif; ?>
  <p><a href="<?= $e($url('/admin')) ?>"><?= $e($t('Torna alla dashboard')) ?></a></p>
</main>
</body>
</html>
