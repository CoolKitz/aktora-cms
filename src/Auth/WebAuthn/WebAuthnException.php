<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Auth\WebAuthn;

/** A passkey ceremony that does not hold up; the message is for the log and, worded for people, for the panel. */
final class WebAuthnException extends \RuntimeException
{
}
