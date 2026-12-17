<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

final class Privacy
{
    /** IPv4: last octet zeroed. IPv6: only the first 48 bits kept. */
    public static function anonymizeIp(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return '0.0.0.0';
        }
        if (strlen($bin) === 4) {
            return (string)inet_ntop(substr($bin, 0, 3) . "\0");
        }
        return (string)inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10));
    }
}
