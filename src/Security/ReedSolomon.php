<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

/** Reed–Solomon error correction codewords for QR codes: arithmetic in GF(256) with the polynomial x^8+x^4+x^3+x^2+1. */
final class ReedSolomon
{
    /** @var array<int,list<int>> generator polynomials by degree */
    private static array $generators = [];

    /**
     * The $degree correction codewords of $data: the remainder of data·x^degree divided by the generator
     * (x − α^0)(x − α^1)…(x − α^(degree−1)).
     * @param list<int> $data
     * @return list<int>
     */
    public static function remainder(array $data, int $degree): array
    {
        $gen = self::generator($degree);
        $rem = array_fill(0, $degree, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($rem);
            $rem[] = 0;
            for ($i = 0; $i < $degree; $i++) {
                $rem[$i] ^= self::multiply($gen[$i], $factor);
            }
        }
        return $rem;
    }

    /**
     * Coefficients after the leading 1, highest degree first.
     * @return list<int>
     */
    private static function generator(int $degree): array
    {
        if (isset(self::$generators[$degree])) {
            return self::$generators[$degree];
        }
        // Start from 1 and multiply by (x − α^i), keeping the coefficients highest degree first.
        $poly = [1];
        $alpha = 1;
        for ($i = 0; $i < $degree; $i++) {
            $next = array_fill(0, count($poly) + 1, 0);
            foreach ($poly as $j => $c) {
                $next[$j] ^= $c;                                // c·x
                $next[$j + 1] ^= self::multiply($c, $alpha);    // c·α^i
            }
            $poly = $next;
            $alpha = self::multiply($alpha, 2);
        }
        array_shift($poly);
        return self::$generators[$degree] = $poly;
    }

    private static function multiply(int $a, int $b): int
    {
        $r = 0;
        for ($i = 7; $i >= 0; $i--) {
            $r = ($r << 1) ^ (($r >> 7) * 0x11D);
            $r ^= (($b >> $i) & 1) * $a;
        }
        return $r & 0xFF;
    }
}
