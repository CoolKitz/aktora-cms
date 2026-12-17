<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Security\Crypto;
use Aktora\Security\PasswordHasher;
use Aktora\Security\RecoveryCodes;
use PHPUnit\Framework\TestCase;

final class SecurityPrimitivesTest extends TestCase
{
    public function testArgon2idHashing(): void
    {
        $h = new PasswordHasher();
        $hash = $h->hash('CorrectHorse-Battery-9');
        $this->assertStringStartsWith('$argon2id$', $hash);
        $this->assertTrue($h->verify('CorrectHorse-Battery-9', $hash));
        $this->assertFalse($h->verify('wrong', $hash));
        $this->assertFalse($h->verify('', ''));
        $this->assertFalse($h->verify(str_repeat('a', 300), $hash));
    }

    public function testPasswordPolicy(): void
    {
        $h = new PasswordHasher();
        $this->assertNotEmpty($h->validatePolicy('short'));
        $this->assertNotEmpty($h->validatePolicy('mario-rossi-2024', 'mario'));
        $this->assertNotEmpty($h->validatePolicy('aaaaaaaaaaaaaa'));
        $this->assertNotEmpty($h->validatePolicy('password12345'));
        $this->assertSame([], $h->validatePolicy('Tr0ub4dor&3-xkcd!', 'mario', 'mario@x.it'));
    }

    public function testCryptoRoundTripAndTamperDetection(): void
    {
        $c = new Crypto(Crypto::generateKey());
        $enc = $c->encrypt('secret-totp');
        $this->assertSame('secret-totp', $c->decrypt($enc));
        $this->assertNotSame($enc, $c->encrypt('secret-totp'), 'nonce must differ');
        $raw = base64_decode($enc, true);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0x01);
        $this->expectException(\RuntimeException::class);
        $c->decrypt(base64_encode($raw));
    }

    public function testCryptoRejectsBadKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Crypto('short');
    }

    public function testRecoveryCodesSingleUse(): void
    {
        $rc = new RecoveryCodes();
        $codes = $rc->generate(4);
        $this->assertCount(4, $codes);
        $hashes = $rc->hashAll($codes);
        $remaining = $rc->consume($hashes, strtolower($codes[1]));
        $this->assertNotNull($remaining);
        $this->assertCount(3, $remaining);
        $this->assertNull($rc->consume($remaining, $codes[1]), 'code must be single use');
        $this->assertNull($rc->consume($remaining, 'XXXXX-XXXXX'));
    }
}
