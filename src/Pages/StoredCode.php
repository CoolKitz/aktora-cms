<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

use Aktora\Core\App;
use Aktora\I18n\PanelText;

/**
 * Content saved before the stricter check of active content (0.60.1) is not checked again by itself. This finds,
 * for the administrators, what today would be refused to the roles without write_code, without changing anything:
 * - pages and fragments whose HTML holds what that check added (markup inside style/title/textarea…, CDATA hiding
 *   markup, HTML left open): before 0.60.1 an author could save it; code ActiveContent already refused (scripts,
 *   handlers…) is left out, because only those who may write code could have put it there;
 * - proposals waiting, of pages and fragments, that add code their author may not write (ProposalCode): those
 *   cannot be applied any more and are better discarded.
 * Shown on the administrators' dashboard.
 */
final class StoredCode
{
    /** The kinds of item the 0.60.1 check added. */
    private const NEW_KINDS = ['markup', 'cdata', 'open'];

    /**
     * Reading every page is not free (a few ms each): the result is kept in storage/cache until pages, fragments,
     * proposals, roles or the version change.
     * @return list<array{label:string, what:string, url:string}>
     */
    public static function find(App $app): array
    {
        $db = $app->db();
        $fingerprint = hash('sha256', (string)json_encode([
            App::VERSION,
            $db->fetchAll('SELECT COUNT(*) AS n, MAX(updated_at) AS t, SUM(LENGTH(html)) AS l FROM {pages}'),
            $db->fetchAll('SELECT COUNT(*) AS n, MAX(updated_at) AS t, SUM(LENGTH(html)) AS l FROM {snippets}'),
            $db->fetchAll('SELECT COUNT(*) AS n, MAX(id) AS m FROM {page_revisions} WHERE pending = 1'),
            $db->fetchAll('SELECT COUNT(*) AS n, MAX(id) AS m FROM {snippet_revisions} WHERE pending = 1'),
            $db->fetchAll('SELECT id, role FROM {users} ORDER BY id'),
        ]));
        $file = $app->storageDir() . '/cache/stored-code.json';
        $cached = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        if (is_array($cached) && ($cached['fingerprint'] ?? null) === $fingerprint && is_array($cached['found'] ?? null)) {
            /** @var list<array{type:string, id:int, rid:int, name:string, item:string}> $found */
            $found = $cached['found'];
        } else {
            $found = self::scan($app);
            if (is_dir(dirname($file)) || @mkdir(dirname($file), 0750, true)) {
                @file_put_contents($file, (string)json_encode(['fingerprint' => $fingerprint, 'found' => $found]), LOCK_EX);
            }
        }
        return array_map(static fn(array $f): array => [
            'label' => match ($f['type']) {
                'page' => PanelText::t('Pagina "{title}"', ['title' => $f['name']]),
                'page_proposal' => PanelText::t('Proposta per la pagina "{title}"', ['title' => $f['name']]),
                'snippet' => PanelText::t('Frammento "{name}"', ['name' => $f['name']]),
                default => PanelText::t('Proposta per il frammento "{name}"', ['name' => $f['name']]),
            },
            'what' => ActiveContent::describe($f['item']),
            'url' => match ($f['type']) {
                'page' => '/admin/pages/' . $f['id'] . '/edit',
                'page_proposal' => '/admin/pages/' . $f['id'] . '/revisions/' . $f['rid'] . '/diff',
                'snippet' => '/admin/snippets/' . $f['id'] . '/edit',
                default => '/admin/snippets/' . $f['id'] . '/revisions/' . $f['rid'] . '/diff',
            },
        ], $found);
    }

    /** @return list<array{type:string, id:int, rid:int, name:string, item:string}> */
    private static function scan(App $app): array
    {
        $db = $app->db();
        $out = [];
        foreach ($db->fetchAll('SELECT id, title, html FROM {pages} ORDER BY title, id') as $p) {
            if (($item = self::newKind((string)$p['html'])) !== null) {
                $out[] = ['type' => 'page', 'id' => (int)$p['id'], 'rid' => 0, 'name' => (string)$p['title'], 'item' => $item];
            }
        }
        foreach ($db->fetchAll('SELECT r.id, r.page_id, r.user_id, r.html, r.pending, p.title, p.html AS current_html FROM {page_revisions} r JOIN {pages} p ON p.id = r.page_id WHERE r.pending = 1 ORDER BY p.title, r.id') as $r) {
            if (($refused = ProposalCode::refused($app, $r, (string)$r['current_html'])) !== []) {
                $out[] = ['type' => 'page_proposal', 'id' => (int)$r['page_id'], 'rid' => (int)$r['id'], 'name' => (string)$r['title'], 'item' => $refused[0]];
            }
        }
        foreach ($db->fetchAll('SELECT id, name, html FROM {snippets} ORDER BY name, id') as $s) {
            if (($item = self::newKind((string)$s['html'])) !== null) {
                $out[] = ['type' => 'snippet', 'id' => (int)$s['id'], 'rid' => 0, 'name' => (string)$s['name'], 'item' => $item];
            }
        }
        foreach ($db->fetchAll('SELECT r.id, r.snippet_id, r.user_id, r.html, r.pending, s.name, s.html AS current_html FROM {snippet_revisions} r JOIN {snippets} s ON s.id = r.snippet_id WHERE r.pending = 1 ORDER BY s.name, r.id') as $r) {
            if (($refused = ProposalCode::refused($app, $r, (string)$r['current_html'])) !== []) {
                $out[] = ['type' => 'snippet_proposal', 'id' => (int)$r['snippet_id'], 'rid' => (int)$r['id'], 'name' => (string)$r['name'], 'item' => $refused[0]];
            }
        }
        return $out;
    }

    /** The first item of a kind the 0.60.1 check added (also inside a <noscript>), or null. */
    private static function newKind(string $html): ?string
    {
        foreach (ActiveContent::items($html) as $item) {
            $kind = explode('|', (string)preg_replace('/^(?:noscript\|)+/', '', $item), 2)[0];
            if (in_array($kind, self::NEW_KINDS, true)) {
                return $item;
            }
        }
        return null;
    }
}
