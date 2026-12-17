<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

use Aktora\Core\Database;
use Aktora\Security\Privacy;

return static function (Database $db): void {
    // Until 0.41.2 the activity log kept the full IP and browser of every visitor who sent a form, even with
    // "anonymize" on. Bring the rows already written in line with the messages: shortened IP, no browser.
    $k = $db->quoteIdent('key');
    if ((string)($db->value("SELECT value FROM {settings} WHERE $k = ?", ['anonymize_ip']) ?? '1') !== '1') {
        return;
    }
    $rows = $db->fetchAll("SELECT id, ip FROM {audit_log} WHERE action IN ('form.submitted', 'form.honeypot', 'form.turnstile_failed')");
    foreach ($rows as $row) {
        $db->run('UPDATE {audit_log} SET ip = ?, user_agent = ? WHERE id = ?', [Privacy::anonymizeIp((string)$row['ip']), '', (int)$row['id']]);
    }
};
