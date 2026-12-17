<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Mcp;

/** A failure the model can understand and act on: returned to it as an isError tool result. */
final class ToolError extends \RuntimeException
{
}
