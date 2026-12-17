<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Security\QrCode;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode as Reference;
use chillerlan\QRCode\QROptions;
use PHPUnit\Framework\TestCase;

/**
 * The QR generator of Aktora, checked against a complete QR library (chillerlan/php-qrcode, a development
 * dependency only): same modules for every version, level and mask, and every code reads back.
 */
final class QrCodeTest extends TestCase
{
    private const TEXT = 'otpauth://totp/Aktora%20%CE%91:anna%40example.com?secret=JBSWY3DPEHPK3PXP&issuer=Aktora%20%CE%91 é€ ';

    /** The most a version holds at a level: the next version is never needed. */
    private static function fullText(int $version, string $level): string
    {
        $bytes = QrCode::blocks($version, $level)['data'] - ($version < 10 ? 2 : 3);
        return substr(str_repeat(self::TEXT, 1 + intdiv($bytes, strlen(self::TEXT))), 0, $bytes);
    }

    /** @param list<list<bool>> $m */
    private static function png(array $m, string $file): void
    {
        $q = 4;
        $s = 4;
        $n = count($m) + 2 * $q;
        $im = imagecreatetruecolor($n * $s, $n * $s);
        imagefill($im, 0, 0, (int)imagecolorallocate($im, 255, 255, 255));
        $black = (int)imagecolorallocate($im, 0, 0, 0);
        foreach ($m as $y => $row) {
            foreach ($row as $x => $on) {
                if ($on) {
                    imagefilledrectangle($im, ($x + $q) * $s, ($y + $q) * $s, ($x + $q + 1) * $s - 1, ($y + $q + 1) * $s - 1, $black);
                }
            }
        }
        imagepng($im, $file);
    }

    public function testSameModulesAsAReferenceLibraryForEveryVersionLevelAndMask(): void
    {
        $compared = 0;
        foreach (['M' => EccLevel::M, 'L' => EccLevel::L] as $level => $ecc) {
            for ($version = 1; $version <= 40; $version++) {
                $text = self::fullText($version, $level);
                foreach (range(0, 7) as $mask) {
                    $mine = QrCode::matrix($text, $mask, $level);
                    $this->assertCount($version * 4 + 17, $mine, "$level v$version: smallest version that holds the text");
                    $options = new QROptions();
                    $options->fromIterable(['version' => $version, 'eccLevel' => $ecc, 'maskPattern' => $mask, 'addQuietzone' => false]);
                    $ref = new Reference($options);
                    $ref->addByteSegment($text);
                    $matrix = $ref->getQRMatrix();
                    $theirs = [];
                    for ($y = 0; $y < $matrix->getSize(); $y++) {
                        for ($x = 0; $x < $matrix->getSize(); $x++) {
                            $theirs[$y][$x] = $matrix->check($x, $y);
                        }
                    }
                    $this->assertTrue($theirs === $mine, "$level v$version mask $mask: modules differ");
                    $compared++;
                }
            }
        }
        $this->assertSame(640, $compared);
    }

    /**
     * Arbitrary binary data, the same at every run. Random bytes made this test fail now and then: about 1 code in 60
     * is not read back by the reference decoder, although its modules are exactly those of the reference encoder
     * (checked on 300 random inputs on 17/12/2026); phones read them.
     */
    private static function binary(int $length): string
    {
        $out = '';
        for ($i = 0; strlen($out) < $length; $i++) {
            $out .= hash('sha256', 'aktora-qr-' . $i, true);
        }
        return substr($out, 0, $length);
    }

    public function testCodesReadBack(): void
    {
        $file = sys_get_temp_dir() . '/aktora-qr-' . bin2hex(random_bytes(4)) . '.png';
        try {
            $texts = [
                'otpauth://totp/Aktora:anna%40example.com?secret=JBSWY3DPEHPK3PXP&issuer=Aktora&algorithm=SHA1&digits=6&period=30',
                'a', '', str_repeat('Ω', 300), self::binary(200), self::fullText(40, 'M'), self::fullText(40, 'L'),
            ];
            foreach ($texts as $i => $text) {
                self::png(QrCode::matrix($text), $file);
                if ($text === '') {
                    $this->assertFileExists($file, 'an empty text still makes a (version 1) code');
                    continue;
                }
                $this->assertSame($text, (string)(new Reference())->readFromFile($file), "text $i");
            }
        } finally {
            @unlink($file);
        }
    }

    public function testLevelMWhileItFitsThenL(): void
    {
        $maxM = QrCode::blocks(40, 'M')['data'] - 3;
        $this->assertCount(177, QrCode::matrix(str_repeat('a', $maxM)));
        $this->assertLessThan(177, count(QrCode::matrix(str_repeat('a', $maxM + 1))), 'level L, a smaller version');
        $this->expectException(\InvalidArgumentException::class);
        QrCode::matrix(str_repeat('a', QrCode::blocks(40, 'L')['data'] - 2));
    }

    public function testSvgIsSelfContained(): void
    {
        $uri = QrCode::svgDataUri('abc');
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        $svg = (string)base64_decode(substr($uri, 26), true);
        $this->assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 25 25"', $svg, '21 modules and a quiet zone of 2');
        $this->assertSame(1, preg_match('#^<svg [^>]*><path fill="\#000" d="(M\d+ \d+h1v1h-1z)+"/></svg>$#', $svg));
        // Every dark module and nothing else.
        preg_match_all('#M(\d+) (\d+)#', $svg, $cells, PREG_SET_ORDER);
        $dark = 0;
        foreach (QrCode::matrix('abc') as $row) {
            $dark += count(array_filter($row));
        }
        $this->assertCount($dark, $cells);
    }
}
