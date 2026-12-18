<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Media;

use Aktora\Core\App;

/**
 * Where the media files are used, read from what the site holds now: pages (drafts too) and snippets — their code
 * and a page's sharing image —, the forms' CSS, the site style (global CSS/JS and font files) and the settings that
 * name a file (default sharing image, logo, tools, tracking). Old revisions do not count, nor anything outside Aktora
 * (other sites, emails) that may link to a file.
 */
final class MediaUsage
{
    /** A file's address as written in content: /media/ID/… (absolute addresses contain it too). */
    private const ADDRESS = '~/media/(\d{1,10})/~';

    /** @var array<int, list<array{label:string, url:string}>>|null */
    private ?array $map = null;

    public function __construct(private App $app)
    {
    }

    /** @return array<int, list<array{label:string, url:string}>> media id => places using it */
    public function map(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }
        $map = [];
        $add = static function (array $ids, string $label, string $url) use (&$map): void {
            foreach (array_unique($ids) as $id) {
                if ($id > 0) {
                    $map[$id][] = ['label' => $label, 'url' => $url];
                }
            }
        };
        $db = $this->app->db();
        foreach ($db->fetchAll('SELECT id, title, status, html, css, js, head, og_image_id FROM {pages} ORDER BY title') as $p) {
            $name = $p['status'] !== 'published' ? \Aktora\I18n\PanelText::t('Pagina «{title}» (bozza)', ['title' => (string)$p['title']]) : \Aktora\I18n\PanelText::t('Pagina «{title}»', ['title' => (string)$p['title']]);
            $url = '/admin/pages/' . (int)$p['id'] . '/edit';
            $add(self::ids($p['html'] . "\n" . $p['css'] . "\n" . $p['js'] . "\n" . $p['head']), $name, $url);
            $add([(int)($p['og_image_id'] ?? 0)], \Aktora\I18n\PanelText::t('{place} — immagine di condivisione', ['place' => $name]), $url);
        }
        foreach ($db->fetchAll('SELECT id, name, html, css, js FROM {snippets} ORDER BY name') as $s) {
            $add(self::ids($s['html'] . "\n" . $s['css'] . "\n" . $s['js']), \Aktora\I18n\PanelText::t('Frammento «{name}»', ['name' => (string)$s['name']]), '/admin/snippets/' . (int)$s['id'] . '/edit');
        }
        foreach ($db->fetchAll('SELECT id, name, css FROM {forms} ORDER BY name') as $f) {
            $add(self::ids((string)($f['css'] ?? '')), \Aktora\I18n\PanelText::t('Modulo «{name}»', ['name' => (string)$f['name']]), '/admin/forms/' . (int)$f['id'] . '/edit');
        }
        $style = $this->app->siteStyle()->current();
        $add(self::ids((string)json_encode($style, JSON_UNESCAPED_SLASHES)), \Aktora\I18n\PanelText::t('Stile del sito'), '/admin/style');
        $add(array_map(static fn(array $f): int => $f['media'], $style['fonts']), \Aktora\I18n\PanelText::t('Stile del sito — file dei font'), '/admin/style');
        $s = $this->app->settings();
        $add([(int)$s->get('seo_default_image', '0')], \Aktora\I18n\PanelText::t('SEO e condivisione — immagine predefinita'), '/admin/seo');
        $add([(int)$s->get('org_logo', '0')], \Aktora\I18n\PanelText::t('SEO e condivisione — logo'), '/admin/seo');
        $add([(int)$s->get('site_icon', '0')], \Aktora\I18n\PanelText::t('SEO e condivisione — icona del sito'), '/admin/seo');
        foreach ($db->fetchAll('SELECT ' . $db->quoteIdent('key') . ' AS name, value FROM {settings}') as $row) {
            $key = (string)$row['name'];
            $ids = self::ids((string)$row['value']);
            if ($ids === []) {
                continue;
            }
            [$label, $url] = match (true) {
                $key === 'tools' => [\Aktora\I18n\PanelText::t('Strumenti'), '/admin/tools'],
                str_starts_with($key, 'tracking') => [\Aktora\I18n\PanelText::t('Monitoraggio e pixel'), '/admin/tracking'],
                str_starts_with($key, 'seo_') || str_starts_with($key, 'org_') => [\Aktora\I18n\PanelText::t('SEO e condivisione'), '/admin/seo'],
                default => [\Aktora\I18n\PanelText::t('Impostazioni'), '/admin/settings'],
            };
            $add($ids, $label, $url);
        }
        // One line per place, even when a place names the file twice.
        foreach ($map as $id => $places) {
            $map[$id] = array_values(array_unique($places, SORT_REGULAR));
        }
        return $this->map = $map;
    }

    /** @return list<array{label:string, url:string}> */
    public function of(int $id): array
    {
        return $this->map()[$id] ?? [];
    }

    /** @return list<int> */
    private static function ids(string $text): array
    {
        if (!str_contains($text, '/media/') || preg_match_all(self::ADDRESS, $text, $m) === 0) {
            return [];
        }
        return array_values(array_unique(array_map('intval', $m[1])));
    }
}
