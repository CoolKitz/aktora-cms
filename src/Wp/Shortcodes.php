<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

final class Shortcodes
{
    /** @var array<string, callable> */
    private array $tags = [];
    /** @var array<string, ?string> */
    private array $owners = [];

    public function __construct(private ?Runtime $runtime = null)
    {
    }

    public function add(string $tag, callable $cb): void
    {
        if (preg_match('/^[a-zA-Z0-9_\-]+$/', $tag) === 1) {
            $this->tags[$tag] = $cb;
            $this->owners[$tag] = $this->runtime?->currentPlugin;
        }
    }

    public function remove(string $tag): void
    {
        unset($this->tags[$tag]);
    }

    public function exists(string $tag): bool
    {
        return isset($this->tags[$tag]);
    }

    public function has(string $content, string $tag): bool
    {
        return $this->exists($tag) && preg_match('/\[' . preg_quote($tag, '/') . '(\s|\]|\/)/', $content) === 1;
    }

    public function hasAny(string $content): bool
    {
        if ($this->tags === [] || !str_contains($content, '[')) {
            return false;
        }
        return preg_match($this->regex(), $content) === 1;
    }

    public function render(string $content): string
    {
        if (!$this->hasAny($content)) {
            return $content;
        }
        return preg_replace_callback($this->regex(), [$this, 'callback'], $content) ?? $content;
    }

    private function regex(): string
    {
        $names = implode('|', array_map(fn($t) => preg_quote($t, '/'), array_keys($this->tags)));
        // [[escaped]] · [tag attrs] · [tag attrs/] · [tag attrs]content[/tag]
        return '/\[(\[?)(' . $names . ')(?![\w-])([^\]\/]*(?:\/(?!\])[^\]\/]*)*?)(?:(\/)\]|\](?:([^\[]*+(?:\[(?!\/\2\])[^\[]*+)*+)\[\/\2\])?)(\]?)/s';
    }

    /** @param array<int,string> $m */
    private function callback(array $m): string
    {
        if ($m[1] === '[' && ($m[6] ?? '') === ']') {
            return substr($m[0], 1, -1);
        }
        $tag = $m[2];
        $atts = self::parseAtts($m[3]);
        $content = isset($m[5]) && $m[5] !== '' ? $this->render($m[5]) : null;
        $rt = $this->runtime;
        $previous = $rt?->currentPlugin;
        if ($rt !== null && ($this->owners[$tag] ?? null) !== null) {
            $rt->currentPlugin = $this->owners[$tag];
        }
        try {
            if ($rt !== null && !$rt->permits(Permissions::PUBLIC)) {
                return ''; // the plugin may not put anything on public pages
            }
            $out = ($this->tags[$tag])($atts, $content, $tag);
        } finally {
            if ($rt !== null) {
                $rt->currentPlugin = $previous;
            }
        }
        return $m[1] . (is_scalar($out) ? (string)$out : '') . ($m[6] ?? '');
    }

    /** @return array<int|string,string> */
    public static function parseAtts(string $text): array
    {
        $atts = [];
        $text = preg_replace('/[\x{00a0}\x{200b}]+/u', ' ', $text) ?? $text;
        $pattern = '/([\w-]+)\s*=\s*"([^"]*)"(?:\s|$)|([\w-]+)\s*=\s*\'([^\']*)\'(?:\s|$)|([\w-]+)\s*=\s*([^\s\'"]+)(?:\s|$)|"([^"]*)"(?:\s|$)|\'([^\']*)\'(?:\s|$)|(\S+)(?:\s|$)/';
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                if (!empty($m[1])) {
                    $atts[strtolower($m[1])] = $m[2];
                } elseif (!empty($m[3])) {
                    $atts[strtolower($m[3])] = $m[4];
                } elseif (!empty($m[5])) {
                    $atts[strtolower($m[5])] = $m[6];
                } elseif (isset($m[7]) && $m[7] !== '') {
                    $atts[] = $m[7];
                } elseif (isset($m[8]) && $m[8] !== '') {
                    $atts[] = $m[8];
                } elseif (isset($m[9])) {
                    $atts[] = $m[9];
                }
            }
        }
        return $atts;
    }
}
