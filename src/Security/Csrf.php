<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Security;

use Aktora\Core\Request;

final class Csrf
{
    public function __construct(private SessionManager $session)
    {
    }

    public function token(): string
    {
        $token = $this->session->get('_csrf');
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $this->session->set('_csrf', $token);
        }
        return $token;
    }

    public function validate(Request $request): bool
    {
        $expected = $this->session->get('_csrf');
        if (!is_string($expected) || $expected === '') {
            return false;
        }
        $given = $request->post['_token'] ?? $request->header('x-csrf-token');
        if (!is_string($given) || !hash_equals($expected, $given)) {
            return false;
        }
        return $this->originAllowed($request);
    }

    private function originAllowed(Request $request): bool
    {
        $origin = $request->header('origin');
        $source = $origin ?? $request->header('referer');
        if ($source === null || $source === '' || $source === 'null') {
            return $origin === null;
        }
        $host = parse_url($source, PHP_URL_HOST);
        if (!is_string($host)) {
            return false;
        }
        $expectedHost = strtolower(explode(':', $request->header('host') ?? $request->host)[0]);
        return strtolower($host) === $expectedHost;
    }
}
