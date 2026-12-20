<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

// Installs the site the weekly ZAP scan attacks (SQLite, an editor, a few pages and a form). Runs inside the container,
// as www-data, from the project folder: php .github/zap/prepare.php EDITOR_PASSWORD
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$config = [
    'app_key' => \Aktora\Security\Crypto::generateKey(),
    'debug' => false,
    'db' => ['driver' => 'sqlite', 'sqlite_path' => $root . '/storage/aktora.sqlite', 'prefix' => 'aktora_'],
    'session' => ['name' => 'aktora_zap', 'idle_timeout' => 1800, 'absolute_timeout' => 43200],
    'security' => ['require_2fa_roles' => ['admin'], 'login_max_attempts' => 5, 'login_window' => 900, 'login_lockout' => 900,
        'trusted_proxies' => [], 'trusted_proxy_header' => null, 'public_csp' => ''],
    'media' => ['max_upload_bytes' => 20 * 1024 * 1024],
];
@mkdir($root . '/config', 0750, true);
@mkdir($root . '/storage', 0750, true);
file_put_contents($root . '/config/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");

$app = new \Aktora\Core\App($config, $root);
$app->useTestSession();
$app->migrator()->migrate();
$app->settings()->set('site_url', 'https://sito.aktora.test');
$app->users()->create('editor@aktora.test', 'redattore', $app->hasher()->hash((string)($argv[1] ?? '')), \Aktora\Users\Roles::EDITOR);

$page = static fn(string $slug, string $title, string $html, string $status = 'published') => $app->pages()->create(
    ['slug' => $slug, 'title' => $title, 'status' => $status, 'html' => $html, 'css' => 'body{font-family:sans-serif}', 'js' => '', 'head' => ''], null);
$page('home', 'Home', '<h1>Benvenuti</h1><p><a href="chi-siamo">Chi siamo</a> · <a href="contatti">Contatti</a> · <a href="cerca?q=prova">Cerca</a></p>');
$page('chi-siamo', 'Chi siamo', '<h1>Chi siamo</h1><p>Testo.</p>');
$app->forms()->create(['slug' => 'contatti', 'name' => 'Contatti', 'turnstile' => 0, 'fields' => (string)json_encode([
    ['name' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true],
    ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
    ['name' => 'messaggio', 'label' => 'Messaggio', 'type' => 'textarea', 'required' => false],
])]);
$page('contatti', 'Contatti', '<h1>Contatti</h1><!--modulo:contatti-->');
$page('bozza', 'Bozza', '<p>BOZZA-NON-PUBBLICA</p>', 'draft');
echo "Sito di prova pronto\n";
