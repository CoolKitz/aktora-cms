<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Notify;

use Aktora\Diff\LineDiff;
use Aktora\I18n\PanelText;

/**
 * What a change does, field by field, for an email: which fields changed and how many lines were added and removed
 * (the same line diff as the panel's comparison). Only numbers and field names: the content itself never goes into
 * the email.
 */
final class ChangeList
{
    /** Fields of a page, with the kind of diff; a NULL value in the new version means "kept as it is". */
    public const PAGE = ['title' => 'text', 'meta_title' => 'text', 'meta_description' => 'text', 'head' => 'html', 'html' => 'html',
        'css' => 'css', 'js' => 'js', 'og_title' => 'text', 'og_description' => 'text', 'og_image_id' => 'text', 'og_type' => 'text',
        'jsonld' => 'js', 'no_index' => 'text'];
    public const SNIPPET = ['name' => 'text', 'html' => 'html', 'css' => 'css', 'js' => 'js'];

    /**
     * @param array<string,mixed> $current
     * @param array<string,mixed> $new
     * @param array<string,'html'|'css'|'js'|'text'> $fields
     * @return list<array{field:string, added:int, removed:int, whole:bool}> whole: too different to count lines
     */
    public static function compute(array $current, array $new, array $fields): array
    {
        $out = [];
        foreach ($fields as $field => $kind) {
            if (!array_key_exists($field, $new) || $new[$field] === null) {
                continue;
            }
            $old = str_replace("\r\n", "\n", (string)($current[$field] ?? ''));
            $now = str_replace("\r\n", "\n", (string)$new[$field]);
            if ($old === $now) {
                continue;
            }
            $hunks = LineDiff::hunks($old, $now, $kind, 0);
            $added = $removed = 0;
            foreach ($hunks ?? [] as $hunk) {
                foreach ($hunk as $line) {
                    $added += $line['type'] === 'add' ? 1 : 0;
                    $removed += $line['type'] === 'del' ? 1 : 0;
                }
            }
            $out[] = ['field' => $field, 'added' => $added, 'removed' => $removed, 'whole' => $hunks === null];
        }
        return $out;
    }

    /**
     * One line per changed field, in the language of the email being written.
     * @param list<array{field:string, added:int, removed:int, whole:bool}> $changes
     * @return list<array{0:string,1:string}>
     */
    public static function rows(array $changes): array
    {
        $rows = [];
        foreach ($changes as $c) {
            $kind = self::PAGE[$c['field']] ?? self::SNIPPET[$c['field']] ?? 'text';
            $rows[] = [self::label($c['field']), match (true) {
                $c['whole'] => PanelText::t('riscritto quasi del tutto'),
                $kind === 'text' => PanelText::t('cambiato'),
                default => self::counts($c['added'], $c['removed']),
            }];
        }
        return $rows;
    }

    private static function counts(int $added, int $removed): string
    {
        $parts = [];
        if ($added > 0) {
            $parts[] = $added === 1 ? PanelText::t('1 riga aggiunta') : PanelText::t('{n} righe aggiunte', ['n' => (string)$added]);
        }
        if ($removed > 0) {
            $parts[] = $removed === 1 ? PanelText::t('1 riga tolta') : PanelText::t('{n} righe tolte', ['n' => (string)$removed]);
        }
        return $parts === [] ? PanelText::t('cambiato') : implode(', ', $parts);
    }

    private static function label(string $field): string
    {
        return match ($field) {
            'title' => PanelText::t('Titolo'),
            'name' => PanelText::t('Nome'),
            'meta_title' => PanelText::t('Titolo per i motori di ricerca'),
            'meta_description' => PanelText::t('Descrizione per i motori di ricerca'),
            'head' => PanelText::t('Codice nel <head>'),
            'html' => PanelText::t('Contenuto (HTML)'),
            'css' => PanelText::t('Stile (CSS)'),
            'js' => PanelText::t('Script (JS)'),
            'og_title' => PanelText::t('Titolo social'),
            'og_description' => PanelText::t('Descrizione social'),
            'og_image_id' => PanelText::t('Immagine di condivisione'),
            'og_type' => PanelText::t('Tipo di contenuto social'),
            'jsonld' => PanelText::t('Dati strutturati (JSON-LD)'),
            'no_index' => PanelText::t('Esclusione dai motori di ricerca'),
            default => $field,
        };
    }
}
