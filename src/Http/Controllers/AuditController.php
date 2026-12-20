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
        $total = $this->app->audit()->count();
        $pages = max(1, (int)ceil($total / $perPage));
        // Clamped to the last page: a huge ?p= would turn the offset into a float (TypeError, 500).
        $page = min($pages, max(1, (int)$request->queryString('p', '1')));
        return $this->render('admin/audit', [
            'entries' => $this->app->audit()->recent($perPage, ($page - 1) * $perPage),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ]);
    }
}
