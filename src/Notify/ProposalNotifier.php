<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Notify;

use Aktora\Core\App;
use Aktora\Users\Roles;

/**
 * Emails the people who can approve when an AI assistant proposes a change to a published page or to a
 * snippet in use. Off by default (Impostazioni → Notifiche). Throttled so that an assistant making many
 * proposals in a row does not flood anyone: one email per page/snippet every 10 minutes, at most 20 an hour
 * for the whole site. Sent after the MCP response, so the assistant never waits on the mail server.
 */
final class ProposalNotifier
{
    public const PER_TARGET_WINDOW = 600;
    public const PER_HOUR = 20;

    public function __construct(private App $app)
    {
    }

    /** @return list<string> */
    public function recipients(): array
    {
        $s = $this->app->settings();
        if ($s->get('notify_ai_proposals', '0') !== '1') {
            return [];
        }
        if ($s->get('notify_ai_to', 'approvers') === 'custom') {
            return self::parseEmails($s->get('notify_ai_emails', ''));
        }
        $out = [];
        foreach ($this->app->users()->all() as $u) {
            if ($u['status'] === 'active' && Roles::can((string)$u['role'], 'publish_pages')) {
                $out[] = mb_strtolower((string)$u['email']);
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Valid addresses from a free-form list (commas, semicolons, spaces or new lines), at most 20.
     * @return list<string>
     */
    public static function parseEmails(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $candidate) {
            $candidate = mb_strtolower(trim($candidate));
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
                $out[] = $candidate;
            }
        }
        return array_slice(array_values(array_unique($out)), 0, 20);
    }

    /**
     * @param 'page'|'snippet' $type
     * @param list<string> $affects titles of the published pages the change would reach
     * @param string $assistant the AI assistant (token name), or '' for a change proposed in the panel by $owner
     */
    public function proposalCreated(string $type, int $id, int $revisionId, string $title, int $pending, string $assistant, string $owner, array $affects = []): void
    {
        $to = $this->recipients();
        if ($to === []) {
            return;
        }
        $limiter = $this->app->limiter();
        $target = $type . ':' . $id;
        if ($limiter->used('notify-proposal', $target, self::PER_TARGET_WINDOW) > 0
            || $limiter->used('notify-proposal-all', 'site', 3600) >= self::PER_HOUR) {
            return;
        }
        $limiter->consume('notify-proposal', $target, 1, self::PER_TARGET_WINDOW);
        $limiter->consume('notify-proposal-all', 'site', 1, 3600);

        $title = self::clean($title);
        $site = self::clean($this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME));
        $what = $type === 'page' ? 'la pagina' : 'il frammento';
        $path = ($type === 'page' ? '/admin/pages/' : '/admin/snippets/') . $id . '/revisions';
        $baseUrl = $this->app->panelAddress()->base();
        $subject = "[$site] Proposta di modifica per $what \"" . mb_substr($title, 0, 80) . '"';
        $byAi = $assistant !== '';
        $rows = [$byAi ? ['Assistente', self::clean($assistant) . ' (account ' . self::clean($owner) . ')'] : ['Autore', self::clean($owner)]];
        if ($affects !== []) {
            $rows[] = ['Pagine che cambierebbero applicandola', self::clean(implode(', ', $affects))];
        }
        if ($pending > 1) {
            $rows[] = ["Proposte in attesa per $what", (string)$pending];
        }
        $body = (new Email($byAi ? "Proposta dell'AI" : 'Proposta di un autore', 'Proposta di modifica per ' . $what . ' "' . $title . '"'))
            ->status('info', 'Da approvare')
            ->para(($byAi ? 'Un assistente AI ha proposto' : 'Un autore ha proposto') . " una modifica per $what \"$title\" sul sito $site. Nulla è cambiato sul sito finché la proposta non viene applicata.", false)
            ->rows($rows)
            // Links only from the configured address of the site: the address the assistant reached us at is the
            // client's word (a Host header), and would let a token send approvers to a look-alike site.
            ->button('Guarda cosa cambia', $baseUrl !== '' ? $baseUrl . $path . '/' . $revisionId . '/diff' : '', 'Tutte le revisioni', $baseUrl !== '' ? $baseUrl . $path : '')
            ->note($baseUrl === '' ? 'La trovi nel pannello, nelle revisioni ' . ($type === 'page' ? 'della pagina (Contenuti → Pagine).' : 'del frammento (Contenuti → Frammenti).') : '')
            ->note('Per altre proposte sulla stessa pagina nei prossimi 10 minuti non verranno inviate altre email.')
            ->footer('Le notifiche si gestiscono in Impostazioni → Notifiche.');
        $this->deliver($to, $subject, $body, $target, 'notify.ai_proposal');
    }

    /**
     * The author learns what became of their proposal (applied, scheduled, discarded) by someone else. Only for the
     * author role: the others can apply their own changes, an assistant's account owner sees them in the panel.
     * @param 'page'|'snippet' $type
     * @param 'applied'|'discarded' $outcome
     */
    public function proposalDecided(string $type, int $id, string $title, ?int $authorId, string $outcome, ?int $byId): void
    {
        $author = $authorId !== null ? $this->app->users()->find($authorId) : null;
        if ($author === null || $author['status'] !== 'active' || $author['role'] !== Roles::AUTHOR || $authorId === $byId) {
            return;
        }
        $limiter = $this->app->limiter();
        // A burst of decisions (many proposals discarded at once) does not become a burst of emails.
        if ($limiter->used('notify-decided', (string)$authorId, 600) >= 5) {
            return;
        }
        $limiter->consume('notify-decided', (string)$authorId, 1, 600);
        $title = self::clean($title);
        $site = self::clean($this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME));
        $what = $type === 'page' ? 'la pagina' : 'il frammento';
        $applied = $outcome === 'applied';
        $baseUrl = $this->app->panelAddress()->base();
        $path = ($type === 'page' ? '/admin/pages/' : '/admin/snippets/') . $id . '/revisions';
        $subject = "[$site] " . ($applied ? 'Proposta applicata' : 'Proposta scartata') . " per $what \"" . mb_substr($title, 0, 80) . '"';
        $body = (new Email('Proposta di un autore', ($applied ? 'Proposta applicata' : 'Proposta scartata') . ' per ' . $what . ' "' . $title . '"'))
            ->status($applied ? 'ok' : 'warn', $applied ? 'Applicata' : 'Scartata')
            ->para($applied
                ? "La modifica che hai proposto per $what \"$title\" è stata applicata: ora è sul sito."
                : "La modifica che hai proposto per $what \"$title\" è stata scartata da chi approva le proposte.", false)
            ->button('Apri le revisioni', $baseUrl !== '' ? $baseUrl . $path : '')
            ->footer('Ricevi questa email perché hai il ruolo di autore sul sito ' . $site . '.');
        $this->deliver([mb_strtolower((string)$author['email'])], $subject, $body, $type . ':' . $id, 'notify.proposal_decided');
    }

    private static function clean(string $v): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? '');
    }

    /** @param list<string> $to */
    private function deliver(array $to, string $subject, Email $body, string $target, string $action): void
    {
        $this->app->defer(function () use ($to, $subject, $body, $target, $action): void {
            $mailer = $this->app->mailer()->withTimeout(5);
            $sent = 0;
            $errors = [];
            foreach ($to as $address) {
                // One email per person: recipients do not see each other's address.
                if ($mailer->send([$address], $subject, $body)) {
                    $sent++;
                } else {
                    $errors[] = $mailer->lastError();
                }
            }
            if ($errors !== []) {
                $this->app->logger()->warning('Proposal notification failed', ['target' => $target, 'error' => $errors[0]]);
            }
            $this->app->audit()->record(null, $action, null, $target, 'system', 'aktora', ['sent' => $sent, 'failed' => count($errors)]);
        });
    }
}
