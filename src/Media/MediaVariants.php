<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Media;

use Aktora\Update\CodeSwap;

/**
 * Reduced copies of the images in the media (/media/ID/name?w=800), made the first time they are asked for and kept
 * in storage/cache/media/<id>/: no rows in the database, the folder goes with the file (deleted, replaced, restored)
 * and maintenance removes what is left over. WebP when this server can write it, otherwise the original format.
 */
final class MediaVariants
{
    /** The only widths made: any other request goes up to the next one, so nobody can fill the disk with sizes. */
    public const WIDTHS = [320, 480, 640, 800, 1024, 1280, 1600, 1920];
    private const KINDS = ['image/jpeg', 'image/png', 'image/webp'];
    /** Bumped when the way variants are made changes: every address gets a new version, browsers fetch again. */
    private const REVISION = '1';

    /** Quality of the lossy WebP tried for PNG originals (photos saved as PNG), next to the lossless one. */
    private const PNG_LOSSY_QUALITY = 90;

    /** @param \Closure():void|null $onHeavy called when a copy turns out heavier than its original (cached pages must drop it) */
    public function __construct(private MediaService $media, private string $dir, private int $quality, private ?\Closure $onHeavy = null)
    {
    }

    /**
     * Whether the copy of $width is heavier than its original: then the srcset leaves it out (it still exists, with
     * the right width, for an address that asks for it).
     * @param array<string,mixed> $m
     */
    public function heavy(array $m, int $width): bool
    {
        return is_file($this->dir . '/' . (int)$m['id'] . '/' . $this->version($m) . '-' . $width . '.heavy');
    }

    /** @param array<string,mixed> $m a row of media */
    public static function resizable(array $m): bool
    {
        return in_array((string)($m['mime'] ?? ''), self::KINDS, true)
            && (int)($m['width'] ?? 0) > self::WIDTHS[0] && (int)($m['height'] ?? 0) > 0;
    }

    /**
     * The version in the addresses Aktora writes (?v=…): changes with the file and with the quality of the variants,
     * so an address with the current version can be kept by the browser for a year.
     * @param array<string,mixed> $m
     */
    public function version(array $m): string
    {
        return substr(hash('sha256', (string)($m['hash'] ?? '') . '|' . $this->quality . '|' . self::REVISION), 0, 12);
    }

    /**
     * The widths below the original's, the ones a srcset offers besides the original.
     * @param array<string,mixed> $m
     * @return list<int>
     */
    public static function widthsFor(array $m): array
    {
        if (!self::resizable($m)) {
            return [];
        }
        $w = (int)$m['width'];
        return array_values(array_filter(self::WIDTHS, static fn(int $x): bool => $x < $w));
    }

    /**
     * The width served for a request of $w: the first allowed one not smaller, or null for the original (as large
     * or larger than the original, or not an image that has variants).
     * @param array<string,mixed> $m
     */
    public static function pick(array $m, int $w): ?int
    {
        foreach (self::widthsFor($m) as $x) {
            if ($x >= $w) {
                return $x;
            }
        }
        return null;
    }

    /** Whether the variants are written as WebP (GD built with WebP). */
    public static function webp(): bool
    {
        return function_exists('imagewebp') && (imagetypes() & IMG_WEBP) !== 0;
    }

    /**
     * The variant of $width, made now when missing; null when it cannot be made at this moment (another one took too
     * long, not enough memory, GD failed): the original is served this time. A copy is never replaced by the
     * original for good, even when not lighter: its width must be the one the srcset says.
     * @param array<string,mixed> $m
     * @return array{path:string, mime:string, ext:string}|null
     */
    public function file(array $m, int $width): ?array
    {
        if (!in_array($width, self::widthsFor($m), true)) {
            return null;
        }
        $folder = $this->dir . '/' . (int)$m['id'];
        $base = $folder . '/' . $this->version($m) . '-' . $width;
        if (($found = self::existing($base)) !== null) {
            return $found;
        }
        $source = $this->media->absolutePath((string)$m['filename']);
        if ($source === null || !is_file($source)) {
            return null;
        }
        if (!is_dir($folder) && !@mkdir($folder, 0750, true) && !is_dir($folder)) {
            return null;
        }
        // One variant at a time on the whole site: a burst of requests does not pile up PHP processes that each
        // decode a large image, nor keeps them waiting. After a very short wait the original stands in.
        $lock = @fopen($this->dir . '/.making', 'c');
        if ($lock === false) {
            return null;
        }
        try {
            $deadline = microtime(true) + 0.15;
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) > $deadline) {
                    return null;
                }
                usleep(25_000);
            }
            if (($found = self::existing($base)) !== null) {
                return $found;
            }
            $made = $this->make($source, $m, $width);
            if ($made === null) {
                return null;
            }
            [$bytes, $ext] = $made;
            $target = $base . '.' . $ext;
            $tmp = $base . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, $bytes) === false || !@rename($tmp, $target)) {
                @unlink($tmp);
                return null;
            }
            @chmod($target, 0640);
            if (strlen($bytes) >= (int)filesize($source)) {
                @touch($base . '.heavy');
                if ($this->onHeavy !== null) {
                    ($this->onHeavy)();
                }
            }
            return ['path' => $target, 'mime' => self::MIMES[$ext], 'ext' => $ext];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private const MIMES = ['webp' => 'image/webp', 'png' => 'image/png', 'jpg' => 'image/jpeg'];

    /**
     * The copy already on disk, in whichever format won; another request may have just written it.
     * @phpstan-impure
     * @return array{path:string, mime:string, ext:string}|null
     */
    private static function existing(string $base): ?array
    {
        foreach (self::MIMES as $ext => $mime) {
            clearstatcache(true, $base . '.' . $ext);
            if (is_file($base . '.' . $ext)) {
                return ['path' => $base . '.' . $ext, 'mime' => $mime, 'ext' => $ext];
            }
        }
        return null;
    }

    /**
     * The reduced image encoded as WebP (when this server can) and in the original's format; the lightest is kept.
     * A PNG is tried as lossless WebP (drawings, screenshots) and as lossy WebP at high quality (photos saved as
     * PNG, which lossless would make heavier than the original); photos use the site's quality.
     * @param array<string,mixed> $m
     * @return array{0:string, 1:'webp'|'png'|'jpg'}|null bytes and extension
     */
    private function make(string $source, array $m, int $width): ?array
    {
        $w = (int)$m['width'];
        $h = (int)$m['height'];
        $nh = max(1, (int)round((float)$h * (float)$width / (float)$w));
        // GD allocates ~5 bytes a pixel for the decoded original and for the copy, outside what PHP counts well.
        if (!MediaService::fitsInMemory(($w * $h + $width * $nh) * 5 + (int)filesize($source) * 3)) {
            return null;
        }
        $data = @file_get_contents($source);
        $img = $data !== false ? @imagecreatefromstring($data) : false;
        unset($data);
        if ($img === false) {
            return null;
        }
        if (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }
        $out = imagecreatetruecolor($width, $nh);
        if ($out === false) {
            return null;
        }
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, (int)imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $img, 0, 0, 0, 0, $width, $nh, imagesx($img), imagesy($img));
        unset($img);
        $png = (string)$m['mime'] === 'image/png';
        $own = match ((string)$m['mime']) {
            'image/png' => 'png', 'image/webp' => 'webp', default => 'jpg'
        };
        $best = null;
        $tries = [];
        if (self::webp()) {
            $tries[] = ['webp', $png ? IMG_WEBP_LOSSLESS : $this->quality];
            if ($png) {
                $tries[] = ['webp', self::PNG_LOSSY_QUALITY];
            }
        }
        if ($own !== 'webp' || !self::webp()) {
            $tries[] = [$own, $this->quality];
        }
        foreach ($tries as [$ext, $quality]) {
            ob_start();
            $ok = match ($ext) {
                'webp' => imagewebp($out, null, $quality),
                'png' => imagepng($out, null, 9),
                default => imagejpeg($out, null, $quality),
            };
            $bytes = ob_get_clean();
            if ($ok && is_string($bytes) && $bytes !== '' && ($best === null || strlen($bytes) < strlen($best[0]))) {
                $best = [$bytes, $ext];
            }
        }
        return $best;
    }

    /** Removes the variants of one file (deleted, replaced, restored). */
    public function forget(int $id): void
    {
        if ($id > 0) {
            CodeSwap::rrmdir($this->dir . '/' . $id);
        }
    }

    /** Removes every variant (the quality changed): they are made again when asked for. */
    public function clear(): void
    {
        foreach (@scandir($this->dir) ?: [] as $f) {
            if (ctype_digit($f)) {
                CodeSwap::rrmdir($this->dir . '/' . $f);
            }
        }
    }

    /**
     * What maintenance removes: folders of files that no longer exist, variants of an older version, temporary
     * files of a request that died.
     * @param array<int, array<string,mixed>> $media rows by id
     */
    public function prune(array $media): int
    {
        $n = 0;
        foreach (@scandir($this->dir) ?: [] as $f) {
            if (!ctype_digit($f)) {
                continue;
            }
            $m = $media[(int)$f] ?? null;
            if ($m === null) {
                CodeSwap::rrmdir($this->dir . '/' . $f);
                $n++;
                continue;
            }
            $current = $this->version($m) . '-';
            foreach (@scandir($this->dir . '/' . $f) ?: [] as $file) {
                $path = $this->dir . '/' . $f . '/' . $file;
                if (!is_file($path)) {
                    continue;
                }
                $stale = !str_starts_with($file, $current) || (str_ends_with($file, '.tmp') && time() - (int)filemtime($path) > 3600);
                if ($stale && @unlink($path)) {
                    $n++;
                }
            }
        }
        return $n;
    }
}
