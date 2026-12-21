<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;
use Aktora\Core\SiteTime;
use Aktora\I18n\Languages;
use Aktora\I18n\PanelText;
use Aktora\I18n\SiteText;

/**
 * "Strumenti": small features an administrator switches on when a site needs them, instead of installing a
 * WordPress plugin. All of them are Aktora's own code; a tool that is off leaves no trace on the site. Settings
 * live in one JSON setting ("tools"): which tools are on and each tool's configuration.
 *
 * What visitors see (contact button, notice) is plain HTML/CSS/JS added at the end of public pages only (never in
 * previews), with times checked in the browser so that cached pages stay right as the hours and dates pass.
 */
final class Tools
{
    /** key => [name, what it does, group] */
    public const LIST = [
        'duplicate' => ['Duplica pagina', 'Un pulsante "Duplica" nell\'elenco delle pagine e nell\'editor: crea una copia in bozza, con contenuto, stile, codice e SEO. Anche Claude può duplicare una pagina via MCP.', 'Contenuti'],
        'maintenance' => ['Modalità manutenzione', 'I visitatori vedono una pagina "torniamo presto" (risposta 503, che i motori di ricerca capiscono come temporanea); chi è entrato nel pannello vede il sito normale.', 'Gestione'],
        'contact' => ['Pulsante WhatsApp / chiamata', 'Pulsanti fissi in un angolo per scrivere su WhatsApp, telefonare o mandare un\'email, con gli orari in cui mostrarli. Nessuno script esterno, nessun consenso necessario.', 'Contatto'],
        'notice' => ['Barra avvisi / popup', 'Un avviso in cima alle pagine o in una finestra (es. "chiusi per ferie", una promozione), con date di inizio e fine; il visitatore può chiuderlo.', 'Contatto'],
        'toc' => ['Indice dei contenuti', 'Con il tag <!--strumento:indice--> nella pagina compare l\'indice cliccabile dei suoi titoli (H2, e volendo H3).', 'Contenuti'],
        'gallery' => ['Galleria con lightbox', 'Le immagini dentro un contenitore con data-aktora-galleria diventano una griglia; un clic le apre a schermo intero, con frecce, tastiera e scorrimento col dito.', 'Media'],
        'slider' => ['Slider / carosello', 'Gli elementi dentro un contenitore con data-aktora-slider scorrono uno alla volta, con frecce, punti e scorrimento automatico facoltativo.', 'Media'],
        'embeds' => ['Video e mappe con consenso', 'I video di YouTube e Vimeo e le mappe di Google Maps incorporati nelle pagine si caricano solo dopo un clic (o il consenso al marketing): prima nessuna richiesta a quei servizi.', 'Media'],
        'search' => ['Ricerca nel sito', 'Con il tag <!--strumento:ricerca--> compare un campo di ricerca: mentre si scrive mostra i primi risultati, con Invio apre la pagina /cerca con tutti i risultati.', 'Contenuti'],
        'protected' => ['Pagine protette', 'Una password per pagina, da dare a chi deve leggerla: chi la inserisce vede la pagina per 30 giorni. Le pagine protette non finiscono in cache, sitemap, ricerca, elenchi e feed.', 'Gestione'],
        'links' => ['Controllo link rotti', 'Controlla i link di pagine e frammenti (verso il sito e verso altri siti) quando vuoi e da solo ogni settimana; ti scrive se trova link rotti nuovi.', 'Gestione'],
        'reviews' => ['Recensioni Google', 'Con il tag <!--strumento:recensioni--> mostra il voto e le recensioni Google della tua attività (carosello, griglia, elenco o badge), aggiornati ogni giorno dal sito.', 'Media'],
        'languages' => ['Multilingua', 'Lingue del sito con la loro home, selettore di lingua (<!--strumento:lingue-->), frammenti e moduli per lingua, testi per il visitatore tradotti e modificabili.', 'Contenuti'],
        'stats' => ['Statistiche senza cookie', 'Visite, visitatori, pagine più viste, provenienza, dispositivi e durata delle visite, senza cookie e senza salvare indirizzi IP: non serve il banner per il consenso.', 'Gestione'],
    ];
    public const DAYS = [1 => 'lun', 2 => 'mar', 3 => 'mer', 4 => 'gio', 5 => 'ven', 6 => 'sab', 7 => 'dom'];

    /** @var array{enabled: array<string,bool>, config: array<string, array<string,mixed>>}|null */
    private ?array $data = null;

    public function __construct(private App $app)
    {
    }

    /** @return array{enabled: array<string,bool>, config: array<string, array<string,mixed>>} */
    private function data(): array
    {
        if ($this->data === null) {
            $raw = json_decode($this->app->settings()->get('tools', ''), true);
            $enabled = [];
            $config = [];
            foreach (array_keys(self::LIST) as $key) {
                $enabled[$key] = is_array($raw) && ($raw['enabled'][$key] ?? false) === true;
                $stored = is_array($raw) && is_array($raw['config'][$key] ?? null) ? $raw['config'][$key] : [];
                $config[$key] = $this->normalize($key, $stored, true)[0];
            }
            $this->data = ['enabled' => $enabled, 'config' => $config];
        }
        return $this->data;
    }

    public function enabled(string $key): bool
    {
        return $this->data()['enabled'][$key] ?? false;
    }

    /** @return array<string,mixed> */
    public function config(string $key): array
    {
        return $this->data()['config'][$key] ?? [];
    }

    /** @param array<string,mixed> $config already normalized */
    public function save(string $key, bool $enabled, array $config): void
    {
        $data = $this->data();
        $data['enabled'][$key] = $enabled;
        $data['config'][$key] = $config;
        $this->app->settings()->set('tools', (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->data = null;
        $this->app->text()->reset();
        $this->app->pageCache()->clear();
    }

    /**
     * A sentence for visitors in the page's language.
     * @param array<string,string|int> $vars
     */
    private function t(string $key, array $vars = []): string
    {
        return $this->app->text()->t($key, $vars);
    }

    /**
     * A text written in a tool's card is in the main language: shown there, while pages in the other languages get
     * the built-in translation of the default.
     * @param array<string,string|int> $vars
     */
    private function own(string $custom, string $key, array $vars = []): string
    {
        return $custom !== '' && $this->app->text()->lang() === $this->app->languages()->main() ? $custom : $this->t($key, $vars);
    }

    /**
     * JSON safe inside a <script>: <, >, &, ' and " come out as \u escapes, so no text can close the script or an
     * attribute.
     * @param array<string,mixed> $data
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function json(array $data): string
    {
        return (string)json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    }

    /**
     * A tool's settings checked and reduced to known keys and safe values. Dates arrive as site time from the
     * form (stored UTC), or already in UTC from storage ($stored).
     * @param array<mixed> $in
     * @return array{0: array<string,mixed>, 1: list<string>}
     */
    public function normalize(string $key, array $in, bool $stored = false): array
    {
        $errors = [];
        $text = static fn(mixed $v, int $max): string => is_string($v) ? mb_substr(trim((string)preg_replace('/\s+/u', ' ', $v)), 0, $max) : '';
        $time = $this->app->time();
        $date = function (mixed $v, string $label) use (&$errors, $stored, $time): string {
            $v = is_string($v) ? trim($v) : '';
            if ($v === '') {
                return '';
            }
            if ($stored) {
                return SiteTime::timestamp($v) !== null ? $v : '';
            }
            $utc = $time->parse($v);
            if ($utc === null) {
                $errors[] = PanelText::t('{field}: data non valida.', ['field' => $label]);
                return '';
            }
            return $utc;
        };
        switch ($key) {
            case 'maintenance':
                $out = [
                    'title' => $text($in['title'] ?? '', 120),
                    'message' => is_string($in['message'] ?? null) ? mb_substr(trim(str_replace("\r\n", "\n", $in['message'])), 0, 2000) : '',
                    'page_id' => is_scalar($in['page_id'] ?? null) && ctype_digit((string)$in['page_id']) ? (int)$in['page_id'] : 0,
                    'until' => $date($in['until'] ?? '', PanelText::t('Fine della manutenzione')),
                ];
                if (!$stored && $out['page_id'] > 0 && $this->app->pages()->find($out['page_id']) === null) {
                    $errors[] = PanelText::t('La pagina scelta per la manutenzione non esiste più.');
                    $out['page_id'] = 0;
                }
                return [$out, $errors];

            case 'contact':
                $wa = is_string($in['whatsapp'] ?? null) ? (string)preg_replace('/[\s().\-]/', '', $in['whatsapp']) : '';
                $wa = ltrim(str_starts_with($wa, '00') ? substr($wa, 2) : $wa, '+');
                if ($wa !== '' && preg_match('/^[1-9]\d{6,14}$/D', $wa) !== 1) {
                    $errors[] = PanelText::t('Numero WhatsApp non valido: scrivilo con il prefisso internazionale (es. +39 340 1234567).');
                    $wa = '';
                }
                $phone = is_string($in['phone'] ?? null) ? trim($in['phone']) : '';
                if ($phone !== '' && preg_match('/^\+?[0-9][0-9 ().\-]{4,24}$/D', $phone) !== 1) {
                    $errors[] = PanelText::t('Numero di telefono non valido.');
                    $phone = '';
                }
                $email = is_string($in['email'] ?? null) ? trim($in['email']) : '';
                if ($email !== '' && (mb_strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
                    $errors[] = PanelText::t('Indirizzo email non valido.');
                    $email = '';
                }
                $days = [];
                foreach (is_array($in['days'] ?? null) ? $in['days'] : [] as $d) {
                    if (is_scalar($d) && isset(self::DAYS[(int)$d])) {
                        $days[(int)$d] = (int)$d;
                    }
                }
                ksort($days);
                $hhmm = static fn(mixed $v): string => is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $v) === 1 ? $v : '';
                $out = [
                    'whatsapp' => $wa,
                    'message' => $text($in['message'] ?? '', 300),
                    'phone' => $phone,
                    'email' => $email,
                    'position' => ($in['position'] ?? '') === 'left' ? 'left' : 'right',
                    'days' => array_values($days),
                    'from' => $hhmm($in['from'] ?? ''),
                    'to' => $hhmm($in['to'] ?? ''),
                    'after_hours' => ($in['after_hours'] ?? '') === 'email' ? 'email' : 'hide',
                    'excluded' => self::ids($in['excluded'] ?? []),
                    // Look: '' means "as the site style" (primary colour; WhatsApp green; white icons).
                    'color_wa' => self::hex($in['color_wa'] ?? ''),
                    'color_tel' => self::hex($in['color_tel'] ?? ''),
                    'color_mail' => self::hex($in['color_mail'] ?? ''),
                    'color_icon' => self::hex($in['color_icon'] ?? ''),
                    'size' => self::pick($in['size'] ?? '', ['medium', 'small', 'large']),
                    'shape' => self::pick($in['shape'] ?? '', ['round', 'rounded']),
                    'label_wa' => $text($in['label_wa'] ?? '', 40),
                    'label_tel' => $text($in['label_tel'] ?? '', 40),
                    'label_mail' => $text($in['label_mail'] ?? '', 40),
                    'grouped' => in_array($in['grouped'] ?? false, [true, '1', 1], true),
                    'group_label' => $text($in['group_label'] ?? '', 40),
                    'offset_x' => self::int($in['offset_x'] ?? '', 0, 200, 20),
                    'offset_y' => self::int($in['offset_y'] ?? '', 0, 200, 20),
                ];
                foreach (['color_wa', 'color_tel', 'color_mail', 'color_icon'] as $f) {
                    if (!$stored && is_string($in[$f] ?? null) && trim($in[$f]) !== '' && $out[$f] === '') {
                        $errors[] = match ($f) {
                            'color_wa' => PanelText::t('Colore WhatsApp non valido: usa il formato #rrggbb.'),
                            'color_tel' => PanelText::t('Colore telefono non valido: usa il formato #rrggbb.'),
                            'color_mail' => PanelText::t('Colore email non valido: usa il formato #rrggbb.'),
                            default => PanelText::t('Colore icone non valido: usa il formato #rrggbb.'),
                        };
                    }
                }
                if (!$stored && ($out['from'] === '') !== ($out['to'] === '')) {
                    $errors[] = PanelText::t('Orari: indica sia l\'inizio sia la fine, o lascia vuoti tutti e due (sempre visibile).');
                }
                if (!$stored && $out['from'] !== '' && $out['from'] >= $out['to']) {
                    $errors[] = PanelText::t('Orari: l\'inizio deve venire prima della fine.');
                }
                return [$out, $errors];

            case 'toc':
                return [[
                    'title' => $text($in['title'] ?? '', 60),
                    'levels' => self::pick($in['levels'] ?? '', ['h2', 'h2h3']),
                    'collapsible' => in_array($in['collapsible'] ?? false, [true, '1', 1], true),
                    'numbered' => in_array($in['numbered'] ?? false, [true, '1', 1], true),
                ], $errors];

            case 'gallery':
                return [[
                    'columns' => self::int($in['columns'] ?? '', 1, 6, 3),
                    'gap' => self::int($in['gap'] ?? '', 0, 48, 8),
                    'rounded' => !array_key_exists('rounded', $in) && $stored ? true : in_array($in['rounded'] ?? false, [true, '1', 1], true),
                    'captions' => !array_key_exists('captions', $in) && $stored ? true : in_array($in['captions'] ?? false, [true, '1', 1], true),
                ], $errors];

            case 'slider':
                return [[
                    'autoplay' => self::int($in['autoplay'] ?? '', 0, 30, 0),
                    'arrows' => !array_key_exists('arrows', $in) && $stored ? true : in_array($in['arrows'] ?? false, [true, '1', 1], true),
                    'dots' => !array_key_exists('dots', $in) && $stored ? true : in_array($in['dots'] ?? false, [true, '1', 1], true),
                ], $errors];

            case 'embeds':
                $out = ['text' => $text($in['text'] ?? '', 300), 'remember' => !array_key_exists('remember', $in) && $stored ? true : in_array($in['remember'] ?? false, [true, '1', 1], true)];
                foreach (self::PROVIDERS as $prov => $_) {
                    $out[$prov] = !array_key_exists($prov, $in) && $stored ? true : in_array($in[$prov] ?? false, [true, '1', 1], true);
                }
                return [$out, $errors];

            case 'search':
                return [[
                    'quick_max' => self::int($in['quick_max'] ?? '', 1, 10, 5),
                    'placeholder' => $text($in['placeholder'] ?? '', 80),
                    'excluded' => self::ids($in['excluded'] ?? []),
                ], $errors];

            case 'protected':
                return [[], $errors];

            case 'languages':
                return $this->normalizeLanguages($in, $stored, $errors);

            case 'links':
                return [['email' => !array_key_exists('email', $in) && $stored ? true : in_array($in['email'] ?? false, [true, '1', 1], true)], $errors];

            case 'reviews':
                $placeId = is_string($in['place_id'] ?? null) ? trim($in['place_id']) : '';
                if ($placeId !== '' && !Reviews::validPlaceId($placeId)) {
                    $errors[] = PanelText::t('Place ID non valido: sceglilo con "Cerca l\'attività" o copialo dalla Places API.');
                    $placeId = '';
                }
                return [[
                    'place_id' => $placeId,
                    'place_name' => $text($in['place_name'] ?? '', 200),
                    'layout' => self::pick($in['layout'] ?? '', array_keys(Reviews::LAYOUTS)),
                    'limit' => self::int($in['limit'] ?? '', 1, 5, 5),
                    'min_rating' => self::int($in['min_rating'] ?? '', 1, 5, 1),
                ], $errors];

            case 'stats':
                $retention = is_scalar($in['retention'] ?? null) && ctype_digit((string)$in['retention']) ? (int)$in['retention'] : 13;
                return [['retention' => array_key_exists($retention, Stats::RETENTION) ? $retention : 13, 'email_monthly' => in_array($in['email_monthly'] ?? false, [true, '1', 1], true)], $errors];

            case 'notice':
                $link = is_string($in['link'] ?? null) ? trim($in['link']) : '';
                if ($link !== '' && preg_match('#^(/(?!/)[A-Za-z0-9._~\-/]*|https://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~\-/%?=&+]*)?)(\#[A-Za-z0-9_\-]*)?$#D', $link) !== 1) {
                    $errors[] = PanelText::t('Link non valido: usa un percorso del sito (es. /contatti) o un indirizzo https://.');
                    $link = '';
                }
                $out = [
                    'text' => $text($in['text'] ?? '', 300),
                    'link' => $link,
                    'link_label' => $text($in['link_label'] ?? '', 60),
                    'mode' => ($in['mode'] ?? '') === 'popup' ? 'popup' : 'bar',
                    'start' => $date($in['start'] ?? '', PanelText::t('Inizio')),
                    'end' => $date($in['end'] ?? '', PanelText::t('Fine')),
                    'dismissible' => in_array($in['dismissible'] ?? false, [true, '1', 1], true),
                    'pages' => ($in['pages'] ?? '') === 'selected' ? 'selected' : 'all',
                    'page_ids' => self::ids($in['page_ids'] ?? []),
                    'title' => $text($in['title'] ?? '', 120),
                    'link_style' => self::pick($in['link_style'] ?? '', ['link', 'button']),
                    'bg' => self::hex($in['bg'] ?? ''),
                    'fg' => self::hex($in['fg'] ?? ''),
                    'align' => self::pick($in['align'] ?? '', ['center', 'left']),
                    'sticky' => in_array($in['sticky'] ?? false, [true, '1', 1], true),
                    'delay' => self::int($in['delay'] ?? '', 0, 120, 0),
                ];
                foreach (['bg', 'fg'] as $f) {
                    if (!$stored && is_string($in[$f] ?? null) && trim($in[$f]) !== '' && $out[$f] === '') {
                        $errors[] = $f === 'bg' ? PanelText::t('Colore di sfondo non valido: usa il formato #rrggbb.') : PanelText::t('Colore del testo non valido: usa il formato #rrggbb.');
                    }
                }
                if (!$stored && $out['start'] !== '' && $out['end'] !== '' && $out['start'] >= $out['end']) {
                    $errors[] = PanelText::t('La fine dell\'avviso deve venire dopo l\'inizio.');
                }
                return [$out, $errors];
        }
        return [[], []];
    }

    /**
     * @param array<mixed> $in
     * @param list<string> $errors
     * @return array{0: array<string,mixed>, 1: list<string>}
     */
    private function normalizeLanguages(array $in, bool $stored, array $errors): array
    {
        $code = static fn(mixed $v): string => is_string($v) && preg_match('/^[a-z]{2,3}$/D', strtolower(trim($v))) === 1 ? strtolower(trim($v)) : '';
        $main = $code($in['main'] ?? '');
        if ($main === '') {
            if (!$stored && trim((string)(is_scalar($in['main'] ?? null) ? $in['main'] : '')) !== '') {
                $errors[] = PanelText::t('Lingua principale non valida: usa il codice di due o tre lettere (it, en, de…).');
            }
            $main = 'it';
        }
        $others = [];
        $raw = $in['others'] ?? [];
        foreach (is_array($raw) ? $raw : [] as $v) {
            $c = $code($v);
            if ($c !== '' && $c !== $main) {
                $others[$c] = $c;
            }
        }
        // Other languages beyond the five ready ones: one per line, "code=Name" (e.g. "pt=Português").
        $extraRaw = is_array($in['names'] ?? null) ? $in['names'] : [];
        if (is_string($in['extra'] ?? null)) {
            foreach (preg_split('/\R/', $in['extra']) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $parts = explode('=', $line, 2);
                $c = $code($parts[0]);
                if ($c === '') {
                    $errors[] = PanelText::t('Riga "{line}": il codice della lingua deve avere due o tre lettere.', ['line' => mb_substr($line, 0, 40)]);
                    continue;
                }
                $extraRaw[$c] = trim($parts[1] ?? '');
                if ($c !== $main) {
                    $others[$c] = $c;
                }
            }
        }
        $others = array_slice(array_values($others), 0, 20);
        $names = [];
        foreach ($extraRaw as $c => $n) {
            $c = $code((string)$c);
            if ($c !== '' && !isset(SiteText::BUILT_IN[$c]) && ($c === $main || in_array($c, $others, true))) {
                $names[$c] = is_string($n) ? mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F<>"]+/u', '', $n)), 0, 40) : '';
            }
        }
        $homes = [];
        foreach (is_array($in['homes'] ?? null) ? $in['homes'] : [] as $c => $id) {
            $c = $code((string)$c);
            if ($c !== '' && in_array($c, $others, true) && is_scalar($id) && ctype_digit((string)$id) && (int)$id > 0) {
                if ($stored || Languages::canBeHome($this->app->pages()->find((int)$id), $c)) {
                    $homes[$c] = (int)$id;
                } else {
                    $errors[] = PanelText::t('La home in "{lang}" deve essere una pagina pubblicata, non protetta, in quella lingua.', ['lang' => $c]);
                }
            }
        }
        return [[
            'main' => $main, 'others' => $others, 'names' => $names, 'homes' => $homes,
            'style' => self::pick($in['style'] ?? '', array_keys(Languages::STYLES)),
        ], $errors];
    }

    /**
     * A colour as #rrggbb (lowercase), or '' (written into CSS as is).
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function hex(mixed $v): string
    {
        $v = is_string($v) ? strtolower(trim($v)) : '';
        return preg_match('/^#[0-9a-f]{6}$/D', $v) === 1 ? $v : '';
    }

    /**
     * One of $allowed (the list's own string), the first one otherwise.
     * @param non-empty-list<string> $allowed
     */
    private static function pick(mixed $v, array $allowed): string
    {
        foreach ($allowed as $a) {
            if ($v === $a) {
                return $a;
            }
        }
        return $allowed[0];
    }

    private static function int(mixed $v, int $min, int $max, int $default): int
    {
        return is_scalar($v) && preg_match('/^\d{1,4}$/D', trim((string)$v)) === 1 ? max($min, min($max, (int)trim((string)$v))) : $default;
    }

    /** @return list<int> */
    private static function ids(mixed $v): array
    {
        $out = [];
        foreach (is_array($v) ? $v : [] as $id) {
            if (is_scalar($id) && ctype_digit((string)$id) && (int)$id > 0) {
                $out[(int)$id] = (int)$id;
            }
        }
        return array_values($out);
    }

    /** Whether a tool is on and has what it needs to show something (what the panel warns about otherwise). */
    public function ready(string $key): bool
    {
        if (!$this->enabled($key)) {
            return false;
        }
        $c = $this->config($key);
        return match ($key) {
            'contact' => $c['whatsapp'] !== '' || $c['phone'] !== '' || $c['email'] !== '',
            'notice' => $c['text'] !== '',
            'reviews' => $c['place_id'] !== '' && $this->app->reviews()->apiKey() !== '',
            default => true,
        };
    }

    // ---- maintenance ---------------------------------------------------------------------------------------------

    /** On, and its end (if any) still ahead. */
    public function maintenanceActive(): bool
    {
        if (!$this->enabled('maintenance')) {
            return false;
        }
        $until = SiteTime::timestamp((string)$this->config('maintenance')['until']);
        return $until === null || $until > time();
    }

    /** Seconds for Retry-After: until the announced end, otherwise an hour. */
    public function retryAfter(): int
    {
        $until = SiteTime::timestamp((string)$this->config('maintenance')['until']);
        return $until !== null && $until > time() ? max(60, $until - time()) : 3600;
    }

    // ---- what public pages get -------------------------------------------------------------------------------------

    /**
     * The contact button, the notice and the statistics script for a page, to place at the end of <body>; '' when
     * none applies. $pageId 0 is the search page (/cerca): counted as a page of its own.
     */
    public function forPage(int $pageId, bool $searchPage = false): string
    {
        $out = '';
        if ($this->ready('contact') && !in_array($pageId, $this->config('contact')['excluded'], true)) {
            $out .= $this->contactHtml($this->config('contact'));
        }
        if ($this->ready('notice')) {
            $n = $this->config('notice');
            $end = SiteTime::timestamp((string)$n['end']);
            $onPage = $n['pages'] === 'all' || in_array($pageId, $n['page_ids'], true);
            if ($onPage && ($end === null || $end > time())) {
                $out .= $this->noticeHtml($n);
            }
        }
        if (($pageId > 0 || $searchPage) && $this->enabled('stats')) {
            $out .= $this->app->stats()->script($pageId);
        }
        return $out;
    }

    /** Tools whose page in the panel shows the site with the settings not yet saved. */
    public const PREVIEWABLE = ['contact', 'notice'];

    /**
     * What a tool adds to a page in the panel's live preview, with settings that may not be saved yet: always
     * visible (no days, hours or dates, on any page, no delay), so the result can be judged while editing.
     * @param array<string,mixed> $config already normalized
     */
    public function preview(string $key, array $config): string
    {
        if ($key === 'contact') {
            $config = ['days' => [], 'from' => '', 'to' => ''] + $config;
            return $config['whatsapp'] !== '' || $config['phone'] !== '' || $config['email'] !== '' ? $this->contactHtml($config) : '';
        }
        if ($key === 'notice') {
            $config = ['start' => '', 'end' => '', 'delay' => 0, 'dismissible' => false] + $config;
            if ($config['text'] === '') {
                $config['text'] = PanelText::t('Qui compare il testo dell\'avviso.');
            }
            return $this->noticeHtml($config);
        }
        return '';
    }

    /** Sizes of the contact buttons: [button, icon] in rem. */
    private const SIZES = ['small' => ['2.75', '1.35'], 'medium' => ['3.25', '1.6'], 'large' => ['3.9', '1.9']];

    /** @param array<string,mixed> $c */
    private function contactHtml(array $c): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $item = static function (string $kind, string $href, string $aria, string $label, bool $external) use ($e): string {
            return '<a class="ac-' . $kind . ($label !== '' ? ' ac-has-label' : '') . '" data-kind="' . $kind . '" href="' . $e($href) . '"'
                . ($external ? ' target="_blank" rel="noopener"' : '') . ' aria-label="' . $e($label !== '' ? $label : $aria) . '">'
                . '<span class="ac-icon">' . self::ICONS[$kind] . '</span>' . ($label !== '' ? '<span class="ac-label">' . $e($label) . '</span>' : '') . '</a>';
        };
        $links = '';
        if ($c['whatsapp'] !== '') {
            $links .= $item('wa', 'https://wa.me/' . $c['whatsapp'] . ($c['message'] !== '' ? '?text=' . rawurlencode((string)$c['message']) : ''), $this->t('contact.whatsapp'), (string)$c['label_wa'], true);
        }
        if ($c['phone'] !== '') {
            $links .= $item('tel', 'tel:' . (string)preg_replace('/[^0-9+]/', '', (string)$c['phone']), $this->t('contact.call'), (string)$c['label_tel'], false);
        }
        if ($c['email'] !== '') {
            $links .= $item('mail', 'mailto:' . $c['email'], $this->t('contact.email'), (string)$c['label_mail'], false);
        }
        $hours = $c['from'] !== '' || $c['days'] !== [] ? (string)json_encode([
            'zone' => $this->app->time()->zoneName(), 'days' => $c['days'], 'from' => $c['from'], 'to' => $c['to'], 'after' => $c['after_hours'],
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : '';
        $side = $c['position'] === 'left' ? 'left' : 'right';
        $grouped = (bool)$c['grouped'];
        $toggleLabel = (string)$c['group_label'];
        // Colours go through hex() again where they become CSS (only #rrggbb can come out).
        $col = static fn(mixed $v, string $default): string => ($h = self::hex($v)) !== '' ? $h : $default;
        $html = '<div id="aktora-contact" class="ac-' . $side . ' ac-' . $e((string)$c['size']) . ' ac-' . $e((string)$c['shape']) . ($grouped ? ' ac-grouped' : '') . '"'
            . ($hours !== '' ? ' data-hours="' . $e($hours) . '" hidden' : '') . '>'
            . '<div class="ac-list" id="aktora-contact-list"' . ($grouped ? ' hidden' : '') . '>' . $links . '</div>'
            . ($grouped ? '<button type="button" class="ac-toggle' . ($toggleLabel !== '' ? ' ac-has-label' : '') . '" aria-expanded="false" aria-controls="aktora-contact-list" aria-label="' . $e($toggleLabel !== '' ? $toggleLabel : $this->t('contact.toggle')) . '">'
                . '<span class="ac-icon">' . self::ICONS['chat'] . '</span>' . ($toggleLabel !== '' ? '<span class="ac-label">' . $e($toggleLabel) . '</span>' : '') . '</button>' : '')
            . '</div>';
        [$size, $icon] = self::SIZES[(string)$c['size']] ?? self::SIZES['medium'];
        $primary = 'var(--colore-primario,#1d1d1f)';
        $css = '#aktora-contact{position:fixed;bottom:' . (int)$c['offset_y'] . 'px;' . $side . ':' . (int)$c['offset_x'] . 'px;z-index:2147482990;display:flex;flex-direction:column;align-items:' . ($side === 'right' ? 'flex-end' : 'flex-start') . ';gap:.6rem;font:600 15px/1.2 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
            . '#aktora-contact[hidden],#aktora-contact [hidden]{display:none!important}'
            . '#aktora-contact .ac-list{display:flex;flex-direction:column;align-items:inherit;gap:.6rem}'
            . '#aktora-contact a,#aktora-contact .ac-toggle{display:inline-flex;align-items:center;justify-content:center;gap:.55rem;min-width:' . $size . 'rem;height:' . $size . 'rem;padding:0;border:0;'
            . 'border-radius:' . ($c['shape'] === 'rounded' ? '.85rem' : '999px') . ';color:' . $col($c['color_icon'], '#fff') . ';text-decoration:none;cursor:pointer;box-shadow:0 4px 14px rgba(0,0,0,.25);transition:transform .15s;font:inherit}'
            . '#aktora-contact .ac-has-label{padding:0 1.1rem 0 .8rem}'
            . '#aktora-contact a:hover,#aktora-contact .ac-toggle:hover{transform:scale(1.05)}'
            . '#aktora-contact a:focus-visible,#aktora-contact .ac-toggle:focus-visible{outline:3px solid #2563eb;outline-offset:3px}'
            . '#aktora-contact .ac-icon{display:grid;place-items:center}#aktora-contact svg{width:' . $icon . 'rem;height:' . $icon . 'rem;fill:currentColor}'
            . '#aktora-contact .ac-wa{background:' . $col($c['color_wa'], '#25d366') . '}'
            . '#aktora-contact .ac-tel{background:' . $col($c['color_tel'], $primary) . '}'
            . '#aktora-contact .ac-mail{background:' . $col($c['color_mail'], $primary) . '}'
            . '#aktora-contact .ac-toggle{background:' . $col($c['color_tel'], $primary) . '}'
            . '@media print{#aktora-contact{display:none}}';
        return $html . '<style>' . $css . '</style><script>' . self::CONTACT_JS . '</script>';
    }

    /**
     * Shows the buttons only on the chosen days and hours, in the site's time zone (not the visitor's), and opens
     * or closes the grouped list.
     */
    private const CONTACT_JS = '(function(){var b=document.getElementById("aktora-contact");if(!b)return;var list=b.querySelector(".ac-list"),t=b.querySelector(".ac-toggle");'
        . 'if(t){var set=function(o){list.hidden=!o;t.setAttribute("aria-expanded",o?"true":"false")};t.addEventListener("click",function(){set(list.hidden)});'
        . 'document.addEventListener("keydown",function(ev){if(ev.key==="Escape"&&!list.hidden){set(false);t.focus()}})}'
        . 'var raw=b.getAttribute("data-hours");if(!raw)return;var h;try{h=JSON.parse(raw)}catch(e){b.hidden=false;return}'
        . 'var p={};try{new Intl.DateTimeFormat("en-GB",{timeZone:h.zone,weekday:"short",hour:"2-digit",minute:"2-digit",hour12:false}).formatToParts(new Date()).forEach(function(x){p[x.type]=x.value})}catch(e){b.hidden=false;return}'
        . 'var day=["Mon","Tue","Wed","Thu","Fri","Sat","Sun"].indexOf(p.weekday)+1,now=(p.hour==="24"?"00":p.hour)+":"+p.minute;'
        . 'var open=(!h.days.length||h.days.indexOf(day)>=0)&&(!h.from||(now>=h.from&&now<h.to));'
        . 'if(!open){if(h.after!=="email")return;var any=false;b.querySelectorAll("a").forEach(function(a){if(a.getAttribute("data-kind")!=="mail")a.hidden=true;else any=true});if(!any)return}'
        . 'b.hidden=false})();';

    private const ICONS = [
        'wa' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17.5 14.4c-.3-.1-1.8-.9-2-1-.3-.1-.5-.1-.7.1-.2.3-.8 1-.9 1.2-.2.2-.3.2-.6.1-.3-.1-1.3-.5-2.4-1.5-.9-.8-1.5-1.8-1.6-2.1-.2-.3 0-.5.1-.6l.4-.5c.2-.2.2-.3.3-.5.1-.2 0-.4 0-.5l-.9-2.2c-.2-.6-.5-.5-.7-.5h-.6c-.2 0-.5.1-.8.4-.3.3-1 1-1 2.5s1.1 2.9 1.2 3.1c.1.2 2.1 3.2 5.1 4.5.7.3 1.3.5 1.7.6.7.2 1.4.2 1.9.1.6-.1 1.8-.7 2-1.4.2-.7.2-1.3.2-1.4-.1-.1-.3-.2-.6-.3zM12 21.8c-1.8 0-3.5-.5-5-1.4l-.4-.2-3.7 1 1-3.6-.2-.4C2.7 15.6 2.2 13.8 2.2 12 2.2 6.6 6.6 2.2 12 2.2S21.8 6.6 21.8 12 17.4 21.8 12 21.8zM12 0C5.4 0 0 5.4 0 12c0 2.1.6 4.2 1.6 6L0 24l6.2-1.6c1.8 1 3.8 1.5 5.8 1.5 6.6 0 12-5.4 12-12S18.6 0 12 0z"/></svg>',
        'tel' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6.6 10.8c1.4 2.8 3.8 5.1 6.6 6.6l2.2-2.2c.3-.3.7-.4 1-.2 1.1.4 2.3.6 3.6.6.6 0 1 .4 1 1V20c0 .6-.4 1-1 1C10.6 21 3 13.4 3 4c0-.6.4-1 1-1h3.5c.6 0 1 .4 1 1 0 1.3.2 2.5.6 3.6.1.3 0 .7-.2 1l-2.3 2.2z"/></svg>',
        'mail' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 4H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 4-8 5-8-5V6l8 5 8-5v2z"/></svg>',
        'chat' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2zM7 9h10v2H7V9zm6 5H7v-2h6v2zm4-6H7V6h10v2z"/></svg>',
    ];

    /** @param array<string,mixed> $n */
    private function noticeHtml(array $n): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $link = (string)$n['link'];
        $href = $link === '' ? '' : (str_starts_with($link, '/') ? $this->app->url($link) : $link);
        $popup = $n['mode'] === 'popup';
        // A new text, link, title or form shows again to visitors who had closed the previous notice.
        $version = substr(hash('sha256', $n['text'] . '|' . $link . '|' . $n['link_label'] . '|' . $n['mode'] . '|' . $n['title']), 0, 12);
        $start = SiteTime::timestamp((string)$n['start']);
        $end = SiteTime::timestamp((string)$n['end']);
        $label = $this->own((string)$n['link_label'], 'notice.more');
        $button = $href !== '' && $n['link_style'] === 'button';
        $body = ($popup && $n['title'] !== '' ? '<p class="an-title">' . $e((string)$n['title']) . '</p>' : '')
            . '<p class="an-text">' . $e((string)$n['text']) . ($href !== '' && !$button ? ' <a class="an-link" href="' . $e($href) . '">' . $e($label) . '</a>' : '') . '</p>'
            . ($button ? '<a class="an-button" href="' . $e($href) . '">' . $e($label) . '</a>' : '')
            . ($n['dismissible'] || $popup ? '<button type="button" class="an-close" aria-label="' . $e($this->t('notice.close')) . '">×</button>' : '');
        $classes = ($popup ? 'an-popup' : 'an-bar') . (!$popup && $n['sticky'] ? ' an-sticky' : '') . ($n['align'] === 'left' ? ' an-left' : ' an-center');
        $bg = self::hex($n['bg']) !== '' ? self::hex($n['bg']) : ($popup ? '#fff' : 'var(--colore-primario,#1d1d1f)');
        $fg = self::hex($n['fg']) !== '' ? self::hex($n['fg']) : ($popup ? '#1d1d1f' : '#fff');
        $css = '#aktora-notice[hidden]{display:none!important}'
            . '#aktora-notice .an-box{display:flex;align-items:center;gap:.5rem 1rem;background:' . $bg . ';color:' . $fg . ';font:15px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
            . '#aktora-notice p{margin:0}#aktora-notice .an-text{flex:1}#aktora-notice .an-link{color:inherit;font-weight:600;text-decoration:underline}'
            . '#aktora-notice .an-title{font-weight:700;font-size:1.2rem}'
            . '#aktora-notice .an-button{display:inline-block;flex:none;padding:.5rem 1.1rem;border-radius:8px;font-weight:600;text-decoration:none;border:2px solid currentColor;color:inherit}'
            . '#aktora-notice .an-close{flex:none;width:2rem;height:2rem;border:0;border-radius:50%;background:rgba(127,127,127,.2);color:inherit;font-size:1.3rem;line-height:1;cursor:pointer}'
            . '#aktora-notice .an-close:focus-visible,#aktora-notice a:focus-visible{outline:3px solid currentColor;outline-offset:2px}'
            . '#aktora-notice.an-bar{position:relative;z-index:2147482980}#aktora-notice.an-sticky{position:sticky;top:0}'
            . '#aktora-notice.an-bar .an-box{padding:.7rem 1.25rem}#aktora-notice.an-bar.an-center .an-text{text-align:center}'
            . '#aktora-notice.an-popup{position:fixed;inset:0;z-index:2147482980;display:grid;place-items:center;padding:1rem;background:rgba(0,0,0,.45)}'
            . '#aktora-notice.an-popup .an-box{position:relative;flex-direction:column;align-items:stretch;max-width:30rem;padding:1.5rem 1.6rem;border-radius:12px;box-shadow:0 12px 40px rgba(0,0,0,.3)}'
            . '#aktora-notice.an-popup.an-center .an-box{text-align:center;align-items:center}#aktora-notice.an-popup .an-title,#aktora-notice.an-popup .an-text{padding-right:1.5rem}'
            . '#aktora-notice.an-popup.an-center .an-title,#aktora-notice.an-popup.an-center .an-text{padding:0 1.5rem}'
            . '#aktora-notice .an-box:focus{outline:none}#aktora-notice.an-popup .an-button{background:var(--colore-primario,#1d1d1f);border-color:var(--colore-primario,#1d1d1f);color:#fff}'
            . '#aktora-notice.an-popup .an-close{position:absolute;top:.6rem;right:.6rem}#aktora-notice.an-popup .an-button{margin-top:.5rem;align-self:' . ($n['align'] === 'left' ? 'flex-start' : 'center') . '}';
        return '<div id="aktora-notice" class="' . $classes . '" role="' . ($popup ? 'dialog' : 'region') . '" aria-label="' . $e($this->t('notice.label')) . '" hidden'
            . ' data-v="' . $version . '" data-start="' . ($start !== null ? $start * 1000 : '') . '" data-end="' . ($end !== null ? $end * 1000 : '') . '"'
            . ' data-remember="' . ($n['dismissible'] ? '1' : '') . '" data-delay="' . ($popup ? (int)$n['delay'] : 0) . '"><div class="an-box">' . $body . '</div></div>'
            . '<style>' . $css . '</style><script>' . self::NOTICE_JS . '</script>';
    }

    /** Dates checked in the browser (cached pages stay right); the bar moves to the top of the page; the popup can wait. */
    private const NOTICE_JS = '(function(){var n=document.getElementById("aktora-notice");if(!n)return;var now=Date.now(),s=+n.getAttribute("data-start")||0,e=+n.getAttribute("data-end")||0;'
        . 'if((s&&now<s)||(e&&now>=e))return;var popup=n.classList.contains("an-popup"),k="aktora-notice-"+n.getAttribute("data-v"),remember=n.getAttribute("data-remember")==="1";'
        . 'try{if(remember&&localStorage.getItem(k))return;if(!remember&&popup&&sessionStorage.getItem(k))return}catch(x){}'
        . 'if(!popup)document.body.insertBefore(n,document.body.firstChild);var c=n.querySelector(".an-close");'
        . 'function close(){n.hidden=true;try{(remember?localStorage:sessionStorage).setItem(k,"1")}catch(x){}}if(c)c.addEventListener("click",close);'
        . 'function show(){n.hidden=false;if(popup){var box=n.querySelector(".an-box");box.setAttribute("tabindex","-1");box.focus()}}'
        . 'if(popup){n.addEventListener("click",function(ev){if(ev.target===n)close()});document.addEventListener("keydown",function(ev){if(ev.key==="Escape"&&!n.hidden)close()})}'
        . 'var d=(+n.getAttribute("data-delay")||0)*1000;if(d)setTimeout(show,d);else show()})();';

    /** Embedded players and maps that wait for a click: provider => [label, host pattern of the iframe src, aspect ratio]. */
    public const PROVIDERS = [
        'youtube' => ['YouTube', '#^https?://(www\.)?(youtube\.com|youtube-nocookie\.com)/embed/#i', '16 / 9'],
        'vimeo' => ['Vimeo', '#^https?://player\.vimeo\.com/video/#i', '16 / 9'],
        'maps' => ['Google Maps', '#^https?://(www\.|maps\.)?google\.[a-z.]{2,6}/maps(/embed|\?)#i', '4 / 3'],
    ];

    /**
     * Applies the content tools to a finished page: the table of contents in place of its tag, external players
     * and maps behind a click, and the CSS/JS of the tools the page actually uses (nothing for the others). Also the
     * versions and reduced copies of the media images (MediaMarkup), which every public page gets.
     * @param array<string,mixed>|null $page the page shown (for the language switcher)
     */
    public function enhance(string $html, ?array $page = null): string
    {
        $html = $this->app->mediaMarkup()->apply($html);
        $assets = [];
        if (preg_match(self::LANG_TAG, $html) === 1) {
            // The switcher needs the page (its language and translations): without one (or with the tool off) the
            // tag simply goes away.
            $n = 0;
            $shown = false;
            $html = \Aktora\Pages\HtmlScan::replaceComments($html, self::LANG_TAG, function () use (&$n, &$shown, $page): string {
                $block = $page !== null && $this->enabled('languages') ? $this->app->languages()->switcher($page, ++$n) : '';
                $shown = $shown || $block !== '';
                return $block;
            }, 5);
            if ($shown) {
                $assets[] = '<style>' . Languages::CSS . '</style><script>' . Languages::JS . '</script>';
            }
        }
        if ($this->enabled('toc') && preg_match('/<!--\s*strumento\s*:\s*indice\s*-->/i', $html) === 1) {
            $c = $this->config('toc');
            $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $title = $this->own((string)$c['title'], 'toc.title');
            $nav = '<nav class="aktora-toc' . ($c['numbered'] ? ' toc-numbered' : '') . '" aria-label="' . $e($title) . '" data-levels="' . ($c['levels'] === 'h2h3' ? 'h2,h3' : 'h2') . '" hidden>'
                . ($c['collapsible'] ? '<details open><summary class="toc-title">' . $e($title) . '</summary><ol class="toc-list"></ol></details>' : '<p class="toc-title">' . $e($title) . '</p><ol class="toc-list"></ol>')
                . '</nav>';
            $html = \Aktora\Pages\HtmlScan::replaceComments($html, '/<!--\s*strumento\s*:\s*indice\s*-->/i', static fn(): string => $nav, 1);
            $assets[] = '<style>' . self::TOC_CSS . '</style><script>' . self::TOC_JS . '</script>';
        }
        if ($this->enabled('gallery') && str_contains($html, 'data-aktora-galleria')) {
            $c = $this->config('gallery');
            $assets[] = '<style>[data-aktora-galleria]{display:grid;grid-template-columns:repeat(' . (int)$c['columns'] . ',minmax(0,1fr));gap:' . (int)$c['gap'] . 'px}'
                . '@media (max-width:600px){[data-aktora-galleria]{grid-template-columns:repeat(' . min(2, (int)$c['columns']) . ',minmax(0,1fr))}}'
                . '[data-aktora-galleria] img{display:block;width:100%;height:100%;aspect-ratio:1;object-fit:cover;cursor:zoom-in;' . ($c['rounded'] ? 'border-radius:8px;' : '') . '}'
                . '[data-aktora-galleria] a{display:block}' . self::LIGHTBOX_CSS . '</style>'
                . '<script>(function(C){' . self::LIGHTBOX_JS . '})(' . self::json(['captions' => (bool)$c['captions'], 'l' => ['label' => $this->t('lightbox.label'), 'prev' => $this->t('lightbox.prev'), 'next' => $this->t('lightbox.next'), 'close' => $this->t('close')]]) . ');</script>';
        }
        if ($this->enabled('slider') && str_contains($html, 'data-aktora-slider')) {
            $c = $this->config('slider');
            $assets[] = '<style>' . self::SLIDER_CSS . '</style><script>(function(C){' . self::SLIDER_JS . '})(' . self::json(['autoplay' => (int)$c['autoplay'], 'arrows' => (bool)$c['arrows'], 'dots' => (bool)$c['dots'],
                'l' => ['label' => $this->t('slider.label'), 'prev' => $this->t('slider.prev'), 'next' => $this->t('slider.next'), 'go' => $this->t('slider.go')]]) . ');</script>';
        }
        if ($this->enabled('search') && (str_contains($html, 'data-aktora-search') || preg_match(self::SEARCH_TAG, $html) === 1)) {
            $n = 0;
            $html = \Aktora\Pages\HtmlScan::replaceComments($html, self::SEARCH_TAG, function () use (&$n): string {
                return $this->searchForm('', ++$n);
            }, 5);
            $assets[] = '<style>' . self::SEARCH_CSS . '</style><script>' . self::SEARCH_JS . '</script>';
        }
        if ($this->enabled('reviews') && preg_match(self::REVIEWS_TAG, $html) === 1) {
            $n = 0;
            $used = false;
            $html = \Aktora\Pages\HtmlScan::replaceComments($html, self::REVIEWS_TAG, function (array $m) use (&$n, &$used): string {
                $block = $this->app->reviews()->render(Reviews::TAG_LAYOUTS[strtolower($m[1] ?? '')] ?? '', ++$n);
                $used = $used || $block !== '';
                return $block;
            }, 5);
            if ($used) {
                $assets[] = '<style>' . Reviews::CSS . '</style><script>' . Reviews::JS . '</script>';
            }
        }
        if ($this->enabled('embeds') && stripos($html, '<iframe') !== false) {
            [$html, $count] = $this->holdEmbeds($html, $this->config('embeds'));
            if ($count > 0) {
                $assets[] = '<style>' . self::EMBED_CSS . '</style><script>' . self::EMBED_JS . '</script>';
            }
        }
        if ($assets === []) {
            return $html;
        }
        $insert = implode("\n", $assets);
        $end = \Aktora\Pages\HtmlScan::find($html, 'body', true);
        return $end !== null ? substr($html, 0, $end['offset']) . $insert . "\n" . substr($html, $end['offset']) : $html . "\n" . $insert;
    }

    /**
     * Each iframe of a held provider becomes a placeholder; the iframe itself waits, inert, in a <template> (nothing
     * inside a template loads). YouTube moves to youtube-nocookie.com.
     * @param array<string,mixed> $c
     * @return array{0:string, 1:int}
     */
    private function holdEmbeds(string $html, array $c): array
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out = '';
        $cursor = 0;
        $count = 0;
        foreach (\Aktora\Pages\HtmlScan::tokens($html) as $t) {
            if ($t['type'] !== 'raw' || $t['name'] !== 'iframe') {
                continue;
            }
            $attrs = \Aktora\Pages\HtmlScan::attributes($t['attrs']);
            $src = html_entity_decode((string)($attrs['src'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $provider = null;
            foreach (self::PROVIDERS as $key => [, $pattern]) {
                if (($c[$key] ?? false) === true && preg_match($pattern, $src) === 1) {
                    $provider = $key;
                    break;
                }
            }
            if ($provider === null) {
                continue;
            }
            [$label, , $ratio] = self::PROVIDERS[$provider];
            $frame = substr($html, $t['offset'], $t['length']);
            if ($provider === 'youtube') {
                $frame = (string)preg_replace('#(https?:)?//(www\.)?youtube\.com/embed/#i', 'https://www.youtube-nocookie.com/embed/', $frame);
            }
            $w = (int)($attrs['width'] ?? 0);
            $h = (int)($attrs['height'] ?? 0);
            if ($w > 0 && $h > 0) {
                $ratio = $w . ' / ' . $h;
            }
            $open = match ($provider) {
                'youtube' => preg_match('#/embed/([A-Za-z0-9_-]{6,20})#', $src, $m) === 1 ? 'https://www.youtube.com/watch?v=' . $m[1] : '',
                'vimeo' => preg_match('#/video/(\d{1,15})#', $src, $m) === 1 ? 'https://vimeo.com/' . $m[1] : '',
                default => '',
            };
            $text = $this->own((string)$c['text'], $provider === 'maps' ? 'embed.map_text' : 'embed.video_text', ['p' => $label]);
            $out .= substr($html, $cursor, $t['offset'] - $cursor)
                . '<div class="aktora-embed" data-provider="' . $provider . '" style="aspect-ratio:' . $e($ratio) . '">'
                . '<template class="ae-frame">' . str_ireplace('</template', '', $frame) . '</template>'
                . '<div class="ae-box"><p class="ae-text">' . $e($text) . '</p>'
                . '<button type="button" class="ae-load">' . $e($this->t($provider === 'maps' ? 'embed.load_map' : 'embed.load_video')) . '</button>'
                . ($c['remember'] ? '<label class="ae-remember"><input type="checkbox"> ' . $e($this->t('embed.always', ['p' => $label])) . '</label>' : '')
                . ($open !== '' ? '<a class="ae-open" href="' . $e($open) . '" target="_blank" rel="noopener">' . $e($this->t('embed.open', ['p' => $label])) . '</a>' : '')
                . '</div></div>';
            $cursor = $t['offset'] + $t['length'];
            $count++;
        }
        return [$out . substr($html, $cursor), $count];
    }

    private const SEARCH_TAG = '/<!--\s*strumento\s*:\s*ricerca\s*-->/i';
    private const LANG_TAG = '/<!--\s*strumento\s*:\s*lingue\s*-->/i';
    private const REVIEWS_TAG = '/<!--\s*strumento\s*:\s*recensioni\s*(?::\s*(carosello|griglia|elenco|badge)\s*)?-->/i';

    /** The search field: a plain form to /cerca (works without JavaScript), with quick results while typing. */
    public function searchForm(string $value, int $n = 1): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $c = $this->config('search');
        $id = 'aktora-search-' . $n;
        $lang = $this->app->text()->lang();
        return '<form class="aktora-search" data-aktora-search role="search" method="get" action="' . $e($this->app->url('/cerca')) . '" data-url="' . $e($this->app->url('/cerca.json')) . '"'
            . ' data-none="' . $e($this->t('search.none_for')) . '" data-all="' . $e($this->t('search.all')) . '">'
            . ($this->app->languages()->enabled() ? '<input type="hidden" name="lingua" value="' . $e($lang) . '">' : '')
            . '<label class="as-label" for="' . $id . '">' . $e($this->t('search.label')) . '</label>'
            . '<input type="search" id="' . $id . '" name="q" value="' . $e($value) . '" maxlength="' . Search::QUERY_MAX . '" autocomplete="off" required minlength="2"'
            . ' placeholder="' . $e($this->own((string)$c['placeholder'], 'search.placeholder')) . '"'
            . ' role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="' . $id . '-list">'
            . '<button type="submit">' . $e($this->t('search.button')) . '</button><div class="as-results" id="' . $id . '-list" role="listbox" aria-label="' . $e($this->t('search.results')) . '" hidden></div></form>';
    }

    public const SEARCH_CSS = '.aktora-search{position:relative;display:flex;gap:.5rem;max-width:36rem;margin:1rem 0}'
        . '.aktora-search .as-label{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}'
        . '.aktora-search input{flex:1;min-width:0;padding:.65rem .8rem;font:inherit;border:1px solid rgba(127,127,127,.5);border-radius:8px;background:#fff;color:#1d1d1f}'
        . '.aktora-search button{padding:.65rem 1.1rem;font:inherit;font-weight:600;border:0;border-radius:8px;background:var(--colore-primario,#1d1d1f);color:#fff;cursor:pointer}'
        . '.aktora-search input:focus-visible,.aktora-search button:focus-visible{outline:3px solid #2563eb;outline-offset:2px}'
        . '.aktora-search .as-results{position:absolute;top:calc(100% + .35rem);left:0;right:0;z-index:2147482970;background:#fff;color:#1d1d1f;border:1px solid rgba(127,127,127,.35);border-radius:10px;box-shadow:0 10px 30px rgba(0,0,0,.15);max-height:70vh;overflow-y:auto;font-size:.95rem;line-height:1.4}'
        . '.aktora-search .as-results[hidden]{display:none}'
        . '.aktora-search .as-results a{display:block;padding:.6rem .9rem;text-decoration:none;color:inherit;border-bottom:1px solid rgba(127,127,127,.15)}'
        . '.aktora-search .as-results a:last-child{border-bottom:0}'
        . '.aktora-search .as-results a[aria-selected="true"],.aktora-search .as-results a:hover{background:rgba(127,127,127,.12)}'
        . '.aktora-search .as-title{display:block;font-weight:600}'
        . '.aktora-search .as-snippet{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;font-size:.85em;opacity:.75;margin-top:.15rem}'
        . '.aktora-search .as-all{font-weight:600;color:var(--colore-primario,#1d1d1f)!important}'
        . '.aktora-search .as-empty{margin:0;padding:.7rem .9rem;opacity:.75}';

    /** Quick results while typing (from 2 characters, after a short pause), with arrows, Enter and Esc. */
    private const SEARCH_JS = '(function(){document.querySelectorAll("form.aktora-search").forEach(function(f){var i=f.querySelector("input[type=search]"),box=f.querySelector(".as-results"),url=f.getAttribute("data-url"),timer,seq=0,items=[],cur=-1;if(!i||!box)return;'
        . 'function close(){box.hidden=true;i.setAttribute("aria-expanded","false");i.removeAttribute("aria-activedescendant");cur=-1}'
        . 'function mark(n){cur=n;items.forEach(function(a,k){a.setAttribute("aria-selected",k===n?"true":"false")});if(n>=0){i.setAttribute("aria-activedescendant",items[n].id);items[n].scrollIntoView({block:"nearest"})}}'
        . 'function add(cls,href,id){var a=document.createElement("a");a.className=cls;a.href=href;a.id=id;a.setAttribute("role","option");a.setAttribute("aria-selected","false");box.appendChild(a);items.push(a);return a}'
        . 'function show(d,q){box.innerHTML="";items=[];if(!d.results.length){var p=document.createElement("p");p.className="as-empty";p.textContent=(f.getAttribute("data-none")||"").split("{q}").join(q);box.appendChild(p)}'
        . 'd.results.forEach(function(r,k){var a=add("as-item",r.url,box.id+"-"+k),t=document.createElement("span");t.className="as-title";t.textContent=r.title;a.appendChild(t);if(r.snippet){var s=document.createElement("span");s.className="as-snippet";s.textContent=r.snippet;a.appendChild(s)}});'
        . 'if(d.total>d.results.length)add("as-all",f.action+"?q="+encodeURIComponent(q)+(f.querySelector("input[name=lingua]")?"&lingua="+encodeURIComponent(f.querySelector("input[name=lingua]").value):""),box.id+"-all").textContent=(f.getAttribute("data-all")||"").split("{n}").join(d.total);box.hidden=false;i.setAttribute("aria-expanded","true");cur=-1}'
        . 'i.addEventListener("input",function(){clearTimeout(timer);var q=i.value.trim();if(q.length<2){seq++;close();return}timer=setTimeout(function(){var n=++seq;'
        . 'var lg=f.querySelector("input[name=lingua]");fetch(url+"?q="+encodeURIComponent(q)+(lg?"&lingua="+encodeURIComponent(lg.value):""),{headers:{Accept:"application/json"},credentials:"same-origin"}).then(function(r){return r.ok?r.json():null}).then(function(d){if(d&&n===seq&&d.results)show(d,q)}).catch(function(){})},250)});'
        . 'i.addEventListener("keydown",function(e){if(e.key==="Escape"){close();return}if(box.hidden||!items.length)return;'
        . 'if(e.key==="ArrowDown"){e.preventDefault();mark((cur+1)%items.length)}else if(e.key==="ArrowUp"){e.preventDefault();mark((cur-1+items.length)%items.length)}else if(e.key==="Enter"&&cur>=0){e.preventDefault();items[cur].click()}});'
        . 'document.addEventListener("click",function(e){if(!f.contains(e.target))close()})})})();';

    private const TOC_CSS = '.aktora-toc{margin:1.5rem 0;padding:1rem 1.25rem;border:1px solid rgba(127,127,127,.3);border-radius:8px}.aktora-toc[hidden]{display:none}'
        . '.aktora-toc .toc-title{margin:0;font-weight:700;cursor:default}.aktora-toc summary.toc-title{cursor:pointer}'
        . '.aktora-toc .toc-list{margin:.6rem 0 0;padding-left:1.25rem;list-style:none}.aktora-toc.toc-numbered .toc-list{list-style:decimal}'
        . '.aktora-toc .toc-list .toc-sub{padding-left:1.25rem}.aktora-toc .toc-list li{margin:.25rem 0}';

    /** Builds the list from the page's headings, giving them an id when they have none. */
    private const TOC_JS = '(function(){document.querySelectorAll("nav.aktora-toc").forEach(function(nav){var list=nav.querySelector(".toc-list"),sel=nav.getAttribute("data-levels")||"h2",used={},n=0;'
        . 'document.querySelectorAll(sel).forEach(function(h){if(nav.contains(h)||h.closest("nav,header,footer,#aktora-notice"))return;var t=(h.textContent||"").trim();if(!t)return;'
        . 'if(!h.id){var b=t.toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g,"").replace(/[^a-z0-9]+/g,"-").replace(/^-|-$/g,"")||"sezione",id=b,i=2;while(document.getElementById(id)||used[id])id=b+"-"+i++;h.id=id}used[h.id]=1;'
        . 'var li=document.createElement("li");if(h.tagName==="H3")li.className="toc-sub";var a=document.createElement("a");a.href="#"+h.id;a.textContent=t;li.appendChild(a);list.appendChild(li);n++});'
        . 'if(n)nav.hidden=false})})();';

    private const LIGHTBOX_CSS = '#aktora-lightbox{position:fixed;inset:0;z-index:2147483100;display:grid;place-items:center;background:rgba(0,0,0,.9);color:#fff;font:15px/1.4 system-ui,sans-serif}'
        . '#aktora-lightbox[hidden]{display:none}#aktora-lightbox img{max-width:92vw;max-height:84vh;object-fit:contain;box-shadow:0 8px 40px rgba(0,0,0,.5)}'
        . '#aktora-lightbox .lb-caption{position:absolute;bottom:1rem;left:0;right:0;text-align:center;padding:0 4rem}'
        . '#aktora-lightbox button{position:absolute;border:0;background:rgba(255,255,255,.15);color:#fff;width:3rem;height:3rem;border-radius:50%;font-size:1.6rem;line-height:1;cursor:pointer}'
        . '#aktora-lightbox button:focus-visible{outline:3px solid #fff;outline-offset:2px}#aktora-lightbox .lb-close{top:1rem;right:1rem}'
        . '#aktora-lightbox .lb-prev{left:1rem;top:50%;transform:translateY(-50%)}#aktora-lightbox .lb-next{right:1rem;top:50%;transform:translateY(-50%)}'
        . '#aktora-lightbox .lb-count{position:absolute;top:1.4rem;left:1.25rem;opacity:.8}';

    /** One lightbox for all galleries of the page: arrows, Esc, keyboard, swipe; the full image from the link if any. */
    private const LIGHTBOX_JS = 'var d=document,items=[],cur=0,box,img,cap,cnt,last;'
        . 'function build(){box=d.createElement("div");box.id="aktora-lightbox";box.hidden=true;box.setAttribute("role","dialog");box.setAttribute("aria-modal","true");box.setAttribute("aria-label",C.l.label);'
        . 'box.innerHTML=\'<span class="lb-count"></span><img alt=""><p class="lb-caption"></p><button type="button" class="lb-prev">‹</button><button type="button" class="lb-next">›</button><button type="button" class="lb-close">×</button>\';'
        . 'box.querySelector(".lb-prev").setAttribute("aria-label",C.l.prev);box.querySelector(".lb-next").setAttribute("aria-label",C.l.next);box.querySelector(".lb-close").setAttribute("aria-label",C.l.close);'
        . 'd.body.appendChild(box);img=box.querySelector("img");cap=box.querySelector(".lb-caption");cnt=box.querySelector(".lb-count");'
        . 'box.querySelector(".lb-close").onclick=close;box.querySelector(".lb-prev").onclick=function(){go(-1)};box.querySelector(".lb-next").onclick=function(){go(1)};'
        . 'box.addEventListener("click",function(e){if(e.target===box)close()});var x=null;box.addEventListener("touchstart",function(e){x=e.touches[0].clientX},{passive:true});'
        . 'box.addEventListener("touchend",function(e){if(x===null)return;var dx=e.changedTouches[0].clientX-x;if(Math.abs(dx)>40)go(dx<0?1:-1);x=null});'
        . 'd.addEventListener("keydown",function(e){if(box.hidden)return;if(e.key==="Escape")close();else if(e.key==="ArrowRight")go(1);else if(e.key==="ArrowLeft")go(-1)})}'
        . 'function show(){var it=items[cur];img.src=it.src;img.alt=it.alt;cap.textContent=C.captions?it.alt:"";cnt.textContent=items.length>1?(cur+1)+" / "+items.length:"";'
        . 'box.querySelector(".lb-prev").hidden=box.querySelector(".lb-next").hidden=items.length<2}'
        . 'function go(s){cur=(cur+s+items.length)%items.length;show()}function close(){box.hidden=true;d.body.style.overflow="";if(last)last.focus()}'
        . 'd.querySelectorAll("[data-aktora-galleria]").forEach(function(g){var imgs=[].slice.call(g.querySelectorAll("img"));imgs.forEach(function(im,i){var a=im.closest("a");'
        . 'var trigger=a||im;if(!a){im.tabIndex=0;im.setAttribute("role","button")}trigger.addEventListener("click",function(e){e.preventDefault();if(!box)build();'
        . 'items=imgs.map(function(m){var l=m.closest("a");return{src:l&&/\.(jpe?g|png|webp|gif|avif)(\?|$)/i.test(l.getAttribute("href")||"")?l.href:(m.currentSrc||m.src),alt:m.alt||""}});'
        . 'cur=i;last=trigger;show();box.hidden=false;d.body.style.overflow="hidden";box.querySelector(".lb-close").focus()});'
        . 'if(!a)im.addEventListener("keydown",function(e){if(e.key==="Enter"||e.key===" "){e.preventDefault();im.click()}})})});';

    private const SLIDER_CSS = '[data-aktora-slider]{position:relative;overflow:hidden}[data-aktora-slider] .sl-track{display:flex;transition:transform .45s ease}'
        . '[data-aktora-slider] .sl-track>*{flex:0 0 100%;min-width:0;margin:0}[data-aktora-slider] .sl-track img{display:block;width:100%;height:auto}'
        . '@media (prefers-reduced-motion:reduce){[data-aktora-slider] .sl-track{transition:none}}'
        . '[data-aktora-slider] .sl-prev,[data-aktora-slider] .sl-next{position:absolute;top:50%;transform:translateY(-50%);width:2.75rem;height:2.75rem;border:0;border-radius:50%;background:rgba(0,0,0,.45);color:#fff;font-size:1.5rem;line-height:1;cursor:pointer}'
        . '[data-aktora-slider] .sl-prev{left:.75rem}[data-aktora-slider] .sl-next{right:.75rem}'
        . '[data-aktora-slider] .sl-dots{position:absolute;bottom:.75rem;left:0;right:0;display:flex;justify-content:center;gap:.45rem}'
        . '[data-aktora-slider] .sl-dots button{width:.7rem;height:.7rem;padding:0;border:0;border-radius:50%;background:rgba(255,255,255,.55);box-shadow:0 0 0 1px rgba(0,0,0,.25);cursor:pointer}'
        . '[data-aktora-slider] .sl-dots button[aria-current="true"]{background:#fff}[data-aktora-slider] button:focus-visible{outline:3px solid #2563eb;outline-offset:2px}';

    /** Each direct child is a slide; data-autoplay="seconds" on the container overrides the setting. Pauses on hover/focus. */
    private const SLIDER_JS = 'document.querySelectorAll("[data-aktora-slider]").forEach(function(s){var slides=[].slice.call(s.children);if(slides.length<2)return;'
        . 'var t=document.createElement("div");t.className="sl-track";slides.forEach(function(x){t.appendChild(x)});s.appendChild(t);s.setAttribute("role","region");s.setAttribute("aria-roledescription","carosello");'
        . 'if(!s.getAttribute("aria-label"))s.setAttribute("aria-label",C.l.label);var i=0,dots=[];'
        . 'function go(n){i=(n+slides.length)%slides.length;t.style.transform="translateX("+(-100*i)+"%)";slides.forEach(function(x,k){x.setAttribute("aria-hidden",k===i?"false":"true");x.inert=k!==i});dots.forEach(function(d,k){d.setAttribute("aria-current",k===i?"true":"false")})}'
        . 'if(C.arrows){[["sl-prev","‹",C.l.prev,-1],["sl-next","›",C.l.next,1]].forEach(function(b){var e=document.createElement("button");e.type="button";e.className=b[0];e.textContent=b[1];e.setAttribute("aria-label",b[2]);e.onclick=function(){go(i+b[3])};s.appendChild(e)})}'
        . 'if(C.dots){var w=document.createElement("div");w.className="sl-dots";slides.forEach(function(x,k){var b=document.createElement("button");b.type="button";b.setAttribute("aria-label",C.l.go.replace("{n}",k+1));b.onclick=function(){go(k)};w.appendChild(b);dots.push(b)});s.appendChild(w)}'
        . 'var x=null;s.addEventListener("touchstart",function(e){x=e.touches[0].clientX},{passive:true});s.addEventListener("touchend",function(e){if(x===null)return;var dx=e.changedTouches[0].clientX-x;if(Math.abs(dx)>40)go(i+(dx<0?1:-1));x=null});'
        . 'var sec=parseInt(s.getAttribute("data-autoplay")||C.autoplay,10)||0,timer=null,paused=false;'
        . 'if(sec>0&&!(window.matchMedia&&matchMedia("(prefers-reduced-motion: reduce)").matches)){timer=setInterval(function(){if(!paused)go(i+1)},sec*1000);'
        . '["mouseenter","focusin"].forEach(function(ev){s.addEventListener(ev,function(){paused=true})});["mouseleave","focusout"].forEach(function(ev){s.addEventListener(ev,function(){paused=false})})}'
        . 'go(0)});';

    private const EMBED_CSS = '.aktora-embed{position:relative;width:100%;max-width:100%;background:#1d1d1f;color:#fff;border-radius:8px;overflow:hidden;display:grid;place-items:center;font:15px/1.45 system-ui,sans-serif}'
        . '.aktora-embed .ae-box{max-width:30rem;padding:1.25rem;text-align:center;display:grid;gap:.75rem;justify-items:center}.aktora-embed .ae-text{margin:0;opacity:.9}'
        . '.aktora-embed .ae-load{padding:.65rem 1.3rem;border:0;border-radius:999px;background:#fff;color:#1d1d1f;font:inherit;font-weight:600;cursor:pointer}'
        . '.aktora-embed .ae-remember{font-size:.85rem;opacity:.85;display:flex;gap:.4rem;align-items:center;cursor:pointer}.aktora-embed .ae-open{color:#fff;font-size:.85rem}'
        . '.aktora-embed iframe{position:absolute;inset:0;width:100%;height:100%;border:0}';

    /** Loads on click, or by itself if the visitor chose "always" for the provider or accepted marketing in Aktora's banner. */
    private const EMBED_JS = '(function(){function ok(p){try{if(localStorage.getItem("aktora-embed-"+p)==="1")return true;var c=JSON.parse(localStorage.getItem("aktora-consent")||"null");'
        . 'return!!(c&&c.v===1&&c.c&&Object.prototype.hasOwnProperty.call(c.c,"marketing")&&c.c.marketing===true)}catch(e){return false}}'
        . 'function load(el){var t=el.querySelector("template.ae-frame");if(!t)return;var f=t.content.cloneNode(true);el.innerHTML="";el.appendChild(f);el.classList.add("ae-loaded")}'
        . 'document.querySelectorAll(".aktora-embed").forEach(function(el){var p=el.getAttribute("data-provider");if(ok(p)){load(el);return}var b=el.querySelector(".ae-load"),r=el.querySelector(".ae-remember input");'
        . 'b.addEventListener("click",function(){if(r&&r.checked){try{localStorage.setItem("aktora-embed-"+p,"1")}catch(e){}document.querySelectorAll(\'.aktora-embed[data-provider="\'+p+\'"]\').forEach(load)}else load(el)})})})();';

    /**
     * The identifiers to target with the site's own CSS, by tool, described in the panel's language (shown in the
     * tool's page of the panel).
     * @return array<string, list<array{0:string, 1:string}>>
     */
    public static function selectors(): array
    {
        return [
            'contact' => [
                ['#aktora-contact', PanelText::t('il contenitore dei pulsanti (posizione, distanza dal bordo)')],
                ['#aktora-contact .ac-wa / .ac-tel / .ac-mail', PanelText::t('i singoli pulsanti WhatsApp, telefono, email')],
                ['#aktora-contact .ac-toggle', PanelText::t('il pulsante unico che apre i canali (se raggruppati)')],
                ['#aktora-contact .ac-list', PanelText::t('l\'elenco dei canali')],
                ['#aktora-contact .ac-icon / .ac-label', PanelText::t('icona e testo dentro un pulsante')],
                ['#aktora-contact.ac-small / .ac-medium / .ac-large', PanelText::t('la dimensione scelta')],
                ['#aktora-contact.ac-round / .ac-rounded', PanelText::t('la forma scelta')],
                ['#aktora-contact.ac-right / .ac-left', PanelText::t('l\'angolo scelto')],
            ],
            'notice' => [
                ['#aktora-notice', PanelText::t('l\'avviso (contenitore esterno; nel popup è lo sfondo scuro)')],
                ['#aktora-notice.an-bar / .an-popup', PanelText::t('barra o popup')],
                ['#aktora-notice.an-sticky', PanelText::t('barra che resta in cima scorrendo')],
                ['#aktora-notice .an-box', PanelText::t('il riquadro con colori e testo')],
                ['#aktora-notice .an-title', PanelText::t('il titolo del popup')],
                ['#aktora-notice .an-text / .an-link', PanelText::t('il testo e il link nel testo')],
                ['#aktora-notice .an-button', PanelText::t('il link mostrato come pulsante')],
                ['#aktora-notice .an-close', PanelText::t('il pulsante di chiusura')],
            ],
            'toc' => [
                ['.aktora-toc', PanelText::t('il riquadro dell\'indice')],
                ['.aktora-toc .toc-title', PanelText::t('il titolo ("Indice")')],
                ['.aktora-toc .toc-list / li / a', PanelText::t('l\'elenco e le voci')],
                ['.aktora-toc .toc-sub', PanelText::t('le voci dei titoli H3')],
                ['.aktora-toc.toc-numbered', PanelText::t('indice numerato')],
            ],
            'gallery' => [
                ['[data-aktora-galleria]', PanelText::t('la griglia (colonne, spazi)')],
                ['[data-aktora-galleria] img', PanelText::t('le miniature')],
                ['#aktora-lightbox', PanelText::t('la vista a schermo intero')],
                ['#aktora-lightbox img / .lb-caption / .lb-count', PanelText::t('immagine, didascalia, contatore')],
                ['#aktora-lightbox .lb-prev / .lb-next / .lb-close', PanelText::t('frecce e chiusura')],
            ],
            'slider' => [
                ['[data-aktora-slider]', PanelText::t('il carosello (es. altezza, angoli)')],
                ['[data-aktora-slider] .sl-track', PanelText::t('la fascia che scorre')],
                ['[data-aktora-slider] .sl-prev / .sl-next', PanelText::t('le frecce')],
                ['[data-aktora-slider] .sl-dots / .sl-dots button', PanelText::t('i punti')],
            ],
            'embeds' => [
                ['.aktora-embed', PanelText::t('il riquadro al posto del video o della mappa')],
                ['.aktora-embed[data-provider="youtube"]', PanelText::t('solo YouTube (anche "vimeo", "maps")')],
                ['.aktora-embed .ae-text / .ae-load', PanelText::t('il testo e il pulsante "Carica"')],
                ['.aktora-embed .ae-remember / .ae-open', PanelText::t('"Carica sempre" e il link al servizio')],
            ],
            'search' => [
                ['.aktora-search', PanelText::t('il campo di ricerca (modulo con campo e pulsante)')],
                ['.aktora-search input / button', PanelText::t('il campo e il pulsante "Cerca"')],
                ['.aktora-search .as-results', PanelText::t('il menu dei risultati veloci')],
                ['.aktora-search .as-title / .as-snippet / .as-all', PanelText::t('titolo e estratto di un risultato, link "Tutti i risultati"')],
                ['.aktora-search-page', PanelText::t('la pagina /cerca (contenitore)')],
                ['.aktora-search-page .asp-list / .asp-title / .asp-snippet / mark', PanelText::t('l\'elenco dei risultati, titolo, estratto, parole trovate')],
                ['.aktora-search-page .asp-pages', PanelText::t('i link alle altre pagine di risultati')],
            ],
            'reviews' => [
                ['.aktora-reviews', PanelText::t('il blocco delle recensioni')],
                ['.aktora-reviews.ar-carousel / .ar-grid / .ar-list / .ar-badge', PanelText::t('l\'impaginazione')],
                ['.aktora-reviews .ar-summary / .ar-score / .ar-count', PanelText::t('riepilogo: nome, voto medio, numero di recensioni')],
                ['.aktora-reviews .ar-card', PanelText::t('una recensione')],
                ['.aktora-reviews .ar-avatar / .ar-author / .ar-when / .ar-text', PanelText::t('iniziale, autore, data, testo')],
                ['.aktora-reviews .ar-stars / .ar-stars-on', PanelText::t('le stelle (vuote / piene)')],
                ['.aktora-reviews .ar-nav button', PanelText::t('le frecce del carosello')],
                ['.aktora-reviews .ar-attribution', PanelText::t('il riferimento a Google (obbligatorio: non nasconderlo)')],
            ],
            'languages' => [
                ['.aktora-lang', PanelText::t('il selettore di lingua')],
                ['.aktora-lang--code / --name / --select', PanelText::t('lo stile scelto')],
                ['.aktora-lang a / a[aria-current]', PanelText::t('le lingue e quella della pagina')],
            ],
            'protected' => [
                ['#aktora-protected', PanelText::t('la pagina che chiede la password (contenitore centrale)')],
                ['#aktora-protected .ap-title / .ap-text / .ap-error', PanelText::t('titolo, testo, messaggio di password errata')],
            ],
            'maintenance' => [
                ['#aktora-maintenance', PanelText::t('la pagina di manutenzione predefinita (contenitore centrale)')],
                ['#aktora-maintenance .am-site / .am-title / .am-message', PanelText::t('nome del sito, titolo e messaggio')],
            ],
        ];
    }

    /**
     * For Claude (MCP site_info): the tools that are on and what they mean for writing pages.
     * @return list<array<string,string>>
     */
    public function forAssistant(): array
    {
        $out = [];
        foreach (array_keys(self::LIST) as $key) {
            if (!$this->enabled($key)) {
                continue;
            }
            // Name and note in the site's language (the MCP request speaks it); the tags (<!--strumento:…-->) stay as they are.
            $out[] = ['key' => $key, 'name' => Catalog::name($key), 'note' => match ($key) {
                'duplicate' => PanelText::t('Puoi duplicare una pagina con duplicate_page: la copia nasce in bozza.'),
                'maintenance' => $this->maintenanceActive() ? PanelText::t('Il sito è in manutenzione: i visitatori vedono la pagina di manutenzione.') : PanelText::t('Modalità manutenzione pronta ma non attiva.'),
                'contact' => PanelText::t('Il sito mostra già pulsanti fissi WhatsApp/telefono/email: non aggiungerne altri nelle pagine.'),
                'toc' => $this->config('toc')['levels'] === 'h2h3'
                    ? PanelText::t('Scrivi <!--strumento:indice--> nell\'html dove vuoi l\'indice dei titoli H2 e H3 della pagina.')
                    : PanelText::t('Scrivi <!--strumento:indice--> nell\'html dove vuoi l\'indice dei titoli H2 della pagina.'),
                'gallery' => PanelText::t('Galleria: <div data-aktora-galleria><img src="…" alt="…">…</div> (immagini da upload_media; un <a href="immagine-grande"> attorno a un <img> apre quella più grande).'),
                'slider' => PanelText::t('Carosello: <div data-aktora-slider><img src="…" alt="…"><div>…</div></div>: ogni figlio diretto è una slide; data-autoplay="5" per scorrere da solo ogni 5 secondi.'),
                'embeds' => PanelText::t('Gli iframe di YouTube, Vimeo e Google Maps vengono mostrati al visitatore solo dopo un clic: incollali normalmente.'),
                'search' => PanelText::t('Scrivi <!--strumento:ricerca--> nell\'html dove vuoi il campo di ricerca (per esempio nel frammento dell\'intestazione); i risultati completi sono alla pagina /cerca, che non va creata.'),
                'protected' => PanelText::t('Alcune pagine possono essere protette da password (get_page lo indica con "protected"): la password si imposta solo dal pannello.'),
                'stats' => PanelText::t('Il sito conta le visite da solo, senza cookie: non aggiungere altri contatori o script di statistiche nelle pagine.'),
                'languages' => PanelText::t('Sito multilingua: lingue {list} (principale {main}). Ogni pagina ha la sua lingua (lang) e si collega alle traduzioni con translation_of; il selettore di lingua si scrive <!--strumento:lingue--> (di solito nel frammento del menu). Frammenti e moduli automatici possono valere per una sola lingua: controlla automatic_snippets in get_page.', ['list' => implode(', ', $this->app->languages()->all()), 'main' => $this->app->languages()->main()]),
                'links' => PanelText::t('Il sito controlla da solo i link rotti: quando crei pagine usa indirizzi di pagine pubblicate (list_pages) e file caricati (list_media).'),
                'reviews' => PanelText::t('Scrivi <!--strumento:recensioni--> dove vuoi le recensioni Google (oppure <!--strumento:recensioni:griglia-->, :carosello, :elenco, :badge): non copiare a mano recensioni o voti, che devono venire da Google.'),
                default => PanelText::t('Il sito può mostrare un avviso in cima o in un popup, gestito dal pannello: non crearne di propri nelle pagine.'),
            }];
        }
        return $out;
    }
}
