<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The panel CSP (style-src with a nonce) drops style="…" attributes: the templates use classes from admin.css. */
final class TemplateStylesTest extends TestCase
{
    public function testNoStyleAttributesInPanelTemplates(): void
    {
        $found = [];
        $dir = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/templates/admin', \FilesystemIterator::SKIP_DOTS));
        foreach ($dir as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $n => $line) {
                if (preg_match('/<[a-z][^>]*\sstyle="/i', $line)) {
                    $found[] = $file->getFilename() . ':' . ($n + 1);
                }
            }
        }
        $this->assertSame([], $found, 'style attributes are ignored by the panel CSP: use a class');
    }
}
