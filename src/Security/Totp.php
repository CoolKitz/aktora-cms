<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function __construct(
        private int $period = 30,
        private int $digits = 6,
        private int $window = 1,
    ) {
    }

    public function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    public function code(string $secret, ?int $timestamp = null): string
    {
        $step = intdiv($timestamp ?? time(), $this->period);
        return $this->codeForStep($secret, $step);
    }

    /**
     * Verifies a code. Returns the matched time step on success (for replay protection), null on failure.
     */
    public function verify(string $secret, string $code, ?int $timestamp = null, ?int $lastUsedStep = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{' . $this->digits . '}$/', $code) !== 1) {
            return null;
        }
        $now = intdiv($timestamp ?? time(), $this->period);
        $matched = null;
        for ($i = -$this->window; $i <= $this->window; $i++) {
            $step = $now + $i;
            if ($lastUsedStep !== null && $step <= $lastUsedStep) {
                continue;
            }
            $expected = $this->codeForStep($secret, $step);
            if (hash_equals($expected, $code) && $matched === null) {
                $matched = $step;
            }
        }
        return $matched;
    }

    public function provisioningUri(string $secret, string $account, string $issuer): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode($issuer),
            rawurlencode($account),
            $secret,
            rawurlencode($issuer),
            $this->digits,
            $this->period
        );
    }

    private function codeForStep(string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        $msg = pack('J', $step);
        $hash = hash_hmac('sha1', $msg, $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);
        $otp = $binary % (10 ** $this->digits);
        return str_pad((string)$otp, $this->digits, '0', STR_PAD_LEFT);
    }

    public static function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $out .= self::ALPHABET[(int)bindec($chunk)];
        }
        return $out;
    }

    public static function base32Decode(string $data): string
    {
        $data = strtoupper(rtrim($data, '='));
        $bits = '';
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $pos = strpos(self::ALPHABET, $data[$i]);
            if ($pos === false) {
                throw new \InvalidArgumentException('Invalid base32');
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int)bindec($byte));
            }
        }
        return $out;
    }
}
