<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Core;

/**
 * An installation made before 0.56 cannot take the prefix aktora_: tables with those names belong to another site
 * (another Aktora installed later in the same database), not to an update that went back. Nothing was renamed or
 * dropped; the site must not run on the other site's tables.
 */
final class LegacyTablesConflict extends \RuntimeException
{
}
