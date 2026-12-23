<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pdf;

/**
 * A tiny PDF writer, no library: A4 pages, the standard Helvetica fonts (no font files to embed: every PDF reader
 * has them; WinAnsi covers Italian, German, French and Spanish accents and €), text, lines, rectangles, paths and
 * JPEG images. Text stays text (selectable, searchable, read by screen readers). Coordinates are points from the
 * top-left corner of the page.
 */
final class PdfDocument
{
    public const W = 595.28;
    public const H = 841.89;
    /** Glyph widths (1/1000 em) of Helvetica and Helvetica-Bold for ASCII 32–126 (Adobe AFM). */
    private const WIDTHS = [
        'F1' => [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584],
        'F2' => [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584],
    ];

    /** @var list<string> */
    private array $pages = [];
    /** @var list<array{w:int,h:int,data:string}> */
    private array $images = [];

    private int $current = -1;

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->current = count($this->pages) - 1;
    }

    /**
     * Draws on every page already made (footers with "page n of m", once the number is known).
     * @param callable(self, int): void $draw
     */
    public function eachPage(callable $draw): void
    {
        $last = $this->current;
        foreach (array_keys($this->pages) as $i) {
            $this->current = $i;
            $draw($this, $i);
        }
        $this->current = $last;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    private function op(string $s): void
    {
        if ($this->pages === []) {
            $this->addPage();
        }
        $this->pages[$this->current] .= $s . "\n";
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    /** @param string $hex #rrggbb */
    private static function rgb(string $hex): string
    {
        $h = ltrim($hex, '#');
        return self::n(hexdec(substr($h, 0, 2)) / 255) . ' ' . self::n(hexdec(substr($h, 2, 2)) / 255) . ' ' . self::n(hexdec(substr($h, 4, 2)) / 255);
    }

    /**
     * UTF-8 → the WinAnsi bytes of the standard fonts (accents, €, «» included), escaped for a PDF string: a text can
     * never close its string and add drawing operators. The result only ever goes into a PDF file (served as
     * application/pdf, as a download), never into HTML.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function enc(string $s): string
    {
        $b = self::winAnsi($s);
        return str_replace(['\\', '(', ')', "\r"], ['\\\\', '\\(', '\\)', ''], $b);
    }

    /** UTF-8 → Windows-1252 (characters it lacks become "?"), without control characters. */
    private static function winAnsi(string $s): string
    {
        $s = (string)preg_replace('/[\x00-\x1F\x7F]/u', ' ', $s);
        $out = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
        return $out === false ? (string)mb_convert_encoding($s, 'Windows-1252', 'UTF-8') : $out;
    }

    public static function width(string $s, float $size, bool $bold = false): float
    {
        $w = 0;
        $table = self::WIDTHS[$bold ? 'F2' : 'F1'];
        foreach (str_split(self::winAnsi($s)) as $c) {
            $o = ord($c);
            $w += $o >= 32 && $o <= 126 ? $table[$o - 32] : ($o >= 0xC0 ? ($bold ? 611 : 556) : 556);
        }
        return (float)$w * $size / 1000.0;
    }

    /** $align: left, right (x is the right edge), center. */
    public function text(float $x, float $y, string $s, float $size = 10, string $color = '#1d1d1f', bool $bold = false, string $align = 'left'): void
    {
        $w = self::width($s, $size, $bold);
        $x = $align === 'right' ? $x - $w : ($align === 'center' ? $x - $w / 2.0 : $x);
        $this->op('BT /' . ($bold ? 'F2' : 'F1') . ' ' . self::n($size) . ' Tf ' . self::rgb($color) . ' rg ' . self::n($x) . ' ' . self::n(self::H - $y) . ' Td (' . self::enc($s) . ') Tj ET');
    }

    /** Text cut with "…" to fit a width. */
    public function textFit(float $x, float $y, string $s, float $maxW, float $size = 10, string $color = '#1d1d1f', bool $bold = false): void
    {
        if (self::width($s, $size, $bold) > $maxW) {
            while ($s !== '' && self::width($s . '…', $size, $bold) > $maxW) {
                $s = mb_substr($s, 0, -1);
            }
            $s .= '…';
        }
        $this->text($x, $y, $s, $size, $color, $bold);
    }

    public function rect(float $x, float $y, float $w, float $h, string $fill, ?string $stroke = null, float $radius = 0): void
    {
        $op = ($stroke !== null ? self::rgb($stroke) . ' RG 0.6 w ' : '') . self::rgb($fill) . ' rg ';
        if ($radius > 0) {
            $this->op($op . $this->roundedPath($x, $y, $w, $h, $radius) . ($stroke !== null ? ' B' : ' f'));
        } else {
            $this->op($op . self::n($x) . ' ' . self::n(self::H - $y - $h) . ' ' . self::n($w) . ' ' . self::n($h) . ' re ' . ($stroke !== null ? 'B' : 'f'));
        }
    }

    private function roundedPath(float $x, float $y, float $w, float $h, float $r): string
    {
        $k = 0.5523 * $r;
        $x1 = $x;
        $x2 = $x + $w;
        $y1 = self::H - $y - $h;
        $y2 = self::H - $y;
        $p = static fn(float ...$v): string => implode(' ', array_map(static fn(float $x): string => self::n($x), $v));
        return $p($x1 + $r, $y1) . ' m ' . $p($x2 - $r, $y1) . ' l ' . $p($x2 - $r + $k, $y1, $x2, $y1 + $r - $k, $x2, $y1 + $r) . ' c '
            . $p($x2, $y2 - $r) . ' l ' . $p($x2, $y2 - $r + $k, $x2 - $r + $k, $y2, $x2 - $r, $y2) . ' c '
            . $p($x1 + $r, $y2) . ' l ' . $p($x1 + $r - $k, $y2, $x1, $y2 - $r + $k, $x1, $y2 - $r) . ' c '
            . $p($x1, $y1 + $r) . ' l ' . $p($x1, $y1 + $r - $k, $x1 + $r - $k, $y1, $x1 + $r, $y1) . ' c h';
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color, float $width = 0.5, bool $dashed = false): void
    {
        $this->op(($dashed ? '[2 2] 0 d ' : '') . self::rgb($color) . ' RG ' . self::n($width) . ' w ' . self::n($x1) . ' ' . self::n(self::H - $y1) . ' m ' . self::n($x2) . ' ' . self::n(self::H - $y2) . ' l S' . ($dashed ? ' [] 0 d' : ''));
    }

    /** @param list<array{0: float, 1: float}> $points */
    public function polyline(array $points, string $color, float $width = 1.5): void
    {
        $d = [];
        foreach ($points as $i => [$x, $y]) {
            $d[] = self::n($x) . ' ' . self::n(self::H - $y) . ($i === 0 ? ' m' : ' l');
        }
        $this->op(self::rgb($color) . ' RG ' . self::n($width) . ' w 1 J 1 j ' . implode(' ', $d) . ' S');
    }

    /**
     * Area under a line down to $baseY, filled.
     * @param list<array{0: float, 1: float}> $points
     */
    public function area(array $points, float $baseY, string $fill): void
    {
        $d = [self::n($points[0][0]) . ' ' . self::n(self::H - $baseY) . ' m'];
        foreach ($points as [$x, $y]) {
            $d[] = self::n($x) . ' ' . self::n(self::H - $y) . ' l';
        }
        $d[] = self::n($points[count($points) - 1][0]) . ' ' . self::n(self::H - $baseY) . ' l h';
        $this->op(self::rgb($fill) . ' rg ' . implode(' ', $d) . ' f');
    }

    public function circle(float $cx, float $cy, float $r, string $fill): void
    {
        $this->rect($cx - $r, $cy - $r, 2.0 * $r, 2.0 * $r, $fill, null, $r);
    }

    /** A JPEG (the logo; PNG logos are turned into JPEG with GD first). */
    public function jpeg(string $data, float $x, float $y, float $w): void
    {
        $info = getimagesizefromstring($data);
        if ($info === false) {
            return;
        }
        $this->images[] = ['w' => $info[0], 'h' => $info[1], 'data' => $data];
        $h = $w * (float)$info[1] / (float)max(1, $info[0]);
        $this->op('q ' . self::n($w) . ' 0 0 ' . self::n($h) . ' ' . self::n($x) . ' ' . self::n(self::H - $y - $h) . ' cm /Im' . count($this->images) . ' Do Q');
    }

    public function output(string $title): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $fontObj = 3;
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $next = 5;
        $xobjects = '';
        foreach ($this->images as $i => $img) {
            $objects[$next] = "<< /Type /XObject /Subtype /Image /Width {$img['w']} /Height {$img['h']} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($img['data']) . " >>\nstream\n" . $img['data'] . "\nendstream";
            $xobjects .= '/Im' . ($i + 1) . ' ' . $next . ' 0 R ';
            $next++;
        }
        $resources = '<< /Font << /F1 ' . $fontObj . ' 0 R /F2 4 0 R >>' . ($xobjects !== '' ? ' /XObject << ' . $xobjects . '>>' : '') . ' >>';
        $kids = [];
        foreach ($this->pages as $content) {
            $z = (string)gzcompress($content, 9);
            $objects[$next] = '<< /Length ' . strlen($z) . " /Filter /FlateDecode >>\nstream\n" . $z . "\nendstream";
            $objects[$next + 1] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::n(self::W) . ' ' . self::n(self::H) . '] /Resources ' . $resources . ' /Contents ' . $next . ' 0 R >>';
            $kids[] = ($next + 1) . ' 0 R';
            $next += 2;
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        $objects[$next] = '<< /Title (' . self::enc($title) . (') /Producer (' . \Aktora\Core\Brand::NAME . ') /CreationDate (D:') . gmdate('YmdHis') . 'Z) >>';
        $info = $next;
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= $num . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . ($info + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $info; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . ($info + 1) . " /Root 1 0 R /Info $info 0 R >>\nstartxref\n$xref\n%%EOF\n";
        return $pdf;
    }
}
