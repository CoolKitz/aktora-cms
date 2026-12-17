<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Media\MediaService;
use PHPUnit\Framework\TestCase;

final class MediaLimitTest extends TestCase
{
    public function testPhpSizesAreRead(): void
    {
        $this->assertSame(2 * 1048576, MediaService::iniBytes('2M'));
        $this->assertSame(512 * 1024, MediaService::iniBytes('512K'));
        $this->assertSame(1073741824, MediaService::iniBytes('1G'));
        $this->assertSame(1000, MediaService::iniBytes('1000'));
        $this->assertSame(0, MediaService::iniBytes('0'), '0 = no limit');
        $this->assertSame(0, MediaService::iniBytes('molto'));
    }

    public function testTheLowerPhpLimitWins(): void
    {
        $limit = MediaService::serverUploadLimit();
        $upload = MediaService::iniBytes((string)ini_get('upload_max_filesize'));
        $post = MediaService::iniBytes((string)ini_get('post_max_size'));
        if ($upload === 0 && $post === 0) {
            $this->assertNull($limit);
            return;
        }
        $this->assertNotNull($limit);
        $this->assertLessThanOrEqual($upload > 0 ? $upload : PHP_INT_MAX, $limit['bytes']);
        $this->assertLessThan($post > 0 ? $post : PHP_INT_MAX, $limit['bytes'], 'room for the rest of the form');
    }
}
