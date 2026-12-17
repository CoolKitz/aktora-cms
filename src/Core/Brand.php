<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

/**
 * The identity of the product in one place: the code is free software, the name and the logo are a trademark
 * (TRADEMARK.md). A modified version distributed by someone else changes these values and the files in
 * public/assets/brand/.
 *
 * Not here on purpose, because changing them breaks existing installations unless a migration moves them:
 * - the PHP namespace Aktora\ (src/, composer.json);
 * - the prefix of the tables, Database::DEFAULT_PREFIX ("aktora_"), and of the plugin tables ("aktora_wp_");
 * - the name of the session cookie, written in config/config.php by the installer ("aktora_…", App::sessionCookieName);
 * - the prefix of the AI access tokens, Mcp\TokenRepository::PREFIX ("akt_"), and of the OAuth clients and refresh
 *   tokens ("aktc_", "aktr_");
 * - the headers of the update protocol (X-Aktora-Key, X-Aktora-Version, X-Aktora-Hub-…), the HMAC label of the Hub
 *   ("aktora-hub-v1") and the other X-Aktora-… response headers;
 * - the file names of the logos in public/assets/brand/ (aktora-logo.svg…), referenced by sites and emails.
 */
final class Brand
{
    /** Name of the product, as people read it in the panel, the emails and the guide for the AI. */
    public const NAME = 'Aktora';
    /** Folder of the logo, icons and mascot, relative to public/ (and to the address of the site). */
    public const ASSETS = 'assets/brand';
    /** Update server used when the configuration names none (config "update_server"). */
    public const UPDATE_SERVER = 'https://updates.maurovallotti.it';
    /** User-Agent of the requests to the update server. */
    public const USER_AGENT = self::NAME . '-Updater';
}
