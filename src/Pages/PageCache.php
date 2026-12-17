<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

final class PageCache
{
    public function __construct(private string $dir)
    {
    }

    /** $ttlMinutes = 0: no expiry (kept until something invalidates it). */
    public function get(string $slug, int $ttlMinutes = 0): ?string
    {
        $file = $this->path($slug);
        if (!is_file($file)) {
            return null;
        }
        if ($ttlMinutes > 0) {
            // A long process (cron) may have stat()ed the file before: PHP would answer from its stat cache.
            clearstatcache(true, $file);
            $mtime = @filemtime($file);
            if ($mtime !== false && time() - $mtime > $ttlMinutes * 60) {
                @unlink($file);
                return null;
            }
        }
        $content = file_get_contents($file);
        return $content === false ? null : $content;
    }

    public function put(string $slug, string $html): void
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0750, true);
        }
        $file = $this->path($slug);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $html, LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
    }

    public function forget(string $slug): void
    {
        @unlink($this->path($slug));
    }

    public function clear(): void
    {
        foreach (glob($this->dir . '/*.html') ?: [] as $file) {
            @unlink($file);
        }
    }

    public function has(string $slug): bool
    {
        return is_file($this->path($slug));
    }

    /** @return array{count:int, bytes:int, oldest:?int, newest:?int} */
    public function stats(): array
    {
        $files = glob($this->dir . '/*.html') ?: [];
        $bytes = 0;
        $oldest = null;
        $newest = null;
        foreach ($files as $file) {
            $size = @filesize($file);
            $mtime = @filemtime($file);
            if ($size !== false) {
                $bytes += $size;
            }
            if ($mtime !== false) {
                $oldest = $oldest === null ? $mtime : min($oldest, $mtime);
                $newest = $newest === null ? $mtime : max($newest, $mtime);
            }
        }
        return ['count' => count($files), 'bytes' => $bytes, 'oldest' => $oldest, 'newest' => $newest];
    }

    /** The cache key for a page's slug: the home page is cached under the empty key (its public path is "/"). */
    public static function keyFor(string $slug, string $homeSlug): string
    {
        return $slug === $homeSlug ? '' : $slug;
    }

    private function path(string $slug): string
    {
        return $this->dir . '/' . hash('sha256', $slug) . '.html';
    }
}
