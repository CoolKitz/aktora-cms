<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Users;

final class Roles
{
    public const ADMIN = 'admin';
    public const EDITOR = 'editor';
    public const AUTHOR = 'author';
    public const VIEWER = 'viewer';

    /**
     * write_code: JavaScript (the page's JS and head fields, scripts and event handlers in its HTML). Code in a page
     * runs on the same address as the panel, so only roles trusted with the site have it.
     * An author writes drafts and proposes changes to what is online; someone who can publish approves them.
     * @var array<string, list<string>>
     */
    private const CAPABILITIES = [
        self::ADMIN => [
            'manage_users', 'manage_pages', 'publish_pages', 'write_code', 'manage_media', 'manage_forms', 'manage_settings', 'view_audit',
        ],
        self::EDITOR => [
            'manage_pages', 'publish_pages', 'write_code', 'manage_media', 'manage_forms',
        ],
        self::AUTHOR => [
            'manage_pages', 'manage_media',
        ],
        self::VIEWER => [],
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::CAPABILITIES);
    }

    public static function isValid(string $role): bool
    {
        return array_key_exists($role, self::CAPABILITIES);
    }

    public static function can(string $role, string $capability): bool
    {
        return in_array($capability, self::CAPABILITIES[$role] ?? [], true);
    }

    public static function label(string $role): string
    {
        return match ($role) {
            self::ADMIN => \Aktora\I18n\PanelText::t('Amministratore'),
            self::EDITOR => \Aktora\I18n\PanelText::t('Editor'),
            self::AUTHOR => \Aktora\I18n\PanelText::t('Autore'),
            self::VIEWER => \Aktora\I18n\PanelText::t('Visualizzatore'),
            default => $role,
        };
    }
}
