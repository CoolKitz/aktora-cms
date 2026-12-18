<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\I18n;

/**
 * Texts of the panel (not of the site: that is SiteText). The Italian text is the key: t('Pagina salvata.') gives
 * the English of lang/en/*.php (next to this file: the folder travels with every update, like all of src/) when the panel speaks English, otherwise the Italian itself, so a missing
 * translation never shows a code. Placeholders are {name}; their values are plain text like the rest.
 *
 * The language is the user's choice (Profilo) or the site's (Impostazioni, chosen at installation). It is
 * resolved once per request by the resolver App sets; inLanguage() runs something in another language (an email
 * to someone who reads English while an Italian is signed in).
 */
final class PanelText
{
    public const LANGUAGES = ['it' => 'Italiano', 'en' => 'English'];
    public const DEFAULT = 'it';

    private static ?string $lang = null;
    /** @var (\Closure(): string)|null */
    private static ?\Closure $resolver = null;
    /** @var array<string, array<string,string>> */
    private static array $dicts = [];
    private static ?string $dir = null;

    public static function isLanguage(string $lang): bool
    {
        return isset(self::LANGUAGES[$lang]);
    }

    /** @param \Closure(): string $resolver */
    public static function setResolver(\Closure $resolver): void
    {
        self::$resolver = $resolver;
        self::$lang = null;
    }

    /** Forget the language of this request (a sign-in, a change in the profile): asked again at the next text. */
    public static function reset(): void
    {
        self::$lang = null;
    }

    public static function lang(): string
    {
        if (self::$lang === null) {
            $lang = self::$resolver !== null ? (self::$resolver)() : self::DEFAULT;
            self::$lang = self::known($lang);
        }
        return self::$lang;
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function inLanguage(string $lang, callable $fn): mixed
    {
        $before = self::$lang;
        self::$lang = self::known($lang);
        try {
            return $fn();
        } finally {
            self::$lang = $before;
        }
    }

    /**
     * Taint is followed call by call (specialize): a visitor's value in one message does not mark every text.
     * @param array<string, string|int|float> $vars
     * @psalm-taint-specialize
     */
    public static function t(string $it, array $vars = []): string
    {
        $lang = self::lang();
        $text = $lang === self::DEFAULT ? $it : (self::dict($lang)[$it] ?? $it);
        if ($vars === []) {
            return $text;
        }
        $pairs = [];
        foreach ($vars as $k => $v) {
            $pairs['{' . $k . '}'] = (string)$v;
        }
        return strtr($text, $pairs);
    }

    /**
     * A text with markup: the translation is escaped, then the placeholders take the HTML the caller built (and
     * escaped) itself, e.g. html('Apri {a}le impostazioni{/a}.', ['a' => '<a href="…">', '/a' => '</a>']).
     * @param array<string, string> $html
     * @psalm-taint-specialize
     */
    public static function html(string $it, array $html = []): string
    {
        $lang = self::lang();
        $text = $lang === self::DEFAULT ? $it : (self::dict($lang)[$it] ?? $it);
        $pairs = [];
        foreach ($html as $k => $v) {
            $pairs['{' . $k . '}'] = $v;
        }
        return strtr(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'), $pairs);
    }

    /** A number written the way the panel's language writes it: 1.234,5 in Italian, 1,234.5 in English. */
    public static function number(int|float $n, int $decimals = 0): string
    {
        return self::lang() === 'en' ? number_format($n, $decimals, '.', ',') : number_format($n, $decimals, ',', '.');
    }

    /**
     * A size in bytes for people: "850 KB", "1,2 MB" ("1.2 MB" in English).
     */
    public static function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => self::number($bytes / 1024 ** 3, 1) . ' GB',
            $bytes >= 1024 ** 2 => self::number($bytes / 1024 ** 2, 1) . ' MB',
            $bytes >= 1024 => self::number($bytes / 1024, 0) . ' KB',
            default => $bytes . ' B',
        };
    }

    /**
     * A word typed to confirm something dangerous ("ELIMINA"): the Italian word or its translation in the panel's
     * language, whatever the case and the spaces around it.
     */
    public static function typed(string $typed, string $it): bool
    {
        $typed = mb_strtoupper(trim($typed));
        return $typed !== '' && ($typed === mb_strtoupper($it) || $typed === mb_strtoupper(self::t($it)));
    }

    /**
     * The texts of the panel's JavaScript (lang/<lang>/js.php) for the page, or [] in Italian: the scripts look
     * their Italian texts up in it (T('…') in public/assets/*.js).
     * @return array<string,string>
     */
    public static function scriptTexts(): array
    {
        $lang = self::lang();
        if ($lang === self::DEFAULT) {
            return [];
        }
        $file = self::dir() . '/' . self::known($lang) . '/js.php';
        $all = is_file($file) ? require $file : [];
        return is_array($all) ? array_filter($all, 'is_string') : [];
    }

    /**
     * All the translations of a language (Italian => translation), from lang/<lang>/*.php.
     * @return array<string,string>
     */
    public static function dict(string $lang): array
    {
        if (!isset(self::$dicts[$lang])) {
            $all = [];
            foreach (glob(self::dir() . '/' . self::known($lang) . '/*.php') ?: [] as $file) {
                $part = require $file;
                foreach (is_array($part) ? $part : [] as $it => $tr) {
                    if (is_string($tr)) {
                        $all[(string)$it] ??= $tr;
                    }
                }
            }
            self::$dicts[$lang] = $all;
        }
        return self::$dicts[$lang];
    }

    /**
     * One of the languages of the panel, written here, never the text that was asked (a setting, a user's choice):
     * it ends up in paths of lang/ and in the pages.
     */
    private static function known(string $lang): string
    {
        return match ($lang) {
            'en' => 'en',
            default => 'it',
        };
    }

    private static function dir(): string
    {
        return self::$dir ??= __DIR__ . '/lang';
    }
}
