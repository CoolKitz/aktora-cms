<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Media;

use Aktora\Core\Database;

final class MediaRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM {media} WHERE id = ?', [$id]);
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string,mixed>> by id
     */
    public function findMany(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->fetchAll('SELECT * FROM {media} WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $r) {
            $out[(int)$r['id']] = $r;
        }
        return $out;
    }

    /** @return array<int, array<string,mixed>> every file by id, only the fields that say what it is now */
    public function versions(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT id, mime, width, height, hash FROM {media}') as $r) {
            $out[(int)$r['id']] = $r;
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function all(int $limit = 200, int $offset = 0, ?int $folder = null): array
    {
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $where = $folder === null ? '' : ($folder === 0 ? 'WHERE m.folder_id IS NULL ' : 'WHERE m.folder_id = ? ');
        return $this->db->fetchAll('SELECT m.*, u.username FROM {media} m LEFT JOIN {users} u ON u.id = m.user_id ' . $where . 'ORDER BY m.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset, $folder !== null && $folder > 0 ? [$folder] : []);
    }

    /** File families shown in the media dashboard, as SQL conditions on the MIME type. */
    public const TYPES = [
        'images' => ['Immagini', "mime LIKE 'image/%'"],
        'av' => ['Video e audio', "(mime LIKE 'video/%' OR mime LIKE 'audio/%')"],
        'docs' => ['Documenti', "(mime = 'application/pdf' OR mime LIKE 'text/%' OR mime = 'application/json')"],
        'other' => ['Altro', "NOT (mime LIKE 'image/%' OR mime LIKE 'video/%' OR mime LIKE 'audio/%' OR mime = 'application/pdf' OR mime LIKE 'text/%' OR mime = 'application/json')"],
    ];
    /** Labels of TYPES in the language of the panel. */
    public static function typeLabel(string $type): string
    {
        return match ($type) {
            'images' => \Aktora\I18n\PanelText::t('Immagini'),
            'av' => \Aktora\I18n\PanelText::t('Video e audio'),
            'docs' => \Aktora\I18n\PanelText::t('Documenti'),
            'other' => \Aktora\I18n\PanelText::t('Altro'),
            default => self::TYPES[$type][0] ?? $type,
        };
    }

    public const SORTS = [
        'recent' => 'm.id DESC',
        'size' => 'm.size DESC, m.id DESC',
        // Files without an original size (uploaded before it was recorded) go last.
        'saved' => '(m.original_size IS NULL), (m.original_size - m.size) DESC, m.id DESC',
    ];

    /**
     * Files of one family (or all), in one of the SORTS orders, in one folder ($folder: null = everywhere, 0 = not
     * in a folder). Both keys come from the fixed lists above.
     * @return list<array<string,mixed>>
     */
    public function browse(string $type, string $sort, ?int $folder = null, int $limit = 200): array
    {
        $where = [];
        $params = [];
        if (isset(self::TYPES[$type])) {
            $where[] = str_replace('mime', 'm.mime', self::TYPES[$type][1]);
        }
        if ($folder === 0) {
            $where[] = 'm.folder_id IS NULL';
        } elseif ($folder !== null) {
            $where[] = 'm.folder_id = ?';
            $params[] = $folder;
        }
        $order = self::SORTS[$sort] ?? self::SORTS['recent'];
        return $this->db->fetchAll('SELECT m.*, u.username FROM {media} m LEFT JOIN {users} u ON u.id = m.user_id '
            . ($where !== [] ? 'WHERE ' . implode(' AND ', $where) . ' ' : '') . 'ORDER BY ' . $order . ' LIMIT ' . max(1, min(500, $limit)), $params);
    }

    public function countUnfiled(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM {media} WHERE folder_id IS NULL');
    }

    /**
     * Totals per family: files, space used now, and — over the files whose original size is known — what they
     * weighed when they arrived and what they weigh now.
     * @return array<string, array{label: string, files: int, size: int, measured: int, original: int, stored: int}>
     */
    public function savings(): array
    {
        $out = [];
        foreach (self::TYPES as $key => [, $where]) {
            $row = $this->db->fetch(
                "SELECT COUNT(*) AS files, COALESCE(SUM(size), 0) AS size,
                        COALESCE(SUM(CASE WHEN original_size IS NOT NULL THEN 1 ELSE 0 END), 0) AS measured,
                        COALESCE(SUM(original_size), 0) AS original,
                        COALESCE(SUM(CASE WHEN original_size IS NOT NULL THEN size ELSE 0 END), 0) AS stored
                 FROM {media} WHERE $where"
            ) ?? [];
            $out[$key] = [
                'label' => self::typeLabel($key), 'files' => (int)($row['files'] ?? 0), 'size' => (int)($row['size'] ?? 0),
                'measured' => (int)($row['measured'] ?? 0), 'original' => (int)($row['original'] ?? 0), 'stored' => (int)($row['stored'] ?? 0),
            ];
        }
        return $out;
    }

    public function count(): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM {media}');
    }

    /** @param array<string,mixed> $data */
    public function create(array $data): int
    {
        $data['created_at'] = $this->db->now();
        return $this->db->insert('media', $data);
    }

    public function setVisibility(int $id, string $visibility): void
    {
        $this->db->update('media', ['visibility' => $visibility], ['id' => $id]);
    }

    /** @param array<string,mixed> $fields */
    public function update(int $id, array $fields): void
    {
        $this->db->update('media', $fields, ['id' => $id]);
    }

    /**
     * File $id takes the stored file of row $from (just uploaded), which goes away; $previous is what $id held.
     * @param array<string,mixed> $previous
     */
    public function swapVersion(int $id, int $from, array $previous): void
    {
        $new = $this->find($from);
        if ($new === null) {
            return;
        }
        $this->db->transaction(function () use ($id, $from, $new, $previous): void {
            $fields = array_intersect_key($new, array_flip(['filename', 'original_name', 'mime', 'size', 'original_size', 'width', 'height', 'hash']));
            // The file name is unique: the row of the upload goes first.
            $this->db->delete('media', ['id' => $from]);
            $this->db->update('media', $fields + ['previous' => (string)json_encode($previous, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], ['id' => $id]);
        });
    }

    public function delete(int $id): void
    {
        $this->db->delete('media', ['id' => $id]);
    }
}
