<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Snippets;

use Aktora\Pages\Markers;

/**
 * Snippet input rules shared by the admin panel and the MCP endpoint, mirroring Aktora\Pages\PageValidator.
 */
final class SnippetValidator
{
    public const MAX_FIELD = 2_000_000;
    public const CODE_FIELDS = ['html', 'css', 'js'];

    public function __construct(private SnippetRepository $snippets)
    {
    }

    /**
     * Non-string values are treated as missing, like Request::postString().
     * @param array<array-key,mixed> $in
     * @return array{0: array<string,mixed>, 1: list<string>}
     */
    public function validate(array $in, ?int $exceptId): array
    {
        $str = static function (string $key, string $default = '') use ($in): string {
            $v = $in[$key] ?? $default;
            return is_string($v) || is_int($v) ? (string)$v : $default;
        };
        $errors = [];
        $name = mb_substr(trim($str('name')), 0, 100);
        $key = SnippetRepository::normalizeKey($str('key') ?: $name);
        if ($name === '') {
            $errors[] = \Aktora\I18n\PanelText::t('Inserisci un nome.');
        }
        if (!SnippetRepository::isValidKey($key)) {
            $errors[] = \Aktora\I18n\PanelText::t('Chiave non valida (usa lettere minuscole, numeri e trattini, es. "header" o "footer-cta").');
        } elseif ($this->snippets->keyExists($key, $exceptId)) {
            $errors[] = \Aktora\I18n\PanelText::t('Esiste già un frammento con questa chiave.');
        }
        $fields = [];
        foreach (self::CODE_FIELDS as $f) {
            $val = $str($f);
            if (strlen($val) > self::MAX_FIELD) {
                $errors[] = \Aktora\I18n\PanelText::t('Il campo {field} supera la dimensione massima.', ['field' => $f]);
            }
            $fields[$f] = str_replace("\r\n", "\n", $val);
        }
        $errors = array_merge($errors, Markers::errors($fields['html']));
        $data = ['name' => $name, 'snippet_key' => $key] + $fields;
        // Automatic insertion is set from the panel only: absent from the input means "leave it as it is".
        if (array_key_exists('placement', $in)) {
            $placement = $str('placement', 'none');
            $position = $str('position', 'top');
            if (!in_array($placement, SnippetRepository::PLACEMENTS, true) || !in_array($position, SnippetRepository::POSITIONS, true)) {
                $errors[] = \Aktora\I18n\PanelText::t('Inserimento automatico non valido.');
            }
            $data['placement'] = $placement;
            $data['position'] = $position;
            $only = $str('placement_lang', '');
            if ($only !== '' && preg_match('/^[a-z]{2,3}$/D', $only) !== 1) {
                $errors[] = \Aktora\I18n\PanelText::t('Lingua dell\'inserimento automatico non valida.');
                $only = '';
            }
            $data['placement_lang'] = $only;
        }
        return [$data, $errors];
    }
}
