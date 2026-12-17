<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

use Aktora\Core\Response;

/** Thrown by wp_die(), wp_redirect(), wp_send_json(): plugin code expects the request to stop here. */
final class WpExit extends \RuntimeException
{
    /** @param string $output what the plugin printed before exiting (when no response was built) */
    public function __construct(public readonly ?Response $response = null, string $message = 'exit', public readonly string $output = '')
    {
        parent::__construct($message);
    }
}
