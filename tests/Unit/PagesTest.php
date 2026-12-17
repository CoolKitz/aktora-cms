<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Pages\PageRenderer;
use Aktora\Pages\PageRepository;
use PHPUnit\Framework\TestCase;

final class PagesTest extends TestCase
{
    public function testSlugValidation(): void
    {
        $this->assertTrue(PageRepository::isValidSlug('home'));
        $this->assertTrue(PageRepository::isValidSlug('servizi/web-design'));
        $this->assertFalse(PageRepository::isValidSlug('admin'));
        $this->assertFalse(PageRepository::isValidSlug('admin/login'));
        $this->assertFalse(PageRepository::isValidSlug('media'));
        $this->assertFalse(PageRepository::isValidSlug('../etc'));
        $this->assertFalse(PageRepository::isValidSlug('Home'));
        $this->assertFalse(PageRepository::isValidSlug(''));
        $this->assertFalse(PageRepository::isValidSlug('a//b'));
        $this->assertFalse(PageRepository::isValidSlug(str_repeat('a', 200)));
    }

    public function testSlugNormalisation(): void
    {
        $this->assertSame('chi-siamo', PageRepository::normalizeSlug('Chi Siamo!'));
        $this->assertSame('servizi/web', PageRepository::normalizeSlug('/servizi//web/'));
        $this->assertSame('citta-e-paesi', PageRepository::normalizeSlug('Città e paesi'));
    }

    public function testFragmentIsWrappedAndEscaped(): void
    {
        $html = (new PageRenderer())->render([
            'title' => 'Ciao <b>', 'meta_description' => 'desc "q"', 'html' => '<h1>Hi</h1>', 'css' => 'h1{color:red}', 'js' => 'console.log(1)', 'head' => '<meta name="x" content="y">',
        ], 'Sito');
        $this->assertStringContainsString('<title>Ciao &lt;b&gt; – Sito</title>', $html);
        $this->assertStringContainsString('content="desc &quot;q&quot;"', $html);
        $this->assertStringContainsString('<meta name="x" content="y">', $html);
        $this->assertStringContainsString("<style>\nh1{color:red}\n</style>", $html);
        $this->assertStringContainsString("<script>\nconsole.log(1)\n</script>\n</body>", $html);
    }

    public function testFullDocumentGetsInjected(): void
    {
        $html = (new PageRenderer())->render([
            'title' => 'x', 'html' => "<!DOCTYPE html><html><head><title>T</title></head><body><p>hi</p></body></html>", 'css' => 'p{}', 'js' => 'x()', 'head' => '',
        ]);
        $this->assertStringContainsString("<style>\np{}\n</style>\n</head>", $html);
        $this->assertStringContainsString("<script>\nx()\n</script>\n</body>", $html);
        $this->assertStringNotContainsString('<title>x</title>', $html);
    }

    public function testStyleAndScriptBreakoutIsNeutralised(): void
    {
        $html = (new PageRenderer())->render(['title' => 'x', 'html' => '', 'css' => '</style><script>evil()</script>', 'js' => '</script><img src=x>']);
        $this->assertStringNotContainsString('</style><script>', $html);
        $this->assertStringNotContainsString('</script><img', $html);
    }
}
