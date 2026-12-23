<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
// Publishing Aktora updates, on the publisher's computer only (never part of a package).
//
//   php tools/release.php keygen                      signing key in ~/.config/aktora/signing.key (once; keep a copy)
//   php tools/release.php publish preview "Novità…"   builds the package of HEAD and lists it in the channel
//   php tools/release.php build                       builds the package of HEAD only: no signature, no list (CI)
//   php tools/release.php promote 0.33.0              lists a preview version in the stable channel too
//   php tools/release.php refresh                     signs both lists again (they expire after 180 days)
//   php tools/release.php withdraw 0.33.5             takes a version off both lists (sites that have it keep it)
//   (site keys: from the Hub, Sistema → Siti collegati; keys.json lives on the server since 0.36.0)
//   php tools/release.php hub:secret                  new secret of the modalità Hub (hub.json + the line for config.php)
//
// Output (AKTORA_UPDATES_DIR, default build/updates in this folder, ignored by git): www/ for the folder of the update server's domain,
// aktora-updates-data/ next to that folder (outside what the web server publishes).
declare(strict_types=1);

use Aktora\Update\Manifest;
use Aktora\Update\Package;
use Aktora\Update\Signing;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

const EXPIRY_DAYS = 180;
const KEEP_VERSIONS = 15;

$home = (string)getenv('HOME');
$keyFile = $home . '/.config/aktora/signing.key';
$out = (string)(getenv('AKTORA_UPDATES_DIR') ?: $root . '/build/updates');
$args = array_slice($argv, 1);
$cmd = array_shift($args) ?? 'help';

function fail(string $m): never
{
    fwrite(STDERR, "Errore: $m\n");
    exit(1);
}

function secretKey(string $keyFile): string
{
    $raw = is_file($keyFile) ? base64_decode(trim((string)file_get_contents($keyFile)), true) : false;
    if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        fail("chiave di firma mancante: php tools/release.php keygen");
    }
    return $raw;
}

/** @return array<string,mixed> */
function readList(string $out, string $channel, string $publicKey): array
{
    $file = "$out/aktora-updates-data/manifest-$channel.json";
    if (!is_file($file)) {
        return ['format' => 1, 'channel' => $channel, 'generated' => 0, 'expires' => 0, 'versions' => []];
    }
    $outer = json_decode((string)file_get_contents($file), true);
    if (!is_array($outer) || !Signing::verify((string)($outer['payload'] ?? ''), (string)($outer['signature'] ?? ''), [$publicKey])) {
        fail("$file non è firmato con questa chiave");
    }
    return (array)json_decode((string)$outer['payload'], true);
}

/** @param array<string,mixed> $list */
function writeList(string $out, string $channel, array $list, string $secret): void
{
    $versions = (array)$list['versions'];
    usort($versions, static fn(array $a, array $b): int => version_compare($b['version'], $a['version']));
    $list['versions'] = array_slice($versions, 0, KEEP_VERSIONS);
    $list['format'] = 1;
    $list['channel'] = $channel;
    $list['generated'] = max(time(), (int)($list['generated'] ?? 0) + 1);
    $list['expires'] = time() + EXPIRY_DAYS * 86400;
    $payload = (string)json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    @mkdir("$out/aktora-updates-data", 0700, true);
    file_put_contents("$out/aktora-updates-data/manifest-$channel.json", (string)json_encode(['payload' => $payload, 'signature' => Signing::sign($payload, $secret)], JSON_UNESCAPED_SLASHES));
    // A check that the result reads back as the sites will read it.
    Manifest::parse((string)file_get_contents("$out/aktora-updates-data/manifest-$channel.json"), [base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret))], $channel, time());
}

/** www/ goes to the folder of the update server's domain; aktora-updates-data/ next to it (or inside it as data/). */
function serverFiles(string $root, string $out): void
{
    @mkdir("$out/aktora-updates-data/packages", 0700, true);
    @mkdir("$out/www", 0755, true);
    copy("$root/update-server/index.php", "$out/www/index.php");
    copy("$root/update-server/.htaccess", "$out/www/.htaccess");
    copy("$root/update-server/data.htaccess", "$out/aktora-updates-data/.htaccess");
}

function run(string $command): void
{
    passthru($command, $code);
    if ($code !== 0) {
        fail("comando non riuscito: $command");
    }
}

/** Builds aktora-<version>.zip from HEAD: the code, the production vendor folder, nothing else. */
function build(string $root, string $out, string $version): string
{
    $zipPath = "$out/aktora-updates-data/packages/aktora-$version.zip";
    @mkdir(dirname($zipPath), 0700, true);
    $tmp = sys_get_temp_dir() . '/aktora-build-' . bin2hex(random_bytes(4));
    mkdir($tmp, 0700, true);
    run('cd ' . escapeshellarg($root) . ' && git archive HEAD bin migrations public src templates composer.json composer.lock .htaccess THIRD-PARTY-NOTICES.md | tar -x -C ' . escapeshellarg($tmp));
    run('cd ' . escapeshellarg($tmp) . ' && composer install --no-dev --optimize-autoloader --no-interaction -q');
    // Package items are folders every version accepts: the notices travel inside public/assets.
    rename("$tmp/THIRD-PARTY-NOTICES.md", $tmp . '/' . Package::NOTICES);
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        /** @var SplFileInfo $f */
        $rel = substr($f->getPathname(), strlen($tmp) + 1);
        if ($f->isLink()) {
            fwrite(STDERR, "Saltato (collegamento simbolico): $rel\n");
            continue;
        }
        if (!Package::allowedPath($rel)) {
            fail("file fuori dalle cartelle ammesse: $rel");
        }
        $files[] = $rel;
    }
    sort($files);
    // Repeatable build: every file carries the time of the commit, not the time of the build, so two builds of
    // the same commit (with the same Composer and libzip) give the same zip, byte for byte.
    $time = (int)trim((string)shell_exec('cd ' . escapeshellarg($root) . ' && git log -1 --format=%ct HEAD'));
    if ($time <= 0) {
        fail('ora del commit non leggibile');
    }
    @unlink($zipPath);
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL);
    foreach ($files as $rel) {
        $zip->addFile("$tmp/$rel", $rel);
        $zip->setExternalAttributesName($rel, ZipArchive::OPSYS_UNIX, 0100644 << 16);
        $zip->setMtimeName($rel, $time);
    }
    $zip->close();
    run('rm -rf ' . escapeshellarg($tmp));
    Package::check($zipPath, $version);
    try {
        verifyQr($root, $zipPath);
        $apache = apacheFiles($zipPath);
        if ($apache !== []) {
            throw new RuntimeException("nel pacchetto restano file con licenza Apache (incompatibile con GPL-2.0):\n  " . implode("\n  ", $apache));
        }
    } catch (Throwable $e) {
        @unlink($zipPath);
        fail($e->getMessage());
    }
    return $zipPath;
}

/**
 * The package draws a valid QR code: the generator of Aktora (Security\QrCode, the 2FA code of AuthController), run
 * with the code of the package; the code is read back with the QR reader the repository has for its tests.
 */
function verifyQr(string $root, string $zipPath): void
{
    $dir = sys_get_temp_dir() . '/aktora-qr-' . bin2hex(random_bytes(4));
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true || !$zip->extractTo($dir)) {
        throw new RuntimeException('verifica del QR: pacchetto non leggibile');
    }
    $zip->close();
    $text = 'otpauth://totp/Aktora:verifica?secret=JBSWY3DPEHPK3PXP&issuer=Aktora';
    try {
        $draw = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            $svg = (new ReflectionMethod(Aktora\Http\Controllers\AuthController::class, 'qrDataUri'))->invoke(null, $argv[2]);
            if (!str_starts_with($svg, 'data:image/svg+xml;base64,') || !str_contains((string)base64_decode(substr($svg, 26)), '<svg')) { fwrite(STDERR, "SVG non valido\n"); exit(1); }
            $m = Aktora\Security\QrCode::matrix($argv[2]); $q = 4; $s = 6; $n = count($m) + 2 * $q;
            $im = imagecreatetruecolor($n * $s, $n * $s); imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255)); $black = imagecolorallocate($im, 0, 0, 0);
            foreach ($m as $y => $row) { foreach ($row as $x => $on) { if ($on) { imagefilledrectangle($im, ($x + $q) * $s, ($y + $q) * $s, ($x + $q + 1) * $s - 1, ($y + $q + 1) * $s - 1, $black); } } }
            imagepng($im, $argv[1] . '/qr.png');
            PHP;
        $read = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            echo (string)(new chillerlan\QRCode\QRCode())->readFromFile($argv[2] . '/qr.png');
            PHP;
        exec('php -r ' . escapeshellarg($draw) . ' ' . escapeshellarg($dir) . ' ' . escapeshellarg($text) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new RuntimeException("il pacchetto non genera più il QR della verifica in due passaggi:\n" . implode("\n", $out));
        }
        $decoded = shell_exec('php -r ' . escapeshellarg($read) . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($dir) . ' 2>&1');
        if ($decoded !== $text) {
            throw new RuntimeException('il QR generato dal pacchetto non si legge (letto: ' . substr((string)$decoded, 0, 200) . ')');
        }
        echo "QR della verifica in due passaggi: generato dal pacchetto e riletto correttamente.\n";
    } finally {
        run('rm -rf ' . escapeshellarg($dir));
    }
}

/**
 * Files of the package under an Apache licence ("@license Apache-2.0" or the words "Apache License"): not
 * compatible with GPL-2.0, so none may stay.
 * @return list<string>
 */
function apacheFiles(string $zipPath): array
{
    $zip = new ZipArchive();
    $zip->open($zipPath);
    $found = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string)$zip->getNameIndex($i);
        $content = (string)$zip->getFromIndex($i);
        if (str_contains($content, '@license Apache-2.0') || preg_match('/@license\s+Apache-2\.0/', $content) === 1 || str_contains($content, 'Apache License')) {
            $found[] = $name;
        }
    }
    $zip->close();
    return $found;
}

switch ($cmd) {
    case 'keygen':
        if (is_file($keyFile) && !in_array('--force', $args, true)) {
            fail("esiste già $keyFile (con --force ne crei una nuova: i siti accettano solo le chiavi elencate in src/Update/Signing.php)");
        }
        @mkdir(dirname($keyFile), 0700, true);
        $pair = sodium_crypto_sign_keypair();
        file_put_contents($keyFile, base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n");
        chmod($keyFile, 0600);
        echo "Chiave di firma: $keyFile (conservane una copia sicura, per esempio nel gestore di password)\n";
        echo 'Chiave pubblica da mettere in src/Update/Signing.php: ' . base64_encode(sodium_crypto_sign_publickey($pair)) . "\n";
        break;

    case 'pubkey':
        echo base64_encode(sodium_crypto_sign_publickey_from_secretkey(secretKey($keyFile))) . "\n";
        break;

    case 'build':
        // The package of HEAD only, unsigned and listed nowhere: for the releases on GitHub (CI). The update lists
        // are signed on the publisher's computer, with the package built there.
        $version = \Aktora\Core\App::VERSION;
        $zip = build($root, $out, $version);
        echo $zip . "\n" . hash_file('sha256', $zip) . "\n";
        break;

    case 'publish':
        $channel = $args[0] ?? '';
        $notes = trim((string)($args[1] ?? ''));
        if (!in_array($channel, ['preview', 'stable'], true) || $notes === '') {
            fail('uso: php tools/release.php publish preview|stable "Novità della versione"');
        }
        $secret = secretKey($keyFile);
        $public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
        if (!in_array($public, Signing::PUBLIC_KEYS, true)) {
            fail('la chiave pubblica di questa firma non è in src/Update/Signing.php');
        }
        if (trim((string)shell_exec('cd ' . escapeshellarg($root) . ' && git status --porcelain -- src templates public migrations bin composer.json composer.lock')) !== '') {
            fail('ci sono modifiche non salvate in git: il pacchetto si costruisce da HEAD');
        }
        $version = \Aktora\Core\App::VERSION;
        // A version is built once: sites compare what they download with the signed fingerprint of that build.
        foreach (['preview', 'stable'] as $c) {
            foreach ((array)readList($out, $c, $public)['versions'] as $v) {
                if ($v['version'] === $version) {
                    fail("la $version è già pubblicata ($c): alza la versione, oppure ritirala prima con withdraw");
                }
            }
        }
        serverFiles($root, $out);
        $zip = build($root, $out, $version);
        // "listed": when it entered the channel; automatic updates on the stable channel wait 48 hours after it.
        $entry = ['version' => $version, 'sha256' => hash_file('sha256', $zip), 'size' => filesize($zip), 'php_min' => '8.2', 'notes' => $notes, 'released' => date('Y-m-d'), 'listed' => time()];
        foreach ($channel === 'stable' ? ['preview', 'stable'] : ['preview'] as $c) {
            $list = readList($out, $c, $public);
            $list['versions'] = array_values(array_filter((array)$list['versions'], static fn(array $v): bool => $v['version'] !== $version));
            $list['versions'][] = $entry;
            writeList($out, $c, $list, $secret);
        }
        echo "Pubblicata la $version sul canale $channel (" . round($entry['size'] / 1048576, 1) . " MB).\nCarica $out/www nella cartella del dominio degli aggiornamenti e $out/aktora-updates-data accanto (non sovrascrivere seen.json).\n";
        break;

    case 'promote':
        $version = $args[0] ?? '';
        $secret = secretKey($keyFile);
        $public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
        $entry = null;
        foreach ((array)readList($out, 'preview', $public)['versions'] as $v) {
            if ($v['version'] === $version) {
                $entry = $v;
            }
        }
        if ($entry === null) {
            fail("la $version non è nel canale anteprima");
        }
        $list = readList($out, 'stable', $public);
        $list['versions'] = array_values(array_filter((array)$list['versions'], static fn(array $v): bool => $v['version'] !== $version));
        $entry['listed'] = time();
        $list['versions'][] = $entry;
        writeList($out, 'stable', $list, $secret);
        echo "La $version ora è anche sul canale stabile. Carica aktora-updates-data/manifest-stable.json.\n";
        break;

    case 'withdraw':
        $version = $args[0] ?? '';
        $secret = secretKey($keyFile);
        $public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
        $found = false;
        foreach (['preview', 'stable'] as $c) {
            if (!is_file("$out/aktora-updates-data/manifest-$c.json")) {
                continue;
            }
            $list = readList($out, $c, $public);
            $kept = array_values(array_filter((array)$list['versions'], static fn(array $v): bool => $v['version'] !== $version));
            if (count($kept) !== count((array)$list['versions'])) {
                $found = true;
                $list['versions'] = $kept;
                writeList($out, $c, $list, $secret);
            }
        }
        if (!$found) {
            fail("la $version non è in nessun elenco");
        }
        echo "La $version è stata ritirata: i siti che non l'hanno installata non la vedono più. Carica aktora-updates-data/manifest-*.json.\n";
        break;

    case 'refresh':
        $secret = secretKey($keyFile);
        $public = base64_encode(sodium_crypto_sign_publickey_from_secretkey($secret));
        foreach (['preview', 'stable'] as $c) {
            if (is_file("$out/aktora-updates-data/manifest-$c.json")) {
                writeList($out, $c, readList($out, $c, $public), $secret);
            }
        }
        echo "Elenchi firmati di nuovo (validi " . EXPIRY_DAYS . " giorni). Carica aktora-updates-data/manifest-*.json.\n";
        break;

    case 'key:add':
    case 'key:disable':
    case 'key:enable':
    case 'key:list':
        // Since 0.36.0 the server's keys.json is the only copy (the Hub writes it): uploading a local one would
        // delete the keys made since.
        fail("le chiavi dei siti ora si gestiscono dall'Hub (Sistema → Siti collegati): non caricare più keys.json sul server");
        // no break: fail() ends the script

    case 'hub:secret':
        // The Hub signs its requests with this secret; the server keeps it in hub.json, outside the published folder.
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $file = "$out/aktora-updates-data/hub.json";
        serverFiles($root, $out);
        file_put_contents($file, (string)json_encode(['secret' => $secret, 'created' => date('Y-m-d')], JSON_PRETTY_PRINT));
        chmod($file, 0600);
        echo "Segreto dell'Hub (lo vedi solo ora). Nel config/config.php dell'Aktora che fa da Hub:\n\n"
            . "    'hub' => ['secret' => '$secret'],\n\n"
            . "Poi carica aktora-updates-data/hub.json e www/index.php sul server degli aggiornamenti.\n"
            . "Un segreto nuovo sostituisce il vecchio: l'Hub smette di funzionare finché non cambi anche config.php.\n";
        break;

    default:
        echo "Vedi l'inizio di tools/release.php per i comandi.\n";
}
