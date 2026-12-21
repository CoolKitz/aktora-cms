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

    /**
     * The token written on the pages plugins build in the panel: their script runs there, so it must not find the
     * panel's own token. Derived from it (one-way), accepted only by the plugins' own actions (validate($r, true)).
     */
    public function pluginToken(): string
    {
        return hash_hmac('sha256', 'aktora-plugin-pages', $this->token());
    }

    /** @param bool $pluginAction the plugins' own actions (settings, admin-post, admin-ajax, sign out): also the plugin token */
    public function validate(Request $request, bool $pluginAction = false): bool
    {
        $expected = $this->session->get('_csrf');
        if (!is_string($expected) || $expected === '') {
            return false;
        }
        $given = $request->post['_token'] ?? $request->header('x-csrf-token');
        if (!is_string($given) || !(hash_equals($expected, $given) || ($pluginAction && hash_equals($this->pluginToken(), $given)))) {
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
