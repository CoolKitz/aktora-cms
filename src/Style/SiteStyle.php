<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Style;

use Aktora\Core\App;
use Aktora\Media\MediaService;

/**
 * "Stile del sito": colours and fonts that every page can use as CSS variables, an optional base style that
 * applies them, and global CSS/JS. Order on a page: variables and fonts, base style, global CSS, then snippets
 * and forms, then the page itself, so each later layer can override the earlier ones.
 */
final class SiteStyle
{
    public const COLORS = [
        'primario' => 'Primario', 'secondario' => 'Secondario', 'accento' => 'Accento',
        'testo' => 'Testo', 'sfondo' => 'Sfondo', 'link' => 'Link',
    ];
    /** Text levels: key => [label, CSS selector the base style uses]. */
    public const LEVELS = [
        'testo' => ['Testo normale', 'body'],
        'h1' => ['Titolo H1', 'h1'], 'h2' => ['Titolo H2', 'h2'], 'h3' => ['Titolo H3', 'h3'],
        'h4' => ['Titolo H4', 'h4'], 'h5' => ['Titolo H5', 'h5'], 'h6' => ['Titolo H6', 'h6'],
        'pulsanti' => ['Pulsanti', 'button, .button, input[type="submit"], input[type="button"]'],
    ];
    public const SYSTEM_FONTS = [
        'system-sans' => ['Sans-serif di sistema', 'system-ui, -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif'],
        'system-serif' => ['Serif di sistema', 'Georgia, "Times New Roman", Times, serif'],
        'system-mono' => ['Monospazio di sistema', 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace'],
    ];
    public const WEIGHTS = ['100', '200', '300', '400', '500', '600', '700', '800', '900'];
    public const CODE_MAX = 500_000;
    private const KEEP = 30;
    private const FONT_MIMES = ['font/woff2' => 'woff2', 'font/woff' => 'woff'];

    /** @var array<string,mixed>|null */
    private ?array $current = null;

    public function __construct(private App $app)
    {
    }

    /** @return array{colors: array<string,string>, fonts: list<array{media:int, family:string, weight:string, style:string}>, levels: array<string, array{family:string, weight:string, size:string}>, base: bool, css: string, js: string} */
    public static function empty(): array
    {
        return [
            'colors' => array_fill_keys(array_keys(self::COLORS), ''),
            'fonts' => [],
            'levels' => array_fill_keys(array_keys(self::LEVELS), ['family' => '', 'weight' => '', 'size' => '']),
            'base' => false,
            'css' => '',
            'js' => '',
        ];
    }

    /** @return array{colors: array<string,string>, fonts: list<array{media:int, family:string, weight:string, style:string}>, levels: array<string, array{family:string, weight:string, size:string}>, base: bool, css: string, js: string} */
    public function current(): array
    {
        if ($this->current === null) {
            $row = $this->app->db()->fetch('SELECT data FROM {site_styles} ORDER BY id DESC LIMIT 1');
            $decoded = $row !== null ? json_decode((string)$row['data'], true) : null;
            $this->current = is_array($decoded) ? self::normalize($decoded)[0] : self::empty();
        }
        /** @var array{colors: array<string,string>, fonts: list<array{media:int, family:string, weight:string, style:string}>, levels: array<string, array{family:string, weight:string, size:string}>, base: bool, css: string, js: string} */
        return $this->current;
    }

    /**
     * Input from the panel (or a stored version) checked and reduced to known keys and safe values.
     * @param array<mixed> $in
     * @return array{0: array{colors: array<string,string>, fonts: list<array{media:int, family:string, weight:string, style:string}>, levels: array<string, array{family:string, weight:string, size:string}>, base: bool, css: string, js: string}, 1: list<string>}
     */
    public static function normalize(array $in): array
    {
        $out = self::empty();
        $errors = [];
        $colors = is_array($in['colors'] ?? null) ? $in['colors'] : [];
        foreach (self::COLORS as $key => $label) {
            $raw = is_string($colors[$key] ?? null) ? strtolower(trim($colors[$key])) : '';
            $v = self::hexColor($raw);
            if ($raw !== '' && $v === '') {
                $errors[] = "Colore \"$label\" non valido: usa il formato #rrggbb.";
            }
            $out['colors'][$key] = $v;
        }
        $families = [];
        foreach (is_array($in['fonts'] ?? null) ? $in['fonts'] : [] as $f) {
            if (!is_array($f)) {
                continue;
            }
            $media = is_scalar($f['media'] ?? null) && ctype_digit((string)$f['media']) ? (int)$f['media'] : 0;
            $family = is_string($f['family'] ?? null) ? trim((string)preg_replace('/\s+/', ' ', $f['family'])) : '';
            if ($media <= 0 || $family === '') {
                continue; // a font file not used
            }
            if (self::familyName($family) === '') {
                $errors[] = "Nome del font \"" . mb_substr($family, 0, 60) . "\" non valido: lettere, numeri, spazi e trattini.";
                continue;
            }
            $family = self::familyName($family);
            $weight = self::weight($f['weight'] ?? null, '400');
            $style = ($f['style'] ?? '') === 'italic' ? 'italic' : 'normal';
            $out['fonts'][] = ['media' => $media, 'family' => $family, 'weight' => $weight, 'style' => $style];
            $families[$family] = true;
        }
        $levels = is_array($in['levels'] ?? null) ? $in['levels'] : [];
        foreach (self::LEVELS as $key => [$label]) {
            $l = is_array($levels[$key] ?? null) ? $levels[$key] : [];
            $family = is_string($l['family'] ?? null) ? self::familyName($l['family']) : '';
            if ($family !== '' && !isset(self::SYSTEM_FONTS[$family]) && !isset($families[$family])) {
                $errors[] = "$label: il font \"" . mb_substr($family, 0, 60) . "\" non è tra quelli disponibili.";
                $family = '';
            }
            $weight = self::weight($l['weight'] ?? null, '');
            $rawSize = is_string($l['size'] ?? null) ? strtolower(str_replace(',', '.', trim($l['size']))) : '';
            $size = self::cssSize($rawSize);
            if ($rawSize !== '' && $size === '') {
                $errors[] = "$label: dimensione non valida (es. 18px, 1.2rem, 2em).";
            }
            $out['levels'][$key] = ['family' => $family, 'weight' => $weight, 'size' => $size];
        }
        $out['base'] = in_array($in['base'] ?? false, [true, '1', 1], true);
        foreach (['css', 'js'] as $code) {
            $v = is_string($in[$code] ?? null) ? str_replace("\r\n", "\n", $in[$code]) : '';
            if (strlen($v) > self::CODE_MAX) {
                $errors[] = strtoupper($code) . ' globale troppo lungo (al massimo ' . intdiv(self::CODE_MAX, 1000) . ' KB).';
                $v = '';
            }
            $out[$code] = self::adminCode($v);
        }
        return [$out, $errors];
    }

    /**
     * A colour as #rrggbb (lowercase), or ''.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function hexColor(string $value): string
    {
        return preg_match('/^#[0-9a-f]{6}$/D', $value) === 1 ? $value : '';
    }

    /**
     * A font family name written into CSS inside double quotes: letters, digits, spaces, hyphens only, or ''.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function familyName(string $value): string
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9 \-]{0,59}$/D', $value) === 1 ? $value : '';
    }

    /**
     * A size: a number with px, rem, em or %, or ''.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function cssSize(string $value): string
    {
        return preg_match('/^\d{1,3}(\.\d{1,3})?(px|rem|em|%)$/D', $value) === 1 ? $value : '';
    }

    /** A weight from the fixed list (the list's own string), or $default. */
    private static function weight(mixed $value, string $default): string
    {
        foreach (self::WEIGHTS as $w) {
            if ($value === $w) {
                return $w;
            }
        }
        return $default;
    }

    /**
     * Global CSS and JS are code the administrator writes for the whole site on purpose, exactly like a page's
     * CSS and JS: saved only with manage_settings and a fresh password, placed by PageRenderer inside <style>
     * and <script> with their closing tags neutralised, and shown in previews only under a sandbox CSP (opaque
     * origin, no access to the admin session).
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function adminCode(string $code): string
    {
        return $code;
    }

    /** @param array<string,mixed> $data already normalized */
    public function save(array $data, ?int $userId, ?string $note = null): int
    {
        $db = $this->app->db();
        $id = $db->insert('site_styles', [
            'data' => (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'user_id' => $userId, 'note' => $note !== null ? mb_substr($note, 0, 255) : null, 'created_at' => $db->now(),
        ]);
        $old = array_map('intval', array_column($db->fetchAll('SELECT id FROM {site_styles} ORDER BY id DESC LIMIT 1000 OFFSET ' . self::KEEP), 'id'));
        if ($old !== []) {
            $db->run('DELETE FROM {site_styles} WHERE id IN (' . implode(',', $old) . ')');
        }
        $this->current = null;
        $this->app->pageCache()->clear();
        return $id;
    }

    /** @return list<array<string,mixed>> saved versions, newest first (the first is the one in use) */
    public function history(): array
    {
        return $this->app->db()->fetchAll('SELECT s.id, s.note, s.created_at, u.username FROM {site_styles} s LEFT JOIN {users} u ON u.id = s.user_id ORDER BY s.id DESC LIMIT ' . self::KEEP);
    }

    /** @return array<string,mixed>|null a saved version, normalized */
    public function version(int $id): ?array
    {
        $row = $this->app->db()->fetch('SELECT data FROM {site_styles} WHERE id = ?', [$id]);
        $decoded = $row !== null ? json_decode((string)$row['data'], true) : null;
        return is_array($decoded) ? self::normalize($decoded)[0] : null;
    }

    /**
     * Font files in Media (WOFF2/WOFF), for choosing family, weight and style. Private ones are listed but cannot
     * be used: visitors could not download them.
     * @return list<array<string,mixed>>
     */
    public function fontFiles(): array
    {
        return $this->app->db()->fetchAll("SELECT id, original_name, mime, visibility, size FROM {media} WHERE mime IN ('font/woff2', 'font/woff') ORDER BY original_name, id");
    }

    /**
     * The pieces of the style: @font-face rules (only files visitors can download), the variables, the base rules
     * (written only for what was chosen: a rule with an undefined variable would wipe the browser's defaults).
     * @param array<string,mixed> $s
     * @return array{faces: list<string>, vars: array<string,string>, base: list<string>, families: list<string>}
     */
    private function build(array $s): array
    {
        $faces = [];
        $usable = [];
        $ids = array_values(array_unique(array_map(static fn(array $f): int => $f['media'], $s['fonts'])));
        $files = [];
        foreach ($ids === [] ? [] : $this->app->db()->fetchAll(
            "SELECT id, original_name, mime FROM {media} WHERE visibility = 'public' AND mime IN ('font/woff2', 'font/woff') AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')',
            $ids
        ) as $f) {
            $files[(int)$f['id']] = $f;
        }
        foreach ($s['fonts'] as $font) {
            $file = $files[$font['media']] ?? null;
            if ($file === null) {
                continue;
            }
            $usable[$font['family']] = true;
            $src = $this->app->url('/media/' . (int)$file['id'] . '/' . MediaService::publicFilename((string)$file['original_name']));
            $faces[] = '@font-face{font-family:"' . $font['family'] . '";src:url("' . $src . '") format("' . self::FONT_MIMES[(string)$file['mime']] . '");'
                . 'font-weight:' . $font['weight'] . ';font-style:' . $font['style'] . ';font-display:swap}';
        }
        $vars = [];
        foreach ($s['colors'] as $key => $value) {
            if ($value !== '') {
                $vars['--colore-' . $key] = $value;
            }
        }
        $stack = static function (string $family) use ($usable): ?string {
            if (isset(self::SYSTEM_FONTS[$family])) {
                return self::SYSTEM_FONTS[$family][1];
            }
            return isset($usable[$family]) ? '"' . $family . '", ' . self::SYSTEM_FONTS['system-sans'][1] : null;
        };
        $base = [];
        foreach (self::LEVELS as $key => [, $selector]) {
            $l = $s['levels'][$key];
            $decl = [];
            $font = $l['family'] !== '' ? $stack($l['family']) : null;
            if ($font !== null) {
                $vars['--font-' . $key] = $font;
                $decl[] = 'font-family:var(--font-' . $key . ')';
            }
            if ($l['weight'] !== '') {
                $vars['--peso-' . $key] = $l['weight'];
                $decl[] = 'font-weight:var(--peso-' . $key . ')';
            }
            if ($l['size'] !== '') {
                $vars['--dimensione-' . $key] = $l['size'];
                $decl[] = 'font-size:var(--dimensione-' . $key . ')';
            }
            if ($key === 'testo') {
                foreach (['sfondo' => 'background-color', 'testo' => 'color'] as $color => $prop) {
                    if ($s['colors'][$color] !== '') {
                        $decl[] = $prop . ':var(--colore-' . $color . ')';
                    }
                }
            }
            if ($key === 'pulsanti' && $s['colors']['primario'] !== '') {
                $decl[] = 'background-color:var(--colore-primario)';
            }
            if ($decl !== []) {
                $base[] = $selector . '{' . implode(';', $decl) . '}';
            }
        }
        if ($s['colors']['link'] !== '') {
            $base[] = 'a{color:var(--colore-link)}';
        }
        return ['faces' => $faces, 'vars' => $vars, 'base' => $base, 'families' => array_keys($usable)];
    }

    /**
     * The CSS for a page: @font-face rules, the variables, the base style when it is on, then the global CSS.
     * @param array<string,mixed>|null $style a style to show instead of the current one (preview)
     */
    public function css(?array $style = null): string
    {
        $s = $style ?? $this->current();
        $b = $this->build($s);
        $parts = $b['faces'];
        if ($b['vars'] !== []) {
            $parts[] = ':root{' . implode(';', array_map(static fn(string $k, string $v): string => $k . ':' . $v, array_keys($b['vars']), $b['vars'])) . '}';
        }
        if ($s['base'] && $b['base'] !== []) {
            $parts[] = implode("\n", $b['base']);
        }
        if (trim($s['css']) !== '') {
            $parts[] = $s['css'];
        }
        return implode("\n", $parts);
    }

    /** @param array<string,mixed>|null $style */
    public function js(?array $style = null): string
    {
        return ($style ?? $this->current())['js'];
    }

    /**
     * What Claude needs to write pages that use the site's look (MCP site_info): variable names and values.
     * @return array<string,mixed>
     */
    public function forAssistant(): array
    {
        $s = $this->current();
        $b = $this->build($s);
        return [
            'variables' => $b['vars'],
            'base_style' => $s['base'],
            'fonts' => $b['families'],
            'global_css' => $s['css'] !== '',
            'global_js' => $s['js'] !== '',
            'note' => 'Usa queste variabili CSS (es. color: var(--colore-primario); font-family: var(--font-h1)) invece di colori e font fissi. Lo stile del sito si cambia solo dal pannello.',
        ];
    }
}
