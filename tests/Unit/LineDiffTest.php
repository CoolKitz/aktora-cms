<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Diff\LineDiff;
use PHPUnit\Framework\TestCase;

final class LineDiffTest extends TestCase
{
    /** @param list<list<array<string,mixed>>> $hunks */
    private static function flat(array $hunks): string
    {
        $out = [];
        foreach ($hunks as $h) {
            foreach ($h as $l) {
                $out[] = ['ctx' => ' ', 'del' => '-', 'add' => '+'][$l['type']] . $l['text'];
            }
            $out[] = '@@';
        }
        return implode("\n", $out);
    }

    public function testIdenticalAndEmpty(): void
    {
        $this->assertSame([], LineDiff::hunks("a\nb", "a\nb"));
        $this->assertSame([], LineDiff::hunks('', ''));
        $this->assertSame("+x\n+y\n@@", self::flat((array)LineDiff::hunks('', "x\ny")));
        $this->assertSame("-x\n@@", self::flat((array)LineDiff::hunks('x', '')));
    }

    public function testChangeWithContextAndSeparateHunks(): void
    {
        $old = implode("\n", range(1, 20));
        $new = str_replace(["\n3\n", "\n17\n"], ["\ntre\n", "\n17\nnuova\n"], $old);
        $hunks = LineDiff::hunks($old, $new, 'text', 1);
        $this->assertSame(" 2\n-3\n+tre\n 4\n@@\n 17\n+nuova\n 18\n@@", self::flat((array)$hunks));
        // Line numbers refer to each side.
        $this->assertSame(17, $hunks[1][1]['old'] ?? $hunks[1][0]['old']);
    }

    public function testMinimalScriptOnInterleavedEdits(): void
    {
        $hunks = LineDiff::hunks("a\nb\nc\nd\ne", "a\nc\nd\nx\ne", 'text', 0);
        $this->assertSame("-b\n@@\n+x\n@@", self::flat((array)$hunks));
    }

    public function testLongHtmlLineIsSplitBetweenTags(): void
    {
        $old = '<header><nav><a href="/">Home</a><a href="/chi">Chi siamo</a></nav></header><main><h1>Benvenuti</h1><p>Testo di esempio molto lungo per superare la soglia.</p></main>';
        $new = str_replace('Benvenuti', 'Benvenuto', $old);
        $hunks = LineDiff::hunks($old, $new, 'html', 0);
        $this->assertCount(1, $hunks);
        [$del, $add] = $hunks[0];
        $this->assertSame('<h1>Benvenuti</h1>', $del['text']);
        $this->assertSame('<h1>Benvenuto</h1>', $add['text']);
        // Only the differing part of the pair is marked.
        $this->assertSame('<h1>Benvenut', $del['pre']);
        $this->assertSame('i', $del['mid']);
        $this->assertSame('o', $add['mid']);
    }

    public function testSidesAroundTheThresholdLineUp(): void
    {
        // Old version just under the long-line threshold, new one just over it: still a one-line change.
        $old = '<main><h1>Benvenuti</h1>' . str_repeat('<p>r</p>', 6) . '</main>';
        $new = str_replace('<h1>Benvenuti</h1>', '<h1>Benvenuti a tutti quanti</h1>', $old);
        $this->assertLessThanOrEqual(80, strlen($old));
        $this->assertGreaterThan(80, strlen($new));
        $hunks = LineDiff::hunks($old, $new, 'html', 0);
        $this->assertSame("-<h1>Benvenuti</h1>\n+<h1>Benvenuti a tutti quanti</h1>\n@@", self::flat((array)$hunks));
    }

    public function testLongCssLineIsSplitAfterRules(): void
    {
        $old = str_repeat('.a{color:red;margin:0}', 10) . '.b{color:blue}';
        $new = str_replace('.b{color:blue}', '.b{color:green}', $old);
        $hunks = LineDiff::hunks($old, $new, 'css', 0);
        $this->assertSame("-color:blue}\n+color:green}\n@@", self::flat((array)$hunks));
    }

    public function testMultibyteCharactersAreNotCut(): void
    {
        $hunks = LineDiff::hunks('perché è così', 'perché è cosà', 'text', 0);
        [$del, $add] = $hunks[0];
        $this->assertTrue(mb_check_encoding($del['mid'], 'UTF-8') && mb_check_encoding($add['mid'], 'UTF-8'));
        $this->assertSame('ì', $del['mid']);
        $this->assertSame('à', $add['mid']);
    }

    public function testTooDifferentGivesUp(): void
    {
        $old = implode("\n", array_map(fn($i) => "a$i", range(1, 800)));
        $new = implode("\n", array_map(fn($i) => "b$i", range(1, 800)));
        $this->assertNull(LineDiff::hunks($old, $new));
    }

    public function testRandomEditsReconstructBothSides(): void
    {
        mt_srand(42);
        for ($round = 0; $round < 50; $round++) {
            $a = array_map(fn() => (string)mt_rand(0, 6), range(0, mt_rand(0, 30)));
            $b = $a;
            for ($e = 0; $e < mt_rand(1, 6); $e++) {
                $pos = mt_rand(0, count($b));
                mt_rand(0, 1) === 0 && $b !== [] ? array_splice($b, min($pos, count($b) - 1), 1) : array_splice($b, $pos, 0, [(string)mt_rand(0, 9)]);
            }
            $hunks = LineDiff::hunks(implode("\n", $a), implode("\n", $b), 'text', 1000);
            $old = [];
            $new = [];
            foreach ((array)$hunks as $h) {
                foreach ($h as $l) {
                    if ($l['type'] !== 'add') {
                        $old[] = $l['text'];
                    }
                    if ($l['type'] !== 'del') {
                        $new[] = $l['text'];
                    }
                }
            }
            if ($hunks === []) {
                $this->assertSame($a, $b);
                continue;
            }
            $this->assertSame(LineDiff::lines(implode("\n", $a), 'text'), $old, "round $round");
            $this->assertSame(LineDiff::lines(implode("\n", $b), 'text'), $new, "round $round");
        }
    }
}
