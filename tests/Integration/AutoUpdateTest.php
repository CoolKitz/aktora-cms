<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Forms\Mailer;
use Aktora\Tests\AppTestCase;
use Aktora\Update\AutoUpdater;
use Aktora\Update\Updater;
use Aktora\Users\Roles;
use Aktora\Core\Brand;

/** Automatic updates: notices, fix releases in the night window, the stable delay, the way back by itself. */
final class AutoUpdateTest extends AppTestCase
{
    use UpdateFixtures;

    /** @var list<array{to:string, subject:string, body:string}> */
    private array $mails = [];
    private int $now = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpUpdate();
        $this->app->setService('mailer', new Mailer('noreply@example.com', 'Aktora', function (string $to, string $subject, string $body, string $headers): bool {
            $this->mails[] = ['to' => $to, 'subject' => (string)iconv_mime_decode($subject), 'body' => $body];
            return true;
        }));
        $this->app->settings()->set('site_name', 'Sito Prova');
        $this->app->settings()->set('update_notify', 'address');
        $this->app->settings()->set('update_notify_email', 'mauro@example.com');
        $this->now = $this->at('2026-12-01 12:00');
    }

    private function at(string $local): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone('Europe/Rome')))->getTimestamp();
    }

    /** A fix release 1.0.1 and a new version 1.1.0, both published; $listed: when they entered the channel. */
    private function publishBoth(int $listed): void
    {
        $versions = [];
        foreach (['1.0.1', '1.1.0'] as $v) {
            $zip = $this->zipOf($v);
            $versions[] = ['version' => $v, 'sha256' => hash_file('sha256', $zip), 'size' => filesize($zip), 'php_min' => '8.2', 'notes' => "Novità $v", 'released' => '2026-12-01', 'listed' => $listed];
            $this->server['/v1/package?version=' . $v] = (string)file_get_contents($zip);
        }
        $this->server['/v1/manifest?channel=stable'] = $this->signedList($versions, 'stable', $listed);
    }

    private function auto(): AutoUpdater
    {
        return new AutoUpdater($this->app, $this->updater(), fn(): int => $this->now);
    }

    public function testNoticeOncePerVersionAndNothingInstalledWhenOff(): void
    {
        $this->publishBoth($this->now - 86400 * 5);
        $this->assertSame('check', $this->auto()->tick());
        $this->assertCount(1, $this->mails);
        $this->assertSame('mauro@example.com', $this->mails[0]['to']);
        $this->assertStringContainsString('È disponibile ' . Brand::NAME . ' 1.1.0', $this->mails[0]['subject']);
        $this->assertStringContainsString('Novità 1.0.1', $this->mails[0]['body']);
        $this->assertNull($this->updater()->state(), 'automatic updates are off: nothing starts');
        $this->now += AutoUpdater::CHECK_EVERY + 1;
        $this->auto()->tick();
        $this->assertCount(1, $this->mails, 'one email per version');
    }

    public function testFixReleaseInstallsItselfInTheWindow(): void
    {
        $this->app->settings()->set('update_auto', '1');
        $this->publishBoth($this->now - 86400 * 3);
        $this->assertSame('check', $this->auto()->tick(), 'noon: outside the 02-05 window');
        $this->assertNull($this->updater()->state());
        $this->assertSame(min($this->now + AutoUpdater::COMMANDS_EVERY, $this->now + AutoUpdater::CHECK_EVERY, $this->at('2026-12-02 02:00')), (int)$this->app->settings()->get('update_next_tick'), 'next: the Hub\'s commands, the check or the window, whichever comes first');

        $this->now = $this->at('2026-12-02 02:10');
        $this->assertTrue($this->auto()->due());
        $this->assertSame('start', $this->auto()->tick());
        $this->assertSame('1.0.1', $this->updater()->state()['to'] ?? null, 'the fix release, never the new version');
        $this->assertSame('step:download:running', $this->auto()->tick());
        $this->assertSame('step:extract:running', $this->auto()->tick());
        $this->assertSame('step:backup:running', $this->auto()->tick());
        $this->assertSame('swapped', $this->auto()->tick());
        $this->assertSame('auto', file_get_contents($this->site . '/public/' . Updater::LOCK), 'no path in the lock: index.php takes them from the configuration');
        $this->assertSame([], glob($this->site . '/public/aktora-rescue-*.php'), 'no rescue script in public/ for automatic updates');

        $this->running = '1.0.1';
        $this->assertSame('step:verify:running', $this->auto()->tick());
        $this->assertSame('step:finish:done', $this->auto()->tick());
        $this->assertFileDoesNotExist($this->site . '/public/' . Updater::LOCK);
        $last = end($this->mails);
        $this->assertStringContainsString('Aggiornato alla versione 1.0.1', $last['subject']);
    }

    public function testStableChannelWaitsTwoDays(): void
    {
        $this->app->settings()->set('update_auto', '1');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 3600);
        $this->assertSame('check', $this->auto()->tick());
        $this->assertNull($this->updater()->state(), 'listed an hour ago: not yet');
        $this->now += AutoUpdater::STABLE_DELAY;
        $this->assertSame('start', $this->auto()->tick());
        $this->app->settings()->set('update_channel', 'preview');
        $this->assertNotNull($this->auto()->candidate($this->now - AutoUpdater::STABLE_DELAY), 'no wait on the preview channel');
    }

    public function testFailedCheckGoesBackByItself(): void
    {
        $this->app->settings()->set('update_auto', '1');
        file_put_contents($this->site . '/config/config.php', '<?php return ' . var_export($this->app->config(), true) . ';');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        $this->app->pages()->create(['title' => 'Prima', 'slug' => 'prima', 'html' => '<p>x</p>'], null);
        $this->auto()->tick();
        for ($i = 0; $i < 4; $i++) {
            $this->auto()->tick();
        }
        $this->assertStringContainsString('new', (string)file_get_contents($this->site . '/src/Core/App.php'));
        // The new code runs, but its database changes failed: the check fails, nobody is at the page.
        $this->running = '1.0.1';
        touch($this->tmp . '/storage/cache/schema.failed');
        $this->assertSame('step:verify:rescue', $this->auto()->tick());
        $this->assertSame('rescue', $this->auto()->tick(), 'old code back, on the new one');
        $this->assertStringContainsString('old', (string)file_get_contents($this->site . '/src/Core/App.php'));
        @unlink($this->tmp . '/storage/cache/schema.failed');
        $this->running = '1.0.0';
        $this->assertSame('rescued', $this->auto()->tick(), 'then the database, on the old code');
        $this->assertSame('rolledback', $this->updater()->state()['step'] ?? null);
        $this->assertFileDoesNotExist($this->site . '/public/' . Updater::LOCK);
        $this->assertStringContainsString('annullato', (string)end($this->mails)['subject']);
        $this->assertSame('idle', $this->auto()->tick(), 'the same version is not tried again');
        $this->assertNull($this->auto()->candidate($this->now));
    }

    private function visit(string $path = '/chi-siamo'): string
    {
        $prepend = $this->tmp . '/prepend-visitor.php';
        file_put_contents($prepend, '<?php $_SERVER["REQUEST_URI"] = getenv("RU"); $_SERVER["SCRIPT_NAME"] = "/public/index.php";');
        return (string)shell_exec('RU=' . escapeshellarg($path) . ' ' . escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($prepend) . ' ' . escapeshellarg($this->site . '/public/index.php') . ' 2>/dev/null');
    }

    public function testIndexPhpPutsTheOldCodeBackWhenTheNewOneCannotStart(): void
    {
        $this->app->settings()->set('update_auto', '1');
        file_put_contents($this->site . '/config/config.php', '<?php return ' . var_export($this->app->config(), true) . ';');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        for ($i = 0; $i < 5; $i++) {
            $this->auto()->tick();
        }
        $this->assertSame('verify', $this->updater()->state()['step'] ?? null);
        // The new version's index.php, with a new code that never starts.
        copy(dirname(__DIR__, 2) . '/public/index.php', $this->site . '/public/index.php');
        file_put_contents($this->site . '/vendor/autoload.php', '<?php throw new \Error("broken");');
        for ($i = 1; $i <= 3; $i++) {
            $this->assertStringContainsString('Aggiornamento in corso', $this->visit(), 'the visitor gets the waiting page');
            $this->assertStringContainsString('new', (string)file_get_contents($this->site . '/src/Core/App.php'), "start $i failed: not yet");
        }
        $marks = glob($this->tmp . '/storage/updates/boots/*.boot') ?: [];
        $this->assertCount(3, $marks, 'each failed start left its mark');
        $this->visit();
        $this->assertStringContainsString('new', (string)file_get_contents($this->site . '/src/Core/App.php'), 'recent marks: those processes may still be running');
        foreach (glob($this->tmp . '/storage/updates/boots/*.boot') ?: [] as $m) {
            touch($m, time() - 400);
        }
        $this->visit();
        $this->assertStringContainsString('old', (string)file_get_contents($this->site . '/src/Core/App.php'), 'three failed starts: the old code is back');
        $this->assertSame('rescue-db', $this->updater()->state()['step'] ?? null);
        $this->assertSame('rescued', $this->auto()->tick(), 'the database follows on the old code');
        $this->assertFileDoesNotExist($this->site . '/public/' . Updater::LOCK);
    }

    public function testVisitorsArrivingTogetherDoNotUndoAGoodUpdate(): void
    {
        $this->app->settings()->set('update_auto', '1');
        file_put_contents($this->site . '/config/config.php', '<?php return ' . var_export($this->app->config(), true) . ';');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        for ($i = 0; $i < 5; $i++) {
            $this->auto()->tick();
        }
        // Eight requests loading the new code right now (their marks are fresh), with nothing wrong.
        mkdir($this->tmp . '/storage/updates/boots', 0750, true);
        for ($i = 0; $i < 8; $i++) {
            touch($this->tmp . '/storage/updates/boots/' . $i . '.boot');
        }
        copy(dirname(__DIR__, 2) . '/public/index.php', $this->site . '/public/index.php');
        file_put_contents($this->site . '/vendor/autoload.php', '<?php throw new \Error("not now");');
        $this->visit();
        $this->assertStringContainsString('new', (string)file_get_contents($this->site . '/src/Core/App.php'), 'the new code stays');
        $this->assertSame('verify', $this->updater()->state()['step'] ?? null);
    }

    public function testAProcessHoldingTheOldCodeLeavesTheCheckAlone(): void
    {
        $this->app->settings()->set('update_auto', '1');
        $this->app->settings()->set('site_url', '');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        for ($i = 0; $i < 5; $i++) {
            $this->auto()->tick();
        }
        // Another request swapped the code; this process still runs 1.0.0.
        $this->assertSame('stale', $this->auto()->tick());
        $this->assertSame(['stale'], $this->auto()->work());
        $this->assertSame('wait', $this->updater()->step()['status'], 'the check does not fail for it');
        $this->assertSame('verify', $this->updater()->state()['step'] ?? null, 'nothing undone');
        $this->running = '1.0.1';
        $this->assertSame(['step:verify:running', 'step:finish:done'], $this->auto()->work());
    }

    public function testSlowVisitsDoNotUndoAGoodUpdate(): void
    {
        $this->app->settings()->set('update_auto', '1');
        file_put_contents($this->site . '/config/config.php', '<?php return ' . var_export($this->app->config(), true) . ';');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        for ($i = 0; $i < 5; $i++) {
            $this->auto()->tick();
        }
        $this->running = '1.0.1';
        $this->auto()->tick();
        $this->assertSame('finish', $this->updater()->state()['step'] ?? null);
        // Hours later the first visitor arrives: nothing is undone, the update finishes.
        touch($this->site . '/public/' . Updater::LOCK, time() - 7200);
        $this->assertSame('step:finish:done', $this->auto()->tick());
        $this->assertStringContainsString('new', (string)file_get_contents($this->site . '/src/Core/App.php'));
        // A lock left behind by an update that is over does not keep the site closed.
        file_put_contents($this->site . '/public/' . Updater::LOCK, 'auto');
        copy(dirname(__DIR__, 2) . '/public/index.php', $this->site . '/public/index.php');
        $this->visit('/admin/updates');
        $this->visit();
        $this->assertFileDoesNotExist($this->site . '/public/' . Updater::LOCK);
    }

    public function testSwapStoppedHalfWayIsTakenUpAgain(): void
    {
        $this->app->settings()->set('update_auto', '1');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        for ($i = 0; $i < 4; $i++) {
            $this->auto()->tick();
        }
        $this->assertSame('swap', $this->updater()->state()['step'] ?? null);
        // As if PHP died inside the swap: old src already in previous/, the new one not yet in place.
        $prev = $this->tmp . '/storage/updates/previous';
        mkdir($prev . '/public', 0750, true);
        file_put_contents($prev . '/absent.json', '[]');
        rename($this->site . '/src', $prev . '/src');
        rename($this->site . '/bin', $prev . '/bin');
        // Only the tag of this update on the copy (as CodeSwap::apply writes it first), no other mark.
        file_put_contents($prev . '/.tag', (string)$this->updater()->state()['id']);
        $this->assertSame('swapped', $this->auto()->tick());
        $this->assertStringContainsString('new', (string)file_get_contents($this->site . '/src/Core/App.php'));
        $this->assertStringContainsString('old', (string)file_get_contents($prev . '/src/Core/App.php'), 'the copy of the old code survived');
        $this->assertStringContainsString('old', (string)file_get_contents($prev . '/bin/aktora'));
    }

    public function testNothingRunsOnEveryRequest(): void
    {
        $this->app->settings()->set('update_auto', '1');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        $this->app->settings()->set('update_auto_skip', '1.0.1');
        $this->auto()->tick();
        $this->assertNull($this->updater()->state(), 'a version marked to skip is not installed');
        $this->assertGreaterThanOrEqual($this->now + 300, (int)$this->app->settings()->get('update_next_tick'));
        $this->assertFalse($this->auto()->due(), 'the next request does no work');
        $this->app->settings()->set('update_key', '');
        $this->app->settings()->set('update_next_tick', '0');
        $this->assertFalse($this->auto()->due(), 'no key and nothing running: never due');
    }

    public function testOneVisitorChecksTheOthersGoOn(): void
    {
        $this->publishBoth($this->now - 86400 * 3);
        $held = fopen($this->tmp . '/storage/updates-auto.lock', 'c');
        $this->assertTrue(flock($held, LOCK_EX));
        try {
            $this->assertSame('busy', $this->auto()->tick());
            $this->assertCount(0, $this->mails);
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        $this->assertSame('check', $this->auto()->tick());
        $this->assertCount(1, $this->mails);
    }

    public function testStableNeedsAListingTime(): void
    {
        $this->app->settings()->set('update_auto', '1');
        $this->publishBoth(0);
        $this->now = $this->at('2026-12-02 03:00');
        $this->auto()->tick();
        $this->assertNull($this->updater()->state(), 'no listing time on the stable channel: not by itself');
    }

    public function testManualWayBackIsNotUndoneAtNight(): void
    {
        $this->app->settings()->set('update_auto', '1');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        for ($i = 0; $i < 5; $i++) {
            $this->auto()->tick();
        }
        $this->running = '1.0.1';
        $this->auto()->tick();
        $this->auto()->tick();
        $this->assertSame('done', $this->updater()->state()['step'] ?? null);
        file_put_contents($this->site . '/config/config.php', '<?php return ' . var_export($this->app->config(), true) . ';');
        $rescue = $this->updater()->prepareRollback(null);
        $this->assertTrue($this->rescue($rescue, 'code')['ok']);
        $this->assertTrue($this->rescue($rescue, 'db')['ok']);
        $fresh = $this->makeApp($this->app->config());
        $this->assertSame('1.0.1', $fresh->settings()->get('update_auto_skip'), 'still marked after the database came back');
    }

    public function testIndexPhpListsTheSameItemsAsThePackage(): void
    {
        $index = (string)file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        preg_match('/\$items = (\[[^\]]+\]);/', $index, $m);
        $this->assertSame(\Aktora\Update\Package::ITEMS, eval('return ' . ($m[1] ?? '[]') . ';'));
    }

    public function testWebCronAddress(): void
    {
        $key = $this->app->autoUpdater()->cronKey();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $key);
        $this->assertStringNotContainsString($key, $this->app->settings()->get('update_cron_key'), 'stored encrypted');
        $this->assertSame(404, $this->get('/aktora/cron/' . str_repeat('0', 32))->status(), 'a wrong key: like any missing page');
        $this->app->settings()->set('update_cron_key', 'not-decryptable');
        $this->assertSame(404, $this->get('/aktora/cron/' . $key)->status());
        $this->assertSame('not-decryptable', $this->app->settings()->get('update_cron_key'), 'an anonymous request never replaces the key');
        $key = $this->app->autoUpdater()->rotateCronKey();
        $r = $this->get('/aktora/cron/' . $key);
        $this->assertSame(200, $r->status());
        $this->assertSame("ok\n", $r->body(), 'answers at once; the work runs after the answer');
        $this->assertGreaterThan(0, (int)$this->app->settings()->get('update_cron_last'));
        // Wrong keys, as many as anyone likes: the real cron is not slowed down by them.
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(404, $this->get('/aktora/cron/' . str_repeat('1', 32))->status());
        }
        $this->assertSame(200, $this->get('/aktora/cron/' . $key)->status());
        $this->assertSame(200, $this->get('/aktora/cron/' . $key)->status());
        $this->assertSame(429, $this->get('/aktora/cron/' . $key)->status(), 'at most three calls a minute');
        $this->app->runDeferred();

        $id = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($id);
        $this->app->settings()->set('update_check', (string)json_encode(['checked' => time(), 'newest' => null, 'patch' => null, 'notes' => [], 'error' => '']));
        $this->assertStringContainsString('/aktora/cron/' . $key, $this->get('/admin/updates')->body());
        $this->post('/admin/updates/cron-key');
        $this->assertNotSame($key, $this->app->autoUpdater()->cronKey(), 'a new address');
        $this->assertFalse($this->app->autoUpdater()->cronKeyMatches($key), 'the old one no longer works');
    }

    public function testOneCronCallCarriesAnUpdateToTheSwap(): void
    {
        $this->app->settings()->set('update_auto', '1');
        $this->app->settings()->set('site_url', '');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        $done = $this->auto()->work();
        $this->assertSame(['start', 'step:download:running', 'step:extract:running', 'step:backup:running', 'swapped'], $done);
        // The next request runs on the new code: the check and the cleanup in one go.
        $this->running = '1.0.1';
        $this->assertSame(['step:verify:running', 'step:finish:done'], $this->auto()->work());
        $this->assertSame(['check'], $this->auto()->work(), 'right after an update: a fresh look at the list');
        $this->assertSame(['idle'], $this->auto()->work(), 'then nothing until the next check');
    }

    public function testTheProcessThatMovedTheCodeStopsThere(): void
    {
        $this->app->settings()->set('update_auto', '1');
        $this->app->settings()->set('site_url', '');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        $auto = $this->auto();
        $done = $auto->work();
        $this->assertSame('swapped', end($done));
        // The same request then gets its after-response turn (the cron call): it holds the old code.
        $this->assertSame('stale', $auto->tick());
    }

    public function testNoStartFromAVersionThatIsNoLongerOnDisk(): void
    {
        $this->publishBoth($this->now - 86400 * 3);
        file_put_contents($this->site . '/src/Core/App.php', "<?php\nfinal class App\n{\n    public const VERSION = '1.0.1';\n}\n");
        $this->expectExceptionMessage('appena cambiato');
        $this->updater()->start(null);
    }

    /** The last check as Updater::check() leaves it, with $newest the newest version listed (or none). */
    private function lastCheckWith(?string $newest, int $listed = 0): void
    {
        $v = $newest === null ? null : ['version' => $newest, 'sha256' => str_repeat('0', 64), 'size' => 1, 'php_min' => '8.2', 'notes' => 'Novità', 'released' => '2026-12-01', 'listed' => $listed];
        $this->app->settings()->set('update_check', (string)json_encode(['checked' => $this->now, 'newest' => $v, 'patch' => null, 'notes' => [], 'error' => '']));
    }

    public function testNoticeForThePanel(): void
    {
        $this->assertNull($this->auto()->notice($this->now), 'never checked');
        $this->lastCheckWith(null);
        $this->assertNull($this->auto()->notice($this->now), 'up to date');
        $this->lastCheckWith('1.0.0', $this->now);
        $this->assertNull($this->auto()->notice($this->now), 'the version in place is not news');

        $this->lastCheckWith('1.1.0', $this->now);
        $this->assertSame('todo', $this->auto()->notice($this->now)['kind'] ?? null);
        $this->lastCheckWith('1.0.1', $this->now - 3600);
        $this->assertSame('todo', $this->auto()->notice($this->now)['kind'] ?? null, 'a fix release, but automatic updates are off');

        $this->app->settings()->set('update_auto', '1');
        $n = $this->auto()->notice($this->now);
        $this->assertSame('auto', $n['kind'] ?? null, 'it will install by itself: nothing to do');
        $this->assertSame($this->now - 3600 + AutoUpdater::STABLE_DELAY, $n['after'] ?? null, 'stable channel: not before two days');
        $this->assertSame([2, 5], [$n['from'] ?? null, $n['to'] ?? null]);
        $this->lastCheckWith('1.0.1', 0);
        $this->assertSame('todo', $this->auto()->notice($this->now)['kind'] ?? null, 'stable without a listing time never installs by itself');
        $this->app->settings()->set('update_channel', 'preview');
        $this->assertSame(['auto', 0], [$this->auto()->notice($this->now)['kind'] ?? null, $this->auto()->notice($this->now)['after'] ?? null], 'preview: no wait');
        $this->lastCheckWith('1.1.0', $this->now);
        $this->assertSame('todo', $this->auto()->notice($this->now)['kind'] ?? null, 'a new version (not a fix) is always by hand');

        $this->lastCheckWith('1.0.1', $this->now);
        $this->app->settings()->set('update_auto_skip', '1.0.1');
        $this->assertSame('failed', $this->auto()->notice($this->now)['kind'] ?? null, 'the automatic update to it went wrong');
    }

    public function testNoticeAndDotInThePanel(): void
    {
        [$major, $minor, $patch] = array_map('intval', explode('.', \Aktora\Core\App::VERSION));
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin);
        $body = $this->get('/admin')->body();
        $this->assertStringNotContainsString('flash-update', $body, 'no check yet: nothing to say');
        $this->assertStringNotContainsString('todo-dot', $body);

        $this->lastCheckWith(($major + 1) . '.0.0', $this->now);
        $body = $this->get('/admin')->body();
        $this->assertStringContainsString('È disponibile <strong>' . Brand::NAME . ' ' . ($major + 1) . '.0.0</strong>', $body);
        $this->assertStringContainsString('Vai agli aggiornamenti', $body);
        $this->assertSame(1, substr_count($body, 'class="todo-dot" title='), 'a dot on the entry');
        $this->assertMatchesRegularExpression('#<p class="nav-title">Sistema<span class="todo-dot"#', $body, 'and on its group');
        $this->assertStringContainsString('todo-dot', $this->get('/admin/pages')->body(), 'the dot on every page of the panel');

        // A fix release that will install by itself: told on the dashboard, but no dot.
        $this->app->settings()->set('update_auto', '1');
        $this->app->settings()->set('update_channel', 'preview');
        $this->app->settings()->set('update_window', '0-6');
        $this->lastCheckWith("$major.$minor." . ($patch + 1), $this->now);
        $body = $this->get('/admin')->body();
        $this->assertStringContainsString('verrà installata da sola tra le 00:00 e le 06:00.', $body);
        $this->assertStringNotContainsString('todo-dot', $body);

        $this->app->settings()->set('update_auto_skip', "$major.$minor." . ($patch + 1));
        $this->assertStringContainsString('non è riuscito ed è stato annullato', $this->get('/admin')->body());

        // Editors cannot update: neither notice nor dot.
        $this->loginAs($this->createUser(Roles::EDITOR, 'editor'));
        $body = $this->get('/admin')->body();
        $this->assertStringNotContainsString('flash-update', $body);
        $this->assertStringNotContainsString('todo-dot', $body);
    }

    public function testHubCommands(): void
    {
        // Noon, outside the night window; automatic updates off; a new version (not a fix) asked by the Hub.
        $this->publishBoth($this->now - 3600);
        $this->server['/v1/commands'] = '{"hold":false,"update":{"id":"0123456789abcdef","version":"1.1.0"}}';
        $this->assertSame('command', $this->auto()->tick());
        $state = $this->updater()->state();
        $this->assertSame(['1.1.0', true, true], [$state['to'] ?? null, $state['auto'] ?? null, $state['command'] ?? null], 'any newer version, at once, carried on by itself');
        $this->assertSame('0123456789abcdef', $this->app->settings()->get('update_cmd_done'));
        $this->assertSame('step:download:running', $this->auto()->tick());
    }

    public function testHubCommandsAreTriedOnceAndCanBeRefused(): void
    {
        $this->publishBoth($this->now - 3600);
        $this->server['/v1/commands'] = '{"hold":false,"update":{"id":"0123456789abcdef","version":"1.1.0"}}';
        $this->app->settings()->set('update_accept_commands', '0');
        $this->auto()->tick();
        $this->assertNull($this->updater()->state(), 'the site turned commands off');
        $this->assertSame((string)($this->now + AutoUpdater::COMMANDS_EVERY), $this->app->settings()->get('update_cmd_next'), 'asked again in an hour');

        $this->app->settings()->set('update_accept_commands', '1');
        $this->app->settings()->set('update_cmd_done', '0123456789abcdef');
        $this->now += AutoUpdater::COMMANDS_EVERY;
        $this->auto()->tick();
        $this->assertNull($this->updater()->state(), 'a command already tried is not tried again');

        $this->server['/v1/commands'] = '{"hold":false,"update":{"id":"fedcba9876543210","version":"9.9.9"}}';
        $this->now += AutoUpdater::COMMANDS_EVERY;
        $this->auto()->tick();
        $this->assertNull($this->updater()->state(), 'a version that is not in the signed list');
        $this->assertStringContainsString('Aggiornamento richiesto non avviato', end($this->mails)['subject']);
        $this->assertSame('fedcba9876543210', $this->app->settings()->get('update_cmd_done'), 'and not tried every hour');

        $this->server['/v1/commands'] = '{"hold":false,"update":{"id":"zz","version":"1.1.0"}}';
        $this->now += AutoUpdater::COMMANDS_EVERY;
        $this->auto()->tick();
        $this->assertNull($this->updater()->state(), 'a malformed command is nothing');
    }

    public function testHeldUpdates(): void
    {
        $this->app->settings()->set('update_auto', '1');
        $this->now = $this->at('2026-12-02 03:00');
        $this->publishBoth($this->now - 86400 * 3);
        $this->server['/v1/commands'] = '{"hold":true,"update":null}';
        $this->auto()->tick();
        $this->assertTrue($this->updater()->held());
        $this->assertNull($this->updater()->state(), 'held: not even the fix release in the window');
        $this->assertNull($this->auto()->candidate($this->now));
        try {
            $this->updater()->start(null);
            $this->fail('held: nothing starts by hand either');
        } catch (\Aktora\Update\UpdateException $e) {
            $this->assertStringContainsString('sospesi', $e->getMessage());
        }
        $this->assertSame('held', $this->auto()->notice($this->now)['kind'] ?? null);

        $this->server['/v1/commands'] = '{"hold":false,"update":null}';
        $this->now += AutoUpdater::COMMANDS_EVERY;
        $this->assertSame('start', $this->auto()->tick(), 'released: the fix release goes on');
    }

    public function testHubCommandsCannotLoop(): void
    {
        $this->publishBoth($this->now - 3600);
        // A version this site already went back from: never again by command (one email, not one an hour).
        $this->app->settings()->set('update_auto_skip', '1.1.0');
        for ($i = 0; $i < 3; $i++) {
            $this->server['/v1/commands'] = '{"hold":false,"update":{"id":"' . str_pad((string)$i, 16, 'a') . '","version":"1.1.0"}}';
            $this->auto()->tick();
            $this->now += AutoUpdater::COMMANDS_EVERY;
        }
        $this->assertNull($this->updater()->state());
        $this->assertCount(1, array_filter($this->mails, static fn(array $m): bool => str_contains($m['subject'], 'non avviato')), 'one email a day for the same reason');
        $this->assertStringContainsString('già tornato indietro', end($this->mails)['body']);

        // At most two commanded updates a day.
        $this->app->settings()->set('update_auto_skip', '');
        $this->app->settings()->set('update_cmd_count', (new \DateTimeImmutable('@' . $this->now))->format('Y-m-d') . ':2');
        $this->server['/v1/commands'] = '{"hold":false,"update":{"id":"bbbbbbbbbbbbbbbb","version":"1.1.0"}}';
        $this->auto()->tick();
        $this->assertNull($this->updater()->state(), 'the third of the day waits');
        $this->now += 86400 + AutoUpdater::COMMANDS_EVERY;
        $this->server['/v1/commands'] = '{"hold":false,"update":{"id":"cccccccccccccccc","version":"1.1.0"}}';
        $this->assertSame('command', $this->auto()->tick(), 'a new day');
    }

    public function testHoldRunsOutAndAnswersMustBeReal(): void
    {
        $this->publishBoth($this->now - 3600);
        $this->server['/v1/commands'] = '{"hold":true,"update":null}';
        $this->auto()->tick();
        $this->assertTrue($this->updater()->held());
        // A proxy's error page answering 200: the hold stays as it is.
        $this->server['/v1/commands'] = '<html>Captive portal</html>';
        $this->now += AutoUpdater::COMMANDS_EVERY;
        $this->auto()->tick();
        $this->assertSame('1', $this->app->settings()->get('update_hold'));
        // Not confirmed for a week (the server stopped answering): gone.
        $this->app->settings()->set('update_hold_at', (string)(time() - \Aktora\Update\Updater::HOLD_LASTS - 1));
        $this->assertFalse($this->updater()->held(), 'a silent server cannot hold a site for ever');
        // Another key: the hold of the old one is gone at once.
        $this->app->settings()->set('update_hold_at', (string)time());
        $this->assertTrue($this->updater()->held());
        $this->updater()->saveSettings('another-key-0123456789ABCDEF', 'stable');
        $this->assertFalse($this->updater()->held());
    }

    public function testUpdateBackupsArePruned(): void
    {
        $dir = $this->app->backups()->dir();
        for ($i = 1; $i <= 7; $i++) {
            $name = $this->app->backups()->create(null, 'aggiornamento');
            touch($name, time() - (10 - $i) * 60);
        }
        $this->assertSame(2, $this->app->backups()->prune(5, 'aggiornamento'));
        $this->assertCount(5, glob($dir . '/*-aggiornamento-*') ?: []);
    }

    public function testPanelSettings(): void
    {
        $id = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($id, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($id);
        $this->app->settings()->set('update_check', (string)json_encode(['checked' => time(), 'newest' => null, 'patch' => null, 'notes' => [], 'error' => '']));
        $this->assertStringContainsString('Aggiornamenti automatici e avvisi', $this->get('/admin/updates')->body());
        $this->post('/admin/updates/auto', ['update_auto' => '1', 'window_from' => '1', 'window_to' => '4', 'update_notify' => 'both', 'update_notify_email' => 'Altro@Example.com']);
        $this->assertSame('1', $this->app->settings()->get('update_auto'));
        $this->assertSame('1-4', $this->app->settings()->get('update_window'));
        $this->assertSame(['altro@example.com', 'admin@example.com'], array_slice($this->app->autoUpdater()->recipients(), 0, 2));
        $this->post('/admin/updates/auto', ['update_notify' => 'address', 'update_notify_email' => 'non-valido']);
        $this->assertSame('1', $this->app->settings()->get('update_auto'), 'an invalid address changes nothing');
    }
}
