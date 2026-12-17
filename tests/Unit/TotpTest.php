<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Security\Totp;
use PHPUnit\Framework\TestCase;

final class TotpTest extends TestCase
{
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // "12345678901234567890"

    /** RFC 6238 Appendix B vectors (SHA1, 8 digits truncated to last 6). */
    public function testRfc6238Vectors(): void
    {
        $totp = new Totp();
        $vectors = [59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'];
        foreach ($vectors as $t => $expected) {
            $this->assertSame($expected, $totp->code(self::RFC_SECRET, $t), "T=$t");
        }
    }

    public function testVerifyAcceptsAdjacentWindowAndRejectsFar(): void
    {
        $totp = new Totp();
        $now = 1700000000;
        $this->assertNotNull($totp->verify(self::RFC_SECRET, $totp->code(self::RFC_SECRET, $now), $now));
        $this->assertNotNull($totp->verify(self::RFC_SECRET, $totp->code(self::RFC_SECRET, $now - 30), $now));
        $this->assertNotNull($totp->verify(self::RFC_SECRET, $totp->code(self::RFC_SECRET, $now + 30), $now));
        $this->assertNull($totp->verify(self::RFC_SECRET, $totp->code(self::RFC_SECRET, $now + 90), $now));
        $this->assertNull($totp->verify(self::RFC_SECRET, '000000', $now));
        $this->assertNull($totp->verify(self::RFC_SECRET, 'abcdef', $now));
        $this->assertNull($totp->verify(self::RFC_SECRET, '', $now));
    }

    public function testReplayIsRejected(): void
    {
        $totp = new Totp();
        $now = 1700000000;
        $code = $totp->code(self::RFC_SECRET, $now);
        $step = $totp->verify(self::RFC_SECRET, $code, $now);
        $this->assertNotNull($step);
        $this->assertNull($totp->verify(self::RFC_SECRET, $code, $now, $step));
        $this->assertNull($totp->verify(self::RFC_SECRET, $code, $now + 30, $step));
    }

    public function testBase32RoundTrip(): void
    {
        $raw = random_bytes(20);
        $this->assertSame($raw, Totp::base32Decode(Totp::base32Encode($raw)));
        $this->assertSame('12345678901234567890', Totp::base32Decode(self::RFC_SECRET));
    }

    public function testProvisioningUriEscapes(): void
    {
        $uri = (new Totp())->provisioningUri('ABC', 'a b@x.it', 'My Site');
        $this->assertStringStartsWith('otpauth://totp/My%20Site:a%20b%40x.it?secret=ABC&issuer=My%20Site', $uri);
    }
}
