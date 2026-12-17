<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Core\Request;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    /** @param array<string,mixed> $extra */
    private function make(string $uri, string $script = '/index.php', array $extra = [], array $config = []): Request
    {
        return Request::fromGlobals(['REQUEST_URI' => $uri, 'SCRIPT_NAME' => $script, 'REMOTE_ADDR' => '10.0.0.1'] + $extra, [], [], [], [], $config);
    }

    public function testPathNormalisation(): void
    {
        $this->assertSame('/admin/pages', $this->make('/admin/pages/')->path);
        $this->assertSame('/admin/pages', $this->make('//admin///pages?x=1')->path);
        $this->assertSame('/', $this->make('/')->path);
        $this->assertSame('/a b', $this->make('/a%20b')->path);
    }

    public function testBasePathFromSubdirectoryInstall(): void
    {
        $r = $this->make('/sito/public/admin', '/sito/public/index.php');
        $this->assertSame('/sito', $r->basePath);
        $this->assertSame('/admin', $r->path);

        $r = $this->make('/sito/admin', '/sito/public/index.php');
        $this->assertSame('/admin', $r->path);
    }

    public function testProxyHeaderIgnoredUnlessTrusted(): void
    {
        $cfg = ['security' => ['trusted_proxies' => ['192.168.1.0/24'], 'trusted_proxy_header' => 'X-Forwarded-For']];
        $r = $this->make('/', '/index.php', ['HTTP_X_FORWARDED_FOR' => '1.2.3.4'], $cfg);
        $this->assertSame('10.0.0.1', $r->ip, 'untrusted proxy must not override IP');

        $r = Request::fromGlobals(['REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '192.168.1.7', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 9.9.9.9'], [], [], [], [], $cfg);
        $this->assertSame('9.9.9.9', $r->ip, 'rightmost untrusted hop wins; 1.2.3.4 was client-supplied');

        $r = Request::fromGlobals(['REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php', 'REMOTE_ADDR' => '192.168.1.7', 'HTTP_X_FORWARDED_FOR' => 'not-an-ip'], [], [], [], [], $cfg);
        $this->assertSame('192.168.1.7', $r->ip);
    }

    public function testInputIgnoresArrays(): void
    {
        $r = Request::fromGlobals(['REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php'], [], ['a' => ['x' => 1], 'b' => 'ok'], [], []);
        $this->assertSame('', $r->postString('a'));
        $this->assertSame('ok', $r->postString('b'));
    }
}
