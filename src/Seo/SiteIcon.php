<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Seo;

use Aktora\Core\App;

/**
 * The icon of the public site (favicon), made from one image of the media (SEO e condivisione → "Icona del sito"):
 * 32 px for the browsers' tabs (/favicon.ico and /favicon-32.png), 180 px for iPhone (/apple-touch-icon.png, on
 * white: iOS would put a transparent icon on black) and 192 px for Android (/icon-192.png). A non-square image is
 * fitted inside the square, never cut. The sizes are drawn once and kept in the cache, named after the image and
 * its content, so replacing the image or choosing another one makes new ones.
 */
final class SiteIcon
{
    /** route => [size, opaque background] */
    public const FILES = [
        'favicon-32.png' => [32, false],
        'apple-touch-icon.png' => [180, true],
        'icon-192.png' => [192, false],
    ];

    public function __construct(private App $app)
    {
    }

    /**
     * The media chosen as icon, when it is still a public image GD can read.
     * @return array<string,mixed>|null
     */
    public function media(): ?array
    {
        $id = (int)$this->app->settings()->get('site_icon', '0');
        $m = $id > 0 ? $this->app->mediaRepo()->find($id) : null;
        if ($m === null || $m['visibility'] !== 'public' || !in_array((string)$m['mime'], ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
            return null;
        }
        return $m;
    }

    /**
     * The tags for the head of a public page; none without an icon. The browser asks for /favicon.ico by itself.
     * @return list<array{key:string, html:string}>
     */
    public function tags(): array
    {
        if ($this->media() === null) {
            return [];
        }
        $base = $this->app->url('/');
        $v = $this->version();
        return [
            ['key' => 'link:icon', 'html' => '<link rel="icon" type="image/png" sizes="32x32" href="' . $base . 'favicon-32.png?v=' . $v . '">'],
            ['key' => 'link:icon', 'html' => '<link rel="icon" type="image/png" sizes="192x192" href="' . $base . 'icon-192.png?v=' . $v . '">'],
            ['key' => 'link:apple-touch-icon', 'html' => '<link rel="apple-touch-icon" href="' . $base . 'apple-touch-icon.png?v=' . $v . '">'],
        ];
    }

    /** The PNG for one of FILES (or favicon.ico, which is the 32 px one), drawn when missing; null without an icon. */
    public function png(string $name): ?string
    {
        if ($name === 'favicon.ico') {
            $name = 'favicon-32.png';
        }
        $m = $this->media();
        if ($m === null || !isset(self::FILES[$name])) {
            return null;
        }
        [$size, $opaque] = self::FILES[$name];
        $dir = $this->app->storageDir() . '/cache/icons';
        $file = $dir . '/' . (int)$m['id'] . '-' . $this->version() . '-' . $size . '.png';
        if (is_file($file)) {
            return (string)file_get_contents($file);
        }
        $source = $this->app->media()->absolutePath((string)$m['filename']);
        $img = $source !== null ? @imagecreatefromstring((string)file_get_contents($source)) : false;
        if (!$img instanceof \GdImage) {
            return null;
        }
        $png = self::draw($img, $size, $opaque);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        foreach (glob($dir . '/' . (int)$m['id'] . '-*-' . $size . '.png') ?: [] as $old) {
            @unlink($old);
        }
        @file_put_contents($file, $png, LOCK_EX);
        return $png;
    }

    /** Changes when the chosen image or its content changes ("Sostituisci" keeps the id). */
    private function version(): string
    {
        $m = $this->media();
        return $m === null ? '0' : substr(hash('sha256', (int)$m['id'] . '|' . (string)$m['filename'] . '|' . (string)($m['size'] ?? '') . '|' . (string)($m['updated_at'] ?? $m['created_at'] ?? '')), 0, 12);
    }

    private static function draw(\GdImage $img, int $size, bool $opaque): string
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $scale = (float)$size / (float)max($w, $h, 1);
        $dw = max(1, (int)round((float)$w * $scale));
        $dh = max(1, (int)round((float)$h * $scale));
        $out = imagecreatetruecolor($size, $size);
        if ($opaque) {
            imagefill($out, 0, 0, (int)imagecolorallocate($out, 255, 255, 255));
        } else {
            imagealphablending($out, false);
            imagefill($out, 0, 0, (int)imagecolorallocatealpha($out, 0, 0, 0, 127));
            imagealphablending($out, true);
        }
        imagecopyresampled($out, $img, intdiv($size - $dw, 2), intdiv($size - $dh, 2), 0, 0, $dw, $dh, $w, $h);
        imagesavealpha($out, !$opaque);
        ob_start();
        imagepng($out, null, 9);
        return (string)ob_get_clean();
    }
}
