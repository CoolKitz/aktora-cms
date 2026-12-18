<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Media;

use Aktora\Core\App;

/**
 * Folders of the media library: a label in the database, nested up to MAX_DEPTH levels. A file's address never
 * depends on its folder (/media/ID/name), so moving files or deleting a folder never breaks a link by itself.
 */
final class MediaFolders
{
    public const MAX_DEPTH = 3;
    public const MAX_NAME = 100;
    /** At most this many files moved in one request. */
    public const MAX_MOVE = 500;

    /** @var list<array{id:int, name:string, parent_id:?int}>|null */
    private ?array $rows = null;

    public function __construct(private App $app)
    {
    }

    /** @return list<array{id:int, name:string, parent_id:?int}> */
    private function rows(): array
    {
        return $this->rows ??= array_map(static fn(array $r): array => [
            'id' => (int)$r['id'],
            'name' => (string)$r['name'],
            'parent_id' => $r['parent_id'] !== null ? (int)$r['parent_id'] : null,
        ], $this->app->db()->fetchAll('SELECT id, name, parent_id FROM {media_folders} ORDER BY name'));
    }

    /** @return array{id:int, name:string, parent_id:?int}|null */
    public function find(int $id): ?array
    {
        foreach ($this->rows() as $r) {
            if ($r['id'] === $id) {
                return $r;
            }
        }
        return null;
    }

    /**
     * The folders in tree order (each parent before its children, names in order), with their depth (1-3), full
     * path ("Prodotti / Scarpe") and the files directly inside.
     * @return list<array{id:int, name:string, parent_id:?int, depth:int, path:string, files:int}>
     */
    public function tree(): array
    {
        $counts = [];
        foreach ($this->app->db()->fetchAll('SELECT folder_id, COUNT(*) AS n FROM {media} WHERE folder_id IS NOT NULL GROUP BY folder_id') as $c) {
            $counts[(int)$c['folder_id']] = (int)$c['n'];
        }
        $children = [];
        foreach ($this->rows() as $r) {
            $children[$r['parent_id'] ?? 0][] = $r;
        }
        $out = [];
        $walk = static function (int $parent, int $depth, string $prefix) use (&$walk, &$out, $children, $counts): void {
            foreach ($children[$parent] ?? [] as $r) {
                $path = $prefix === '' ? $r['name'] : $prefix . ' / ' . $r['name'];
                $out[] = $r + ['depth' => $depth, 'path' => $path, 'files' => $counts[$r['id']] ?? 0];
                // A row whose parent chain is broken never shows twice; nothing deeper than the limit is walked.
                if ($depth < self::MAX_DEPTH) {
                    $walk($r['id'], $depth + 1, $path);
                }
            }
        };
        $walk(0, 1, '');
        return $out;
    }

    /** @return array<int,string> folder id => full path */
    public function paths(): array
    {
        return array_column($this->tree(), 'path', 'id');
    }

    /** Depth of a folder (1 at the top), 0 when it does not exist. */
    public function depth(int $id): int
    {
        $depth = 0;
        $seen = [];
        while ($id > 0 && !isset($seen[$id]) && ($r = $this->find($id)) !== null) {
            $seen[$id] = true;
            $depth++;
            $id = $r['parent_id'] ?? 0;
        }
        return $depth;
    }

    /**
     * A folder and every folder under it.
     * @return list<int>
     */
    public function withDescendants(int $id): array
    {
        $ids = [$id];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($this->rows() as $r) {
                if ($r['parent_id'] === $ids[$i] && !in_array($r['id'], $ids, true)) {
                    $ids[] = $r['id'];
                }
            }
        }
        return $ids;
    }

    /**
     * The name as it will be saved, or an error message.
     * @return array{0:string, 1:?string}
     */
    public function cleanName(string $name, ?int $parentId, ?int $exceptId = null): array
    {
        $name = trim((string)preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', '', $name));
        $name = (string)preg_replace('/\s+/u', ' ', str_replace('/', '-', $name));
        if ($name === '') {
            return ['', \Aktora\I18n\PanelText::t('Scrivi un nome per la cartella.')];
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            return ['', \Aktora\I18n\PanelText::t('Il nome può avere al massimo {n} caratteri.', ['n' => self::MAX_NAME])];
        }
        foreach ($this->rows() as $r) {
            if ($r['parent_id'] === $parentId && $r['id'] !== $exceptId && mb_strtolower($r['name']) === mb_strtolower($name)) {
                return ['', \Aktora\I18n\PanelText::t('C\'è già una cartella con questo nome qui.')];
            }
        }
        return [$name, null];
    }

    /** @return array{id?:int, error?:string} */
    public function create(string $name, ?int $parentId): array
    {
        if ($parentId !== null) {
            $depth = $this->depth($parentId);
            if ($depth === 0) {
                return ['error' => \Aktora\I18n\PanelText::t('La cartella in cui crearla non esiste più.')];
            }
            if ($depth >= self::MAX_DEPTH) {
                return ['error' => \Aktora\I18n\PanelText::t('Le cartelle arrivano al massimo a {n} livelli.', ['n' => self::MAX_DEPTH])];
            }
        }
        [$clean, $error] = $this->cleanName($name, $parentId);
        if ($error !== null) {
            return ['error' => $error];
        }
        $id = $this->app->db()->insert('media_folders', ['name' => $clean, 'parent_id' => $parentId, 'created_at' => $this->app->db()->now()]);
        $this->rows = null;
        return ['id' => $id];
    }

    public function rename(int $id, string $name): ?string
    {
        $r = $this->find($id);
        if ($r === null) {
            return \Aktora\I18n\PanelText::t('Questa cartella non esiste più.');
        }
        [$clean, $error] = $this->cleanName($name, $r['parent_id'], $id);
        if ($error !== null) {
            return $error;
        }
        $this->app->db()->update('media_folders', ['name' => $clean], ['id' => $id]);
        $this->rows = null;
        return null;
    }

    /** Files directly or indirectly inside a folder. */
    public function fileCount(int $id): int
    {
        $ids = $this->withDescendants($id);
        return (int)$this->app->db()->value('SELECT COUNT(*) FROM {media} WHERE folder_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
    }

    /**
     * Deletes a folder and the folders under it. With $deleteFiles the files inside are deleted too (their links
     * stop working); otherwise they go back to "Senza cartella". Returns how many files were deleted or moved.
     */
    /** @return list<int> the files in this folder and in those under it */
    public function fileIdsIn(int $id): array
    {
        $ids = $this->withDescendants($id);
        $in = implode(',', array_fill(0, count($ids), '?'));
        return array_map('intval', array_column($this->app->db()->fetchAll("SELECT id FROM {media} WHERE folder_id IN ($in)", $ids), 'id'));
    }

    public function delete(int $id, bool $deleteFiles): int
    {
        if ($this->find($id) === null) {
            return 0;
        }
        $ids = $this->withDescendants($id);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $files = array_map('intval', array_column($this->app->db()->fetchAll("SELECT id FROM {media} WHERE folder_id IN ($in)", $ids), 'id'));
        if ($deleteFiles) {
            foreach ($files as $fileId) {
                $this->app->media()->delete($fileId);
            }
        } else {
            $this->app->db()->run("UPDATE {media} SET folder_id = NULL WHERE folder_id IN ($in)", $ids);
        }
        $this->app->db()->run("DELETE FROM {media_folders} WHERE id IN ($in)", $ids);
        $this->rows = null;
        return count($files);
    }

    /**
     * Puts files in a folder (null: "Senza cartella"). Returns how many moved; unknown ids are ignored.
     * @param list<int> $mediaIds
     */
    public function move(array $mediaIds, ?int $folderId): int
    {
        if ($folderId !== null && $this->find($folderId) === null) {
            return 0;
        }
        $ids = array_values(array_unique(array_filter($mediaIds, static fn(int $i): bool => $i > 0)));
        $ids = array_slice($ids, 0, self::MAX_MOVE);
        if ($ids === []) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $this->app->db()->run("UPDATE {media} SET folder_id = ? WHERE id IN ($in)", array_merge([$folderId], $ids));
        return (int)$this->app->db()->value("SELECT COUNT(*) FROM {media} WHERE id IN ($in)", $ids);
    }
}
