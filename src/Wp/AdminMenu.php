<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

final class AdminMenu
{
    /** @var array<string, array{title:string, menu:string, capability:string, callback:?callable, parent:?string, plugin:string}> */
    private array $pages = [];
    /** @var array<string, array{group:string, sanitize:?callable, default:mixed, plugin:?string}> */
    private array $settings = [];
    /** @var array<string, array<string, array{title:string, callback:?callable, fields:array<string, array{title:string, callback:callable, args:array<mixed>}>}>> */
    private array $sections = [];
    /** @var list<array{setting:string, code:string, message:string, type:string}> */
    private array $errors = [];

    public function addPage(string $title, string $menu, string $capability, string $slug, ?callable $callback, ?string $parent, string $plugin): string
    {
        $slug = preg_replace('/[^A-Za-z0-9_\-.]/', '', $slug) ?? $slug;
        $this->pages[$slug] = ['title' => $title, 'menu' => $menu, 'capability' => $capability, 'callback' => $callback, 'parent' => $parent, 'plugin' => $plugin];
        return $slug;
    }

    /** @return array<string, array{title:string, menu:string, capability:string, callback:?callable, parent:?string, plugin:string}> */
    public function pages(): array
    {
        return $this->pages;
    }

    /** @return array{title:string, menu:string, capability:string, callback:?callable, parent:?string, plugin:string}|null */
    public function page(string $slug): ?array
    {
        return $this->pages[$slug] ?? null;
    }

    /**
     * The screen name WordPress gives a plugin page (get_plugin_page_hookname): "toplevel_page_{slug}" for a menu,
     * "settings_page_{slug}" under Settings, "{parent menu title}_page_{slug}" under a plugin's own menu…
     */
    public function hookName(string $slug): string
    {
        $parent = $this->pages[$slug]['parent'] ?? null;
        if ($parent === null) {
            return 'toplevel_page_' . $slug;
        }
        $prefix = match ($parent) {
            'options-general.php' => 'settings',
            'tools.php' => 'tools',
            'themes.php' => 'appearance',
            'plugins.php' => 'plugins',
            'users.php', 'profile.php' => 'users',
            'index.php' => 'dashboard',
            'upload.php' => 'media',
            'edit-comments.php' => 'comments',
            'edit.php' => 'posts',
            'edit.php?post_type=page' => 'pages',
            default => isset($this->pages[$parent])
                ? (trim((string)preg_replace('/[^a-z0-9_\-]+/', '-', strtolower(strip_tags($this->pages[$parent]['menu'] ?: $this->pages[$parent]['title']))), '-') ?: $parent)
                : $parent,
        };
        return $prefix . '_page_' . $slug;
    }

    public function registerSetting(string $group, string $name, ?callable $sanitize, mixed $default, ?string $plugin = null): void
    {
        $this->settings[$name] = ['group' => $group, 'sanitize' => $sanitize, 'default' => $default, 'plugin' => $plugin];
    }

    /** @return array<string, array{group:string, sanitize:?callable, default:mixed, plugin:?string}> */
    public function settingsInGroup(string $group): array
    {
        return array_filter($this->settings, fn($s) => $s['group'] === $group);
    }

    public function addSection(string $page, string $id, string $title, ?callable $callback): void
    {
        $this->sections[$page][$id] = ['title' => $title, 'callback' => $callback, 'fields' => []];
    }

    /** @param array<mixed> $args */
    public function addField(string $page, string $section, string $id, string $title, callable $callback, array $args): void
    {
        if (!isset($this->sections[$page][$section])) {
            $this->addSection($page, $section, '', null);
        }
        $this->sections[$page][$section]['fields'][$id] = ['title' => $title, 'callback' => $callback, 'args' => $args];
    }

    public function renderSections(string $page): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out = '';
        foreach ($this->sections[$page] ?? [] as $id => $section) {
            if ($section['title'] !== '') {
                $out .= '<h2>' . $e($section['title']) . "</h2>\n";
            }
            if ($section['callback'] !== null) {
                ob_start();
                ($section['callback'])(['id' => $id, 'title' => $section['title']]);
                $out .= (string)ob_get_clean();
            }
            if ($section['fields']) {
                $out .= "<table class=\"form-table\" role=\"presentation\">\n";
                foreach ($section['fields'] as $fid => $field) {
                    ob_start();
                    ($field['callback'])($field['args']);
                    $html = (string)ob_get_clean();
                    $labelFor = isset($field['args']['label_for']) ? ' for="' . $e((string)$field['args']['label_for']) . '"' : '';
                    $out .= '<tr><th scope="row"><label' . $labelFor . '>' . $e($field['title']) . '</label></th><td>' . $html . "</td></tr>\n";
                }
                $out .= "</table>\n";
            }
        }
        return $out;
    }

    public function addError(string $setting, string $code, string $message, string $type = 'error'): void
    {
        $this->errors[] = ['setting' => $setting, 'code' => $code, 'message' => $message, 'type' => $type];
    }

    /** @return list<array{setting:string, code:string, message:string, type:string}> */
    public function errors(): array
    {
        return $this->errors;
    }
}
