<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
?>
<?php $title = 'Installazione'; $bare = true; $values = $values ?? []; ob_start(); ?>
<h1>Installazione di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?></h1>
<ul class="checklist">
  <?php foreach ($checks as $c): ?>
    <li><span class="dot <?= $c['ok'] ? 'ok' : ($c['required'] ? '' : 'warn') ?>"></span><div><?= $e($c['label']) ?><br><small><?= $e($c['detail']) ?></small></div></li>
  <?php endforeach; ?>
</ul>
<?php if (!empty($errors)): ?><div class="errors mt-l"><ul><?php foreach ($errors as $er): ?><li><?= $e($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php $restoring = ($values['mode'] ?? '') === 'restore'; ?>
<form method="post" action="<?= $e($url('/install')) ?>" class="mt-l">
  <input type="hidden" name="mode" value="new">
  <h2>Codice di installazione</h2>
  <p class="help">Per provare che sei il proprietario dello spazio web, apri via FTP il file <code><?= $e($keyFile ?? 'storage/install.key') ?></code> e incolla qui il codice che contiene.</p>
  <label for="install_key">Codice (16 caratteri)</label>
  <input type="text" id="install_key" name="install_key" required maxlength="16" autocomplete="off" class="mono letter-wide">
  <h2>Database</h2>
  <label for="driver">Tipo</label>
  <select id="driver" name="driver">
    <option value="mysql" <?= ($values['driver'] ?? 'mysql') === 'mysql' ? 'selected' : '' ?>>MySQL / MariaDB</option>
    <option value="sqlite" <?= ($values['driver'] ?? '') === 'sqlite' ? 'selected' : '' ?>>SQLite (file locale, nessun server DB)</option>
  </select>
  <div class="field-row">
    <div><label for="db_host">Host</label><input type="text" id="db_host" name="db_host" value="<?= $e($values['db_host'] ?? 'localhost') ?>"></div>
    <div><label for="db_port">Porta</label><input type="number" id="db_port" name="db_port" value="<?= $e($values['db_port'] ?? '3306') ?>"></div>
  </div>
  <label for="db_name">Nome database</label><input type="text" id="db_name" name="db_name" value="<?= $e($values['db_name'] ?? '') ?>">
  <div class="field-row">
    <div><label for="db_user">Utente DB</label><input type="text" id="db_user" name="db_user" value="<?= $e($values['db_user'] ?? '') ?>" autocomplete="off"></div>
    <div><label for="db_pass">Password DB</label><input type="password" id="db_pass" name="db_pass" autocomplete="new-password"></div>
  </div>
  <p class="help">Con SQLite i campi sopra vengono ignorati.</p>
  <label for="db_prefix">Prefisso delle tabelle</label><input type="text" id="db_prefix" name="db_prefix" value="<?= $e($values['db_prefix'] ?? 'aktora_') ?>" maxlength="17" pattern="[a-z][a-z0-9]{1,15}_?" autocomplete="off" class="mono">
  <p class="help">Tutte le tabelle di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> iniziano così: il database può ospitare anche altre applicazioni, o un altro sito <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> con un prefisso diverso. Se non hai un motivo per cambiarlo, lascia aktora_.</p>

  <h2>Sito e amministratore</h2>
  <label for="site_name">Nome del sito</label><input type="text" id="site_name" name="site_name" value="<?= $e($values['site_name'] ?? '') ?>" required maxlength="100">
  <label for="email">Email amministratore</label><input type="email" id="email" name="email" value="<?= $e($values['email'] ?? '') ?>" required>
  <label for="username">Nome utente</label><input type="text" id="username" name="username" value="<?= $e($values['username'] ?? '') ?>" required pattern="[A-Za-z0-9._-]{3,60}">
  <label for="password">Password (min. 12 caratteri)</label><input type="password" id="password" name="password" required minlength="12" autocomplete="new-password">
  <p class="help">Al primo accesso ti verrà chiesto di attivare la verifica in due passaggi (obbligatoria per gli amministratori).</p>
  <button class="btn btn-block" type="submit">Installa</button>
</form>
<details class="card mt-l install-restore"<?= $restoring ? ' open' : '' ?>>
<summary><strong>Hai già un sito <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?>? Ripristinalo da un backup</strong></summary>
<p class="help">Per spostare il sito su questo hosting serve un backup «Scaricabile», fatto con una password (Sistema → Backup). Utenti, pagine, file e impostazioni arrivano dal backup: non si crea un amministratore nuovo.</p>
<form method="post" action="<?= $e($url('/install')) ?>" enctype="multipart/form-data">
  <input type="hidden" name="mode" value="restore">
  <h2>Codice di installazione</h2>
  <p class="help">Per provare che sei il proprietario dello spazio web, apri via FTP il file <code><?= $e($keyFile ?? 'storage/install.key') ?></code> e incolla qui il codice che contiene.</p>
  <label for="r_install_key">Codice (16 caratteri)</label>
  <input type="text" id="r_install_key" name="install_key" required maxlength="16" autocomplete="off" class="mono letter-wide">
  <h2>Database</h2>
  <label for="r_driver">Tipo</label>
  <select id="r_driver" name="driver">
    <option value="mysql" <?= ($values['driver'] ?? 'mysql') === 'mysql' ? 'selected' : '' ?>>MySQL / MariaDB</option>
    <option value="sqlite" <?= ($values['driver'] ?? '') === 'sqlite' ? 'selected' : '' ?>>SQLite (file locale, nessun server DB)</option>
  </select>
  <div class="field-row">
    <div><label for="r_db_host">Host</label><input type="text" id="r_db_host" name="db_host" value="<?= $e($values['db_host'] ?? 'localhost') ?>"></div>
    <div><label for="r_db_port">Porta</label><input type="number" id="r_db_port" name="db_port" value="<?= $e($values['db_port'] ?? '3306') ?>"></div>
  </div>
  <label for="r_db_name">Nome database</label><input type="text" id="r_db_name" name="db_name" value="<?= $e($values['db_name'] ?? '') ?>">
  <div class="field-row">
    <div><label for="r_db_user">Utente DB</label><input type="text" id="r_db_user" name="db_user" value="<?= $e($values['db_user'] ?? '') ?>" autocomplete="off"></div>
    <div><label for="r_db_pass">Password DB</label><input type="password" id="r_db_pass" name="db_pass" autocomplete="new-password"></div>
  </div>
  <p class="help">Con SQLite i campi sopra vengono ignorati.</p>
  <label for="r_db_prefix">Prefisso delle tabelle</label><input type="text" id="r_db_prefix" name="db_prefix" value="<?= $e($values['db_prefix'] ?? 'aktora_') ?>" maxlength="17" pattern="[a-z][a-z0-9]{1,15}_?" autocomplete="off" class="mono">
  <p class="help">Tutte le tabelle di <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> iniziano così: il database può ospitare anche altre applicazioni, o un altro sito <?= htmlspecialchars(\Aktora\Core\Brand::NAME) ?> con un prefisso diverso. Se non hai un motivo per cambiarlo, lascia aktora_.</p>
  <h2>Backup</h2>
  <?php if (!empty($backups)): ?>
  <label for="r_backup_name">Backup già sul server</label>
  <select id="r_backup_name" name="backup_name"><option value="">— scegli —</option><?php foreach ($backups as $b): ?><option value="<?= $e($b['name']) ?>" <?= ($values['backup_name'] ?? '') === $b['name'] ? 'selected' : '' ?>><?= $e($b['name']) ?> (<?= $e(number_format($b['size'] / 1048576, 1, ',', '.')) ?> MB<?= $b['portable'] ? '' : ', senza password' ?>)</option><?php endforeach; ?></select>
  <p class="help">Oppure carica il file qui sotto.</p>
  <?php endif; ?>
  <label for="r_backup">File del backup (.aktorabak)</label>
  <input type="file" id="r_backup" name="backup" accept=".aktorabak">
  <p class="help">Se il file è grande e il caricamento non riesce, mettilo via FTP nella cartella <code><?= $e($backupDir ?? 'storage/backups') ?></code> e ricarica questa pagina: comparirà nell'elenco.</p>
  <label for="r_backup_password">Password del backup</label>
  <input type="password" id="r_backup_password" name="backup_password" required autocomplete="off">
  <button class="btn btn-block mt-m" type="submit">Ripristina il sito</button>
</form>
</details>
<?php $content = ob_get_clean(); echo $view->render('admin/layout', get_defined_vars()); ?>
