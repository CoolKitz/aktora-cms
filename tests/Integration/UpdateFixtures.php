<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Update\Signing;
use Aktora\Update\UpdateClient;
use Aktora\Update\Updater;

/** A stand-in installation, signed lists and a fake update server for the update tests (never the real project). */
trait UpdateFixtures
{
    protected string $secret;
    protected string $public;
    protected string $site;
    /** @var array<string,string> what the fake update server answers, by path */
    protected array $server = [];
    protected string $running = '1.0.0';

    protected function setUpUpdate(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->public = base64_encode(sodium_crypto_sign_publickey($pair));
        $this->site = $this->tmp . '/site';
        $this->makeSite($this->site, '1.0.0', 'old');
        $this->app->settings()->set('update_key', $this->app->crypto()->encrypt('k3y-of-this-site-0123456789'));
    }

    // ---- helpers --------------------------------------------------------------------------------------------

    protected function makeSite(string $dir, string $version, string $mark): void
    {
        $repo = dirname(__DIR__, 2);
        foreach (['bin', 'src/Core', 'templates', 'vendor', 'public/assets', 'migrations', 'config'] as $d) {
            @mkdir("$dir/$d", 0755, true);
        }
        file_put_contents("$dir/src/Core/App.php", "<?php // $mark\nfinal class App\n{\n    public const VERSION = '$version';\n}\n");
        file_put_contents("$dir/vendor/autoload.php", "<?php // $mark\nrequire " . var_export($repo . '/vendor/autoload.php', true) . ";\n");
        file_put_contents("$dir/public/index.php", "<?php // $mark\n");
        file_put_contents("$dir/public/.htaccess", "# $mark\n");
        file_put_contents("$dir/public/assets/admin.css", "/* $mark */\n");
        file_put_contents("$dir/templates/x.php", $mark);
        file_put_contents("$dir/bin/aktora", $mark);
        file_put_contents("$dir/.htaccess", "# $mark\n");
        file_put_contents("$dir/composer.json", '{}');
        foreach (glob($repo . '/migrations/*.php') ?: [] as $m) {
            copy($m, "$dir/migrations/" . basename($m));
        }
    }

    protected function zipOf(string $version, ?\Closure $tweak = null): string
    {
        $src = $this->tmp . '/build-' . $version;
        $this->makeSite($src, $version, 'new');
        file_put_contents("$src/src/Core/Added.php", 'added in ' . $version);
        file_put_contents("$src/migrations/999_update_test.php", "<?php return static function (\\Aktora\\Core\\Database \$db): void { \$db->exec('CREATE TABLE {zz_update_test} (id INTEGER)'); };");
        \Aktora\Update\CodeSwap::rrmdir("$src/config");
        $zipPath = $this->tmp . "/aktora-$version.zip";
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $zip->addFile($f->getPathname(), substr($f->getPathname(), strlen($src) + 1));
        }
        if ($tweak) {
            $tweak($zip);
        }
        $zip->close();
        return $zipPath;
    }

    /** @param list<array<string,mixed>> $versions */
    protected function signedList(array $versions, string $channel = 'stable', ?int $generated = null, ?int $expires = null): string
    {
        $payload = (string)json_encode(['format' => 1, 'channel' => $channel, 'generated' => $generated ?? time(), 'expires' => $expires ?? time() + 86400, 'versions' => $versions]);
        return (string)json_encode(['payload' => $payload, 'signature' => Signing::sign($payload, $this->secret)]);
    }

    protected function publish(string $zipPath, string $version): void
    {
        $this->server['/v1/manifest?channel=stable'] = $this->signedList([
            ['version' => $version, 'sha256' => hash_file('sha256', $zipPath), 'size' => filesize($zipPath), 'php_min' => '8.2', 'notes' => 'Novità', 'released' => '2026-11-26'],
        ]);
        $this->server['/v1/package?version=' . $version] = (string)file_get_contents($zipPath);
    }

    protected function updater(): Updater
    {
        $transport = function (string $url, array $headers, ?string $saveTo, int $max): array {
            $this->assertContains('X-Aktora-Key: k3y-of-this-site-0123456789', $headers);
            $path = substr($url, strlen('https://updates.test'));
            if (!isset($this->server[$path])) {
                return ['status' => 404, 'body' => ''];
            }
            $body = $this->server[$path];
            if ($saveTo !== null) {
                file_put_contents($saveTo, $body);
                return ['status' => 200, 'body' => ''];
            }
            return ['status' => 200, 'body' => $body];
        };
        $client = new UpdateClient('https://updates.test', 'k3y-of-this-site-0123456789', $this->running, \Closure::fromCallable($transport));
        return new Updater($this->app, $this->site, $client, fn(): string => $this->running, [$this->public]);
    }

    /** Runs the rescue script as Apache would, in its own PHP process. @return array<string,mixed> */
    protected function rescue(array $rescue, string $phase): array
    {
        $file = $this->site . '/public/' . basename((string)parse_url($rescue['url'], PHP_URL_PATH));
        $this->assertFileExists($file);
        $prepend = $this->tmp . '/prepend.php';
        file_put_contents($prepend, '<?php $_SERVER["REQUEST_METHOD"] = "POST"; $_POST = ["secret" => getenv("RS"), "phase" => getenv("RP")];');
        $out = shell_exec('RS=' . escapeshellarg($rescue['secret']) . ' RP=' . escapeshellarg($phase) . ' ' . escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($prepend) . ' ' . escapeshellarg($file) . ' 2>/dev/null');
        $data = json_decode((string)$out, true);
        $this->assertIsArray($data, 'rescue output: ' . $out);
        return $data;
    }

}
