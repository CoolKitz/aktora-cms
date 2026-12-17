<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

/**
 * Daily housekeeping without cron (shared hosting): triggered after admin responses or via `bin/aktora maintenance:run`.
 * Applies GDPR retention, purges rate-limit rows, sends the Hub's email of problems and takes the automatic backup.
 */
final class Maintenance
{
    private const INTERVAL = 86400;

    public function __construct(private App $app)
    {
    }

    public function runIfDue(): void
    {
        if ($this->claim()) {
            $this->run();
        }
    }

    /** @return array<string,int> */
    public function run(): array
    {
        $s = $this->app->settings();
        $db = $this->app->db();
        $summary = ['submissions' => 0, 'audit' => 0, 'backup' => 0, 'pruned' => 0];

        $formDays = (int)$s->get('form_retention_days', '0');
        if ($formDays > 0) {
            $summary['submissions'] = $db->run('DELETE FROM {form_submissions} WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - $formDays * 86400)])->rowCount();
        }
        $auditDays = (int)$s->get('audit_retention_days', '365');
        if ($auditDays > 0) {
            $summary['audit'] = $db->run('DELETE FROM {audit_log} WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - $auditDays * 86400)])->rowCount();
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

        if ($s->get('backup_auto', '0') === '1' && time() - (int)$s->get('backup_last', '0') >= self::INTERVAL - 600) {
            try {
                $this->app->backups()->create(null, 'auto');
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

    /** Compare-and-set on settings so that concurrent requests run maintenance only once. */
    private function claim(): bool
    {
        $db = $this->app->db();
        $k = $db->quoteIdent('key');
        $now = time();
        $last = $db->value("SELECT value FROM {settings} WHERE $k = ?", ['maintenance_last']);
        if ($last === null) {
            try {
                $db->run("INSERT INTO {settings} ($k, value) VALUES (?, ?)", ['maintenance_last', (string)$now]);
                return true;
            } catch (\Throwable) {
                return false;
            }
        }
        if ($now - (int)$last < self::INTERVAL) {
            return false;
        }
        return $db->run("UPDATE {settings} SET value = ? WHERE $k = ? AND value = ?", [(string)$now, 'maintenance_last', (string)$last])->rowCount() === 1;
    }
}
