<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

/**
 * Dates are stored in UTC ("Y-m-d H:i:s"); people read and type them in the site's time zone.
 */
final class SiteTime
{
    public const DEFAULT_ZONE = 'Europe/Rome';
    /** Short month names in the languages of the panel (\Aktora\I18n\PanelText). */
    private const MONTHS = [
        'it' => ['gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'],
        'en' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
    ];

    private \DateTimeZone $zone;

    public function __construct(string $zone)
    {
        $this->zone = new \DateTimeZone(self::isValidZone($zone) ? $zone : self::DEFAULT_ZONE);
    }

    public static function isValidZone(string $zone): bool
    {
        return in_array($zone, \DateTimeZone::listIdentifiers(), true);
    }

    public function zoneName(): string
    {
        return $this->zone->getName();
    }

    /** The calendar day ("Y-m-d") of a Unix time in the site zone: the unit of the daily jobs. */
    public function day(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($this->zone)->format('Y-m-d');
    }

    /** "17 nov 2026, 22:26" in the site zone; '' for an empty or unreadable value. */
    public function format(?string $utc, bool $seconds = false): string
    {
        $d = $this->local($utc);
        if ($d === null) {
            return '';
        }
        return $d->format('j') . ' ' . self::month($d) . ' ' . $d->format($seconds ? 'Y, H:i:s' : 'Y, H:i');
    }

    /**
     * Short form for lists: "oggi 23:23", "ieri 02:16", "27 nov 14:05"; the year only when it is not this one.
     * $now: the moment to compare with (a Unix time).
     */
    public function short(?string $utc, int $now): string
    {
        $d = $this->local($utc);
        if ($d === null) {
            return '';
        }
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($d->getTimezone());
        $day = $d->format('Y-m-d');
        return match (true) {
            $day === $today->format('Y-m-d') => \Aktora\I18n\PanelText::t('oggi {time}', ['time' => $d->format('H:i')]),
            $day === $today->modify('-1 day')->format('Y-m-d') => \Aktora\I18n\PanelText::t('ieri {time}', ['time' => $d->format('H:i')]),
            $d->format('Y') === $today->format('Y') => $d->format('j') . ' ' . self::month($d) . ' ' . $d->format('H:i'),
            default => $this->format($utc),
        };
    }

    private static function month(\DateTimeInterface $d): string
    {
        return (self::MONTHS[\Aktora\I18n\PanelText::lang()] ?? self::MONTHS['it'])[(int)$d->format('n') - 1];
    }

    /** Value for an <input type="datetime-local">. */
    public function input(?string $utc): string
    {
        return $this->local($utc)?->format('Y-m-d\TH:i') ?? '';
    }

    /** ISO 8601 with the site's offset, for machines (MCP). */
    public function iso(?string $utc): ?string
    {
        return $this->local($utc)?->format('Y-m-d\TH:i:sP');
    }

    /** Unix timestamp of a stored UTC date, or null. */
    public static function timestamp(?string $utc): ?int
    {
        if ($utc === null || $utc === '') {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $utc, new \DateTimeZone('UTC'));
        return $d === false ? null : $d->getTimestamp();
    }

    /**
     * Reads a date typed by a person or sent by an assistant and returns it in UTC storage format.
     * Without an explicit offset ("2026-11-20T09:00", "2026-11-20 09:00") it is site time; "…Z" or "…+01:00" are honoured.
     */
    public function parse(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 40) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $value) !== 1) {
            return null;
        }
        $hasOffset = preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $value) === 1;
        try {
            $d = new \DateTimeImmutable(str_replace(' ', 'T', $value), $hasOffset ? null : $this->zone);
        } catch (\Exception) {
            return null;
        }
        // Reject impossible dates that PHP would silently roll over (31 Feb → 3 Mar, 24:00 → next day), with or
        // without an explicit offset: $d keeps the offset it was written with.
        $local = $hasOffset ? $d : $d->setTimezone($this->zone);
        if ($local->format('Y-m-d H:i') !== substr(str_replace('T', ' ', $value), 0, 16)) {
            return null;
        }
        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function local(?string $utc): ?\DateTimeImmutable
    {
        $ts = self::timestamp($utc);
        return $ts === null ? null : (new \DateTimeImmutable('@' . $ts))->setTimezone($this->zone);
    }
}
