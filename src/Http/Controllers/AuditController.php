<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Http\Controllers;

use Aktora\Core\Request;
use Aktora\Core\Response;

final class AuditController extends BaseController
{
    /** @param array<string,string> $params */
    public function index(Request $request, array $params): Response
    {
        $perPage = 50;
        $page = max(1, (int)$request->queryString('p', '1'));
        $total = $this->app->audit()->count();
        return $this->render('admin/audit', [
            'entries' => $this->app->audit()->recent($perPage, ($page - 1) * $perPage),
            'page' => $page,
            'pages' => max(1, (int)ceil($total / $perPage)),
            'total' => $total,
        ]);
    }
}
