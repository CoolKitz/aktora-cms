<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Tests\AppTestCase;

final class RateLimiterTest extends AppTestCase
{
    public function testLockoutAfterMaxAttempts(): void
    {
        $l = $this->app->limiter();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(0, $l->retryAfter('login', 'bob', 3, 900, 600));
            $l->hit('login', 'bob', 900);
        }
        $wait = $l->retryAfter('login', 'bob', 3, 900, 600);
        $this->assertGreaterThan(0, $wait);
        $this->assertLessThanOrEqual(600, $wait);
        $this->assertSame(0, $l->retryAfter('login', 'alice', 3, 900, 600));
        $this->assertSame(0, $l->retryAfter('login', 'BOB', 3, 900, 600) === 0 ? 1 : 0, 'identifier is case-insensitive');
        $l->clear('login', 'bob');
        $this->assertSame(0, $l->retryAfter('login', 'bob', 3, 900, 600));
    }

    public function testIpv6AddressesOfOneBlockShareACounter(): void
    {
        $l = $this->app->limiter();
        $l->hit('form', '2001:db8:1:2::1', 600);
        $l->hit('form', '2001:db8:1:2:ffff::9', 600);
        $this->assertSame(2, $l->used('form', '2001:db8:1:2::abcd', 600));
        $this->assertSame(0, $l->used('form', '2001:db8:1:3::1', 600), 'another /64 is another counter');
    }
}
