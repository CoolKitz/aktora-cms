<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Forms;

use Aktora\I18n\PanelText;

/**
 * Field definitions and submission validation.
 *
 * A form's "fields" column holds a JSON list of objects (built by the visual editor in the panel):
 *   {"name":"email","label":"Email","type":"email","required":true,"max":191,"options":["a","b"],
 *    "placeholder":"…","help":"…","width":"full|half","value":"…" (hidden only),"reply_to":true (email only)}
 */
final class FormFields
{
    public const TYPES = ['text', 'email', 'tel', 'number', 'date', 'textarea', 'select', 'radio', 'checkbox', 'hidden'];
    /** Types that need a list of choices. */
    public const CHOICE_TYPES = ['select', 'radio'];
    public const RESERVED = ['_token', 'cf-turnstile-response'];
    private const MAX_FIELDS = 40;
    private const MAX_LENGTH = 5000;
    private const MAX_OPTIONS = 200;

    /**
     * @return array{0: list<array<string,mixed>>, 1: list<string>} normalised fields, errors
     */
    public static function parse(string $json): array
    {
        $errors = [];
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || array_is_list($decoded) === false) {
            return [[], [PanelText::t('La definizione dei campi deve essere una lista JSON di oggetti.')]];
        }
        if (count($decoded) > self::MAX_FIELDS) {
            return [[], [PanelText::t('Troppi campi (max {n}).', ['n' => self::MAX_FIELDS])]];
        }
        $fields = [];
        $names = [];
        foreach ($decoded as $i => $f) {
            if (!is_array($f)) {
                $errors[] = PanelText::t('Campo #{n}: non è un oggetto.', ['n' => $i + 1]);
                continue;
            }
            $name = (string)($f['name'] ?? '');
            if (preg_match('/^[a-z][a-z0-9_-]{0,59}$/', $name) !== 1) {
                $errors[] = PanelText::t('Campo #{n}: "name" non valido (minuscole, numeri, _ e -, inizia con una lettera).', ['n' => $i + 1]);
                continue;
            }
            if (in_array($name, self::RESERVED, true) || isset($names[$name])) {
                $errors[] = PanelText::t('Campo "{name}": nome riservato o duplicato.', ['name' => $name]);
                continue;
            }
            $names[$name] = true;
            $type = (string)($f['type'] ?? 'text');
            if (!in_array($type, self::TYPES, true)) {
                $errors[] = PanelText::t('Campo "{name}": tipo "{type}" non supportato ({types}).', ['name' => $name, 'type' => $type, 'types' => implode(', ', self::TYPES)]);
                continue;
            }
            $max = (int)($f['max'] ?? ($type === 'textarea' ? self::MAX_LENGTH : 500));
            $options = [];
            if (in_array($type, self::CHOICE_TYPES, true)) {
                $raw = $f['options'] ?? [];
                $options = is_array($raw)
                    ? array_values(array_unique(array_filter(array_map(fn($o) => is_scalar($o) ? trim(mb_substr((string)$o, 0, 200)) : '', $raw), fn($o) => $o !== '')))
                    : [];
                if ($options === []) {
                    $errors[] = PanelText::t('Campo "{name}": servono le opzioni tra cui scegliere.', ['name' => $name]);
                    continue;
                }
                if (count($options) > self::MAX_OPTIONS) {
                    $errors[] = PanelText::t('Campo "{name}": al massimo {n} opzioni.', ['name' => $name, 'n' => self::MAX_OPTIONS]);
                    continue;
                }
            }
            $text = static fn(string $key, int $len): string => is_scalar($f[$key] ?? null) ? mb_substr(trim((string)$f[$key]), 0, $len) : '';
            $fields[] = [
                'name' => $name,
                'label' => mb_substr(is_scalar($f['label'] ?? null) && (string)$f['label'] !== '' ? (string)$f['label'] : ucfirst($name), 0, 120),
                'type' => $type,
                'required' => (bool)($f['required'] ?? false) && $type !== 'hidden',
                'max' => max(1, min(self::MAX_LENGTH, $max)),
                'options' => $options,
                'reply_to' => (bool)($f['reply_to'] ?? false) && $type === 'email',
                'placeholder' => in_array($type, ['text', 'email', 'tel', 'number', 'textarea'], true) ? $text('placeholder', 200) : '',
                'help' => $type === 'hidden' ? '' : $text('help', 300),
                'width' => ($f['width'] ?? 'full') === 'half' && !in_array($type, ['textarea', 'hidden'], true) ? 'half' : 'full',
                'value' => $type === 'hidden' ? $text('value', 500) : '',
            ];
        }
        if ($fields === [] && $errors === []) {
            $errors[] = PanelText::t('Definisci almeno un campo.');
        }
        return [$fields, $errors];
    }

    /**
     * @param list<array<string,mixed>> $fields
     * @param array<array-key,mixed> $input
     * @param null|\Closure(string, array<string,string|int>): string $t messages for the visitor (SiteText::t); Italian without
     * @return array{0: array<string,string>, 1: array<string,string>} values, errors keyed by field name
     */
    public static function validate(array $fields, array $input, ?\Closure $t = null): array
    {
        $t ??= static fn(string $key, array $vars = []): string => strtr(\Aktora\I18n\SiteText::TEXTS[$key][0], array_combine(array_map(static fn($k): string => '{' . $k . '}', array_keys($vars)), array_map('strval', $vars)) ?: []);
        $values = [];
        $errors = [];
        foreach ($fields as $f) {
            $name = (string)$f['name'];
            $raw = $input[$name] ?? '';
            if (is_array($raw)) {
                $raw = '';
            }
            $value = trim(str_replace(["\r\n", "\r"], "\n", (string)$raw));
            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
            $type = (string)$f['type'];

            if ($type === 'checkbox') {
                $values[$name] = $value !== '' && $value !== '0' ? 'sì' : 'no';
                if ($f['required'] && $values[$name] === 'no') {
                    $errors[$name] = $t('form.required', []);
                }
                continue;
            }
            if ($value === '') {
                if ($f['required']) {
                    $errors[$name] = $t('form.required', []);
                }
                $values[$name] = '';
                continue;
            }
            if (mb_strlen($value) > (int)$f['max']) {
                $errors[$name] = $t('form.too_long', ['n' => (int)$f['max']]);
                continue;
            }
            if ($type !== 'textarea' && str_contains($value, "\n")) {
                $errors[$name] = $t('form.invalid', []);
                continue;
            }
            switch ($type) {
                case 'email':
                    if (filter_var($value, FILTER_VALIDATE_EMAIL) === false || mb_strlen($value) > 191) {
                        $errors[$name] = $t('form.email', []);
                    }
                    break;
                case 'tel':
                    if (preg_match('/^[0-9 +().\-]{5,30}$/', $value) !== 1) {
                        $errors[$name] = $t('form.phone', []);
                    }
                    break;
                case 'number':
                    if (!is_numeric($value)) {
                        $errors[$name] = $t('form.number', []);
                    }
                    break;
                case 'select':
                case 'radio':
                    if (!in_array($value, $f['options'], true)) {
                        $errors[$name] = $t('form.choice', []);
                    }
                    break;
                case 'date':
                    $p = explode('-', $value);
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || !checkdate((int)$p[1], (int)$p[2], (int)$p[0])) {
                        $errors[$name] = $t('form.date', []);
                    }
                    break;
            }
            $values[$name] = $value;
        }
        return [$values, $errors];
    }

    public static function example(): string
    {
        return json_encode([
            ['name' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true, 'max' => 100, 'width' => 'half'],
            ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'reply_to' => true, 'width' => 'half'],
            ['name' => 'telefono', 'label' => 'Telefono', 'type' => 'tel', 'help' => 'Facoltativo: ti richiamiamo se preferisci.'],
            ['name' => 'motivo', 'label' => 'Motivo', 'type' => 'select', 'options' => ['Preventivo', 'Assistenza', 'Altro']],
            ['name' => 'messaggio', 'label' => 'Messaggio', 'type' => 'textarea', 'required' => true, 'max' => 3000],
            ['name' => 'privacy', 'label' => 'Accetto la privacy policy', 'type' => 'checkbox', 'required' => true],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
    }

    /**
     * The form's HTML, as inserted in pages by <!--form:slug--> (or copied by hand). Every element carries a
     * class so the form can be styled from its own CSS: .aktora-form, .aktora-form--{slug}, .aktora-field,
     * .aktora-field--{type}, .aktora-field--half, .aktora-help, .aktora-req, .aktora-choices, .aktora-submit.
     * @param list<array<string,mixed>> $fields
     */
    public static function snippet(string $action, array $fields, string $honeypot, bool $turnstile, string $siteKey, string $slug = '', string $submitLabel = ''): string
    {
        $slugClass = $slug !== '' ? ' aktora-form--' . self::esc($slug) : '';
        $idPrefix = 'f-' . ($slug !== '' ? self::esc($slug) . '-' : '');
        $out = '<form method="post" action="' . self::esc($action) . '" class="aktora-form' . $slugClass . '">' . "\n";
        foreach ($fields as $f) {
            $n = self::esc((string)$f['name']);
            $type = (string)$f['type'];
            if ($type === 'hidden') {
                $out .= "  <input type=\"hidden\" name=\"$n\" value=\"" . self::esc((string)($f['value'] ?? '')) . "\">\n";
                continue;
            }
            $id = $idPrefix . $n;
            $l = self::esc((string)$f['label']);
            $required = (bool)$f['required'];
            $req = $required ? ' required' : '';
            $mark = $required ? ' <span class="aktora-req" aria-hidden="true">*</span>' : '';
            $help = (string)($f['help'] ?? '');
            $describedBy = $help !== '' ? ' aria-describedby="' . $id . '-help"' : '';
            $ph = (string)($f['placeholder'] ?? '') !== '' ? ' placeholder="' . self::esc((string)$f['placeholder']) . '"' : '';
            $classes = 'aktora-field aktora-field--' . self::esc($type) . (($f['width'] ?? 'full') === 'half' ? ' aktora-field--half' : '');
            $out .= "  <div class=\"$classes\">\n";
            $out .= match ($type) {
                'textarea' => "    <label for=\"$id\">$l$mark</label>\n    <textarea id=\"$id\" name=\"$n\" maxlength=\"" . (int)$f['max'] . "\"$ph$req$describedBy></textarea>\n",
                'select' => "    <label for=\"$id\">$l$mark</label>\n    <select id=\"$id\" name=\"$n\"$req$describedBy>\n"
                    . ($required ? '' : "      <option value=\"\"></option>\n")
                    . implode('', array_map(fn($o) => '      <option value="' . self::esc((string)$o) . '">' . self::esc((string)$o) . "</option>\n", $f['options'])) . "    </select>\n",
                'radio' => "    <fieldset class=\"aktora-choices\"$describedBy>\n      <legend>$l$mark</legend>\n"
                    . implode('', array_map(fn($i, $o) => "      <label><input type=\"radio\" name=\"$n\" value=\"" . self::esc((string)$o) . '"' . ($required && $i === 0 ? ' required' : '') . '> ' . self::esc((string)$o) . "</label>\n", array_keys($f['options']), $f['options']))
                    . "    </fieldset>\n",
                'checkbox' => "    <label><input type=\"checkbox\" name=\"$n\" value=\"1\"$req$describedBy> $l$mark</label>\n",
                default => "    <label for=\"$id\">$l$mark</label>\n    <input type=\"" . self::esc($type) . "\" id=\"$id\" name=\"$n\""
                    . ($type === 'date' ? '' : " maxlength=\"" . (int)$f['max'] . "\"") . "$ph$req$describedBy>\n",
            };
            if ($help !== '') {
                $out .= "    <small class=\"aktora-help\" id=\"$id-help\">" . self::esc($help) . "</small>\n";
            }
            $out .= "  </div>\n";
        }
        $hp = self::esc($honeypot);
        $out .= "  <input type=\"text\" name=\"$hp\" value=\"\" tabindex=\"-1\" autocomplete=\"off\" style=\"position:absolute;left:-9999px\" aria-hidden=\"true\">\n";
        if ($turnstile) {
            $out .= "  <div class=\"cf-turnstile\" data-sitekey=\"" . self::esc($siteKey ?: 'INSERISCI_SITE_KEY') . "\"></div>\n";
        }
        $out .= '  <button type="submit" class="aktora-submit">' . self::esc($submitLabel !== '' ? $submitLabel : 'Invia') . "</button>\n</form>\n";
        if ($turnstile) {
            $out .= "<script src=\"https://challenges.cloudflare.com/turnstile/v0/api.js\" async defer></script>\n";
        }
        return $out;
    }

    private static function esc(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A starting point for a form's own CSS, scoped to that form. */
    public static function baseCss(string $slug): string
    {
        $f = '.aktora-form' . ($slug !== '' ? '--' . $slug : '');
        return <<<CSS
{$f} { display: flex; flex-wrap: wrap; gap: 1rem; max-width: 40rem; font: inherit; }
{$f} .aktora-field { flex: 1 1 100%; display: flex; flex-direction: column; gap: .35rem; }
{$f} .aktora-field--half { flex: 1 1 calc(50% - .5rem); min-width: 14rem; }
{$f} label, {$f} legend { font-weight: 600; }
{$f} input:not([type=checkbox]):not([type=radio]), {$f} select, {$f} textarea {
  padding: .65rem .8rem; border: 1px solid #c9ced6; border-radius: 8px; font: inherit; background: #fff; color: #111;
}
{$f} textarea { min-height: 8rem; resize: vertical; }
{$f} input:focus, {$f} select:focus, {$f} textarea:focus { outline: 2px solid #4f46e5; outline-offset: 1px; }
{$f} .aktora-field--checkbox label, {$f} .aktora-choices label { font-weight: 400; display: flex; gap: .5rem; align-items: center; }
{$f} .aktora-choices { border: 0; padding: 0; margin: 0; display: flex; flex-direction: column; gap: .35rem; }
{$f} .aktora-choices legend { padding: 0; margin-bottom: .2rem; }
{$f} .aktora-help { color: #667085; font-size: .875em; }
{$f} .aktora-req { color: #d92d20; }
{$f} .aktora-submit { padding: .75rem 1.5rem; border: 0; border-radius: 8px; background: #4f46e5; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
{$f} .aktora-submit:hover { background: #4338ca; }
{$f} .cf-turnstile { flex: 1 1 100%; margin: .25rem 0; }
CSS;
    }
}
