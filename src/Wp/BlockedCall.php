<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

/** Thrown when plugin code reaches a function the sandbox does not allow. */
final class BlockedCall extends \RuntimeException
{
}
