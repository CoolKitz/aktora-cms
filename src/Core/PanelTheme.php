<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

/**
 * The look of the panel: style (Vetro / Lavanda) and appearance (automatic with the computer, light, dark). Each
 * user chooses in the profile; who has not chosen gets the site default of Impostazioni. Pages before sign-in
 * (login, password reset, invitation) use the site's style and follow the computer.
 */
final class PanelTheme
{
    public const THEMES = ['glass' => 'Vetro', 'lavanda' => 'Lavanda'];
    public const APPEARANCES = ['auto' => 'Automatico', 'light' => 'Chiaro', 'dark' => 'Scuro'];
    public const DEFAULT_THEME = 'glass';
    public const DEFAULT_APPEARANCE = 'auto';

    /**
     * @param array<string,mixed>|null $user
     * @return array{theme: string, appearance: string}
     */
    public static function resolve(Settings $settings, ?array $user): array
    {
        $theme = self::theme($settings->get('panel_theme', self::DEFAULT_THEME));
        $appearance = $user === null ? 'auto' : self::appearance($settings->get('panel_appearance', self::DEFAULT_APPEARANCE));
        if ($user !== null) {
            $theme = self::theme((string)($user['theme'] ?? ''), $theme);
            $appearance = self::appearance((string)($user['appearance'] ?? ''), $appearance);
        }
        return ['theme' => $theme, 'appearance' => $appearance];
    }

    /** A known style, else $fallback. Only names from the list ever reach the page. */
    public static function theme(string $v, string $fallback = self::DEFAULT_THEME): string
    {
        foreach (array_keys(self::THEMES) as $k) {
            if ($k === $v) {
                return $k;
            }
        }
        return $fallback;
    }

    public static function appearance(string $v, string $fallback = self::DEFAULT_APPEARANCE): string
    {
        foreach (array_keys(self::APPEARANCES) as $k) {
            if ($k === $v) {
                return $k;
            }
        }
        return $fallback;
    }
}
