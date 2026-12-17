<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php
/** @var string $nonce @var string $content @var callable $url @var callable $e @var callable $can */
$title = $title ?? \Aktora\Core\Brand::NAME;
$bare = $bare ?? false;
$plain = $plain ?? false;
$user = $user ?? null;
$flashes = $flashes ?? [];
// Grouped by what the user is doing: writing the site, how it looks and what it can do, how it is found and
// measured, who can get in, and the machinery. A group with nothing the user may open is not shown.
$navGroups = [
    ['', [['/admin', 'Dashboard', null]]],
    ['Contenuti', [
        ['/admin/pages', 'Pagine', 'manage_pages'],
        ['/admin/media', 'Media', 'manage_media'],
        ['/admin/forms', 'Moduli', 'manage_forms'],
        ['/admin/snippets', 'Frammenti', 'manage_pages'],
    ]],
    ['Aspetto e funzioni', [
        ['/admin/style', 'Stile del sito', 'manage_settings'],
        ['/admin/tools', 'Strumenti', 'manage_settings'],
        ['/admin/plugins', 'Plugin', 'manage_settings'],
    ]],
    ['Visibilità', [
        ['/admin/stats', 'Statistiche', 'manage_pages', 'stats'],
        ['/admin/links', 'Link rotti', 'manage_pages', 'links'],
        ['/admin/seo', 'SEO e condivisione', 'manage_settings'],
        ['/admin/redirects', 'Redirect', 'manage_pages'],
        ['/admin/tracking', 'Monitoraggio e pixel', 'manage_settings'],
        ['/admin/crawlers', 'Crawler e AI', 'manage_pages'],
    ]],
    ['Persone e sicurezza', [
        ['/admin/users', 'Utenti', 'manage_users'],
        ['/admin/ai-access', 'Accesso AI', 'manage_pages'],
        ['/admin/privacy', 'Privacy', 'manage_settings'],
        ['/admin/security', 'Sicurezza del sito', 'manage_settings'],
        ['/admin/audit', 'Audit log', 'view_audit'],
    ]],
    ['Sistema', [
        ['/admin/settings', 'Impostazioni', 'manage_settings'],
        ['/admin/cache', 'Cache', 'manage_settings'],
        ['/admin/backups', 'Backup', 'manage_settings'],
        ['/admin/updates', 'Aggiornamenti', 'manage_settings'],
        ['/admin/hub', 'Siti collegati', 'manage_settings', 'hub'],
    ]],
];
$current = $currentPath ?? '';
// Something to do (a version to install, an automatic update that went wrong): a dot on the entry and on its group.
$todo = in_array($updateNotice['kind'] ?? '', ['todo', 'failed'], true) ? ['/admin/updates' => 'C\'è un aggiornamento da fare'] : [];
$panel = $panel ?? ['theme' => \Aktora\Core\PanelTheme::DEFAULT_THEME, 'appearance' => 'auto'];
$themeColor = ['light' => '#F5F2FE', 'dark' => '#12102A'];
?>
<!DOCTYPE html>
<html lang="it" data-theme="<?= $e(\Aktora\Core\PanelTheme::theme((string)$panel['theme'])) ?>" data-appearance="<?= $e(\Aktora\Core\PanelTheme::appearance((string)$panel['appearance'])) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $e($title) ?> · <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?></title>
<link rel="icon" href="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/favicon.svg?v=' . ($version ?? ''))) ?>" type="image/svg+xml">
<link rel="icon" href="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/favicon.ico?v=' . ($version ?? ''))) ?>" sizes="48x48">
<link rel="apple-touch-icon" href="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/apple-touch-icon-180.png?v=' . ($version ?? ''))) ?>">
<?php if ($panel['appearance'] === 'auto'): ?>
<meta name="theme-color" content="<?= $themeColor['light'] ?>" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="<?= $themeColor['dark'] ?>" media="(prefers-color-scheme: dark)">
<?php else: ?>
<meta name="theme-color" content="<?= $themeColor[$panel['appearance'] === 'dark' ? 'dark' : 'light'] ?>">
<?php endif; ?>
<link rel="stylesheet" href="<?= $e($url('/assets/admin.css?v=' . ($version ?? ''))) ?>">
</head>
<body class="<?= $plain ? 'plain' : ($bare ? 'bare' : 'shell') ?>">
<?php if ($plain): ?>
<?= $content ?>
<?php elseif ($bare): ?>
<main class="auth-wrap">
  <?php if (!empty($mascot)): ?><div class="auth-stack">
  <div class="auth-mascot" aria-hidden="true"><img class="mascot-open" src="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/mascot-open.webp?v=' . ($version ?? ''))) ?>" alt="" width="176" height="146"><img class="mascot-shy" src="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/mascot-shy.webp?v=' . ($version ?? ''))) ?>" alt="" width="176" height="146"></div>
  <?php endif; ?>
  <div class="auth-card">
    <div class="brand"><img class="logo-on-light" src="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/aktora-logo.svg?v=' . ($version ?? ''))) ?>" alt="<?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>" width="203" height="46"><img class="logo-on-dark" src="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/aktora-logo-dark.svg?v=' . ($version ?? ''))) ?>" alt="<?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>" width="203" height="46"></div>
    <?php foreach ($flashes as $f): ?><div class="flash flash-<?= $e($f['type']) ?>"><?= $e($f['message']) ?></div><?php endforeach; ?>
    <?= $content ?>
  </div>
  <?php if (!empty($mascot)): ?></div><?php endif; ?>
</main>
<?php else: ?>
<aside class="sidebar">
  <a class="brand" href="<?= $e($url('/admin')) ?>" aria-label="<?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>, dashboard"><img class="logo-on-light" src="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/aktora-logo.svg?v=' . ($version ?? ''))) ?>" alt="" width="132" height="30"><img class="logo-on-dark" src="<?= $e($url('/' . \Aktora\Core\Brand::ASSETS . '/aktora-logo-dark.svg?v=' . ($version ?? ''))) ?>" alt="" width="132" height="30"></a>
  <button type="button" class="nav-toggle<?= $todo !== [] ? ' has-todo' : '' ?>" aria-expanded="false" aria-controls="panel-nav"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>Menu<?php if ($todo !== []): ?><span class="todo-dot" aria-hidden="true"></span><?php endif; ?></button>
  <nav id="panel-nav" aria-label="Menu del pannello">
    <?php foreach ($navGroups as [$groupTitle, $items]):
        // A fourth element names the tool (Strumenti) the entry belongs to, or "hub": shown only while that is on.
        $items = array_values(array_filter($items, static fn(array $i): bool => ($i[2] === null || $can($i[2])) && (!isset($i[3]) || in_array($i[3], $toolsOn ?? [], true))));
        if ($items === []) continue; ?>
      <?php if ($groupTitle !== ''): ?><div class="nav-group" role="group" aria-label="<?= $e($groupTitle) ?>"><p class="nav-title"><?= $e($groupTitle) ?><?php if (array_intersect(array_column($items, 0), array_keys($todo)) !== []): ?><span class="todo-dot" aria-hidden="true"></span><?php endif; ?></p><?php endif; ?>
      <?php foreach ($items as [$href, $label]): ?>
        <a href="<?= $e($url($href)) ?>" class="<?= ($href === '/admin' ? $current === '/admin' : str_starts_with($current, $href)) ? 'active' : '' ?>"<?= ($href === '/admin' ? $current === '/admin' : str_starts_with($current, $href)) ? ' aria-current="page"' : '' ?>><?= $e($label) ?><?php if (isset($todo[$href])): ?><span class="todo-dot" title="<?= $e($todo[$href]) ?>"></span><span class="sr-only"> (<?= $e($todo[$href]) ?>)</span><?php endif; ?></a>
      <?php endforeach; ?>
      <?php if ($groupTitle !== ''): ?></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($user): ?><form class="nav-logout" method="post" action="<?= $e($url('/admin/logout')) ?>"><input type="hidden" name="_token" value="<?= $e($csrf) ?>"><button class="btn btn-ghost" type="submit">Esci</button> <a class="btn btn-ghost" href="<?= $e($url('/')) ?>" target="_blank" rel="noopener">Vedi sito ↗</a></form><?php endif; ?>
  </nav>
  <button type="button" class="nav-more<?= $todo !== [] ? ' has-todo' : '' ?>" tabindex="-1" aria-label="Altre voci del menu"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M6 13l6 6 6-6"/></svg></button>
  <div class="sidebar-foot">
    <?php if ($user): ?>
      <a href="<?= $e($url('/admin/profile')) ?>" class="user-chip"><?= $e($user['username']) ?><small><?= $e(\Aktora\Users\Roles::label((string)$user['role'])) ?></small></a>
      <form method="post" action="<?= $e($url('/admin/logout')) ?>">
        <input type="hidden" name="_token" value="<?= $e($csrf) ?>">
        <button class="btn btn-ghost btn-sm" type="submit">Esci</button>
      </form>
    <?php endif; ?>
    <a class="site-link" href="<?= $e($url('/')) ?>" target="_blank" rel="noopener">Vedi sito ↗</a>
  </div>
</aside>
<main class="content">
  <?php if (!empty($passkeyWarning)): ?><div class="flash flash-warn"><?= $e($passkeyWarning) ?></div><?php endif; ?>
  <?php if (!empty($domainNotice)): ?><div class="flash flash-warn">Il sito risponde da <strong><?= $e($domainNotice['to']) ?></strong>, ma il suo indirizzo è <strong><?= $e($domainNotice['from']) ?></strong>. Se lo hai spostato, <a href="<?= $e($url('/admin/domain')) ?>">avvia il cambio di dominio</a>.</div><?php endif; ?>
  <?php foreach ($flashes as $f): ?><div class="flash flash-<?= $e($f['type']) ?>"><?= $e($f['message']) ?></div><?php endforeach; ?>
  <?= $content ?>
  <footer class="foot"><?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> <?= $e($version ?? '') ?></footer>
</main>
<?php endif; ?>
<?php if (!empty($restoreForm)): ?><script type="application/json" id="aktora-restore"><?= \Aktora\Core\View::jsonScript((string)json_encode(['action' => $restoreForm['action'], 'fields' => json_decode($restoreForm['fields'], true), 'auto' => !empty($restoreForm['auto'])])) ?></script><?php endif; ?>
<script nonce="<?= $e($nonce) ?>" src="<?= $e($url('/assets/admin.js?v=' . ($version ?? ''))) ?>"></script>
<?php if (!empty($codeEditor)): ?><script nonce="<?= $e($nonce) ?>" src="<?= $e($url('/assets/editor.js?v=' . $version)) ?>"></script><?php endif; ?>
<?php if (!empty($formBuilder)): ?><script nonce="<?= $e($nonce) ?>" src="<?= $e($url('/assets/form-builder.js?v=' . $version)) ?>"></script><?php endif; ?>
</body>
</html>
