<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Redirects;

use Aktora\Core\App;
use Aktora\Core\Request;

/**
 * The addresses visitors asked for and did not find, counted (no IPs, only the referring site's host), so that
 * the frequent ones can become redirects. Bounded: at most MAX_ROWS addresses, the least requested go first.
 */
final class NotFoundLog
{
    public const MAX_ROWS = 1000;
    /** Parameters that identify old pages (WordPress and similar): the only ones kept, never tokens or emails. */
    private const KEPT_PARAMS = ['p', 'page_id', 'cat', 'tag', 'm', 'author', 'post_type', 'lang', 'id', 'page'];
    private const PRUNE = 100;
    /** Probes by vulnerability scanners and bots: noise, never pages that existed. */
    private const NOISE = '#(^/(wp-(admin|login|content|includes|json|config)|xmlrpc|\.env|\.git|\.svn|\.aws|\.ds_store|cgi-bin|phpmyadmin|pma|vendor|config|server-status|actuator|owa|ecp|autodiscover|boaform|hnap1)\b)|\.(php\d?|asp|aspx|jsp|cgi|env|ini|sql|bak|old|swp|log|yml|yaml|config|map)$#i';

    public function __construct(private App $app)
    {
    }

    public static function isNoise(string $path): bool
    {
        return preg_match(self::NOISE, $path) === 1 || str_contains($path, '..');
    }

    public function record(Request $request): void
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true) || self::isNoise($request->path)) {
            return;
        }
        $q = Redirects::normalizeQuery(array_intersect_key($request->query, array_flip(self::KEPT_PARAMS)));
        $path = mb_strtolower($request->path) . ($q !== '' ? '?' . $q : '');
        if (
            strlen($path) > 191 || !mb_check_encoding($path, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
            // Invisible and direction characters (Unicode Tags, bidi, zero-width, line separators): no real old page
            // has them, and the list reaches the assistant through list_not_found.
            || preg_match('/[\p{Cf}\p{Zl}\p{Zp}\x{80}-\x{9F}]/u', $path) === 1
        ) {
            return;
        }
        $referrer = null;
        $ref = parse_url($request->header('referer') ?? '', PHP_URL_HOST);
        if (is_string($ref) && $ref !== '' && strlen($ref) <= 191 && preg_match('/^[A-Za-z0-9.\-]+$/', $ref) === 1 && strcasecmp($ref, $request->host) !== 0) {
            $referrer = strtolower($ref);
        }
        $db = $this->app->db();
        $now = $db->now();
        try {
            $updated = $db->run('UPDATE {not_found} SET hits = hits + 1, last_seen = ?, referrer = COALESCE(?, referrer) WHERE path = ?', [$now, $referrer, $path])->rowCount();
            if ($updated > 0) {
                return;
            }
            if ((int)$db->value('SELECT COUNT(*) FROM {not_found}') >= self::MAX_ROWS) {
                $old = array_map('intval', array_column($db->fetchAll('SELECT id FROM {not_found} ORDER BY hits ASC, last_seen ASC LIMIT ' . self::PRUNE), 'id'));
                if ($old !== []) {
                    $db->run('DELETE FROM {not_found} WHERE id IN (' . implode(',', $old) . ')');
                }
            }
            $db->insert('not_found', ['path' => $path, 'hits' => 1, 'referrer' => $referrer, 'first_seen' => $now, 'last_seen' => $now]);
        } catch (\Throwable) {
            // A concurrent insert of the same address, or a full disk: the visitor still gets the 404 page.
        }
    }

    /** @return list<array<string,mixed>> most requested first */
    public function all(int $limit = 200): array
    {
        return $this->app->db()->fetchAll('SELECT * FROM {not_found} ORDER BY hits DESC, last_seen DESC LIMIT ' . max(1, min(1000, $limit)));
    }

    public function count(): int
    {
        return (int)$this->app->db()->value('SELECT COUNT(*) FROM {not_found}');
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->app->db()->fetch('SELECT * FROM {not_found} WHERE id = ?', [$id]);
    }

    public function delete(int $id): void
    {
        $this->app->db()->delete('not_found', ['id' => $id]);
    }

    /** Forget an address once a redirect handles it. */
    public function forget(string $source): void
    {
        $this->app->db()->run('DELETE FROM {not_found} WHERE path = ?', [$source]);
    }

    public function clear(): void
    {
        $this->app->db()->run('DELETE FROM {not_found}');
    }

    /** Addresses not requested for $days days (maintenance). */
    public function prune(int $days = 90): int
    {
        return $this->app->db()->run('DELETE FROM {not_found} WHERE last_seen < ?', [gmdate('Y-m-d H:i:s', time() - $days * 86400)])->rowCount();
    }
}
