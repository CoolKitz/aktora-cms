<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;

/**
 * What the "Strumenti" overview shows of each tool: a short line, an icon and a one-line state read from the site
 * ("Nel frammento Menu", "Manca il testo"…), so the whole list fits on one screen and nothing is set up halfway
 * without anyone noticing.
 */
final class Catalog
{
    /** Order of the groups on the page (the third element of Tools::LIST). */
    public const GROUPS = ['Contenuti', 'Contatto', 'Media', 'Gestione'];

    /** key => one line for the tile; the full description stays in Tools::LIST for the tool's own page. */
    public const SHORT = [
        'duplicate' => 'Copia una pagina in bozza con un clic, anche da Claude.',
        'maintenance' => 'Pagina "torniamo presto" per i visitatori, tu vedi il sito.',
        'contact' => 'Pulsanti fissi per WhatsApp, telefono ed email, con orari.',
        'notice' => 'Avviso in cima o in una finestra, con date di inizio e fine.',
        'toc' => 'Indice cliccabile dei titoli della pagina.',
        'gallery' => 'Griglia di immagini che si aprono a schermo intero.',
        'slider' => 'Elementi che scorrono uno alla volta, con frecce e punti.',
        'embeds' => 'YouTube, Vimeo e Google Maps solo dopo un clic o il consenso.',
        'search' => 'Campo di ricerca con i risultati mentre si scrive.',
        'protected' => 'Una password per pagina, valida 30 giorni.',
        'links' => 'Controlla i link ogni settimana e ti scrive se trova errori.',
        'reviews' => 'Voto e recensioni Google della tua attività.',
        'languages' => 'Lingue del sito, selettore e testi tradotti.',
        'stats' => 'Visite e provenienza senza cookie né indirizzi IP.',
    ];

    /** key => SVG path (24×24, stroke), drawn by the panel next to the tool's name. */
    public const ICONS = [
        'duplicate' => 'M8 8h12v12H8zM4 16V4h12',
        'maintenance' => 'M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.6 2.6-2.4-.6-.6-2.4z',
        'contact' => 'M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z',
        'notice' => 'M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9M10.3 21a1.9 1.9 0 0 0 3.4 0',
        'toc' => 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01',
        'gallery' => 'M3 3h7v7H3zM14 3h7v7h-7zM14 14h7v7h-7zM3 14h7v7H3z',
        'slider' => 'M3 5h18v12H3zM8 21h.01M12 21h.01M16 21h.01',
        'embeds' => 'M23 7l-7 5 7 5V7zM1 5h15v14H1z',
        'search' => 'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.3-4.3',
        'protected' => 'M5 11h14v10H5zM7 11V7a5 5 0 0 1 10 0v4',
        'links' => 'M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7',
        'reviews' => 'M12 2l3.1 6.3 6.9 1-5 4.9 1.2 6.8L12 17.8 5.8 21l1.2-6.8-5-4.9 6.9-1z',
        'languages' => 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20zM2 12h20M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20',
        'stats' => 'M18 20V10M12 20V4M6 20v-6',
    ];

    /** Tools used by writing something in the pages: what to look for to tell where. */
    private const MARKERS = [
        'toc' => '<!--strumento:indice',
        'search' => '<!--strumento:ricerca',
        'reviews' => '<!--strumento:recensioni',
        'languages' => '<!--strumento:lingue',
        'gallery' => 'data-aktora-galleria',
        'slider' => 'data-aktora-slider',
    ];

    public function __construct(private App $app)
    {
    }

    /**
     * Every tool, grouped and with the ones that are on first in each group.
     * @return list<array{name: string, tools: list<array{key: string, name: string, short: string, icon: string, on: bool, status: string, tone: string}>}>
     */
    public function groups(): array
    {
        $tools = $this->app->tools();
        $out = [];
        foreach (self::GROUPS as $group) {
            $list = [];
            foreach (Tools::LIST as $key => [$name, , $g]) {
                if ($g !== $group) {
                    continue;
                }
                $on = $tools->enabled($key);
                [$status, $tone] = $on ? $this->status($key) : ['Spento', 'off'];
                $list[] = ['key' => $key, 'name' => $name, 'short' => self::SHORT[$key], 'icon' => self::ICONS[$key], 'on' => $on, 'status' => $status, 'tone' => $tone];
            }
            usort($list, static fn(array $a, array $b): int => (int)$b['on'] <=> (int)$a['on']);
            $out[] = ['name' => $group, 'tools' => $list];
        }
        return $out;
    }

    /**
     * One line on what a tool that is on is doing right now; tone "ok", or "warn" when it is on but shows nothing
     * yet (or, for maintenance, while the site is closed to visitors).
     * @return array{0: string, 1: string}
     */
    public function status(string $key): array
    {
        $tools = $this->app->tools();
        $c = $tools->config($key);
        switch ($key) {
            case 'maintenance':
                return $tools->maintenanceActive() ? ['Sito chiuso ai visitatori', 'warn'] : ['Fine passata: sito visibile', 'ok'];
            case 'contact':
                $channels = array_keys(array_filter(['WhatsApp' => $c['whatsapp'] ?? '', 'telefono' => $c['phone'] ?? '', 'email' => $c['email'] ?? ''], static fn($v): bool => $v !== ''));
                return $channels === [] ? ['Manca un numero o un\'email', 'warn'] : [ucfirst(implode(', ', $channels)), 'ok'];
            case 'notice':
                return ($c['text'] ?? '') === '' ? ['Manca il testo dell\'avviso', 'warn'] : [($c['mode'] ?? '') === 'popup' ? 'Popup attivo' : 'Barra attiva', 'ok'];
            case 'reviews':
                if (!$tools->ready('reviews')) {
                    return ['Mancano la chiave o l\'attività', 'warn'];
                }
                $data = $this->app->reviews()->data($this->app->languages()->main());
                return $data === null ? ['In attesa dei dati da Google', 'warn']
                    : [number_format((float)$data['rating'], 1, ',', '') . ' su 5 · ' . (int)$data['count'] . ' recensioni', 'ok'];
            case 'embeds':
                $names = [];
                foreach (Tools::PROVIDERS as $p => [$label]) {
                    if (!empty($c[$p])) {
                        $names[] = $label;
                    }
                }
                return $names === [] ? ['Nessun servizio scelto', 'warn'] : [implode(', ', $names), 'ok'];
            case 'protected':
                $n = count($this->app->pageAccess()->protectedSlugs());
                return [$n === 0 ? 'Nessuna pagina protetta' : ($n === 1 ? '1 pagina protetta' : "$n pagine protette"), 'ok'];
            case 'links':
                $broken = $this->app->linkChecker()->counts()['broken'];
                if ($this->app->linkChecker()->state()['finished_at'] === null) {
                    return ['Nessun controllo ancora', 'ok'];
                }
                return $broken === 0 ? ['Nessun link rotto', 'ok'] : [($broken === 1 ? '1 link rotto' : "$broken link rotti"), 'warn'];
            case 'stats':
                $views = (int)$this->app->db()->value('SELECT COALESCE(SUM(visits), 0) FROM {stats_days} WHERE day >= ?', [$this->app->stats()->daysAgo(6)]);
                return [($views === 1 ? '1 visita' : "$views visite") . ' negli ultimi 7 giorni', 'ok'];
            case 'duplicate':
                return ['Pulsante "Duplica" nelle pagine', 'ok'];
        }
        if ($key === 'languages') {
            $names = $this->app->languages()->names();
            if (count($names) < 2) {
                return ['Solo la lingua principale', 'warn'];
            }
        }
        if (isset(self::MARKERS[$key])) {
            return $this->usage(self::MARKERS[$key], $key);
        }
        return ['Acceso', 'ok'];
    }

    /**
     * Where a tool written into the pages is used: published pages and snippets that contain its marker.
     * @return array{0: string, 1: string}
     */
    private function usage(string $marker, string $key): array
    {
        $db = $this->app->db();
        // "!" as the escape character: a backslash would be read differently by SQLite and MySQL/MariaDB.
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $marker) . '%';
        $pages = (int)$db->value("SELECT COUNT(*) FROM {pages} WHERE status = 'published' AND html LIKE ? ESCAPE '!'", [$like]);
        $snippets = $db->fetchAll("SELECT name FROM {snippets} WHERE html LIKE ? ESCAPE '!' ORDER BY name LIMIT 3", [$like]);
        if ($pages === 0 && $snippets === []) {
            return [$key === 'languages' ? 'Selettore non ancora nel sito' : 'Non ancora usato nelle pagine', 'warn'];
        }
        $parts = [];
        if ($snippets !== []) {
            $parts[] = (count($snippets) === 1 ? 'Nel frammento ' : 'Nei frammenti ') . implode(', ', array_map(static fn(array $r): string => (string)$r['name'], $snippets));
        }
        if ($pages > 0) {
            $parts[] = $pages === 1 ? '1 pagina' : "$pages pagine";
        }
        return [implode(' · ', $parts), 'ok'];
    }
}
