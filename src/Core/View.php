<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

final class View
{
    /** @var array<string,mixed> */
    private array $shared = [];

    public function __construct(private string $templatesDir)
    {
    }

    public function share(string $key, mixed $value): void
    {
        $this->shared[$key] = $value;
    }

    /** @param array<string,mixed> $data */
    public function render(string $template, array $data = []): string
    {
        if (preg_match('#^[a-z0-9_/\-]+$#i', $template) !== 1) {
            throw new \InvalidArgumentException('Invalid template name');
        }
        $file = rtrim($this->templatesDir, '/') . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Template not found: $template");
        }
        $vars = array_merge($this->shared, $data);
        $view = $this;
        $e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        /** @psalm-suppress TaintedExtract variable names come from controller code, never from user input; values are escaped in templates */
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            require $file;
        } finally {
            $out = ob_get_clean();
        }
        return (string)$out;
    }

    public static function e(mixed $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * JSON for a <script type="application/json"> block: re-encoded so that <, >, &, ' and " are \u escapes and
     * nothing in it can close the script element or start markup.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public static function jsonScript(string $json): string
    {
        $out = json_encode(json_decode($json, true), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return $out === false ? 'null' : $out;
    }
}
