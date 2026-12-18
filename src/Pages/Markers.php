<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

/**
 * Limits on the markers a page (or snippet) may hold: each different list, snippet or form marker costs a query and
 * a render on every view, so a page full of them could take the site down. Beyond the limit a marker stays an
 * inert comment; saving such a page is refused with the reason.
 */
final class Markers
{
    /** Different <!--elenco:…--> lists per page. */
    public const MAX_LISTS = 20;
    /** Different <!--snippet:…--> keys per page. */
    public const MAX_SNIPPETS = 50;
    /** Different <!--form:…--> forms per page. */
    public const MAX_FORMS = 20;

    public const SNIPPET = '/<!--\s*snippet\s*:\s*([a-z0-9-]{1,60})\s*-->/i';
    public const FORM = '/<!--\s*form\s*:\s*([a-z0-9-]{1,80})\s*-->/i';

    /**
     * The different keys of one kind, in the order they first appear, at most $max.
     * @return list<string>
     */
    public static function keys(string $pattern, string $html, int $max): array
    {
        if (!str_contains($html, '<!--') || preg_match_all($pattern, $html, $m) === 0) {
            return [];
        }
        return array_slice(array_values(array_unique(array_map('strtolower', $m[1]))), 0, $max);
    }

    /**
     * The different lists of a page, as PageList keys with prefix and number, at most MAX_LISTS.
     * @return list<array{0:string, 1:string}> prefix and number as written
     */
    public static function lists(string $html): array
    {
        if (!str_contains($html, '<!--') || preg_match_all(PageList::MARKER, $html, $m, PREG_SET_ORDER) === 0) {
            return [];
        }
        $out = [];
        foreach ($m as $l) {
            $key = PageList::key($l[1], $l[2] ?? '');
            if (!isset($out[$key])) {
                if (count($out) >= self::MAX_LISTS) {
                    break;
                }
                $out[$key] = [$l[1], $l[2] ?? ''];
            }
        }
        return array_values($out);
    }

    /**
     * Why the markers of this html are too many, for the person saving it.
     * @return list<string>
     */
    public static function errors(string $html): array
    {
        if (!str_contains($html, '<!--')) {
            return [];
        }
        $errors = [];
        $count = static function (string $pattern, int $group) use ($html): int {
            return preg_match_all($pattern, $html, $m) > 0 ? count(array_unique(array_map('strtolower', $m[$group]))) : 0;
        };
        $lists = preg_match_all(PageList::MARKER, $html, $m, PREG_SET_ORDER) > 0
            ? count(array_unique(array_map(static fn(array $l): string => PageList::key($l[1], $l[2] ?? ''), $m)))
            : 0;
        if ($lists > self::MAX_LISTS) {
            $errors[] = \Aktora\I18n\PanelText::t('Troppi elenchi di pagine (<!--elenco:…-->): al massimo {max} diversi per pagina, qui ce ne sono {n}.', ['max' => self::MAX_LISTS, 'n' => $lists]);
        }
        if (($n = $count(self::SNIPPET, 1)) > self::MAX_SNIPPETS) {
            $errors[] = \Aktora\I18n\PanelText::t('Troppi frammenti diversi (<!--snippet:…-->): al massimo {max} per pagina, qui ce ne sono {n}.', ['max' => self::MAX_SNIPPETS, 'n' => $n]);
        }
        if (($n = $count(self::FORM, 1)) > self::MAX_FORMS) {
            $errors[] = \Aktora\I18n\PanelText::t('Troppi moduli diversi (<!--form:…-->): al massimo {max} per pagina, qui ce ne sono {n}.', ['max' => self::MAX_FORMS, 'n' => $n]);
        }
        return $errors;
    }
}
