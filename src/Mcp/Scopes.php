<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Mcp;

use Aktora\I18n\PanelText;
use Aktora\Users\Roles;

/**
 * Permissions a personal access token can carry. Each scope needs a role capability: a token never does more than
 * its user could do in the panel, and the check is repeated on every call (a demoted user loses the scope at once).
 */
final class Scopes
{
    /** @var array<string, array{capability:string, label:string}> */
    private const SCOPES = [
        'pages:read' => ['capability' => 'manage_pages', 'label' => 'Leggere le pagine e le revisioni'],
        'pages:write' => ['capability' => 'manage_pages', 'label' => 'Creare pagine e proporre modifiche (sempre in bozza)'],
        'pages:publish' => ['capability' => 'publish_pages', 'label' => 'Pubblicare pagine e applicare le proposte'],
        'media:read' => ['capability' => 'manage_media', 'label' => 'Elencare i media'],
        'media:write' => ['capability' => 'manage_media', 'label' => 'Caricare media'],
        'forms:read' => ['capability' => 'manage_forms', 'label' => 'Leggere i moduli e il loro codice HTML'],
        'snippets:read' => ['capability' => 'manage_pages', 'label' => 'Leggere i frammenti riusabili (header, footer...)'],
        'snippets:write' => ['capability' => 'manage_pages', 'label' => 'Creare frammenti e proporre modifiche (in bozza se non ancora usati, altrimenti come proposta)'],
        'snippets:publish' => ['capability' => 'publish_pages', 'label' => 'Applicare le proposte sui frammenti già usati da pagine pubblicate'],
    ];

    /**
     * Scopes that put something online without a person approving it: never preselected in a screen that grants
     * permissions (the OAuth consent, a new token). Every scope that needs publish_pages belongs here.
     */
    public const PUBLISHING = ['pages:publish', 'snippets:publish'];

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::SCOPES);
    }

    public static function label(string $scope): string
    {
        // SCOPES keeps the Italian; the label is shown in the language of the panel (or of the site, for OAuth).
        return match ($scope) {
            'pages:read' => PanelText::t('Leggere le pagine e le revisioni'),
            'pages:write' => PanelText::t('Creare pagine e proporre modifiche (sempre in bozza)'),
            'pages:publish' => PanelText::t('Pubblicare pagine e applicare le proposte'),
            'media:read' => PanelText::t('Elencare i media'),
            'media:write' => PanelText::t('Caricare media'),
            'forms:read' => PanelText::t('Leggere i moduli e il loro codice HTML'),
            'snippets:read' => PanelText::t('Leggere i frammenti riusabili (header, footer...)'),
            'snippets:write' => PanelText::t('Creare frammenti e proporre modifiche (in bozza se non ancora usati, altrimenti come proposta)'),
            'snippets:publish' => PanelText::t('Applicare le proposte sui frammenti già usati da pagine pubblicate'),
            default => self::SCOPES[$scope]['label'] ?? $scope,
        };
    }

    /** @return list<string> scopes the role is allowed to grant */
    public static function forRole(string $role): array
    {
        return array_values(array_filter(self::all(), fn(string $s) => Roles::can($role, self::SCOPES[$s]['capability'])));
    }

    /**
     * Effective scopes: those stored on the token that the user's current role still allows.
     * @param list<string> $tokenScopes
     * @return list<string>
     */
    public static function effective(array $tokenScopes, string $role): array
    {
        return array_values(array_intersect($tokenScopes, self::forRole($role)));
    }

    /** @return list<string> */
    public static function parse(string $stored): array
    {
        return array_values(array_intersect(self::all(), explode(' ', $stored)));
    }
}
