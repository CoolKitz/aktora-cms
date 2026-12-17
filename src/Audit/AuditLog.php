<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Audit;

use Aktora\Core\Database;

final class AuditLog
{
    public function __construct(private Database $db)
    {
    }

    /** @param array<string,mixed> $details */
    public function record(?int $userId, string $action, ?string $targetType, ?string $targetId, string $ip, string $userAgent, array $details = []): void
    {
        $this->db->insert('audit_log', [
            'user_id' => $userId,
            'action' => mb_substr($action, 0, 100),
            'target_type' => $targetType !== null ? mb_substr($targetType, 0, 50) : null,
            'target_id' => $targetId !== null ? mb_substr($targetId, 0, 100) : null,
            'ip' => mb_substr($ip, 0, 45),
            'user_agent' => mb_substr($userAgent, 0, 500),
            'details' => $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'created_at' => $this->db->now(),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 100, int $offset = 0): array
    {
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        return $this->db->fetchAll(
            'SELECT a.*, u.username FROM {audit_log} a LEFT JOIN {users} u ON u.id = a.user_id ORDER BY a.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM {audit_log}');
    }
}
