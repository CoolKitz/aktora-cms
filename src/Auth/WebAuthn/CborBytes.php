<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Auth\WebAuthn;

/** A CBOR byte string, kept apart from text strings (WebAuthn tells them apart). */
final class CborBytes
{
    public function __construct(public readonly string $bytes)
    {
    }
}
