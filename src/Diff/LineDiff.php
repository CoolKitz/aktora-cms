<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Diff;

/**
 * Line-based diff (Myers' O(ND) algorithm) for reviewing revisions and AI proposals.
 *
 * Code written by an AI often comes as one very long line, which a line diff would show as "everything
 * changed"; long lines are therefore split at structural points (between tags for HTML, after ; { } for CSS
 * and JS) before comparing. The decision is taken once for both sides — if either has a long line, every line
 * of both is split the same way — otherwise a version just over the threshold would not line up with one just
 * under it. This only affects how the diff is shown.
 *
 * @phpstan-type DiffLine array{type:'ctx'|'del'|'add', old:?int, new:?int, text:string, pre?:string, mid?:string, suf?:string}
 */
final class LineDiff
{
    /** Lines longer than this are split at structural points before comparing. */
    private const LONG_LINE = 80;
    /**
     * Upper bound on the edit distance explored. Myers keeps one frontier per step, so memory grows with
     * D²; beyond this the revisions are too different for a useful line-by-line view anyway.
     */
    private const MAX_EDITS = 600;

    /**
     * @param 'html'|'css'|'js'|'text' $kind
     * @return list<list<DiffLine>>|null hunks with $context lines around each change; [] when identical;
     *         null when the texts are too different to compare line by line
     */
    public static function hunks(string $old, string $new, string $kind = 'text', int $context = 3): ?array
    {
        $split = $kind !== 'text' && (self::hasLongLine($old) || self::hasLongLine($new));
        $a = self::lines($old, $kind, $split);
        $b = self::lines($new, $kind, $split);
        if ($a === $b) {
            return [];
        }
        $ops = self::diff($a, $b);
        if ($ops === null) {
            return null;
        }
        return self::group(self::highlightPairs($ops), $context);
    }

    /**
     * @param 'html'|'css'|'js'|'text' $kind
     * @return list<string>
     */
    public static function lines(string $text, string $kind, bool $split = false): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if ($text === '') {
            return [];
        }
        $out = [];
        foreach (explode("\n", $text) as $line) {
            if (!$split || $kind === 'text') {
                $out[] = $line;
                continue;
            }
            $split = match ($kind) {
                'html' => preg_replace('/>\s*(?=<)/', ">\n", $line),
                default => preg_replace('/([;{}])\s*(?=\S)/', "$1\n", $line),
            } ?? $line;
            foreach (explode("\n", $split) as $piece) {
                $out[] = $piece;
            }
        }
        return $out;
    }

    private static function hasLongLine(string $text): bool
    {
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
            if (strlen($line) > self::LONG_LINE) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<DiffLine>|null
     */
    private static function diff(array $a, array $b): ?array
    {
        // Common prefix and suffix first: in a typical edit they are almost everything, and they cost nothing.
        $n = count($a);
        $m = count($b);
        $start = 0;
        while ($start < $n && $start < $m && $a[$start] === $b[$start]) {
            $start++;
        }
        $endA = $n;
        $endB = $m;
        while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
            $endA--;
            $endB--;
        }
        $middle = self::myers(array_slice($a, $start, $endA - $start), array_slice($b, $start, $endB - $start));
        if ($middle === null) {
            return null;
        }
        $ops = [];
        for ($i = 0; $i < $start; $i++) {
            $ops[] = ['type' => 'ctx', 'old' => $i + 1, 'new' => $i + 1, 'text' => $a[$i]];
        }
        foreach ($middle as [$type, $oi, $ni]) {
            $ops[] = match ($type) {
                '=' => ['type' => 'ctx', 'old' => $start + $oi + 1, 'new' => $start + $ni + 1, 'text' => $a[$start + $oi]],
                '-' => ['type' => 'del', 'old' => $start + $oi + 1, 'new' => null, 'text' => $a[$start + $oi]],
                default => ['type' => 'add', 'old' => null, 'new' => $start + $ni + 1, 'text' => $b[$start + $ni]],
            };
        }
        for ($i = $endA, $j = $endB; $i < $n; $i++, $j++) {
            $ops[] = ['type' => 'ctx', 'old' => $i + 1, 'new' => $j + 1, 'text' => $a[$i]];
        }
        return $ops;
    }

    /**
     * Myers' shortest edit script, with the frontier of every step kept for backtracking.
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{0:string, 1:int, 2:int}>|null ['=', i, j] | ['-', i, -1] | ['+', -1, j]
     */
    private static function myers(array $a, array $b): ?array
    {
        $n = count($a);
        $m = count($b);
        if ($n === 0 || $m === 0) {
            $ops = [];
            for ($i = 0; $i < $n; $i++) {
                $ops[] = ['-', $i, -1];
            }
            for ($j = 0; $j < $m; $j++) {
                $ops[] = ['+', -1, $j];
            }
            return $ops;
        }
        $v = [1 => 0];
        $trace = [];
        $found = false;
        for ($d = 0; $d <= $n + $m; $d++) {
            if ($d > self::MAX_EDITS) {
                return null;
            }
            $trace[] = $v;
            for ($k = -$d; $k <= $d; $k += 2) {
                $down = $k === -$d || ($k !== $d && ($v[$k - 1] ?? -1) < ($v[$k + 1] ?? -1));
                $x = $down ? ($v[$k + 1] ?? 0) : ($v[$k - 1] ?? 0) + 1;
                $y = $x - $k;
                while ($x < $n && $y < $m && $a[$x] === $b[$y]) {
                    $x++;
                    $y++;
                }
                $v[$k] = $x;
                if ($x >= $n && $y >= $m) {
                    $found = true;
                    break 2;
                }
            }
        }
        if (!$found) {
            return null;
        }
        $ops = [];
        $x = $n;
        $y = $m;
        for ($d = count($trace) - 1; $d >= 0; $d--) {
            $vd = $trace[$d];
            $k = $x - $y;
            $down = $k === -$d || ($k !== $d && ($vd[$k - 1] ?? -1) < ($vd[$k + 1] ?? -1));
            $prevK = $down ? $k + 1 : $k - 1;
            $prevX = $vd[$prevK] ?? 0;
            $prevY = $prevX - $prevK;
            while ($x > $prevX && $y > $prevY) {
                $ops[] = ['=', $x - 1, $y - 1];
                $x--;
                $y--;
            }
            if ($d > 0) {
                $ops[] = $x === $prevX ? ['+', -1, $y - 1] : ['-', $x - 1, -1];
            }
            $x = $prevX;
            $y = $prevY;
        }
        return array_reverse($ops);
    }

    /**
     * Where a run of deleted lines is followed by as many added ones, marks the part that actually differs
     * in each pair (common prefix and suffix stay plain), so a one-word change stands out.
     * @param list<DiffLine> $ops
     * @return list<DiffLine>
     */
    private static function highlightPairs(array $ops): array
    {
        $count = count($ops);
        for ($i = 0; $i < $count;) {
            if ($ops[$i]['type'] !== 'del') {
                $i++;
                continue;
            }
            $dels = $i;
            while ($i < $count && $ops[$i]['type'] === 'del') {
                $i++;
            }
            $adds = $i;
            while ($i < $count && $ops[$i]['type'] === 'add') {
                $i++;
            }
            if ($i - $adds !== $adds - $dels) {
                continue;
            }
            for ($p = 0; $p < $adds - $dels; $p++) {
                [$ops[$dels + $p], $ops[$adds + $p]] = self::markPair($ops[$dels + $p], $ops[$adds + $p]);
            }
        }
        return $ops;
    }

    /**
     * @param DiffLine $del
     * @param DiffLine $add
     * @return array{0: DiffLine, 1: DiffLine}
     */
    private static function markPair(array $del, array $add): array
    {
        $o = $del['text'];
        $n = $add['text'];
        $max = min(strlen($o), strlen($n));
        $pre = 0;
        while ($pre < $max && $o[$pre] === $n[$pre]) {
            $pre++;
        }
        $suf = 0;
        while ($suf < $max - $pre && $o[strlen($o) - 1 - $suf] === $n[strlen($n) - 1 - $suf]) {
            $suf++;
        }
        // Do not cut a multibyte UTF-8 character in half.
        while ($pre > 0 && $pre < strlen($o) && (ord($o[$pre]) & 0xC0) === 0x80) {
            $pre--;
        }
        while ($suf > 0 && (ord($o[strlen($o) - $suf]) & 0xC0) === 0x80) {
            $suf--;
        }
        // Lines that share almost nothing are simply different: marking a stray "<" or ">" would be noise.
        if ($pre + $suf < 3) {
            return [$del, $add];
        }
        $split = static fn(string $s, array $line): array => $line + [
            'pre' => substr($s, 0, $pre),
            'mid' => substr($s, $pre, strlen($s) - $pre - $suf),
            'suf' => $suf > 0 ? substr($s, -$suf) : '',
        ];
        return [$split($o, $del), $split($n, $add)];
    }

    /**
     * @param list<DiffLine> $ops
     * @return list<list<DiffLine>>
     */
    private static function group(array $ops, int $context): array
    {
        $changed = [];
        foreach ($ops as $i => $op) {
            if ($op['type'] !== 'ctx') {
                $changed[] = $i;
            }
        }
        $hunks = [];
        $current = [];
        $last = -1;
        foreach ($changed as $i) {
            $from = max(0, $i - $context);
            if ($current !== [] && $from > $last + 1) {
                $hunks[] = $current;
                $current = [];
            }
            for ($j = max($from, $last + 1); $j <= min(count($ops) - 1, $i + $context); $j++) {
                $current[] = $ops[$j];
                $last = $j;
            }
        }
        if ($current !== []) {
            $hunks[] = $current;
        }
        return $hunks;
    }
}
