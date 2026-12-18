<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

use Aktora\Core\SiteTime;
use Aktora\I18n\PanelText;

/**
 * Rules for the dates of a scheduled publication, shared by the panel and the MCP tools.
 */
final class ScheduleInput
{
    private const MAX_YEARS = 5;

    /**
     * @param string $status the status the page will have after saving ('draft' or 'published')
     * @param string $publish typed date or '' (site time unless it carries an offset)
     * @param string $unpublish typed date or ''
     * @param string $publishLabel how the first date is named in errors: 'di pubblicazione' or 'di applicazione' (a proposal)
     * @return array{0: ?string, 1: ?string, 2: list<string>} publish_at, unpublish_at (UTC), errors
     */
    public static function check(SiteTime $time, string $status, string $publish, string $unpublish, string $publishLabel = 'di pubblicazione'): array
    {
        $errors = [];
        $now = time();
        $limit = $now + self::MAX_YEARS * 366 * 86400;
        $read = static function (string $raw, string $what) use ($time, $now, $limit, &$errors): ?string {
            if (trim($raw) === '') {
                return null;
            }
            $utc = $time->parse($raw);
            $ts = SiteTime::timestamp($utc);
            if ($utc === null || $ts === null) {
                $errors[] = self::message('invalid', $what);
                return null;
            }
            if ($ts <= $now) {
                $errors[] = self::message('past', $what);
                return null;
            }
            if ($ts > $limit) {
                $errors[] = self::message('far', $what);
                return null;
            }
            return $utc;
        };
        // A page that is already going online now has no publication date to wait for.
        $publishAt = $status === 'published' ? null : $read($publish, $publishLabel);
        $unpublishAt = $read($unpublish, 'di ritiro');
        return [$publishAt, $unpublishAt, $errors];
    }

    /** An error about one of the dates, as a whole sentence in the language of the panel. */
    private static function message(string $error, string $what): string
    {
        $years = ['n' => self::MAX_YEARS];
        return match ($what) {
            'di ritiro' => match ($error) {
                'invalid' => PanelText::t('Data e ora di ritiro non valide.'),
                'past' => PanelText::t('La data di ritiro è già passata.'),
                default => PanelText::t('La data di ritiro è troppo lontana (al massimo {n} anni).', $years),
            },
            'di applicazione' => match ($error) {
                'invalid' => PanelText::t('Data e ora di applicazione non valide.'),
                'past' => PanelText::t('La data di applicazione è già passata.'),
                default => PanelText::t('La data di applicazione è troppo lontana (al massimo {n} anni).', $years),
            },
            default => match ($error) {
                'invalid' => PanelText::t('Data e ora di pubblicazione non valide.'),
                'past' => PanelText::t('La data di pubblicazione è già passata.'),
                default => PanelText::t('La data di pubblicazione è troppo lontana (al massimo {n} anni).', $years),
            },
        };
    }

    /**
     * Whether the final dates make sense together (run it after merging with the dates already stored).
     * @return list<string>
     */
    public static function consistency(string $status, ?string $publishAt, ?string $unpublishAt): array
    {
        if ($publishAt !== null && $unpublishAt !== null && $unpublishAt <= $publishAt) {
            return [PanelText::t('Il ritiro deve venire dopo la pubblicazione.')];
        }
        if ($unpublishAt !== null && $status !== 'published' && $publishAt === null) {
            return [PanelText::t('Una bozza non è online: il ritiro serve solo per una pagina pubblicata o con una data di pubblicazione.')];
        }
        return [];
    }
}
