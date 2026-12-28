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
    /** How long the proposal email of an assistant that can publish waits for the change to go online. */
    public const DELAY = 600;
    /** Queue entries are kept this long after the proposal email (an assistant may publish later). */
    private const QUEUE_KEEP = 604800;
    private const QUEUE_MAX = 100;
    public const SUMMARY_MAX = 500;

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
    public function proposalCreated(string $type, int $id, int $revisionId, string $title, int $pending, string $assistant, string $owner, array $affects = [], string $summary = '', bool $canPublish = false): void
    {
        $to = $this->recipientsByLanguage();
        if ($to === []) {
            return;
        }
        $summary = self::summary($summary);
        if ($canPublish && $assistant !== '') {
            // An assistant that can publish often applies its own change a moment later: the proposal email waits,
            // and if the change goes online meanwhile "published" is sent instead (flushDue, aiPublished).
            $entry = ['type' => $type, 'id' => $id, 'rev' => $revisionId, 'title' => $title, 'assistant' => $assistant, 'owner' => $owner,
                'affects' => $affects, 'summary' => $summary, 'at' => time(), 'due' => time() + self::DELAY, 'sent' => false];
            $queued = $this->queue(static function (array $q) use ($entry): array {
                $q[] = $entry;
                return array_slice($q, -self::QUEUE_MAX);
            });
            if ($queued) {
                $this->app->scheduler()->refresh();
                return;
            }
            // The list cannot be written: the proposal email goes now rather than never.
        }
        $this->sendProposal($to, $type, $id, $revisionId, $title, $pending, $assistant, $owner, $affects, $summary);
    }

    /**
     * @param array<string, list<string>> $to
     * @param list<string> $affects
     */
    private function sendProposal(array $to, string $type, int $id, int $revisionId, string $title, int $pending, string $assistant, string $owner, array $affects, string $summary): void
    {
        $limiter = $this->app->limiter();
        $target = $type . ':' . $id;
        if (
            $limiter->used('notify-proposal', $target, self::PER_TARGET_WINDOW) > 0
            || $limiter->used('notify-proposal-all', 'site', 3600) >= self::PER_HOUR
        ) {
            return;
        }
        $limiter->consume('notify-proposal', $target, 1, self::PER_TARGET_WINDOW);
        $limiter->consume('notify-proposal-all', 'site', 1, 3600);

        $title = self::clean($title);
        $site = self::clean($this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME));
        $path = ($type === 'page' ? '/admin/pages/' : '/admin/snippets/') . $id . '/revisions';
        $baseUrl = $this->app->panelAddress()->base();
        $byAi = $assistant !== '';
        if ($byAi) {
            // Names an assistant chose (titles, its own name): shown, never a link to click.
            $title = self::defang($title);
            $assistant = self::defang($assistant);
            $affects = array_map(self::defang(...), $affects);
        }
        $page = $type === 'page';
        $vars = ['title' => $title, 'site' => $site];
        $batches = [];
        foreach ($to as $lang => $addresses) {
            $batches[] = PanelText::inLanguage($lang, function () use ($page, $byAi, $vars, $title, $assistant, $owner, $affects, $pending, $baseUrl, $path, $revisionId, $site, $addresses, $summary): array {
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
                    ->rows($rows);
                if ($summary !== '') {
                    $body->quote($summary, PanelText::t('Spiegazione scritta dall\'assistente'));
                }
                $body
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

    /**
     * An assistant made a change visible on the site (a proposal applied, a draft published, a fragment applied, a
     * scheduled change gone online, a redirect saved or deleted): the approvers learn what changed, and how to go back.
     * Replaces the proposal email still waiting for the same revision.
     * @param 'page_proposal'|'page_draft'|'page_scheduled'|'snippet'|'redirect_saved'|'redirect_deleted' $what
     * @param list<array{field:string, added:int, removed:int, whole:bool}> $changes
     * @param array<'source'|'target'|'code', string> $details a redirect's old address, destination and code (plain text)
     * @param string $backPath panel path where the previous version can be compared and restored ('' = none)
     */
    public function aiPublished(string $what, string $target, string $title, string $assistant, string $owner, array $changes, string $summary, string $backPath, string $allPath, array $details = []): void
    {
        $to = $this->recipientsByLanguage();
        if ($to === []) {
            return;
        }
        $limiter = $this->app->limiter();
        if (
            $limiter->used('notify-published', $target, self::PER_TARGET_WINDOW) > 0
            || $limiter->used('notify-proposal-all', 'site', 3600) >= self::PER_HOUR
        ) {
            return;
        }
        $limiter->consume('notify-published', $target, 1, self::PER_TARGET_WINDOW);
        $limiter->consume('notify-proposal-all', 'site', 1, 3600);

        $title = self::defang(self::clean($title));
        $assistant = self::defang($assistant);
        $summary = self::summary($summary);
        $site = self::clean($this->app->settings()->get('site_name', \Aktora\Core\Brand::NAME));
        $baseUrl = $this->app->panelAddress()->base();
        $batches = [];
        foreach ($to as $lang => $addresses) {
            $batches[] = PanelText::inLanguage($lang, function () use ($what, $title, $assistant, $owner, $changes, $summary, $backPath, $allPath, $details, $site, $baseUrl, $addresses): array {
                $vars = ['title' => $title, 'site' => $site];
                $short = ['title' => mb_substr($title, 0, 80)];
                [$heading, $subject, $intro] = match ($what) {
                    'page_proposal' => [PanelText::t('Pagina modificata dall\'AI: "{title}"', $vars), PanelText::t('Pagina modificata dall\'AI: "{title}"', $short),
                        PanelText::t('Un assistente AI ha modificato la pagina "{title}" sul sito {site}: la modifica è già online.', $vars)],
                    'page_draft' => [PanelText::t('Pagina pubblicata dall\'AI: "{title}"', $vars), PanelText::t('Pagina pubblicata dall\'AI: "{title}"', $short),
                        PanelText::t('Un assistente AI ha pubblicato la pagina "{title}" sul sito {site}: ora è visibile a tutti.', $vars)],
                    'page_scheduled' => [PanelText::t('Pagina andata online come programmato dall\'AI: "{title}"', $vars), PanelText::t('Pagina andata online come programmato dall\'AI: "{title}"', $short),
                        PanelText::t('Una modifica alla pagina "{title}" che un assistente AI aveva programmato è andata online sul sito {site}.', $vars)],
                    'snippet' => [PanelText::t('Frammento modificato dall\'AI: "{title}"', $vars), PanelText::t('Frammento modificato dall\'AI: "{title}"', $short),
                        PanelText::t('Un assistente AI ha applicato una modifica al frammento "{title}" sul sito {site}: è già online nelle pagine che lo usano.', $vars)],
                    'redirect_saved' => [PanelText::t('Redirect salvato dall\'AI'), PanelText::t('Redirect salvato dall\'AI'),
                        PanelText::t('Un assistente AI ha creato o modificato un redirect sul sito {site}: vale già per i visitatori.', $vars)],
                    'redirect_deleted' => [PanelText::t('Redirect eliminato dall\'AI'), PanelText::t('Redirect eliminato dall\'AI'),
                        PanelText::t('Un assistente AI ha eliminato un redirect sul sito {site}: il vecchio indirizzo non viene più reindirizzato.', $vars)],
                };
                $rows = array_merge(
                    [[PanelText::t('Assistente'), PanelText::t('{assistant} (account {owner})', ['assistant' => self::clean($assistant), 'owner' => self::clean($owner)])]],
                    array_values(array_filter([
                        isset($details['source']) ? [PanelText::t('Indirizzo vecchio'), self::clean($details['source'])] : null,
                        isset($details['target']) ? [PanelText::t('Destinazione'), self::clean($details['target'])] : null,
                        isset($details['code']) ? [PanelText::t('Codice'), self::clean($details['code'])] : null,
                    ])),
                    ChangeList::rows($changes),
                );
                $email = (new Email(PanelText::t('Modifica dell\'AI'), $heading))
                    ->status('ok', PanelText::t('Pubblicata'))
                    ->para($intro, false)
                    ->rows($rows);
                if ($summary !== '') {
                    $email->quote($summary, PanelText::t('Spiegazione scritta dall\'assistente'));
                }
                // Links only from the configured address of the site, as for proposals.
                $back = $baseUrl !== '' && $backPath !== '' ? $baseUrl . $backPath : '';
                $all = $baseUrl !== '' && $allPath !== '' ? $baseUrl . $allPath : '';
                $email->button(
                    $back !== '' ? PanelText::t('Guarda cosa è cambiato e, se serve, torna indietro') : PanelText::t('Apri nel pannello'),
                    $back !== '' ? $back : $all,
                    $back !== '' ? PanelText::t('Tutte le revisioni') : '',
                    $back !== '' ? $all : ''
                )
                    ->note(PanelText::t('Altre modifiche dell\'AI allo stesso elemento nei prossimi 10 minuti non manderanno altre email: le trovi nelle revisioni.'))
                    ->footer(PanelText::t('Le notifiche si gestiscono in Impostazioni → Notifiche.'));
                return [$addresses, '[' . $site . '] ' . $subject, $email];
            });
        }
        $this->deliver($batches, $target, 'notify.ai_published');
    }

    /** The explanation the assistant wrote when it saved the revision, taken out of the waiting list (the change is online). */
    public function takeSummary(string $type, int $revisionId): string
    {
        $found = '';
        $this->queue(static function (array $q) use ($type, $revisionId, &$found): array {
            return array_values(array_filter($q, static function (array $e) use ($type, $revisionId, &$found): bool {
                if ($e['type'] === $type && $e['rev'] === $revisionId) {
                    $found = (string)$e['summary'];
                    return false;
                }
                return true;
            }));
        });
        return $found;
    }

    /** Sends the proposal emails whose wait is over and whose revision is still waiting; forgets the old entries. */
    public function flushDue(): void
    {
        $due = [];
        $now = time();
        $this->queue(static function (array $q) use (&$due, $now): array {
            $keep = [];
            foreach ($q as $e) {
                if ($e['at'] < $now - self::QUEUE_KEEP) {
                    continue;
                }
                if (!$e['sent'] && $e['due'] <= $now) {
                    $due[] = $e;
                    $e['sent'] = true;
                }
                $keep[] = $e;
            }
            return $keep;
        });
        if ($due === []) {
            return;
        }
        $to = $this->recipientsByLanguage();
        foreach ($due as $e) {
            $pending = $this->pendingCount($e['type'], $e['id'], $e['rev']);
            // Applied (or discarded) in the panel meanwhile: nothing to approve any more.
            if ($pending === 0 || $to === []) {
                continue;
            }
            $this->sendProposal($to, $e['type'], $e['id'], $e['rev'], $e['title'], $pending, $e['assistant'], $e['owner'], $e['affects'], $e['summary']);
        }
    }

    /** When the next waiting proposal email is due (null: none). */
    public function nextDue(): ?int
    {
        $next = null;
        foreach ($this->readQueue() as $e) {
            if (!$e['sent']) {
                $next = $next === null ? $e['due'] : min($next, $e['due']);
            }
        }
        return $next;
    }

    /** Pending proposals of the page or fragment, 0 when this revision is not one of them any more. */
    private function pendingCount(string $type, int $id, int $revisionId): int
    {
        if ($type === 'page') {
            $rev = $this->app->pages()->revision($id, $revisionId);
            return $rev !== null && (int)$rev['pending'] === 1 ? $this->app->pages()->countPending($id) : 0;
        }
        $rev = $this->app->snippets()->revision($id, $revisionId);
        return $rev !== null && (int)$rev['pending'] === 1 ? $this->app->snippets()->countPending($id) : 0;
    }

    /**
     * The assistant's explanation as plain text for an email: at most SUMMARY_MAX characters, control characters out
     * (line breaks kept), invisible format characters shown as [U+XXXX] so nothing hidden reaches the reader.
     */
    public static function summary(string $text): string
    {
        $text = (string)preg_replace('/\r\n?/', "\n", trim($text));
        $text = (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F\x{80}-\x{9F}]/u', ' ', $text);
        $text = (string)preg_replace_callback('/[\p{Cf}\p{Zl}\p{Zp}]/u', static fn(array $m): string => sprintf('[U+%04X]', mb_ord($m[0])), $text);
        $text = (string)preg_replace('/\n{3,}/', "\n\n", $text);
        // Mail programs turn addresses in plain text into links: an assistant misled by a page it read must not be
        // able to send the approvers, from the site's own address, a link to click. Shown, not clickable.
        $text = (string)preg_replace(['#([a-z][a-z0-9+.-]*):[/\\\\]{1,2}#i', '/@/'], ['$1[://]', '[@]'], $text);
        return mb_substr(self::defang($text), 0, self::SUMMARY_MAX);
    }

    /**
     * Text an assistant chose, for an email: what reads as a domain is not one any more ("aktora-verifica[.]com"),
     * because mail programs turn bare domains into links too (no "https://" needed), and so are the dots that some
     * programs take for one (。．｡). Other text is left as it is.
     */
    public static function defang(string $text): string
    {
        $text = (string)preg_replace('/[\x{3002}\x{FF0E}\x{FF61}]/u', '[.]', $text);
        return (string)preg_replace('/(?<=[\p{L}\p{N}-])\.(?=\p{L}[\p{L}\p{N}-]*)/u', '[.]', $text);
    }

    /**
     * The waiting list, read and rewritten under a lock (two requests at once must not lose an entry).
     * @param callable(list<array{type:string, id:int, rev:int, title:string, assistant:string, owner:string, affects:list<string>, summary:string, at:int, due:int, sent:bool}>): list<array{type:string, id:int, rev:int, title:string, assistant:string, owner:string, affects:list<string>, summary:string, at:int, due:int, sent:bool}> $change
     */
    private function queue(callable $change): bool
    {
        $file = $this->queueFile();
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0750, true);
        }
        $h = @fopen($file, 'c+');
        if ($h === false) {
            $this->app->logger()->warning('Proposal notification queue not writable: storage/cache');
            return false;
        }
        try {
            flock($h, LOCK_EX);
            $list = self::parseQueue((string)stream_get_contents($h));
            $new = $change($list);
            ftruncate($h, 0);
            rewind($h);
            $ok = fwrite($h, (string)json_encode($new, JSON_UNESCAPED_UNICODE)) !== false && fflush($h);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        return $ok;
    }

    /** @return list<array{type:string, id:int, rev:int, title:string, assistant:string, owner:string, affects:list<string>, summary:string, at:int, due:int, sent:bool}> */
    private function readQueue(): array
    {
        $raw = @file_get_contents($this->queueFile());
        return $raw === false ? [] : self::parseQueue($raw);
    }

    /** @return list<array{type:string, id:int, rev:int, title:string, assistant:string, owner:string, affects:list<string>, summary:string, at:int, due:int, sent:bool}> */
    private static function parseQueue(string $raw): array
    {
        $data = json_decode($raw, true);
        $out = [];
        foreach (is_array($data) ? $data : [] as $e) {
            if (!is_array($e) || !in_array($e['type'] ?? null, ['page', 'snippet'], true)) {
                continue;
            }
            $out[] = [
                'type' => (string)$e['type'], 'id' => (int)($e['id'] ?? 0), 'rev' => (int)($e['rev'] ?? 0),
                'title' => (string)($e['title'] ?? ''), 'assistant' => (string)($e['assistant'] ?? ''), 'owner' => (string)($e['owner'] ?? ''),
                'affects' => array_values(array_map('strval', is_array($e['affects'] ?? null) ? $e['affects'] : [])),
                'summary' => (string)($e['summary'] ?? ''), 'at' => (int)($e['at'] ?? 0), 'due' => (int)($e['due'] ?? 0), 'sent' => (bool)($e['sent'] ?? false),
            ];
        }
        return $out;
    }

    private function queueFile(): string
    {
        return $this->app->storageDir() . '/cache/notify-ai-queue.json';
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
