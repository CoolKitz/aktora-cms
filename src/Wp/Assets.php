<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

/** wp_enqueue_* emulation: collects handles and prints <link>/<script> tags. */
final class Assets
{
    /** @var array<string, array<string, array{src:string, deps:list<string>, ver:string, footer:bool, inline:list<string>, before:list<string>, data:list<string>}>> */
    private array $registered = ['script' => [], 'style' => []];
    /** @var array<string, list<string>> */
    private array $queue = ['script' => [], 'style' => []];
    /** @var array<string, list<string>> */
    private array $printed = ['script' => [], 'style' => []];

    /** @param list<string> $deps */
    public function register(string $type, string $handle, string $src, array $deps = [], string $ver = '', bool $footer = false): void
    {
        // Inline code and data added before the file was (re)registered are kept.
        $old = $this->registered[$type][$handle] ?? null;
        $this->registered[$type][$handle] = ['src' => $src, 'deps' => $deps, 'ver' => $ver, 'footer' => $footer, 'inline' => $old['inline'] ?? [], 'before' => $old['before'] ?? [], 'data' => $old['data'] ?? []];
    }

    /** @param list<string> $deps */
    public function enqueue(string $type, string $handle, string $src = '', array $deps = [], string $ver = '', bool $footer = false): void
    {
        if ($src !== '' || !isset($this->registered[$type][$handle])) {
            $this->register($type, $handle, $src, $deps, $ver, $footer);
        }
        if (!in_array($handle, $this->queue[$type], true)) {
            $this->queue[$type][] = $handle;
        }
    }

    public function dequeue(string $type, string $handle): void
    {
        $this->queue[$type] = array_values(array_diff($this->queue[$type], [$handle]));
    }

    public function isEnqueued(string $type, string $handle): bool
    {
        return in_array($handle, $this->queue[$type], true);
    }

    public function addInline(string $type, string $handle, string $code, bool $before = false): void
    {
        if (!isset($this->registered[$type][$handle])) {
            $this->register($type, $handle, '');
        }
        $entry = $this->registered[$type][$handle];
        if ($before && $type === 'script') {
            $entry['before'] = [...$entry['before'], $code]; // printed before the file, as in WordPress
        } elseif ($before) {
            $entry['inline'] = [$code, ...$entry['inline']];
        } else {
            $entry['inline'] = [...$entry['inline'], $code];
        }
        $this->registered[$type][$handle] = $entry;
    }

    /** @param array<mixed> $data */
    public function localize(string $handle, string $objectName, array $data): void
    {
        if (!isset($this->registered['script'][$handle])) {
            $this->register('script', $handle, '');
        }
        if (preg_match('/^[A-Za-z_$][\w$]*$/', $objectName) !== 1) {
            return;
        }
        $this->registered['script'][$handle]['data'][] = 'var ' . $objectName . ' = ' . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) . ';';
    }

    public function printStyles(): string
    {
        $out = '';
        foreach ($this->resolve('style', $this->queue['style']) as $handle) {
            $a = $this->registered['style'][$handle];
            if (in_array($handle, $this->printed['style'], true)) {
                continue;
            }
            $this->printed['style'][] = $handle;
            if ($a['src'] !== '') {
                $out .= '<link rel="stylesheet" id="' . self::attr($handle) . '-css" href="' . self::attr(self::versioned($a['src'], $a['ver'])) . "\">\n";
            }
            if ($a['inline']) {
                $out .= "<style id=\"" . self::attr($handle) . "-inline-css\">\n" . str_ireplace('</style', '<\/style', implode("\n", $a['inline'])) . "\n</style>\n";
            }
        }
        return $out;
    }

    public function printScripts(bool $footer): string
    {
        $out = '';
        foreach ($this->resolve('script', $this->queue['script']) as $handle) {
            $a = $this->registered['script'][$handle];
            if ($a['footer'] !== $footer || in_array($handle, $this->printed['script'], true)) {
                continue;
            }
            $this->printed['script'][] = $handle;
            if ($a['data']) {
                $out .= "<script id=\"" . self::attr($handle) . "-js-extra\">\n" . implode("\n", $a['data']) . "\n</script>\n";
            }
            if ($a['before']) {
                $out .= "<script id=\"" . self::attr($handle) . "-js-before\">\n" . str_ireplace('</script', '<\/script', implode("\n", $a['before'])) . "\n</script>\n";
            }
            if ($a['src'] !== '') {
                $out .= '<script id="' . self::attr($handle) . '-js" src="' . self::attr(self::versioned($a['src'], $a['ver'])) . "\"></script>\n";
            }
            if ($a['inline']) {
                $out .= "<script id=\"" . self::attr($handle) . "-js-after\">\n" . str_ireplace('</script', '<\/script', implode("\n", $a['inline'])) . "\n</script>\n";
            }
        }
        return $out;
    }

    /**
     * @param list<string> $handles
     * @return list<string> dependency-ordered handles
     */
    private function resolve(string $type, array $handles): array
    {
        $ordered = [];
        $visit = function (string $h, int $depth) use (&$visit, &$ordered, $type): void {
            if (in_array($h, $ordered, true) || !isset($this->registered[$type][$h]) || $depth > 20) {
                return;
            }
            foreach ($this->registered[$type][$h]['deps'] as $d) {
                $visit($d, $depth + 1);
            }
            $ordered[] = $h;
        };
        foreach ($handles as $h) {
            $visit($h, 0);
        }
        return $ordered;
    }

    private static function versioned(string $src, string $ver): string
    {
        if ($ver === '' || preg_match('/^(https?:)?\/\/|^\//', $src) !== 1) {
            return $src;
        }
        return $src . (str_contains($src, '?') ? '&' : '?') . 'ver=' . rawurlencode($ver);
    }

    private static function attr(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
