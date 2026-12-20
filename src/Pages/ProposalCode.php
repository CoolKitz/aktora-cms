<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

use Aktora\Core\App;
use Aktora\I18n\PanelText;
use Aktora\Users\Roles;

/**
 * A proposal (pending revision of a page or a fragment) is checked with ActiveContent when it is made. It is checked
 * again when it is opened and applied, whoever applies it: a proposal saved before a stricter check (0.60.1) may
 * hold code its author could not write, and applying it would put that code online with the approver's trust.
 */
final class ProposalCode
{
    /**
     * What the proposal adds to the current HTML that its author may not write (ActiveContent items); empty when the
     * author can write code. The author's role is the current one; a deleted author counts as one who cannot.
     * @param array<string,mixed> $rev
     * @return list<string>
     */
    public static function refused(App $app, array $rev, string $currentHtml): array
    {
        if ((int)($rev['pending'] ?? 0) !== 1) {
            return [];
        }
        $userId = $rev['user_id'] ?? null;
        $user = is_numeric($userId) ? $app->users()->find((int)$userId) : null;
        if ($user !== null && Roles::can((string)$user['role'], 'write_code')) {
            return [];
        }
        return ActiveContent::added($currentHtml, (string)($rev['html'] ?? ''));
    }

    /** @param list<string> $items non-empty */
    public static function message(array $items): string
    {
        return PanelText::t('Questa proposta è di chi non può scrivere codice, ma rispetto alla versione attuale aggiunge {what} (salvata prima di un controllo più severo, o il codice è cambiato dopo). Non si può applicare: scartala, oppure riporta a mano le modifiche che servono.', ['what' => ActiveContent::describe($items[0])]);
    }
}
