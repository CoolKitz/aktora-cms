<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Notify;

use Aktora\Core\App;
use Aktora\I18n\PanelText;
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
        return array_values(array_unique(array_merge([], ...array_values($this->recipientsByLanguage()))));
    }

    /**
     * The recipients grouped by the language their email is written in: an approver's own, the site's for the
     * addresses typed in Impostazioni.
     * @return array<string, list<string>>
     */
    public function recipientsByLanguage(): array
    {
        $s = $this->app->settings();
        if ($s->get('notify_ai_proposals', '0') !== '1') {
            return [];
        }
        if ($s->get('notify_ai_to', 'approvers') === 'custom') {
            $emails = self::parseEmails($s->get('notify_ai_emails', ''));
            return $emails === [] ? [] : [App::panelLanguageOf(null, $s) => $emails];
        }
        $out = [];
        $seen = [];
        foreach ($this->app->users()->all() as $u) {
            $email = mb_strtolower((string)$u['email']);
            if ($u['status'] === 'active' && Roles::can((string)$u['role'], 'publish_pages') && !isset($seen[$email])) {
                $seen[$email] = true;
                $out[App::panelLanguageOf($u, $s)][] = $email;
            }
        }
        return $out;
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
        $to = $this->recipientsByLanguage();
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
        $path = ($type === 'page' ? '/admin/pages/' : '/admin/snippets/') . $id . '/revisions';
        $baseUrl = $this->app->panelAddress()->base();
        $byAi = $assistant !== '';
        $page = $type === 'page';
        $vars = ['title' => $title, 'site' => $site];
        $batches = [];
        foreach ($to as $lang => $addresses) {
            $batches[] = PanelText::inLanguage($lang, function () use ($page, $byAi, $vars, $title, $assistant, $owner, $affects, $pending, $baseUrl, $path, $revisionId, $site, $addresses): array {
                $heading = $page
                    ? PanelText::t('Proposta di modifica per la pagina "{title}"', $vars)
                    : PanelText::t('Proposta di modifica per il frammento "{title}"', $vars);
                $subject = '[' . $site . '] ' . ($page
                    ? PanelText::t('Proposta di modifica per la pagina "{title}"', ['title' => mb_substr($title, 0, 80)])
                    : PanelText::t('Proposta di modifica per il frammento "{title}"', ['title' => mb_substr($title, 0, 80)]));
                $rows = [$byAi
                    ? [PanelText::t('Assistente'), PanelText::t('{assistant} (account {owner})', ['assistant' => self::clean($assistant), 'owner' => self::clean($owner)])]
                    : [PanelText::t('Autore'), self::clean($owner)]];
                if ($affects !== []) {
                    $rows[] = [PanelText::t('Pagine che cambierebbero applicandola'), self::clean(implode(', ', $affects))];
                }
                if ($pending > 1) {
                    $rows[] = [$page ? PanelText::t('Proposte in attesa per la pagina') : PanelText::t('Proposte in attesa per il frammento'), (string)$pending];
                }
                $intro = match (true) {
                    $byAi && $page => PanelText::t('Un assistente AI ha proposto una modifica per la pagina "{title}" sul sito {site}. Nulla è cambiato sul sito finché la proposta non viene applicata.', $vars),
                    $byAi => PanelText::t('Un assistente AI ha proposto una modifica per il frammento "{title}" sul sito {site}. Nulla è cambiato sul sito finché la proposta non viene applicata.', $vars),
                    $page => PanelText::t('Un autore ha proposto una modifica per la pagina "{title}" sul sito {site}. Nulla è cambiato sul sito finché la proposta non viene applicata.', $vars),
                    default => PanelText::t('Un autore ha proposto una modifica per il frammento "{title}" sul sito {site}. Nulla è cambiato sul sito finché la proposta non viene applicata.', $vars),
                };
                $body = (new Email($byAi ? PanelText::t('Proposta dell\'AI') : PanelText::t('Proposta di un autore'), $heading))
                    ->status('info', PanelText::t('Da approvare'))
                    ->para($intro, false)
                    ->rows($rows)
                    // Links only from the configured address of the site: the address the assistant reached us at is the
                    // client's word (a Host header), and would let a token send approvers to a look-alike site.
                    ->button(PanelText::t('Guarda cosa cambia'), $baseUrl !== '' ? $baseUrl . $path . '/' . $revisionId . '/diff' : '', PanelText::t('Tutte le revisioni'), $baseUrl !== '' ? $baseUrl . $path : '')
                    ->note($baseUrl === '' ? ($page ? PanelText::t('La trovi nel pannello, nelle revisioni della pagina (Contenuti → Pagine).') : PanelText::t('La trovi nel pannello, nelle revisioni del frammento (Contenuti → Frammenti).')) : '')
                    ->note(PanelText::t('Per altre proposte sulla stessa pagina nei prossimi 10 minuti non verranno inviate altre email.'))
                    ->footer(PanelText::t('Le notifiche si gestiscono in Impostazioni → Notifiche.'));
                return [$addresses, $subject, $body];
            });
        }
        $this->deliver($batches, $target, 'notify.ai_proposal');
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
        $page = $type === 'page';
        $applied = $outcome === 'applied';
        $baseUrl = $this->app->panelAddress()->base();
        $path = ($page ? '/admin/pages/' : '/admin/snippets/') . $id . '/revisions';
        $address = mb_strtolower((string)$author['email']);
        $batch = PanelText::inLanguage(App::panelLanguageOf($author, $this->app->settings()), function () use ($page, $applied, $title, $site, $baseUrl, $path, $address): array {
            $vars = ['title' => $title];
            $heading = match (true) {
                $applied && $page => PanelText::t('Proposta applicata per la pagina "{title}"', $vars),
                $applied => PanelText::t('Proposta applicata per il frammento "{title}"', $vars),
                $page => PanelText::t('Proposta scartata per la pagina "{title}"', $vars),
                default => PanelText::t('Proposta scartata per il frammento "{title}"', $vars),
            };
            $short = ['title' => mb_substr($title, 0, 80)];
            $subject = '[' . $site . '] ' . match (true) {
                $applied && $page => PanelText::t('Proposta applicata per la pagina "{title}"', $short),
                $applied => PanelText::t('Proposta applicata per il frammento "{title}"', $short),
                $page => PanelText::t('Proposta scartata per la pagina "{title}"', $short),
                default => PanelText::t('Proposta scartata per il frammento "{title}"', $short),
            };
            $text = match (true) {
                $applied && $page => PanelText::t('La modifica che hai proposto per la pagina "{title}" è stata applicata: ora è sul sito.', $vars),
                $applied => PanelText::t('La modifica che hai proposto per il frammento "{title}" è stata applicata: ora è sul sito.', $vars),
                $page => PanelText::t('La modifica che hai proposto per la pagina "{title}" è stata scartata da chi approva le proposte.', $vars),
                default => PanelText::t('La modifica che hai proposto per il frammento "{title}" è stata scartata da chi approva le proposte.', $vars),
            };
            $body = (new Email(PanelText::t('Proposta di un autore'), $heading))
                ->status($applied ? 'ok' : 'warn', $applied ? PanelText::t('Applicata') : PanelText::t('Scartata'))
                ->para($text, false)
                ->button(PanelText::t('Apri le revisioni'), $baseUrl !== '' ? $baseUrl . $path : '')
                ->footer(PanelText::t('Ricevi questa email perché hai il ruolo di autore sul sito {site}.', ['site' => $site]));
            return [[$address], $subject, $body];
        });
        $this->deliver([$batch], $type . ':' . $id, 'notify.proposal_decided');
    }

    private static function clean(string $v): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? '');
    }

    /**
     * One email per language, written in it.
     * @param list<array{0: list<string>, 1: string, 2: Email}> $batches
     */
    private function deliver(array $batches, string $target, string $action): void
    {
        $this->app->defer(function () use ($batches, $target, $action): void {
            $mailer = $this->app->mailer()->withTimeout(5);
            $sent = 0;
            $errors = [];
            foreach ($batches as [$to, $subject, $body]) {
                foreach ($to as $address) {
                    // One email per person: recipients do not see each other's address.
                    if ($mailer->send([$address], $subject, $body)) {
                        $sent++;
                    } else {
                        $errors[] = $mailer->lastError();
                    }
                }
            }
            if ($errors !== []) {
                $this->app->logger()->warning('Proposal notification failed', ['target' => $target, 'error' => $errors[0]]);
            }
            $this->app->audit()->record(null, $action, null, $target, 'system', 'aktora', ['sent' => $sent, 'failed' => count($errors)]);
        });
    }
}
