<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Update;

/**
 * Moves the code of one version out of the way and the code of another into place, item by item (one rename each),
 * and puts it back. Self-contained on purpose: before an update this file is copied next to the rescue script, so
 * the previous version can be restored even when the new code cannot start.
 */
final class CodeSwap
{
    /**
     * Moves each item of $root into $previous and the same item of $staging into $root. Items the old installation
     * did not have are listed in $previous/absent.json so a restore removes them. On failure everything moved so far
     * is put back and an exception is thrown.
     * $tag marks the copy as belonging to one update (previous/.tag), written before anything moves.
     * @param list<string> $items
     */
    public static function apply(string $root, string $staging, string $previous, array $items, string $tag = ''): void
    {
        if (file_exists($previous) || !@mkdir($previous . '/public', 0750, true)) {
            throw new \RuntimeException('Impossibile preparare la copia della versione attuale.');
        }
        file_put_contents($previous . '/.tag', $tag);
        $absent = array_values(array_filter($items, static fn(string $i): bool => !file_exists($root . '/' . $i)));
        file_put_contents($previous . '/absent.json', (string)json_encode($absent));
        foreach ($items as $item) {
            $ok = true;
            if (file_exists($root . '/' . $item)) {
                $ok = @rename($root . '/' . $item, $previous . '/' . $item);
            }
            if ($ok && file_exists($staging . '/' . $item)) {
                $ok = @rename($staging . '/' . $item, $root . '/' . $item);
            }
            if (!$ok) {
                self::restore($root, $previous, $items, $staging . '.undo');
                throw new \RuntimeException('Impossibile sostituire ' . $item . ': il codice precedente è stato rimesso a posto.');
            }
        }
        self::resetOpcache();
    }

    /**
     * Puts back every item found in $previous; items the previous version did not have are removed. What is moved
     * out goes to $trash and is deleted. Idempotent: running it again after a partial run finishes the job.
     * @param list<string> $items
     * @return list<string> problems (empty when everything is back)
     */
    public static function restore(string $root, string $previous, array $items, string $trash): array
    {
        $problems = [];
        $absent = is_file($previous . '/absent.json') ? json_decode((string)file_get_contents($previous . '/absent.json'), true) : [];
        $absent = is_array($absent) ? $absent : [];
        @mkdir($trash . '/public', 0750, true);
        foreach ($items as $item) {
            $old = $previous . '/' . $item;
            $cur = $root . '/' . $item;
            if (file_exists($old)) {
                if (file_exists($cur) && !@rename($cur, $trash . '/' . $item)) {
                    $problems[] = $item;
                    continue;
                }
                if (!@rename($old, $cur)) {
                    $problems[] = $item;
                }
            } elseif (in_array($item, $absent, true) && file_exists($cur) && !@rename($cur, $trash . '/' . $item)) {
                $problems[] = $item;
            }
        }
        self::rrmdir($trash);
        self::resetOpcache();
        return $problems;
    }

    public static function rrmdir(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                self::rrmdir($dir . '/' . $f);
            }
        }
        @rmdir($dir);
    }

    private static function resetOpcache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }
}
