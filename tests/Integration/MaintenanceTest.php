<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Core\Maintenance;
use Aktora\Tests\AppTestCase;

/** Daily maintenance and automatic backup: once per calendar day in the site's time zone (Europe/Rome here). */
final class MaintenanceTest extends AppTestCase
{
    /** Unix time of a local time in Europe/Rome. */
    private static function at(string $local): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone('Europe/Rome')))->getTimestamp();
    }

    private function lastRun(): ?string
    {
        $db = $this->app->db();
        $v = $db->value('SELECT value FROM {settings} WHERE ' . $db->quoteIdent('key') . ' = ?', ['maintenance_last']);
        return $v === null ? null : (string)$v;
    }

    /** Runs runIfDue() at $now and says whether maintenance ran. */
    private function ranAt(int $now): bool
    {
        $before = $this->lastRun();
        $this->app->maintenance()->runIfDue($now);
        return $this->lastRun() === (string)$now && $before !== (string)$now;
    }

    /** @return list<string> */
    private function autoBackups(): array
    {
        return array_values(array_filter(array_column($this->app->backups()->list(), 'name'), static fn(string $n): bool => str_contains($n, '-auto-')));
    }

    public function testPanelVisitAt15DoesNotSkipTheCronAt3OfTheNextDay(): void
    {
        $this->assertTrue($this->ranAt(self::at('2027-01-14 15:00:00')));
        $this->assertTrue($this->ranAt(self::at('2027-01-15 03:00:00')), 'only 12 hours later, but another day');
    }

    public function testCronAFewSecondsEarlyStillRuns(): void
    {
        $this->assertTrue($this->ranAt(self::at('2027-01-14 03:00:05')));
        $this->assertTrue($this->ranAt(self::at('2027-01-15 03:00:00')), '5 seconds short of 24 hours');
    }

    public function testTwoCallsOnTheSameDayRunOnce(): void
    {
        $this->assertTrue($this->ranAt(self::at('2027-01-14 00:00:10')));
        $this->assertFalse($this->ranAt(self::at('2027-01-14 23:59:50')));
        $this->assertTrue($this->ranAt(self::at('2027-01-15 00:00:01')));
    }

    public function testTheDayIsTheSiteDayNotTheUtcDay(): void
    {
        // 23:30 UTC on the 14th is 00:30 on the 15th in Rome.
        $this->assertTrue($this->ranAt(self::at('2027-01-14 10:00:00')));
        $this->assertTrue($this->ranAt((new \DateTimeImmutable('2027-01-14 23:30:00', new \DateTimeZone('UTC')))->getTimestamp()));
    }

    public function testClockMovedBackIsNotANewDay(): void
    {
        $this->assertTrue($this->ranAt(self::at('2027-01-15 10:00:00')));
        $this->assertFalse($this->ranAt(self::at('2027-01-14 10:00:00')));
    }

    public function testConcurrentRequestsClaimOnce(): void
    {
        $take = new \ReflectionMethod(Maintenance::class, 'take');
        $m = $this->app->maintenance();
        // First run ever: both requests read "no row", both try to insert it.
        $now = self::at('2027-01-14 03:00:00');
        $this->assertTrue($take->invoke($m, null, $now));
        $this->assertFalse($take->invoke($m, null, $now + 1));
        // Next day: both requests read the same value, both try to replace it.
        $last = (string)$now;
        $next = self::at('2027-01-15 03:00:00');
        $this->assertTrue($take->invoke($m, $last, $next));
        $this->assertFalse($take->invoke($m, $last, $next + 1));
        $this->assertSame((string)$next, $this->lastRun());
    }

    public function testSpringForwardDayOf23HoursStillRuns(): void
    {
        // Summer time starts on 28/03/2027: from 03:00 on the 27th to 03:00 on the 28th there are 23 hours.
        $a = self::at('2027-03-27 03:00:00');
        $b = self::at('2027-03-28 03:00:00');
        $this->assertSame(23 * 3600, $b - $a);
        $this->assertTrue($this->ranAt($a));
        $this->assertTrue($this->ranAt($b));
    }

    public function testFallBackRepeatedHourRunsOnce(): void
    {
        // Summer time ends on 31/10/2027: 02:30 comes twice, an hour apart, on the same day.
        $first = (new \DateTimeImmutable('2027-10-31 02:30:00+02:00'))->getTimestamp();
        $second = (new \DateTimeImmutable('2027-10-31 02:30:00+01:00'))->getTimestamp();
        $this->assertSame(3600, $second - $first);
        $this->assertTrue($this->ranAt($first));
        $this->assertFalse($this->ranAt($second));
        // The day has 25 hours: the cron at 03:00 the next day runs.
        $this->assertTrue($this->ranAt(self::at('2027-11-01 03:00:00')));
    }

    public function testAutomaticBackupOncePerDayAndNotBlockedByOtherBackups(): void
    {
        $s = $this->app->settings();
        $s->set('backup_auto', '1');
        // A manual backup and one taken before an update, earlier the same day: they update backup_last
        // (shown in the panel) but are not the automatic backup of the day.
        $this->app->backups()->create(null, 'manuale');
        $this->app->backups()->create(null, 'aggiornamento');
        $this->assertNotSame('0', $s->get('backup_last', '0'));

        $day1 = self::at('2027-01-14 03:00:00');
        $this->assertSame(1, $this->app->maintenance()->run($day1)['backup']);
        $this->assertSame((string)$day1, $s->get('backup_auto_last', ''));
        // A second run the same day (maintenance:run from the command line) takes no second backup.
        $this->assertSame(0, $this->app->maintenance()->run(self::at('2027-01-14 22:00:00'))['backup']);
        // Next day, a few seconds short of 24 hours: a new one.
        sleep(1); // backup file names carry the second
        $this->assertSame(1, $this->app->maintenance()->run(self::at('2027-01-15 02:59:55'))['backup']);
        $this->assertCount(2, $this->autoBackups());
    }

    public function testAutomaticBackupFollowsTheDailyRunAfterAPanelVisit(): void
    {
        $this->app->settings()->set('backup_auto', '1');
        $this->app->maintenance()->runIfDue(self::at('2027-01-14 15:00:00'));
        sleep(1);
        $this->app->maintenance()->runIfDue(self::at('2027-01-15 03:00:00'));
        $this->assertCount(2, $this->autoBackups());
    }

    public function testUpdatedSiteTakesTheLastAutomaticBackupFromItsArchive(): void
    {
        // A site from before 0.65: automatic backups on, one taken this morning, no backup_auto_last.
        $s = $this->app->settings();
        $s->set('backup_auto', '1');
        $this->app->backups()->create(null, 'auto');
        $taken = $this->app->backups()->list()[0]['mtime'];
        $this->assertSame('', $s->get('backup_auto_last', ''));
        // The same day: no second automatic backup, and the time is now stored.
        $this->assertSame(0, $this->app->maintenance()->run($taken + 60)['backup']);
        $this->assertSame((string)$taken, $s->get('backup_auto_last', ''));
        $this->assertCount(1, $this->autoBackups());
    }

    public function testNoAutomaticArchiveYetMeansDue(): void
    {
        $this->app->settings()->set('backup_auto', '1');
        $this->assertSame(1, $this->app->maintenance()->run()['backup']);
    }

    public function testRetentionUsesTheGivenMoment(): void
    {
        $this->app->settings()->set('audit_retention_days', '30');
        $this->app->audit()->record(null, 'test.old', null, null, '127.0.0.1', 'test');
        $db = $this->app->db();
        $db->run("UPDATE {audit_log} SET created_at = ? WHERE action = 'test.old'", ['2026-11-01 00:00:00']);
        // Two weeks after the row, not thirty days: it stays, whatever the real clock says.
        $this->app->maintenance()->run(self::at('2026-11-15 03:00:00'));
        $this->assertSame(1, (int)$db->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'test.old'"));
        // Forty days after: it goes.
        $this->app->maintenance()->run(self::at('2026-12-11 03:00:00'));
        $this->assertSame(0, (int)$db->value("SELECT COUNT(*) FROM {audit_log} WHERE action = 'test.old'"));
    }
}
