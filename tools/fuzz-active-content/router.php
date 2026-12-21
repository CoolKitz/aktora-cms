<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

// Local server of the differential fuzzing (see gen.php): /c/<n>.html a rendered case, /b?from=&to= a batch page with
// one iframe per case, /js/<n> records that the payload of case <n> ran. Only for 127.0.0.1, never a real site.
//   AKTORA_FUZZ_DIR=<out dir> PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:9470 tools/fuzz-active-content/router.php

$dir = (string)getenv('AKTORA_FUZZ_DIR');
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
header('Access-Control-Allow-Origin: *');
header('Cache-Control: no-store');

if (preg_match('#^/js/(\d+)$#', $path, $m) === 1) {
    file_put_contents($dir . '/hits.log', $m[1] . "\n", FILE_APPEND | LOCK_EX);
    http_response_code(204);
    return true;
}
if (preg_match('#^/c/(\d+)\.html$#', $path, $m) === 1 && is_file($dir . '/c/' . $m[1] . '.html')) {
    header('Content-Type: text/html; charset=utf-8');
    readfile($dir . '/c/' . $m[1] . '.html');
    return true;
}
if (str_starts_with($path, '/media/')) {
    // Any media address is a real image, so that onload fires as on the site.
    header('Content-Type: image/gif');
    echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    return true;
}
if ($path === '/b') {
    header('Content-Type: text/html; charset=utf-8');
    $from = (int)($_GET['from'] ?? 1);
    $to = (int)($_GET['to'] ?? $from);
    echo "<!DOCTYPE html><html><head><meta charset=utf-8><title>b</title></head><body>";
    $ids = isset($_GET['ids']) ? array_map('intval', explode(',', (string)$_GET['ids'])) : range($from, $to);
    foreach ($ids as $n) {
        if ($n > 0) {
            echo '<iframe id="f' . $n . '" src="/c/' . $n . '.html" width="300" height="150"></iframe>';
        }
    }
    echo '</body></html>';
    return true;
}
http_response_code(404);
return true;
