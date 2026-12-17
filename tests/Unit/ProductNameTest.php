<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The product is called Aktora everywhere since 0.57: the old name may appear only in the places listed here, each
 * with its reason and, for the transition code, the version that removes it. The old name is spelled from two halves
 * so that this file is not one of its own exceptions.
 */
final class ProductNameTest extends TestCase
{
    private const OLD = 'ae' . 'gis';

    /** path => [occurrences allowed, why] */
    private const ALLOWED = [
        // Documents of the rename itself, and the internal notes of the author (never in the public repository).
        'HANDOFF.md' => [null, 'internal notes of the author: history of the project'],
        'RINOMINA-INVENTARIO.md' => [null, 'inventory of the rename'],
        'RINOMINA-NOTE-UPGRADE.md' => [null, 'upgrade notes of the rename'],
        'RINOMINA-CHECKLIST-ESTERNA.md' => [null, 'what the rename asks outside the repository'],
        'tools/rename-inventory.py' => [null, 'the tool of the rename'],
        'tools/rename-notes.md' => [null, 'notes of the inventory'],
    ];

    public function testTheOldNameAppearsOnlyWhereItIsAllowed(): void
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        exec('git -C ' . escapeshellarg($root) . ' ls-files', $files, $code);
        if ($code !== 0 || $files === []) {
            $this->markTestSkipped('not a git checkout');
        }
        $found = [];
        foreach ($files as $file) {
            if (stripos($file, self::OLD) !== false) {
                $found[] = "$file (nome del file)";
            }
            $text = @file_get_contents($root . '/' . $file);
            if (!is_string($text) || str_contains($text, "\0")) {
                continue; // removed in the working tree, or binary
            }
            $count = preg_match_all('/' . self::OLD . '|æ' . 'gis/iu', $text);
            if ($count === 0) {
                continue;
            }
            if (!array_key_exists($file, self::ALLOWED) || (self::ALLOWED[$file][0] !== null && $count > self::ALLOWED[$file][0])) {
                $found[] = "$file ($count)";
            }
        }
        $this->assertSame([], $found, 'the old name of the product is back: rename it, or add the file to ALLOWED with the reason');
    }
}
