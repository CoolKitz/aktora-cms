<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

use Aktora\Core\App;
use Aktora\Core\SiteTime;
use Aktora\Users\Roles;

/**
 * Scheduled publication without cron. The time of the next due item is kept in a small file read on every
 * request: nothing touches the database until something is actually due, and the work runs on the first
 * request after that moment.
 *
 * Whoever scheduled an item lends it their authority, checked again when it runs: if they can no longer
 * publish (deactivated, deleted, demoted), the publication or proposal does not happen.
 */
final class Scheduler
{
    /** With nothing scheduled, look again after this long anyway (e.g. after a backup restore). */
    private const IDLE_RECHECK = 3600;

    public function __construct(private App $app)
    {
    }

    public function runIfDue(): void
    {
        $file = $this->nextFile();
        $raw = @file_get_contents($file);
        // A marker further away than the idle recheck cannot come from refresh(): treat it as due.
        if ($raw !== false && ctype_digit(trim($raw)) && strlen(trim($raw)) <= 12 && (int)trim($raw) > time() && (int)trim($raw) <= time() + self::IDLE_RECHECK) {
            return;
        }
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $lock = @fopen($file . '.lock', 'c');
        if ($lock === false) {
            $this->warn('cannot open the scheduler lock in storage/cache: scheduled publications are not running');
            return;
        }
        try {
            // Another request is already on it: serve this one without waiting.
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return;
            }
            $this->run();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Applies everything due now: proposals first (so that a page published at the same minute goes online
     * with them), then publications, then withdrawals.
     * @return array{applied:int, published:int, unpublished:int, cancelled:int}
     */
    public function run(): array
    {
        $now = $this->app->db()->now();
        $done = ['applied' => 0, 'published' => 0, 'unpublished' => 0, 'cancelled' => 0];
        try {
            $this->runDue($now, $done);
        } finally {
            try {
                // The proposal emails of assistants that can publish, once their wait is over.
                $this->app->notifier()->flushDue();
            } catch (\Throwable $e) {
                $this->app->logger()->warning('Scheduler: proposal emails: ' . $e->getMessage());
            }
            // Even if something failed halfway, what did change must not keep being served from the cache.
            if ($done['applied'] + $done['published'] + $done['unpublished'] > 0) {
                $this->app->pageCache()->clear();
            }
            $this->refresh();
        }
        return $done;
    }

    /** @param array{applied:int, published:int, unpublished:int, cancelled:int} $done */
    private function runDue(string $now, array &$done): void
    {
        $db = $this->app->db();

        $proposals = $db->fetchAll(
            'SELECT id, page_id, apply_user_id, apply_token_id, apply_base FROM {page_revisions} WHERE pending = 1 AND apply_at IS NOT NULL AND apply_at <= ? ORDER BY apply_at, id',
            [$now]
        );
        foreach ($proposals as $r) {
            $rid = (int)$r['id'];
            $pageId = (int)$r['page_id'];
            $uid = self::id($r['apply_user_id']);
            // Claim it first: a concurrent run on another server must not apply it twice.
            if ($db->run('UPDATE {page_revisions} SET apply_at = NULL, apply_user_id = NULL, apply_token_id = NULL, apply_base = NULL WHERE id = ? AND apply_at IS NOT NULL', [$rid])->rowCount() !== 1) {
                continue;
            }
            $reason = !$this->canPublish($uid) ? 'author_cannot_publish' : (!$this->tokenAllows(self::id($r['apply_token_id'])) ? 'token_cannot_publish' : null);
            $page = $this->app->pages()->find($pageId);
            $rev = $page !== null ? $this->app->pages()->revision($pageId, $rid) : null;
            if ($reason === null && ($page === null || $rev === null || ($r['apply_base'] !== null && $this->app->pages()->applyBase($page, (string)$rev['html']) !== $r['apply_base']))) {
                // Applying it now would undo whatever was changed on the page since it was scheduled, or put online
                // a fragment it calls in a version nobody approved.
                $reason = 'page_changed';
            }
            if ($reason === null && ProposalCode::refused($this->app, $rev, (string)$page['html']) !== []) {
                // Code its author could not write (a proposal saved before 0.60.1): never applied, also when scheduled.
                $reason = 'proposal_code';
            }
            if ($reason !== null) {
                $this->record($uid, 'page.schedule_cancelled', $pageId, ['revision' => $rid, 'reason' => $reason]);
                $done['cancelled']++;
                continue;
            }
            $changes = \Aktora\Notify\ChangeList::compute($page, $rev, \Aktora\Notify\ChangeList::PAGE);
            $previous = (int)$db->value('SELECT MAX(id) FROM {page_revisions} WHERE page_id = ? AND pending = 0', [$pageId]);
            if ($this->app->pages()->applyRevision($pageId, $rid, $uid)) {
                $this->record($uid, 'page.proposal_scheduled_apply', $pageId, ['revision' => $rid]);
                $this->tellAiPublished(
                    self::id($r['apply_token_id']),
                    $pageId,
                    (string)$page['title'],
                    $changes,
                    $this->app->notifier()->takeSummary('page', $rid),
                    $previous > 0 ? '/admin/pages/' . $pageId . '/revisions/' . $previous . '/diff' : ''
                );
                $this->app->notifier()->proposalDecided('page', $pageId, (string)$page['title'], $rev['user_id'] !== null ? (int)$rev['user_id'] : null, 'applied', $uid);
                $done['applied']++;
            }
        }

        $due = $db->fetchAll("SELECT id, slug, title, schedule_user_id, schedule_token_id FROM {pages} WHERE status = 'draft' AND publish_at IS NOT NULL AND publish_at <= ?", [$now]);
        foreach ($due as $p) {
            $id = (int)$p['id'];
            $uid = self::id($p['schedule_user_id']);
            $reason = !$this->canPublish($uid) ? 'author_cannot_publish' : (!$this->tokenAllows(self::id($p['schedule_token_id'])) ? 'token_cannot_publish' : null);
            if ($reason !== null) {
                $db->run('UPDATE {pages} SET publish_at = NULL WHERE id = ?', [$id]);
                $this->record($uid, 'page.schedule_cancelled', $id, ['slug' => $p['slug'], 'reason' => $reason]);
                $done['cancelled']++;
                continue;
            }
            $ok = $db->run(
                "UPDATE {pages} SET status = 'published', published_at = COALESCE(published_at, ?), updated_at = ?, publish_at = NULL WHERE id = ? AND status = 'draft' AND publish_at IS NOT NULL AND publish_at <= ?",
                [$now, $now, $id, $now]
            )->rowCount() === 1;
            if ($ok) {
                $this->record($uid, 'page.scheduled_publish', $id, ['slug' => $p['slug']]);
                $this->tellAiPublished(self::id($p['schedule_token_id']), $id, (string)($p['title'] ?? $p['slug']), [], '', '');
                $done['published']++;
            }
        }

        // Taking a page offline is the conservative direction: it happens even if its author can no longer publish.
        $expired = $db->fetchAll("SELECT id, slug, schedule_user_id FROM {pages} WHERE status = 'published' AND unpublish_at IS NOT NULL AND unpublish_at <= ?", [$now]);
        foreach ($expired as $p) {
            $id = (int)$p['id'];
            $ok = $db->run(
                "UPDATE {pages} SET status = 'draft', updated_at = ?, unpublish_at = NULL WHERE id = ? AND status = 'published' AND unpublish_at IS NOT NULL AND unpublish_at <= ?",
                [$now, $id, $now]
            )->rowCount() === 1;
            if ($ok) {
                $this->record(self::id($p['schedule_user_id']), 'page.scheduled_unpublish', $id, ['slug' => $p['slug']]);
                $done['unpublished']++;
            }
        }
        // A withdrawal date left on a page that is no longer online has nothing left to do.
        $db->run("UPDATE {pages} SET unpublish_at = NULL WHERE status <> 'published' AND publish_at IS NULL AND unpublish_at IS NOT NULL AND unpublish_at <= ?", [$now]);
    }

    /** Recomputes when the next item is due. Call it after any change to a schedule. */
    public function refresh(): void
    {
        $db = $this->app->db();
        $times = array_filter([
            $db->value("SELECT MIN(publish_at) FROM {pages} WHERE status = 'draft' AND publish_at IS NOT NULL"),
            $db->value("SELECT MIN(unpublish_at) FROM {pages} WHERE unpublish_at IS NOT NULL AND (status = 'published' OR publish_at IS NOT NULL)"),
            $db->value('SELECT MIN(apply_at) FROM {page_revisions} WHERE pending = 1 AND apply_at IS NOT NULL'),
        ], static fn($v) => is_string($v) && $v !== '');
        $next = time() + self::IDLE_RECHECK;
        $mail = $this->app->notifier()->nextDue();
        if ($mail !== null) {
            $next = min($next, $mail);
        }
        foreach ($times as $t) {
            $ts = SiteTime::timestamp($t);
            if ($ts !== null) {
                $next = min($next, $ts);
            }
        }
        $file = $this->nextFile();
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0750, true);
        }
        if (@file_put_contents($file, (string)$next, LOCK_EX) === false) {
            $this->warn('cannot write storage/cache/schedule-next: the scheduler checks the database on every request');
        }
    }

    /**
     * An assistant's token (or its OAuth connection) must still exist, not be revoked, belong to credentials that
     * were not changed since, and still carry pages:publish. Null = scheduled from the panel.
     */
    private function tokenAllows(?int $tokenId): bool
    {
        if ($tokenId === null) {
            return true;
        }
        $db = $this->app->db();
        $t = $db->fetch('SELECT t.scopes, t.revoked_at, t.created_at, t.grant_id, u.auth_changed_at FROM {api_tokens} t JOIN {users} u ON u.id = t.user_id WHERE t.id = ?', [$tokenId]);
        if ($t === null) {
            return false;
        }
        if ($t['grant_id'] !== null) {
            // OAuth access tokens live an hour and are replaced on refresh: what lasts is the connection.
            // Same rule as OAuthServer::usableGrant: changed credentials make the connection unusable, so what it
            // scheduled must not go online either.
            $g = $db->fetch('SELECT scopes, revoked_at, created_at FROM {oauth_grants} WHERE id = ?', [(int)$t['grant_id']]);
            if ($g === null || $g['revoked_at'] !== null) {
                return false;
            }
            if ($t['auth_changed_at'] !== null && (string)$t['auth_changed_at'] >= (string)$g['created_at']) {
                return false;
            }
            return in_array('pages:publish', explode(' ', (string)$g['scopes']), true);
        }
        if ($t['revoked_at'] !== null) {
            return false;
        }
        if ($t['auth_changed_at'] !== null && (string)$t['auth_changed_at'] >= (string)$t['created_at']) {
            return false;
        }
        return in_array('pages:publish', explode(' ', (string)$t['scopes']), true);
    }

    /**
     * A change an assistant had scheduled went online: the approvers get the "published" email (only for assistants;
     * what a person scheduled from the panel they already know).
     * @param list<array{field:string, added:int, removed:int, whole:bool}> $changes
     */
    private function tellAiPublished(?int $tokenId, int $pageId, string $title, array $changes, string $summary, string $backPath): void
    {
        if ($tokenId === null) {
            return;
        }
        try {
            $t = $this->app->db()->fetch('SELECT t.name, u.username FROM {api_tokens} t JOIN {users} u ON u.id = t.user_id WHERE t.id = ?', [$tokenId]);
            $this->app->notifier()->aiPublished(
                'page_scheduled',
                'page:' . $pageId,
                $title,
                (string)($t['name'] ?? ''),
                (string)($t['username'] ?? ''),
                $changes,
                $summary,
                $backPath,
                '/admin/pages/' . $pageId . '/revisions'
            );
        } catch (\Throwable $e) {
            $this->app->logger()->warning('Scheduler: published email: ' . $e->getMessage());
        }
    }

    private static function id(mixed $v): ?int
    {
        return $v === null ? null : (int)$v;
    }

    /** At most one warning an hour, so an unwritable storage does not flood the log. */
    private function warn(string $message): void
    {
        try {
            $limiter = $this->app->limiter();
            if ($limiter->used('scheduler-warning', 'site', 3600) === 0) {
                $limiter->consume('scheduler-warning', 'site', 1, 3600);
                $this->app->logger()->warning('Scheduler: ' . $message);
            }
        } catch (\Throwable) {
        }
    }

    private function canPublish(?int $userId): bool
    {
        if ($userId === null) {
            return false;
        }
        $u = $this->app->db()->fetch('SELECT role, status, totp_enabled FROM {users} WHERE id = ?', [$userId]);
        if ($u === null || $u['status'] !== 'active' || !Roles::can((string)$u['role'], 'publish_pages')) {
            return false;
        }
        return !$this->app->auth()->requires2fa((string)$u['role']) || (int)$u['totp_enabled'] === 1;
    }

    /** @param array<string,mixed> $details */
    private function record(?int $userId, string $action, int $pageId, array $details): void
    {
        $this->app->audit()->record($userId, $action, 'page', (string)$pageId, 'system', 'aktora', $details + ['scheduled' => true]);
    }

    private function nextFile(): string
    {
        return $this->app->storageDir() . '/cache/schedule-next';
    }
}
