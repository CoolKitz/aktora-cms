<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Core\SiteTime;
use PHPUnit\Framework\TestCase;

final class SiteTimeTest extends TestCase
{
    public function testShortDates(): void
    {
        $t = new SiteTime('Europe/Rome');
        // 29 nov 2026, 23:30 in Rome.
        $now = (new \DateTimeImmutable('2026-11-29 23:30', new \DateTimeZone('Europe/Rome')))->getTimestamp();
        $this->assertSame('oggi 23:23', $t->short('2026-11-29 22:23:00', $now), 'UTC stored, shown in the site time');
        $this->assertSame('oggi 00:10', $t->short('2026-11-28 23:10:00', $now), 'the day of the site, not of UTC');
        $this->assertSame('ieri 02:16', $t->short('2026-11-28 01:16:00', $now));
        $this->assertSame('27 nov 14:05', $t->short('2026-11-27 13:05:00', $now));
        $this->assertSame('3 dic 2025, 09:00', $t->short('2025-12-03 08:00:00', $now), 'another year: the year too');
        $this->assertSame('', $t->short(null, $now));
    }
}
