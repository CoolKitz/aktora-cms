<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Forms;

use Aktora\Core\Database;

final class FormRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM {forms} WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findBySlug(string $slug): ?array
    {
        return $this->db->fetch('SELECT * FROM {forms} WHERE slug = ?', [$slug]);
    }

    /** @return list<array<string,mixed>> */
    public function all(): array
    {
        return $this->db->fetchAll(
            'SELECT f.*, (SELECT COUNT(*) FROM {form_submissions} s WHERE s.form_id = f.id) AS submissions,
                    (SELECT COUNT(*) FROM {form_submissions} s WHERE s.form_id = f.id AND s.status = \'new\') AS unread
             FROM {forms} f ORDER BY f.name ASC'
        );
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM {forms}');
    }

    public function countUnread(): int
    {
        return (int)$this->db->value("SELECT COUNT(*) FROM {form_submissions} WHERE status = 'new'");
    }

    /** @param array<string,mixed> $data */
    public function create(array $data): int
    {
        $now = $this->db->now();
        $data['created_at'] = $now;
        $data['updated_at'] = $now;
        return $this->db->insert('forms', $data);
    }

    /** @param array<string,mixed> $data */
    public function update(int $id, array $data): void
    {
        $data['updated_at'] = $this->db->now();
        $this->db->update('forms', $data, ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->transaction(function (Database $db) use ($id): void {
            $db->delete('form_submissions', ['form_id' => $id]);
            $db->delete('form_pages', ['form_id' => $id]);
            $db->delete('forms', ['id' => $id]);
        });
    }

    public function slugExists(string $slug, ?int $exceptId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM {forms} WHERE slug = ?';
        $params = [$slug];
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        return (int)$this->db->value($sql, $params) > 0;
    }

    /** @param array<string,mixed> $data */
    public function addSubmission(int $formId, array $data, string $ip, string $userAgent): int
    {
        return $this->db->insert('form_submissions', [
            'form_id' => $formId,
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ip' => mb_substr($ip, 0, 45),
            'user_agent' => mb_substr($userAgent, 0, 500),
            'status' => 'new',
            'created_at' => $this->db->now(),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function submissions(int $formId, int $limit = 100, int $offset = 0): array
    {
        $limit = max(1, min(1000, $limit));
        $offset = max(0, $offset);
        $rows = $this->db->fetchAll('SELECT * FROM {form_submissions} WHERE form_id = ? ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset, [$formId]);
        foreach ($rows as &$row) {
            $decoded = json_decode((string)$row['data'], true);
            $row['fields'] = is_array($decoded) ? $decoded : [];
        }
        return $rows;
    }

    public function countSubmissions(int $formId): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM {form_submissions} WHERE form_id = ?', [$formId]);
    }

    public function markRead(int $formId): void
    {
        $this->db->run("UPDATE {form_submissions} SET status = 'read' WHERE form_id = ? AND status = 'new'", [$formId]);
    }

    public function deleteSubmission(int $formId, int $submissionId): void
    {
        $this->db->delete('form_submissions', ['id' => $submissionId, 'form_id' => $formId]);
    }

    /**
     * Data-subject search: submissions whose field values contain $needle (case-insensitive).
     * @return list<array<string,mixed>>
     */
    public function search(string $needle, int $limit = 500): array
    {
        // "!" as the escape character: a backslash would be read differently by SQLite and MySQL/MariaDB.
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($needle)) . '%';
        $rows = $this->db->fetchAll(
            "SELECT s.*, f.name AS form_name, f.slug AS form_slug FROM {form_submissions} s JOIN {forms} f ON f.id = s.form_id
             WHERE LOWER(s.data) LIKE ? ESCAPE '!' ORDER BY s.id DESC LIMIT " . max(1, min(5000, $limit)),
            [$like]
        );
        $out = [];
        $n = mb_strtolower($needle);
        foreach ($rows as $row) {
            $fields = json_decode((string)$row['data'], true);
            if (!is_array($fields)) {
                continue;
            }
            foreach ($fields as $v) {
                if (is_scalar($v) && str_contains(mb_strtolower((string)$v), $n)) {
                    $row['fields'] = $fields;
                    $out[] = $row;
                    break;
                }
            }
        }
        return $out;
    }

    /** @param list<int> $ids */
    public function deleteSubmissions(array $ids): int
    {
        $deleted = 0;
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $deleted += $this->db->run("DELETE FROM {form_submissions} WHERE id IN ($placeholders)", $chunk)->rowCount();
        }
        return $deleted;
    }

    /** @return list<int> pages listed for a form: where it goes ('pages') or where it doesn't ('all') */
    public function pageIds(int $formId): array
    {
        return array_map('intval', array_column($this->db->fetchAll('SELECT page_id FROM {form_pages} WHERE form_id = ? ORDER BY page_id', [$formId]), 'page_id'));
    }

    /** @param list<int> $pageIds */
    public function setPageIds(int $formId, array $pageIds): void
    {
        $this->db->transaction(function (Database $db) use ($formId, $pageIds): void {
            $db->delete('form_pages', ['form_id' => $formId]);
            foreach (array_unique($pageIds) as $pid) {
                $db->insert('form_pages', ['form_id' => $formId, 'page_id' => $pid]);
            }
        });
    }

    /**
     * Active forms inserted automatically into a page, in creation order.
     * @return array{top: list<string>, bottom: list<string>} slugs
     */
    public function automaticFor(int $pageId, string $lang = ''): array
    {
        $out = ['top' => [], 'bottom' => []];
        $rows = $this->db->fetchAll("SELECT id, slug, placement, position, placement_lang FROM {forms} WHERE placement <> 'none' AND active = 1 ORDER BY id");
        if ($rows === []) {
            return $out;
        }
        $listed = $pageId > 0
            ? array_map('intval', array_column($this->db->fetchAll('SELECT form_id FROM {form_pages} WHERE page_id = ?', [$pageId]), 'form_id'))
            : [];
        foreach ($rows as $r) {
            $isListed = in_array((int)$r['id'], $listed, true);
            if ($r['placement'] === 'all' ? !$isListed && \Aktora\Snippets\SnippetRepository::langMatches((string)$r['placement_lang'], $lang) : $isListed) {
                $out[$r['position'] === 'top' ? 'top' : 'bottom'][] = (string)$r['slug'];
            }
        }
        return $out;
    }

    /**
     * @param list<string> $slugs
     * @return list<array<string,mixed>>
     */
    public function findBySlugs(array $slugs): array
    {
        if ($slugs === []) {
            return [];
        }
        return $this->db->fetchAll('SELECT * FROM {forms} WHERE slug IN (' . implode(',', array_fill(0, count($slugs), '?')) . ')', $slugs);
    }

    public static function isValidSlug(string $slug): bool
    {
        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1 && strlen($slug) <= 80;
    }
}
