<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

/**
 * A small QR code generator (ISO/IEC 18004), enough for the codes Aktora draws: the otpauth:// address of the
 * two-step verification. Byte mode, error correction level M (L when M cannot hold the text), versions 1–40.
 * Written for Aktora, so the panel needs no third-party library to draw it; the tests compare every version, level
 * and mask with a complete QR library and read the codes back.
 */
final class QrCode
{
    /**
     * The two tables of the standard per level, version 1–40: error correction codewords per block, and number of
     * blocks. Block lengths follow from the codewords a version holds (short blocks first, then one codeword longer).
     */
    private const EC_PER_BLOCK = [
        'M' => [10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
        'L' => [7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
    ];
    private const BLOCKS = [
        'M' => [1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
        'L' => [1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
    ];
    /** Format bits of each level (L = 1, M = 0, Q = 3, H = 2). */
    private const LEVEL_BITS = ['M' => 0, 'L' => 1];

    /** @var list<list<bool>> [row][column], true = dark */
    private array $dark = [];
    /** @var list<list<bool>> modules of the fixed patterns, never touched by data or masks */
    private array $fixed = [];
    private int $size;

    private function __construct(private int $version, private string $level)
    {
        $this->size = $version * 4 + 17;
        $this->dark = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->fixed = $this->dark;
    }

    /**
     * The modules of the code for $text, quiet zone excluded: the smallest version with level M, or level L when
     * M cannot hold it. $mask and $level force a mask and a level (tests); otherwise the mask with the lowest penalty.
     * @return list<list<bool>> [row][column], true = dark
     * @throws \InvalidArgumentException when even version 40 at level L cannot hold the text
     */
    public static function matrix(string $text, ?int $mask = null, ?string $level = null): array
    {
        [$version, $level] = self::fit(strlen($text), $level);
        $qr = new self($version, $level);
        $qr->drawFixedPatterns();
        $qr->placeData(self::codewords($text, $version, $level));
        $best = null;
        $bestScore = PHP_INT_MAX;
        foreach ($mask !== null ? [$mask] : range(0, 7) as $m) {
            $candidate = clone $qr;
            $candidate->applyMask($m);
            $candidate->drawFormat($m);
            $score = $candidate->penalty();
            if ($score < $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }
        /** @var self $best */
        return $best->dark;
    }

    /** The code as an SVG image in a data: address (black modules on a transparent background, quiet zone of $quiet). */
    public static function svgDataUri(string $text, int $quiet = 2): string
    {
        $m = self::matrix($text);
        $n = count($m) + 2 * $quiet;
        $path = '';
        foreach ($m as $y => $row) {
            foreach ($row as $x => $on) {
                if ($on) {
                    $path .= 'M' . ($x + $quiet) . ' ' . ($y + $quiet) . 'h1v1h-1z';
                }
            }
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $n . ' ' . $n . '" shape-rendering="crispEdges"><path fill="#000" d="' . $path . '"/></svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /** @return array{int, string} version and level */
    private static function fit(int $bytes, ?string $level): array
    {
        foreach ($level !== null ? [$level] : ['M', 'L'] as $l) {
            for ($v = 1; $v <= 40; $v++) {
                // mode (4 bits) + length (8 or 16 bits) + the bytes, in whole codewords
                if (4 + ($v < 10 ? 8 : 16) + 8 * $bytes <= 8 * self::blocks($v, $l)['data']) {
                    return [$v, $l];
                }
            }
        }
        throw new \InvalidArgumentException('Text too long for a QR code.');
    }

    /**
     * How the codewords of a version are split at a level.
     * @return array{ec:int, short:int, shortData:int, long:int, data:int}
     */
    public static function blocks(int $version, string $level): array
    {
        $ec = self::EC_PER_BLOCK[$level][$version - 1];
        $count = self::BLOCKS[$level][$version - 1];
        // Modules left for data and correction: the whole square minus the fixed patterns, in codewords.
        $raw = (16 * $version + 128) * $version + 64;
        if ($version >= 2) {
            $align = intdiv($version, 7) + 2;
            $raw -= (25 * $align - 10) * $align - 55;
            if ($version >= 7) {
                $raw -= 36;
            }
        }
        $total = intdiv($raw, 8);
        $long = $total % $count;
        $shortData = intdiv($total, $count) - $ec;
        return ['ec' => $ec, 'short' => $count - $long, 'shortData' => $shortData, 'long' => $long, 'data' => $total - $ec * $count];
    }

    /**
     * Data and error correction codewords, interleaved block by block.
     * @return list<int>
     */
    private static function codewords(string $text, int $version, string $level): array
    {
        $b = self::blocks($version, $level);
        [$ec, $b1, $d1, $b2, $d2] = [$b['ec'], $b['short'], $b['shortData'], $b['long'], $b['shortData'] + 1];
        $capacity = $b['data'];
        $bits = [];
        $put = static function (int $value, int $length) use (&$bits): void {
            for ($i = $length - 1; $i >= 0; $i--) {
                $bits[] = ($value >> $i) & 1;
            }
        };
        $put(0b0100, 4); // byte mode
        $put(strlen($text), $version < 10 ? 8 : 16);
        foreach (str_split($text) as $ch) {
            $put(ord($ch), 8);
        }
        $put(0, min(4, 8 * $capacity - count($bits))); // terminator
        $put(0, (8 - count($bits) % 8) % 8);
        $data = [];
        foreach (array_chunk($bits, 8) as $chunk) {
            $byte = 0;
            foreach ($chunk as $b) {
                $byte = ($byte << 1) | $b;
            }
            $data[] = $byte;
        }
        for ($pad = 0; count($data) < $capacity; $pad ^= 1) {
            $data[] = $pad === 0 ? 0xEC : 0x11;
        }
        // Blocks: group 1 then group 2 (one data codeword more), each with its error correction.
        $blocks = [];
        $offset = 0;
        foreach (array_merge(array_fill(0, $b1, $d1), array_fill(0, $b2, $d2)) as $length) {
            $block = array_slice($data, $offset, $length);
            $offset += $length;
            $blocks[] = [$block, ReedSolomon::remainder($block, $ec)];
        }
        $out = [];
        for ($i = 0; $i < max($d1, $d2); $i++) {
            foreach ($blocks as [$block]) {
                if (isset($block[$i])) {
                    $out[] = $block[$i];
                }
            }
        }
        for ($i = 0; $i < $ec; $i++) {
            foreach ($blocks as [, $correction]) {
                $out[] = $correction[$i];
            }
        }
        return $out;
    }

    private function set(int $row, int $col, bool $on, bool $fixed = true): void
    {
        $this->dark[$row][$col] = $on;
        if ($fixed) {
            $this->fixed[$row][$col] = true;
        }
    }

    private function drawFixedPatterns(): void
    {
        $s = $this->size;
        // Timing patterns (row and column 6), drawn first: finders and alignments overwrite their ends.
        for ($i = 0; $i < $s; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        // Finder patterns with their light separator, in three corners.
        foreach ([[3, 3], [3, $s - 4], [$s - 4, 3]] as [$cy, $cx]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $y = $cy + $dy;
                    $x = $cx + $dx;
                    if ($y >= 0 && $y < $s && $x >= 0 && $x < $s) {
                        $d = max(abs($dx), abs($dy));
                        $this->set($y, $x, $d !== 2 && $d !== 4);
                    }
                }
            }
        }
        // Alignment patterns: every pair of positions, except the three that overlap the finders.
        $pos = $this->alignmentPositions();
        $last = count($pos) - 1;
        foreach ($pos as $i => $cy) {
            foreach ($pos as $j => $cx) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($cy + $dy, $cx + $dx, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        // Areas of the format information (filled in once the mask is chosen) and the dark module.
        $this->drawFormat(0);
        // Version information, from version 7: 6 bits of version and 12 of BCH code, in two 6×3 blocks.
        if ($this->version >= 7) {
            $rem = $this->version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = ($this->version << 12) | ($rem & 0xFFF);
            for ($i = 0; $i < 18; $i++) {
                $on = (($bits >> $i) & 1) === 1;
                $a = $s - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($b, $a, $on);
                $this->set($a, $b, $on);
            }
        }
    }

    /**
     * Centres of the alignment patterns along one side.
     * @return list<int>
     */
    private function alignmentPositions(): array
    {
        if ($this->version === 1) {
            return [];
        }
        $count = intdiv($this->version, 7) + 2;
        $step = intdiv($this->version * 8 + $count * 3 + 5, $count * 4 - 4) * 2;
        $pos = [6];
        for ($p = $this->size - 7; count($pos) < $count; $p -= $step) {
            array_splice($pos, 1, 0, [$p]);
        }
        return $pos;
    }

    /** 15 bits: level and mask, 10 bits of BCH code, XOR 101010000010010; two copies around the finders. */
    private function drawFormat(int $mask): void
    {
        $data = (self::LEVEL_BITS[$this->level] << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | ($rem & 0x3FF)) ^ 0x5412;
        $bit = static fn(int $i): bool => (($bits >> $i) & 1) === 1;
        $s = $this->size;
        for ($i = 0; $i <= 5; $i++) {
            $this->set($i, 8, $bit($i));
        }
        $this->set(7, 8, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(8, 7, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(8, 14 - $i, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set(8, $s - 1 - $i, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set($s - 15 + $i, 8, $bit($i));
        }
        $this->set($s - 8, 8, true);
    }

    /** @param list<int> $codewords */
    private function placeData(array $codewords): void
    {
        $total = 8 * count($codewords);
        $i = 0;
        // Two columns at a time from the right, up and down in turn; column 6 (timing) is skipped.
        $right = $this->size - 1;
        while ($right >= 1) {
            if ($right === 6) {
                $right = 5;
            }
            $upward = (($right + 1) & 2) === 0;
            for ($v = 0; $v < $this->size; $v++) {
                $y = $upward ? $this->size - 1 - $v : $v;
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    if ($this->fixed[$y][$x]) {
                        continue;
                    }
                    // Remainder bits after the last codeword stay light.
                    $on = $i < $total && (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                    $this->set($y, $x, $on, false);
                    $i++;
                }
            }
            $right -= 2;
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->fixed[$y][$x]) {
                    continue;
                }
                $flip = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    default => ((($x + $y) % 2) + ($x * $y) % 3) % 2 === 0,
                };
                if ($flip) {
                    $this->dark[$y][$x] = !$this->dark[$y][$x];
                }
            }
        }
    }

    /** The four penalty rules of the standard: runs, 2×2 blocks, finder-like patterns, balance of dark modules. */
    private function penalty(): int
    {
        $s = $this->size;
        $score = 0;
        $lines = [];
        for ($i = 0; $i < $s; $i++) {
            $lines[] = $this->dark[$i];
            $lines[] = array_column($this->dark, $i);
        }
        foreach ($lines as $line) {
            $run = 1;
            for ($k = 1; $k <= $s; $k++) {
                if ($k < $s && $line[$k] === $line[$k - 1]) {
                    $run++;
                    continue;
                }
                if ($run >= 5) {
                    $score += $run - 2;
                }
                $run = 1;
            }
            $str = implode('', array_map(static fn(bool $b): string => $b ? '1' : '0', $line));
            $score += 40 * (substr_count('0000' . $str . '0000', '10111010000') + substr_count('0000' . $str . '0000', '00001011101'));
        }
        for ($y = 0; $y < $s - 1; $y++) {
            for ($x = 0; $x < $s - 1; $x++) {
                $c = $this->dark[$y][$x];
                if ($c === $this->dark[$y][$x + 1] && $c === $this->dark[$y + 1][$x] && $c === $this->dark[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }
        $darkCount = 0;
        foreach ($this->dark as $row) {
            $darkCount += count(array_filter($row));
        }
        $score += 10 * intdiv(abs($darkCount * 20 - $s * $s * 10), $s * $s);
        return $score;
    }
}
