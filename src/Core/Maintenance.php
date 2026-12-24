<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

/**
 * Daily housekeeping without cron (shared hosting): triggered after admin responses or via `bin/aktora maintenance:run`.
 * Applies GDPR retention, purges rate-limit rows, sends the Hub's email of problems and takes the automatic backup.
 *
 * "Daily" means once per calendar day in the site's time zone, not every 24 hours: a hosting cron that calls the
 * site once a day (at 3 for example) must not be skipped because a visit to the panel ran it at 15 the day before,
 * or because the cron arrives a few seconds early, or because the day has 23 hours (summer time).
 */
final class Maintenance
{
    public function __construct(private App $app)
    {
    }

    /** $now: the moment to judge by (a Unix time), for the tests. */
    public function runIfDue(?int $now = null): void
    {
        if ($this->claim($now ?? time())) {
            $this->run($now);
        }
    }

    /** @return array<string,int> */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $s = $this->app->settings();
        $db = $this->app->db();
        $summary = ['submissions' => 0, 'audit' => 0, 'backup' => 0, 'pruned' => 0];

        $formDays = (int)$s->get('form_retention_days', '0');
        if ($formDays > 0) {
            $summary['submissions'] = $db->run('DELETE FROM {form_submissions} WHERE created_at < ?', [gmdate('Y-m-d H:i:s', $now - $formDays * 86400)])->rowCount();
        }
        $auditDays = (int)$s->get('audit_retention_days', '365');
        if ($auditDays > 0) {
            $summary['audit'] = $db->run('DELETE FROM {audit_log} WHERE created_at < ?', [gmdate('Y-m-d H:i:s', $now - $auditDays * 86400)])->rowCount();
        }
        $this->app->limiter()->purgeOlderThan(86400);
        $this->app->media()->purgeTemporary();
        $this->app->mediaVariants()->prune($this->app->mediaRepo()->versions());
        $this->app->oauth()->purge();
        $this->app->notFoundLog()->prune(90);
        $this->app->crawlers()->prune();
        $this->app->wpImport()->prune();
        $this->app->passwordReset()->purge();
        $this->app->loginLink()->purge();
        $this->app->invitations()->purge();
        $this->app->stats()->prune();
        if ($this->app->tools()->enabled('search')) {
            // Finishes an index left half built by a large change (an import), without waiting for a search.
            $this->app->searchIndex()->sync(20.0);
        }
        try {
            $this->app->statsExport()->monthlyMailIfDue();
        } catch (\Throwable $e) {
            $this->app->logger()->error('Monthly statistics email: ' . $e->getMessage());
        }

        // backup_auto_last, not backup_last: a manual backup, or the one taken before an update, does not count as
        // the automatic backup of the day.
        if ($s->get('backup_auto', '0') === '1' && $this->newDay($this->lastAutoBackup(), $now)) {
            try {
                $this->app->backups()->create(null, 'auto');
                $s->set('backup_auto_last', (string)$now);
                $summary['backup'] = 1;
                $summary['pruned'] = $this->app->backups()->prune(max(1, (int)$s->get('backup_keep', '7')));
            } catch (\Throwable $e) {
                $this->app->logger()->error('Automatic backup failed: ' . $e->getMessage());
            }
        }
        // The backups taken before each update: the last five (the newest one is the way back of the last update).
        $summary['pruned'] += $this->app->backups()->prune(5, 'aggiornamento');

        // After the backup: a slow update server must not eat the time the backup needs.
        try {
            $this->app->hub()->dailyDigest();
        } catch (\Throwable $e) {
            $this->app->logger()->error('Hub digest: ' . $e->getMessage());
        }
        if (array_sum($summary) > 0) {
            $this->app->audit()->record(null, 'maintenance', null, null, 'system', 'aktora', $summary);
        }
        return $summary;
    }

    /**
     * Unix time of the last automatic backup. Sites updated from before 0.64.1 have no backup_auto_last yet: it is
     * taken once from the newest "-auto-" archive, so the update does not add a second automatic backup that day
     * (and prune() does not drop a day of history for it).
     */
    private function lastAutoBackup(): string
    {
        $s = $this->app->settings();
        $last = $s->get('backup_auto_last', '');
        if ($last !== '') {
            return $last;
        }
        $newest = 0;
        foreach ($this->app->backups()->list() as $b) {
            if (str_contains($b['name'], '-auto-')) {
                $newest = max($newest, $b['mtime']);
            }
        }
        if ($newest === 0) {
            return '';
        }
        $s->set('backup_auto_last', (string)$newest);
        return (string)$newest;
    }

    /** Whether $now falls on a later calendar day (site zone) than the Unix time in $last; true when $last is empty. */
    private function newDay(string $last, int $now): bool
    {
        if (!ctype_digit($last)) {
            return true;
        }
        $time = $this->app->time();
        // Compared as strings ("Y-m-d"): a $last in the future (clock moved back) is not a new day.
        return $time->day($now) > $time->day((int)$last);
    }

    /** Compare-and-set on settings so that concurrent requests run maintenance only once a day. */
    private function claim(int $now): bool
    {
        $db = $this->app->db();
        $last = $db->value('SELECT value FROM {settings} WHERE ' . $db->quoteIdent('key') . ' = ?', ['maintenance_last']);
        return $this->take($last === null ? null : (string)$last, $now);
    }

    /** The write half of claim(): only one of the requests that read the same $last gets true. */
    private function take(?string $last, int $now): bool
    {
        $db = $this->app->db();
        $k = $db->quoteIdent('key');
        if ($last === null) {
            try {
                $db->run("INSERT INTO {settings} ($k, value) VALUES (?, ?)", ['maintenance_last', (string)$now]);
                return true;
            } catch (\Throwable) {
                return false;
            }
        }
        if (!$this->newDay($last, $now)) {
            return false;
        }
        return $db->run("UPDATE {settings} SET value = ? WHERE $k = ? AND value = ?", [(string)$now, 'maintenance_last', $last])->rowCount() === 1;
    }
}
