<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\App;
use Aktora\Forms\Mailer;
use Aktora\Tests\AppTestCase;
use Aktora\Update\Hub;
use Aktora\Update\UpdateClient;
use Aktora\Update\Updater;
use Aktora\Users\Roles;

/**
 * Modalità Hub: the sites' reports and the Hub's signed requests, against the real update server script
 * (update-server/index.php under `php -S`, with data of its own in a temporary folder).
 */
final class HubTest extends AppTestCase
{
    use UpdateFixtures;

    private const SECRET = 'hub-secret-for-the-tests-0123456789abcdefABCDEF';
    private const KEY_A = 'site-a-key-0123456789abcdef';
    private const KEY_B = 'site-b-key-0123456789abcdef';
    private const KEY_C = 'site-c-key-0123456789abcdef';

    private static string $root = '';
    private static int $port = 0;
    /** @var resource|null */
    private static $proc = null;

    /** @var list<array{to:string, subject:string, body:string}> */
    private array $mails = [];

    public static function setUpBeforeClass(): void
    {
        self::$root = sys_get_temp_dir() . '/aktora-hubsrv-' . bin2hex(random_bytes(5));
        mkdir(self::$root . '/www', 0755, true);
        mkdir(self::$root . '/aktora-updates-data/packages', 0700, true);
        copy(dirname(__DIR__, 2) . '/update-server/index.php', self::$root . '/www/index.php');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int)substr(strrchr((string)stream_socket_get_name($probe, false), ':') ?: ':0', 1);
        fclose($probe);
        $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$root . '/www/index.php'], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, self::$root . '/www');
        self::$proc = $proc === false ? null : $proc;
        for ($i = 0; $i < 100; $i++) {
            $s = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.1);
            if ($s !== false) {
                fclose($s);
                return;
            }
            usleep(50000);
        }
        self::fail('the update server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$proc !== null) {
            proc_terminate(self::$proc);
            proc_close(self::$proc);
        }
        if (self::$root !== '' && str_starts_with(self::$root, sys_get_temp_dir())) {
            exec('rm -rf ' . escapeshellarg(self::$root));
        }
    }

    protected function config(): array
    {
        return parent::config() + ['hub' => ['secret' => self::SECRET, 'server' => 'http://127.0.0.1:' . self::$port]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUpdate();
        $data = self::$root . '/aktora-updates-data';
        foreach (glob("$data/*.{json,lock,bak,tmp}", GLOB_BRACE) ?: [] as $f) {
            @unlink($f);
        }
        $key = static fn(string $id, string $name, string $k, bool $active, bool $preview): array => ['id' => $id, 'name' => $name, 'hash' => hash('sha256', $k), 'active' => $active, 'preview' => $preview, 'created' => '2026-11-28'];
        file_put_contents("$data/keys.json", (string)json_encode(['keys' => [
            $key('sito-a', 'Sito A', self::KEY_A, true, true),
            $key('sito-b', 'Sito <b>B</b>', self::KEY_B, true, false),
            $key('sito-c', 'Sito C', self::KEY_C, false, false),
        ]]));
        $v = static fn(string $version): array => ['version' => $version, 'sha256' => str_repeat('0', 64), 'size' => 1, 'php_min' => '8.2', 'notes' => 'x', 'released' => '2026-11-28', 'listed' => time()];
        file_put_contents("$data/manifest-stable.json", $this->signedList([$v('1.0.1'), $v('1.0.0')], 'stable'));
        file_put_contents("$data/manifest-preview.json", $this->signedList([$v('1.1.0'), $v('1.0.1')], 'preview'));
        $this->hubOn();
        $this->app->setService('mailer', new Mailer('noreply@example.com', 'Aktora', function (string $to, string $subject, string $body, string $headers): bool {
            $this->mails[] = ['to' => $to, 'subject' => (string)iconv_mime_decode($subject), 'body' => $body];
            return true;
        }));
        $this->app->settings()->set('update_notify', 'address');
        $this->app->settings()->set('update_notify_email', 'mauro@example.com');
    }

    private function hubOn(bool $on = true): void
    {
        $file = self::$root . '/aktora-updates-data/hub.json';
        $on ? file_put_contents($file, (string)json_encode(['secret' => self::SECRET])) : @unlink($file);
    }

    /**
     * @param list<string> $headers
     * @return array{status:int, body:string}
     */
    private function call(string $method, string $path, array $headers = [], ?string $body = null): array
    {
        if ($method === 'POST' && $body === null) {
            $body = '';
        }
        return UpdateClient::curl('http://127.0.0.1:' . self::$port . $path, $headers, null, 1048576, $body);
    }

    /** @return list<string> */
    private function signed(string $method, string $path, ?int $time = null, ?string $nonce = null, string $secret = self::SECRET): array
    {
        $time ??= time();
        $nonce ??= bin2hex(random_bytes(12));
        return ['X-Aktora-Hub-Time: ' . $time, 'X-Aktora-Hub-Nonce: ' . $nonce, 'X-Aktora-Hub-Signature: ' . Hub::sign($secret, $method, $path, $time, $nonce, '')];
    }

    /** @return array<string,mixed> */
    private function stored(string $file): array
    {
        return (array)json_decode((string)@file_get_contents(self::$root . '/aktora-updates-data/' . $file), true);
    }

    private function siteUpdater(string $key = self::KEY_A): Updater
    {
        $client = new UpdateClient('http://127.0.0.1:' . self::$port, $key, '1.0.0');
        return new Updater($this->app, $this->site, $client, fn(): string => '1.0.0', [$this->public]);
    }

    public function testReportsAreCheckedAndKeptOneAMinute(): void
    {
        $report = [
            'version' => '1.0.0', 'php' => '8.4.1', 'db' => 'mysql', 'db_version' => '10.11.6-MariaDB',
            'site_name' => "Il mio\x07 sito", 'site_url' => 'javascript:alert(1)', 'channel' => 'stable', 'auto' => true,
            'window' => '0-6', 'backup_last' => 1764300000, 'cron_last' => -5, 'extra' => 'ignored',
            'last_update' => ['result' => 'failed', 'version' => '1.0.1', 'at' => 1764300000],
        ];
        $r = $this->call('POST', '/v1/report', ['X-Aktora-Key: ' . self::KEY_A], (string)json_encode($report));
        $this->assertSame(200, $r['status'], $r['body']);
        $a = $this->stored('reports.json')['sito-a'] ?? [];
        $this->assertSame('1.0.0', $a['version']);
        $this->assertSame('Il mio  sito', $a['site_name'], 'control characters out');
        $this->assertSame('', $a['site_url'], 'only http(s) addresses');
        $this->assertSame(0, $a['cron_last']);
        $this->assertArrayNotHasKey('extra', $a, 'only known fields');
        $this->assertSame(['result' => 'failed', 'version' => '1.0.1', 'at' => 1764300000], $a['last_update']);

        $this->assertSame(429, $this->call('POST', '/v1/report', ['X-Aktora-Key: ' . self::KEY_A], (string)json_encode($report))['status'], 'one report a minute');
        $this->assertSame(403, $this->call('POST', '/v1/report', ['X-Aktora-Key: ' . self::KEY_C], '{}')['status'], 'disabled key');
        $this->assertSame(403, $this->call('POST', '/v1/report', [], '{}')['status'], 'no key');
        $this->assertSame(400, $this->call('POST', '/v1/report', ['X-Aktora-Key: ' . self::KEY_B], 'not json')['status']);
        $this->assertSame(400, $this->call('POST', '/v1/report', ['X-Aktora-Key: ' . self::KEY_B], '{"site_name":"' . str_repeat('x', 9000) . '"}')['status'], 'at most 8 KB');
        $this->assertSame(404, $this->call('GET', '/v1/report', ['X-Aktora-Key: ' . self::KEY_B])['status'], 'reports only by POST');
        $this->assertArrayNotHasKey('sito-b', $this->stored('reports.json'), 'a site writes only its own report');
    }

    public function testHubRequestsAreSignedAndUsedOnce(): void
    {
        $this->hubOn(false);
        $this->assertSame(404, $this->call('GET', '/v1/hub/sites', $this->signed('GET', '/v1/hub/sites'))['status'], 'no hub.json: no Hub');
        $this->hubOn();
        $this->assertSame(401, $this->call('GET', '/v1/hub/sites')['status'], 'unsigned');
        $this->assertSame(401, $this->call('GET', '/v1/hub/sites', $this->signed('GET', '/v1/hub/sites', null, null, str_repeat('x', 40)))['status'], 'another secret');
        $this->assertSame(401, $this->call('GET', '/v1/hub/sites', $this->signed('GET', '/v1/hub/sites', time() - 400))['status'], 'too old');
        $this->assertSame(401, $this->call('GET', '/v1/hub/sites', $this->signed('GET', '/v1/hub/other'))['status'], 'signed for another address');
        $this->assertSame(401, $this->call('GET', '/v1/hub/sites', ['X-Aktora-Key: ' . self::KEY_A])['status'], 'a site key is not the Hub');

        $headers = $this->signed('GET', '/v1/hub/sites', null, 'nonce-used-only-once-123');
        $r = $this->call('GET', '/v1/hub/sites', $headers);
        $this->assertSame(200, $r['status'], $r['body']);
        $data = json_decode($r['body'], true);
        $this->assertSame(['stable' => '1.0.1', 'preview' => '1.1.0'], $data['latest']);
        $this->assertSame(['sito-a', 'sito-b', 'sito-c'], array_column($data['sites'], 'id'));
        $this->assertStringNotContainsString(hash('sha256', self::KEY_A), $r['body'], 'never the key hashes');
        $this->assertStringNotContainsString('"hash"', $r['body']);
        $this->assertSame(401, $this->call('GET', '/v1/hub/sites', $headers)['status'], 'the same request twice');

        // Fixed (informative, 0.61): a request signed 300 s ahead (Hub clock ahead) and used at once stays valid
        // until t+300 included, so its nonce must be kept past t+300 (it was kept until exactly t+300 and dropped
        // in that very second, when the same request was valid again).
        $t = time() + 300;
        $this->assertSame(200, $this->call('GET', '/v1/hub/sites', $this->signed('GET', '/v1/hub/sites', $t, 'nonce-at-the-edge-of-time'))['status']);
        $this->assertGreaterThan($t + 300, $this->stored('hub-nonces.json')['nonce-at-the-edge-of-time'] ?? 0);
    }

    public function testFromTheSiteToTheHub(): void
    {
        $this->app->settings()->set('update_channel', 'preview');
        $this->app->settings()->set('site_url', 'https://sito-a.example');
        $this->app->settings()->set('backup_last', '1764300000');
        $this->app->audit()->record(null, 'update.failed', 'aktora', '1.1.0', 'system', 'aktora', []);
        $check = $this->siteUpdater()->check();
        $this->assertSame('', $check['error']);
        $this->assertSame('1.0.0', $this->stored('seen.json')['sito-a']['version'] ?? null);
        $report = $this->stored('reports.json')['sito-a'] ?? [];
        $this->assertSame(['1.0.0', 'preview', 'https://sito-a.example', 1764300000], [$report['version'], $report['channel'], $report['site_url'], $report['backup_last']]);
        $this->assertSame('failed', $report['last_update']['result'] ?? null);

        $hub = $this->app->hub();
        $o = $hub->overview(true);
        $this->assertSame('', $o['error']);
        $byId = array_column($o['sites'], null, 'id');
        $now = time();
        $a = $hub->status($byId['sito-a'], $o['latest'], $now);
        $this->assertSame(['err', 'Aggiornamento non riuscito', '1.0.0', '1.1.0'], [$a['level'], $a['label'], $a['version'], $a['newest']], 'behind after a failed update');
        $this->assertSame(['err', 'Mai collegato'], array_slice(array_values($hub->status($byId['sito-b'], $o['latest'], $now)), 0, 2));
        $this->assertSame('off', $hub->status($byId['sito-c'], $o['latest'], $now)['level']);

        // A later good update: only behind.
        @unlink(self::$root . '/aktora-updates-data/reports.json');
        $this->app->audit()->record(null, 'update.completed', 'aktora', '1.0.0', 'system', 'aktora', []);
        $this->siteUpdater()->check();
        $o = $hub->overview(true);
        $a = $hub->status(array_column($o['sites'], null, 'id')['sito-a'], $o['latest'], $now);
        $this->assertSame(['warn', 'Da aggiornare alla 1.1.0'], [$a['level'], $a['label']]);

        // Five minutes from the cache; when the server is gone, the last list with the reason.
        $this->hubOn(false);
        $this->assertSame('', $hub->overview()['error'], 'from the cache');
        $o = $hub->overview(true);
        $this->assertStringContainsString('non ha questa funzione dell\'Hub', $o['error']);
        $this->assertCount(3, $o['sites'], 'the last good list');
    }

    public function testStatusRules(): void
    {
        $hub = $this->app->hub();
        $now = 2000000000;
        $latest = ['stable' => '1.2.0', 'preview' => '1.3.0'];
        $site = static fn(array $report, int $seen = 0, bool $active = true): array => ['id' => 'x', 'name' => 'X', 'active' => $active, 'preview' => false, 'seen_version' => '', 'seen_at' => $seen, 'report' => $report + ['received' => $now - 3600, 'version' => '1.2.0', 'channel' => 'stable', 'last_update' => null]];
        $this->assertSame('ok', $hub->status($site([]), $latest, $now)['level']);
        $this->assertSame('Nessun contatto da 3 giorni', $hub->status($site(['received' => $now - 3 * 86400 - 60]), $latest, $now)['label']);
        $this->assertSame('ok', $hub->status($site(['received' => $now - 3 * 86400], $now - 600), $latest, $now)['level'], 'a recent call for the list counts as contact');
        $this->assertSame('Tornato alla 1.1.0', $hub->status($site(['version' => '1.1.0', 'last_update' => ['result' => 'rolledback', 'version' => '1.1.0', 'at' => 1]]), $latest, $now)['label']);
        $this->assertSame('ok', $hub->status($site(['last_update' => ['result' => 'failed', 'version' => '1.2.0', 'at' => 1]]), $latest, $now)['level'], 'a failure no longer matters once up to date');
        $this->assertSame('Da aggiornare alla 1.3.0', $hub->status($site(['channel' => 'preview']), $latest, $now)['label'], 'the newest of its own channel');
        $this->assertSame('Versione sconosciuta', $hub->status($site(['version' => '']), $latest, $now)['label']);
        // Updated after the last report: the version read with the list, later, wins.
        $after = $site(['version' => '1.1.0', 'received' => $now - 600]);
        $after['seen_version'] = '1.2.0';
        $after['seen_at'] = $now - 60;
        $this->assertSame(['ok', '1.2.0'], [$hub->status($after, $latest, $now)['level'], $hub->status($after, $latest, $now)['version']]);
        $after['seen_at'] = $now - 900;
        $this->assertSame('1.1.0', $hub->status($after, $latest, $now)['version'], 'and the report when it is the newer');
        $this->assertSame('off', $hub->status($site([], 0, false), $latest, $now)['level']);
        $this->assertSame('Mai collegato', $hub->status($site(['received' => PHP_INT_MAX], PHP_INT_MAX), $latest, $now)['label'], 'times in the future are unknown');
    }

    public function testDailyEmailOnlyWithProblems(): void
    {
        file_put_contents(self::$root . '/aktora-updates-data/reports.json', (string)json_encode(['sito-a' => ['received' => time(), 'version' => '1.1.0', 'channel' => 'preview']]));
        $this->assertSame(1, $this->app->hub()->dailyDigest(), 'sito-b never called');
        $this->assertCount(1, $this->mails);
        $this->assertSame('mauro@example.com', $this->mails[0]['to']);
        $this->assertStringContainsString('Hub: 1 problema', $this->mails[0]['subject']);
        $this->assertStringContainsString('Sito <b>B</b> (sito-b): Mai collegato', $this->mails[0]['body']);
        $this->assertStringNotContainsString('sito-c', $this->mails[0]['body'], 'a disabled key is not a problem');

        // Everybody fine: no email.
        file_put_contents(self::$root . '/aktora-updates-data/keys.json', (string)json_encode(['keys' => [['id' => 'sito-a', 'name' => 'Sito A', 'hash' => hash('sha256', self::KEY_A), 'active' => true, 'preview' => false]]]));
        file_put_contents(self::$root . '/aktora-updates-data/reports.json', (string)json_encode(['sito-a' => ['received' => time(), 'version' => '1.0.1', 'channel' => 'stable']]));
        $this->assertSame(0, $this->app->hub()->dailyDigest());
        $this->assertCount(1, $this->mails);
    }

    public function testServerKeepsReportsPlainAndSignaturesExact(): void
    {
        $r = $this->call('POST', '/v1/report', ['X-Aktora-Key: ' . self::KEY_A], (string)json_encode(['site_name' => 'Rossi <img src=x onerror=alert(1)> & "figli"', 'db_version' => '</script>10.11', 'php' => ['8.4'], 'window' => ['0-6'], 'site_url' => 'https://a.example/"x']));
        $this->assertSame(200, $r['status'], $r['body']);
        $a = $this->stored('reports.json')['sito-a'];
        $this->assertSame(['Rossi img src=x onerror=alert(1)  figli', '/script10.11', '', '', ''], [$a['site_name'], $a['db_version'], $a['php'], $a['window'], $a['site_url']], 'no HTML characters, wrong types and odd addresses dropped');
        $this->assertSame(400, $this->call('POST', '/v1/report', ['X-Aktora-Key: ' . self::KEY_B], '[1,2,3]')['status'], 'an object, not a list');

        $this->assertSame(401, $this->call('GET', '/v1/hub/sites?x=1', $this->signed('GET', '/v1/hub/sites?x=1'))['status'], 'no query');
        $this->assertSame(401, $this->call('GET', '/v1/x/v1/hub/sites', $this->signed('GET', '/v1/x/v1/hub/sites'))['status'], 'one /v1/ only');
        $this->assertSame(200, $this->call('GET', '/updates/v1/hub/sites', $this->signed('GET', '/v1/hub/sites'))['status'], 'a server under a prefix still works');

        // A full list of nonces never locks the Hub out: the oldest go.
        $nonces = [];
        for ($i = 0; $i < 20000; $i++) {
            $nonces['n' . $i . '-padding-1234567'] = time() + 300 + $i;
        }
        file_put_contents(self::$root . '/aktora-updates-data/hub-nonces.json', (string)json_encode($nonces));
        $this->assertSame(200, $this->call('GET', '/v1/hub/sites', $this->signed('GET', '/v1/hub/sites'))['status']);
        $kept = $this->stored('hub-nonces.json');
        $this->assertCount(20000, $kept);
        $this->assertArrayNotHasKey('n0-padding-1234567', $kept, 'the oldest went');
    }

    public function testSiteReportIsShortAndCanBeTurnedOff(): void
    {
        $this->app->settings()->set('update_channel', 'preview');
        $this->app->audit()->record(null, 'update.rollback', 'aktora', '1.0.0', 'system', 'aktora', []);
        $report = $this->siteUpdater()->report();
        $this->assertSame(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $report['php'], 'PHP without its last number');
        $this->assertNull($report['last_update'], 'a way back only counts once it is finished');
        $this->app->audit()->record(null, 'update.rolledback', 'aktora', '1.0.0', 'system', 'aktora', []);
        $this->assertSame('rolledback', $this->siteUpdater()->report()['last_update']['result'] ?? null);

        $this->app->settings()->set('update_report', '0');
        $this->assertSame('', $this->siteUpdater()->check()['error']);
        $this->assertArrayHasKey('sito-a', $this->stored('seen.json'), 'the list is still read');
        $this->assertArrayNotHasKey('sito-a', $this->stored('reports.json'), 'no report when turned off');

        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        $this->app->settings()->set('update_check', (string)json_encode(['checked' => time(), 'newest' => null, 'patch' => null, 'notes' => [], 'error' => '']));
        $this->assertStringContainsString('Manda lo stato del sito', $this->get('/admin/updates')->body());
        $this->post('/admin/updates/settings', ['update_channel' => 'preview', 'update_report' => '1']);
        $this->assertSame('1', $this->app->settings()->get('update_report'));
    }

    public function testFutureDatesFailuresAndLongLists(): void
    {
        $now = time();
        $calls = 0;
        $answer = ['status' => 200, 'body' => ''];
        $transport = function (string $url, array $headers) use (&$calls, &$answer): array {
            $calls++;
            return $answer;
        };
        $hub = new Hub($this->app, \Closure::fromCallable($transport), fn(): int => $now);
        $site = static fn(string $id, array $extra = []): array => ['id' => $id, 'name' => $id, 'active' => true, 'preview' => false, 'seen' => ['version' => '1.0.1', 'at' => '9999-12-31T23:59:59+00:00'], 'report' => $extra + ['received' => PHP_INT_MAX, 'version' => '1.0.1', 'channel' => 'stable']];
        $answer['body'] = (string)json_encode(['latest' => ['stable' => '1.0.1'], 'sites' => [$site('futuro')]]);
        $o = $hub->overview(true);
        $this->assertSame([0, 0], [$o['sites'][0]['seen_at'], $o['sites'][0]['report']['received']], 'dates in the future are unknown');
        $this->assertSame('Mai collegato', $hub->status($o['sites'][0], $o['latest'], $now)['label'], 'so a silent site cannot look alive');

        // A cache from a clock that was ahead is stale at once.
        $file = $this->tmp . '/storage/cache/hub-sites.json';
        $c = json_decode((string)file_get_contents($file), true);
        $c['fetched'] = $now + 86400;
        file_put_contents($file, (string)json_encode($c));
        $this->assertTrue($hub->cached()['stale']);
        $hub->overview();
        $this->assertGreaterThan(0, $hub->cached()['fetched'], 'read again');

        // A failed read: the last good list, and the server left alone for five minutes.
        $answer = ['status' => 0, 'body' => ''];
        $calls = 0;
        $o = $hub->overview(true);
        $this->assertSame([1, 'Server degli aggiornamenti non raggiungibile.', 'futuro'], [$calls, $o['error'], $o['sites'][0]['id'] ?? null]);
        $this->assertFalse($hub->cached()['stale']);
        $hub->overview();
        $this->assertSame(1, $calls, 'no new try for five minutes');
        $this->assertSame('Server degli aggiornamenti non raggiungibile.', $hub->cached()['error'], 'the page says why');
        $hub->overview(true);
        $this->assertSame(2, $calls, 'unless asked');

        // The daily email lists fifty problems at most.
        $many = [];
        for ($i = 0; $i < 60; $i++) {
            $many[] = ['id' => 'sito-' . $i, 'name' => 'Sito ' . $i, 'active' => true, 'preview' => false];
        }
        $answer = ['status' => 200, 'body' => (string)json_encode(['latest' => ['stable' => '1.0.1'], 'sites' => $many])];
        $this->assertSame(60, $hub->dailyDigest());
        $body = end($this->mails)['body'];
        $this->assertSame(50, substr_count($body, 'Mai collegato'));
        $this->assertStringContainsString('… e altri 10 nella pagina Siti collegati.', $body);
    }

    /** A signed POST of an action to the server, as the Hub does it. @param array<string,mixed> $payload @return array{status:int, body:string} */
    private function action(array $payload): array
    {
        $body = (string)json_encode($payload);
        $time = time();
        $nonce = bin2hex(random_bytes(12));
        return $this->call('POST', '/v1/hub/action', ['X-Aktora-Hub-Time: ' . $time, 'X-Aktora-Hub-Nonce: ' . $nonce, 'X-Aktora-Hub-Signature: ' . Hub::sign(self::SECRET, 'POST', '/v1/hub/action', $time, $nonce, $body)], $body);
    }

    public function testHubActionsOnTheServer(): void
    {
        $hash = hash('sha256', 'site-d-key-0123456789abcdef');
        $this->assertSame(200, $this->action(['action' => 'create_key', 'id' => 'sito-d', 'name' => 'Sito <D>', 'domain' => 'sitod.it', 'preview' => false, 'hash' => $hash])['status']);
        $keys = array_column($this->stored('keys.json')['keys'], null, 'id');
        $this->assertSame(['Sito D', $hash, true, false, 'sitod.it', false], [$keys['sito-d']['name'], $keys['sito-d']['hash'], $keys['sito-d']['active'], $keys['sito-d']['preview'], $keys['sito-d']['domain'], $keys['sito-d']['hold']]);
        $this->assertSame(400, $this->action(['action' => 'create_key', 'id' => 'sito-d', 'name' => 'Altro', 'domain' => '', 'hash' => str_repeat('a', 64)])['status'], 'the same id twice');
        $this->assertSame(400, $this->action(['action' => 'create_key', 'id' => 'sito-e', 'name' => 'E', 'domain' => '', 'hash' => $hash])['status'], 'the same key twice');
        $this->assertSame(400, $this->action(['action' => 'create_key', 'id' => 'sito-e', 'name' => 'E', 'domain' => 'javascript:alert(1)', 'hash' => str_repeat('b', 64)])['status'], 'a domain only');
        $this->assertSame(400, $this->action(['action' => 'create_key', 'id' => 'Sito E', 'name' => 'E', 'domain' => '', 'hash' => str_repeat('b', 64)])['status']);
        $this->assertSame(200, $this->call('GET', '/v1/manifest?channel=stable', ['X-Aktora-Key: site-d-key-0123456789abcdef'])['status'], 'the new key works at once');

        $this->assertSame(200, $this->action(['action' => 'edit_key', 'id' => 'sito-d', 'name' => 'Sito D srl', 'domain' => 'sito-d.com', 'preview' => true])['status']);
        $this->assertSame(400, $this->action(['action' => 'edit_key', 'id' => 'nessuno', 'name' => 'X', 'domain' => ''])['status'], 'unknown site');
        $this->assertSame(200, $this->action(['action' => 'set_hold', 'id' => 'sito-a', 'hold' => true])['status']);
        $this->assertSame(200, $this->action(['action' => 'set_active', 'id' => 'sito-b', 'active' => false])['status']);
        $this->assertSame(403, $this->call('GET', '/v1/manifest?channel=stable', ['X-Aktora-Key: ' . self::KEY_B])['status'], 'disabled at once');
        $keys = array_column($this->stored('keys.json')['keys'], null, 'id');
        $this->assertSame(['Sito D srl', 'sito-d.com', true, true, false], [$keys['sito-d']['name'], $keys['sito-d']['domain'], $keys['sito-d']['preview'], $keys['sito-a']['hold'], $keys['sito-b']['active']]);
        $this->assertSame($hash, $keys['sito-d']['hash'], 'an edit never touches the key');

        // Commands: only active sites, only a version listed in a channel the site may use.
        $this->assertSame(400, $this->action(['action' => 'command', 'ids' => ['sito-c'], 'version' => '1.0.1'])['status'], 'disabled site');
        $this->assertSame(400, $this->action(['action' => 'command', 'ids' => ['sito-a', 'sito-d'], 'version' => '9.9.9'])['status'], 'not listed');
        $this->action(['action' => 'edit_key', 'id' => 'sito-d', 'name' => 'Sito D srl', 'domain' => 'sito-d.com', 'preview' => false]);
        $this->assertSame(400, $this->action(['action' => 'command', 'ids' => ['sito-d'], 'version' => '1.1.0'])['status'], 'a preview version for a stable site');
        $this->assertSame(200, $this->action(['action' => 'command', 'ids' => ['sito-d'], 'version' => '1.0.1'])['status']);
        $this->assertSame('1.0.1', $this->stored('commands.json')['sito-d']['version'] ?? null);
        $sites = array_column(json_decode($this->call('GET', '/v1/hub/sites', $this->signed('GET', '/v1/hub/sites'))['body'], true)['sites'], null, 'id');
        $this->assertSame(['1.0.1', 'sito-d.com', true], [$sites['sito-d']['command']['version'], $sites['sito-d']['domain'], $sites['sito-a']['hold']]);

        // The site asks: held sites get no command; the command goes once the site has the version.
        $d = ['X-Aktora-Key: site-d-key-0123456789abcdef', 'X-Aktora-Version: 1.0.0'];
        $c = json_decode($this->call('GET', '/v1/commands', $d)['body'], true);
        $this->assertSame([false, '1.0.1'], [$c['hold'], $c['update']['version']]);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $c['update']['id']);
        $this->assertSame('1.0.0', $this->stored('seen.json')['sito-d']['version'], 'asking counts as a contact');
        $this->assertSame(429, $this->call('GET', '/v1/commands', $d)['status'], 'not again within 20 seconds');
        @unlink(self::$root . '/aktora-updates-data/asked.json');
        $c = json_decode($this->call('GET', '/v1/commands', ['X-Aktora-Key: site-d-key-0123456789abcdef', 'X-Aktora-Version: 1.0.1'])['body'], true);
        $this->assertNull($c['update'], 'done');
        $this->assertArrayNotHasKey('sito-d', $this->stored('commands.json'));
        $this->action(['action' => 'command', 'ids' => ['sito-a'], 'version' => '1.1.0']);
        $c = json_decode($this->call('GET', '/v1/commands', ['X-Aktora-Key: ' . self::KEY_A, 'X-Aktora-Version: 1.0.0'])['body'], true);
        $this->assertSame([true, null], [$c['hold'], $c['update']], 'held: no command');
        $this->assertSame(200, $this->action(['action' => 'cancel', 'id' => 'sito-a'])['status']);
        $this->assertArrayNotHasKey('sito-a', $this->stored('commands.json'));
        $this->assertSame(403, $this->call('GET', '/v1/commands', ['X-Aktora-Key: ' . self::KEY_B])['status'], 'a disabled key asks nothing');
        $this->assertSame(401, $this->call('POST', '/v1/hub/action', ['X-Aktora-Key: ' . self::KEY_A], '{"action":"set_hold","id":"sito-a","hold":false}')['status'], 'only the Hub acts');
    }

    public function testServerKeepsTheKeysSafe(): void
    {
        $file = self::$root . '/aktora-updates-data/keys.json';
        $good = (string)file_get_contents($file);
        // Unreadable (a comma too many after a hand edit): nothing written, the keys are still there.
        file_put_contents($file, substr($good, 0, -1) . ',}');
        $r = $this->action(['action' => 'create_key', 'id' => 'sito-x', 'name' => 'X', 'domain' => '', 'hash' => str_repeat('c', 64)]);
        $this->assertSame([400, '{"error":"storage"}'], [$r['status'], $r['body']]);
        $this->assertSame(substr($good, 0, -1) . ',}', (string)file_get_contents($file), 'never overwritten');
        // A byte-order mark at the start is fine.
        file_put_contents($file, "\xEF\xBB\xBF" . $good);
        $this->assertSame(200, $this->action(['action' => 'set_hold', 'id' => 'sito-a', 'hold' => true])['status']);
        $this->assertCount(3, $this->stored('keys.json')['keys'], 'all the keys kept');
        $this->assertFileExists($file . '.bak', 'the copy of before');
        $this->assertSame(3, count((array)json_decode(substr((string)file_get_contents($file . '.bak'), 3), true)['keys']), 'byte for byte the file of before');
        // Missing: never started again from nothing.
        unlink($file);
        $this->assertSame(400, $this->action(['action' => 'create_key', 'id' => 'sito-x', 'name' => 'X', 'domain' => '', 'hash' => str_repeat('c', 64)])['status']);
        $this->assertFileDoesNotExist($file);
        file_put_contents($file, $good);

        // Fields left out keep their value; wrong types are refused.
        $this->assertSame(200, $this->action(['action' => 'edit_key', 'id' => 'sito-a', 'name' => 'Sito A2'])['status']);
        $a = array_column($this->stored('keys.json')['keys'], null, 'id')['sito-a'];
        $this->assertSame(['Sito A2', true], [$a['name'], $a['preview']], 'preview untouched');
        $this->assertSame(400, $this->action(['action' => 'edit_key', 'id' => 'sito-a', 'preview' => 'yes'])['status']);
        $this->assertSame(400, $this->action(['action' => 'set_hold', 'id' => 'sito-a', 'hold' => 1])['status']);
        $this->assertSame(400, $this->action(['action' => ['x'], 'id' => 'sito-a'])['status'], 'an action that is not a word');
        $this->assertSame(200, $this->action(['action' => 'edit_key', 'id' => 'sito-a', 'name' => "Sito\u{202E}A\u{200B}B\u{0085}"])['status']);
        $this->assertSame('Sito A B', preg_replace('/\s+/', ' ', array_column($this->stored('keys.json')['keys'], null, 'id')['sito-a']['name']), 'no invisible characters');

        // Commands that can no longer be carried out go, and so does the technical report of a key switched off.
        $this->action(['action' => 'command', 'ids' => ['sito-a'], 'version' => '1.1.0']);
        $this->assertSame(200, $this->call('POST', '/v1/report', ['X-Aktora-Key: ' . self::KEY_A], (string)json_encode(['version' => '1.0.0', 'channel' => 'stable']))['status']);
        $this->assertArrayHasKey('sito-a', $this->stored('reports.json'));
        $this->action(['action' => 'set_hold', 'id' => 'sito-a', 'hold' => true]);
        $this->assertArrayHasKey('sito-a', $this->stored('reports.json'), 'a hold keeps the report');
        $this->action(['action' => 'set_active', 'id' => 'sito-a', 'active' => false]);
        $this->assertArrayNotHasKey('sito-a', $this->stored('commands.json'), 'gone with the key switched off');
        $this->assertArrayNotHasKey('sito-a', $this->stored('reports.json'), 'the report goes with the key switched off');
        $this->action(['action' => 'set_active', 'id' => 'sito-a', 'active' => true]);
        $this->action(['action' => 'command', 'ids' => ['sito-a'], 'version' => '1.1.0']);
        $this->action(['action' => 'edit_key', 'id' => 'sito-a', 'preview' => false]);
        $this->assertArrayNotHasKey('sito-a', $this->stored('commands.json'), 'a preview version for a site now on stable only');
        $this->action(['action' => 'edit_key', 'id' => 'sito-a', 'preview' => true]);
        $this->action(['action' => 'command', 'ids' => ['sito-a'], 'version' => '1.1.0']);
        $v = static fn(string $version): array => ['version' => $version, 'sha256' => str_repeat('0', 64), 'size' => 1, 'php_min' => '8.2', 'notes' => 'x', 'released' => '2026-11-28', 'listed' => time()];
        file_put_contents(self::$root . '/aktora-updates-data/manifest-preview.json', $this->signedList([$v('1.0.1')], 'preview'));
        $this->action(['action' => 'set_hold', 'id' => 'sito-a', 'hold' => false]);
        $c = json_decode($this->call('GET', '/v1/commands', ['X-Aktora-Key: ' . self::KEY_A, 'X-Aktora-Version: 1.0.0'])['body'], true);
        $this->assertNull($c['update'], 'a version withdrawn since is not handed out');
        $this->assertArrayNotHasKey('sito-a', $this->stored('commands.json'));
    }

    /** The page as the browser sees it after an action: it reads the server after the response, then reloads. */
    private function hubPage(): string
    {
        $this->get('/admin/hub');
        $this->app->runDeferred();
        return $this->get('/admin/hub')->body();
    }

    public function testHubActionsFromThePanel(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        // A new site: the key shown once, only its hash on the server.
        $body = $this->post('/admin/hub/keys', ['name' => 'Pizzeria da Gino', 'domain' => 'https://www.PizzeriaDaGino.it/', 'id' => ''])->body();
        $this->assertSame(1, preg_match('/class="mono hub-key" value="([A-Za-z0-9_-]{40,})"/', $body, $m), 'the key is on the page');
        $keys = array_column($this->stored('keys.json')['keys'], null, 'id');
        $this->assertSame([hash('sha256', $m[1]), 'pizzeriadagino.it'], [$keys['pizzeria-da-gino']['hash'] ?? null, $keys['pizzeria-da-gino']['domain'] ?? null]);
        $this->assertStringNotContainsString($m[1], (string)json_encode($this->stored('keys.json')));
        $this->assertSame(303, $this->post('/admin/hub/keys', ['name' => 'X', 'domain' => 'non un dominio', 'id' => 'x-y'])->status());
        $this->assertArrayNotHasKey('x-y', array_column($this->stored('keys.json')['keys'], null, 'id'));

        // Sito A reports 1.0.0 on the preview channel: behind 1.1.0.
        $this->app->settings()->set('update_channel', 'preview');
        $this->siteUpdater()->check();
        $this->assertStringContainsString('Aggiorna ora alla 1.1.0', $this->hubPage());
        $this->post('/admin/hub/sito-a/update');
        $this->assertSame('1.1.0', $this->stored('commands.json')['sito-a']['version'] ?? null);
        $page = $this->hubPage();
        $this->assertStringContainsString('Aggiornamento alla <strong>1.1.0</strong> richiesto', $page);
        $this->assertStringContainsString('Annulla la richiesta', $page);
        $this->post('/admin/hub/sito-a/cancel');
        $this->assertArrayNotHasKey('sito-a', $this->stored('commands.json'));

        // All those behind, only with the confirmation.
        $this->post('/admin/hub/update-all', ['ids' => 'sito-a']);
        $this->assertArrayNotHasKey('sito-a', $this->stored('commands.json'), 'not without the confirmation');
        $this->post('/admin/hub/update-all', ['ids' => 'sito-a,sito-c', 'confirm' => '1']);
        $this->assertSame(['sito-a'], array_keys($this->stored('commands.json')), 'only the sites that can take it');

        $this->post('/admin/hub/sito-a/hold', ['hold' => '1']);
        $this->assertTrue(array_column($this->stored('keys.json')['keys'], null, 'id')['sito-a']['hold']);
        $this->assertStringContainsString('>Sospeso<', $this->hubPage());
        $this->post('/admin/hub/sito-b/active', ['active' => '0']);
        $this->assertFalse(array_column($this->stored('keys.json')['keys'], null, 'id')['sito-b']['active']);
        $this->post('/admin/hub/sito-b/edit', ['name' => 'Sito B nuovo', 'domain' => 'sitob.it']);
        $this->assertSame('Sito B nuovo', array_column($this->stored('keys.json')['keys'], null, 'id')['sito-b']['name']);
        $this->assertNotSame(303, $this->post('/admin/hub/..%2F/hold', ['hold' => '1'])->status(), 'not a site id: nothing done');

        // The address a site declares on another domain: told, not a link.
        $this->app->settings()->set('site_url', 'https://sito-a.example');
        $this->app->settings()->set('update_hold', '0');
        @unlink(self::$root . '/aktora-updates-data/reports.json');
        $this->siteUpdater()->check();
        $this->post('/admin/hub/sito-a/edit', ['name' => 'Sito A', 'domain' => 'altro.it', 'preview' => '1']);
        $page = $this->hubPage();
        $this->assertStringContainsString('non è altro.it', $page);

        $this->loginAs($this->createUser(Roles::EDITOR, 'editor'));
        $this->assertNotSame(303, $this->post('/admin/hub/sito-a/hold', ['hold' => '0'])->status(), 'administrators only');
        $this->assertTrue(array_column($this->stored('keys.json')['keys'], null, 'id')['sito-a']['hold']);
    }

    public function testUpdateNowOnAFreshListAndReportAfterAnUpdate(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        $this->app->settings()->set('update_channel', 'preview');
        $this->siteUpdater()->check();
        $this->assertStringContainsString('Aggiorna ora alla 1.1.0', $this->hubPage(), 'cached: behind');

        // The site got 1.1.0 meanwhile; the cached list (a minute old) still says 1.0.0.
        $reports = $this->stored('reports.json');
        $reports['sito-a']['version'] = '1.1.0';
        file_put_contents(self::$root . '/aktora-updates-data/reports.json', (string)json_encode($reports));
        $seen = $this->stored('seen.json');
        $seen['sito-a']['version'] = '1.1.0';
        file_put_contents(self::$root . '/aktora-updates-data/seen.json', (string)json_encode($seen));
        $this->assertFalse($this->app->hub()->cached()['stale']);
        $this->post('/admin/hub/sito-a/update');
        $this->assertArrayNotHasKey('sito-a', $this->stored('commands.json'), 'decided on the list read now');

        // A cache read by another version of this site is out of date.
        $file = $this->tmp . '/storage/cache/hub-sites.json';
        $c = (array)json_decode((string)file_get_contents($file), true);
        $this->assertSame(App::VERSION, $c['self'] ?? null);
        file_put_contents($file, (string)json_encode(['self' => '0.0.1', 'dirty' => false] + $c));
        $this->assertTrue($this->app->hub()->cached()['stale']);

        // Right after an update the new version's report comes within the minute: refused, sent again later.
        @unlink(self::$root . '/aktora-updates-data/reports.json');
        $this->siteUpdater()->check();
        $client = new UpdateClient('http://127.0.0.1:' . self::$port, self::KEY_A, '1.1.0');
        $after = new Updater($this->app, $this->site, $client, fn(): string => '1.1.0', [$this->public]);
        $after->check();
        $this->assertSame('1.0.0', $this->stored('reports.json')['sito-a']['version'], 'one a minute');
        $retry = (int)$this->app->settings()->get('update_report_retry', '0');
        $this->assertGreaterThan(time(), $retry);
        $reports = $this->stored('reports.json');
        $reports['sito-a']['received'] = time() - 120;
        file_put_contents(self::$root . '/aktora-updates-data/reports.json', (string)json_encode($reports));
        $after->sendReport(false);
        $this->assertSame('1.1.0', $this->stored('reports.json')['sito-a']['version']);
        $this->assertSame('0', $this->app->settings()->get('update_report_retry', ''));
    }

    public function testThePanelPage(): void
    {
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        // First visit: nothing read yet; the server is read after the response, never while the page loads.
        $body = $this->get('/admin/hub')->body();
        $this->assertStringContainsString('Sto leggendo l&apos;elenco dal server', $body);
        $this->assertStringNotContainsString('Sito A', $body);
        $this->app->runDeferred();
        $r = $this->get('/admin/hub');
        $this->assertSame(200, $r->status());
        $body = $r->body();
        $this->assertStringNotContainsString('Sto leggendo', $body, 'fresh list: nothing to read');
        $this->assertStringContainsString('Sito &lt;b&gt;B&lt;/b&gt;', $body, 'names from the server are text');
        $this->assertStringContainsString('Mai collegato', $body);
        $this->assertStringContainsString('Chiave disattivata', $body);
        $this->assertStringContainsString('>Siti collegati</a>', $body, 'in the menu');
        $this->assertLessThan(strpos($body, 'Chiave disattivata'), strpos($body, 'Mai collegato'), 'problems first');
        $this->assertSame(303, $this->post('/admin/hub/refresh')->status());

        $this->loginAs($this->createUser(Roles::EDITOR, 'editor'));
        $this->assertNotSame(200, $this->get('/admin/hub')->status(), 'administrators only');

        // Without the secret in config.php: no page, no menu entry.
        $config = $this->app->config();
        unset($config['hub']);
        $this->app = $this->makeApp($config);
        $this->loginAs($admin);
        $this->assertSame(404, $this->get('/admin/hub')->status());
        $this->assertStringNotContainsString('Siti collegati', $this->get('/admin')->body());
    }
}
