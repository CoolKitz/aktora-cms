<?php
declare(strict_types=1);

// Built-in dev server: serve static files directly.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_file($file) && str_starts_with(realpath($file) ?: '', realpath(__DIR__ . '/assets') ?: '-')) {
        return false;
    }
    // The rescue script of an update runs on its own, as it would under Apache.
    if (is_file($file) && preg_match('#^/aktora-rescue-[a-f0-9]{32}\.php$#', (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)) === 1) {
        return false;
    }
}

// While an update swaps the code (a few seconds), only the update page and sign-in answer; files in transit are
// never loaded. The lock is ignored after 30 minutes, unless it says "hold" (the new code failed its check and waits
// for the way back from the update page) or "auto" (an automatic update): then visitors get the waiting page and the
// update moves on right after answering. If the new code fails to start three times (processes that died), the old
// code is put back from here, without loading anything of the new one. Paths come from this file and config/config.php only.
(static function (): void {
    $lock = __DIR__ . '/.aktora-updating';
    if (!is_file($lock)) {
        return;
    }
    $root = dirname(__DIR__);
    $raw = trim((string)@file_get_contents($lock));
    $auto = $raw === 'auto';
    if ($auto) {
        $config = is_file($root . '/config/config.php') ? (static fn(string $f): mixed => require $f)($root . '/config/config.php') : [];
        $storage = is_array($config) && is_string($config['storage_dir'] ?? null) ? $config['storage_dir'] : $root . '/storage';
        $dir = $storage . '/updates';
        $state = json_decode((string)@file_get_contents($dir . '/state.json'), true);
        if (!is_array($state) || !in_array($state['step'] ?? '', ['swap', 'verify', 'finish', 'rescue', 'rescue-db'], true)) {
            // A lock left behind by an update that is over: the site answers again.
            @unlink($lock);
            return;
        }
    } elseif ($raw !== 'hold' && time() - (int)@filemtime($lock) >= 1800) {
        return;
    }
    // The site may live in a subfolder: compare the path after its base ("/sito" for "/sito/public/index.php").
    $base = (string)preg_replace('#/(public/)?index\.php$#', '', $_SERVER['SCRIPT_NAME'] ?? '');
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $path = is_string($path) ? $path : '';
    $allowed = !str_contains($path, '/.') && !str_contains($path, '//')
        // Signing in must work to the end (2FA code under /admin/login/2fa, Google's return): an administrator whose
        // session was lost must reach the update page to complete or undo it (incident of 14/12/2026).
        && preg_match('#^' . preg_quote($base, '#') . '/(admin/(updates|login|reauth)(/[a-z0-9/-]*)?|oauth/google/callback)$#', $path) === 1;
    if ($allowed) {
        return;
    }
    $page = '<!doctype html><html lang="it"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>Aggiornamento in corso</title>'
        . '<body style="font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:90vh;color:#1A1440">'
        . '<div style="text-align:center"><p>Aggiornamento in corso: il sito torna tra pochi istanti.</p>'
        . ($auto ? '' : '<p style="font-size:.9rem"><a href="' . htmlspecialchars($base, ENT_QUOTES, 'UTF-8') . '/admin/login" style="color:#5B31E3">Sei l\'amministratore? Accedi e completa l\'aggiornamento</a></p>')
        . '</div></body></html>';
    http_response_code(503);
    header('Retry-After: 60');
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    if (!$auto) {
        echo $page;
        exit;
    }
    header('Content-Length: ' . strlen($page));
    header('Connection: close');
    ignore_user_abort(true);
    echo $page;
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        flush();
    }
    // A step is running right now (the swap moves files for a few seconds): nothing to do, and no start to count.
    $busy = @fopen($dir . '/step.lock', 'c');
    if ($busy === false || !flock($busy, LOCK_EX | LOCK_NB)) {
        exit;
    }
    flock($busy, LOCK_UN);
    fclose($busy);
    // Failed starts: every request that loads the new code leaves a mark and takes it away when it is done; a mark
    // older than five minutes belongs to a process that died. Healthy visitors arriving together leave nothing.
    $boots = $dir . '/boots';
    $failed = 0;
    foreach (glob($boots . '/*.boot') ?: [] as $mark) {
        if (time() - (int)@filemtime($mark) > 300) {
            $failed++;
        }
    }
    if ($failed >= 3) {
        // The new code failed to start three times: put the old one back with the copy taken before the swap.
        $fh = @fopen($dir . '/step.lock', 'c');
        if ($fh !== false && flock($fh, LOCK_EX | LOCK_NB)) {
            $state = json_decode((string)@file_get_contents($dir . '/state.json'), true);
            if (
                is_array($state) && in_array($state['step'] ?? '', ['swap', 'verify', 'rescue'], true)
                && is_file($dir . '/rescue/CodeSwap.php') && !is_file($dir . '/rescue/code-done')
            ) {
                require_once $dir . '/rescue/CodeSwap.php';
                $items = ['bin', 'migrations', 'src', 'templates', 'vendor', 'public/assets', 'public/index.php', 'public/.htaccess', '.htaccess', 'composer.json', 'composer.lock'];
                $problems = \Aktora\Update\CodeSwap::restore($root, $dir . '/previous', $items, $dir . '/trash-' . bin2hex(random_bytes(4)));
                if ($problems === []) {
                    file_put_contents($dir . '/rescue/code-done', (string)time());
                    @unlink($dir . '/swap-started');
                    \Aktora\Update\CodeSwap::rrmdir($boots);
                    $state['step'] = 'rescue-db';
                    $state['message'] = 'La nuova versione non si avviava: è stato rimesso il codice precedente.';
                    file_put_contents($dir . '/state.json.tmp', (string)json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                    rename($dir . '/state.json.tmp', $dir . '/state.json');
                } else {
                    error_log('Aktora automatic update, way back: could not restore ' . implode(', ', $problems));
                }
            }
            flock($fh, LOCK_UN);
        }
        exit;
    }
    // Otherwise the next units of work: the check on the new code, or the database way back on the old one.
    @mkdir($boots, 0750, true);
    $mark = $boots . '/' . bin2hex(random_bytes(8)) . '.boot';
    @touch($mark);
    try {
        require $root . '/vendor/autoload.php';
        $app = new \Aktora\Core\App(\Aktora\Core\App::loadConfig($root) ?? [], $root);
        // As many units as this code can do (the check, then the cleanup); work() asks the site for a fresh
        // request itself when the next unit needs the other code.
        $app->autoUpdater()->work(6);
        @unlink($mark);
    } catch (\Throwable $e) {
        error_log('Aktora automatic update: ' . $e->getMessage());
    }
    exit;
})();

// Everything lives inside a closure: no App/config object is ever reachable through $GLOBALS (plugins can read it).
(static function (): void {
    $root = dirname(__DIR__);
    require $root . '/vendor/autoload.php';

    error_reporting(E_ALL);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('expose_php', '0');
    ini_set('zend.exception_ignore_args', '1');
    header_remove('X-Powered-By');

    $config = \Aktora\Core\App::loadConfig($root) ?? [];
    if (!empty($config['debug'])) {
        ini_set('display_errors', '1');
    }

    (new \Aktora\Core\App($config, $root))->run();
})();
