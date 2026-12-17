<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Diff;

/**
 * Field-by-field comparison between the current version of a page/snippet and one of its revisions.
 *
 * @phpstan-import-type DiffLine from LineDiff
 * @phpstan-type Section array{label:string, changed:bool, hunks:list<list<DiffLine>>|null}
 */
final class Comparison
{
    /**
     * @param array<string,mixed> $current
     * @param array<string,mixed> $revision
     * @param list<array{0:string, 1:string, 2:'html'|'css'|'js'|'text'}> $fields [column, label, kind]
     * @param list<string> $optional columns a revision may leave NULL, meaning "applying keeps the current value"
     * @return list<Section>
     */
    public static function build(array $current, array $revision, array $fields, array $optional = []): array
    {
        $sections = [];
        foreach ($fields as [$column, $label, $kind]) {
            if (in_array($column, $optional, true) && $revision[$column] === null) {
                continue;
            }
            $old = (string)($current[$column] ?? '');
            $new = (string)($revision[$column] ?? '');
            $changed = str_replace("\r\n", "\n", $old) !== str_replace("\r\n", "\n", $new);
            $sections[] = ['label' => $label, 'changed' => $changed, 'hunks' => $changed ? LineDiff::hunks($old, $new, $kind) : []];
        }
        return $sections;
    }
}
