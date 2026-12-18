<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;
use Aktora\I18n\PanelText;

/**
 * What the "Strumenti" overview shows of each tool: a short line, an icon and a one-line state read from the site
 * ("Nel frammento Menu", "Manca il testo"…), so the whole list fits on one screen and nothing is set up halfway
 * without anyone noticing.
 */
final class Catalog
{
    /** Order of the groups on the page (the third element of Tools::LIST). */
    public const GROUPS = ['Contenuti', 'Contatto', 'Media', 'Gestione'];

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

    /** One line for the tile; the full description is description(). */
    public static function short(string $key): string
    {
        return match ($key) {
            'duplicate' => PanelText::t('Copia una pagina in bozza con un clic, anche da Claude.'),
            'maintenance' => PanelText::t('Pagina "torniamo presto" per i visitatori, tu vedi il sito.'),
            'contact' => PanelText::t('Pulsanti fissi per WhatsApp, telefono ed email, con orari.'),
            'notice' => PanelText::t('Avviso in cima o in una finestra, con date di inizio e fine.'),
            'toc' => PanelText::t('Indice cliccabile dei titoli della pagina.'),
            'gallery' => PanelText::t('Griglia di immagini che si aprono a schermo intero.'),
            'slider' => PanelText::t('Elementi che scorrono uno alla volta, con frecce e punti.'),
            'embeds' => PanelText::t('YouTube, Vimeo e Google Maps solo dopo un clic o il consenso.'),
            'search' => PanelText::t('Campo di ricerca con i risultati mentre si scrive.'),
            'protected' => PanelText::t('Una password per pagina, valida 30 giorni.'),
            'links' => PanelText::t('Controlla i link ogni settimana e ti scrive se trova errori.'),
            'reviews' => PanelText::t('Voto e recensioni Google della tua attività.'),
            'languages' => PanelText::t('Lingue del sito, selettore e testi tradotti.'),
            'stats' => PanelText::t('Visite e provenienza senza cookie né indirizzi IP.'),
            default => '',
        };
    }

    /** The tool's name in the panel's language (Tools::LIST holds the Italian, the same as these texts). */
    public static function name(string $key): string
    {
        return match ($key) {
            'duplicate' => PanelText::t('Duplica pagina'),
            'maintenance' => PanelText::t('Modalità manutenzione'),
            'contact' => PanelText::t('Pulsante WhatsApp / chiamata'),
            'notice' => PanelText::t('Barra avvisi / popup'),
            'toc' => PanelText::t('Indice dei contenuti'),
            'gallery' => PanelText::t('Galleria con lightbox'),
            'slider' => PanelText::t('Slider / carosello'),
            'embeds' => PanelText::t('Video e mappe con consenso'),
            'search' => PanelText::t('Ricerca nel sito'),
            'protected' => PanelText::t('Pagine protette'),
            'links' => PanelText::t('Controllo link rotti'),
            'reviews' => PanelText::t('Recensioni Google'),
            'languages' => PanelText::t('Multilingua'),
            'stats' => PanelText::t('Statistiche senza cookie'),
            default => Tools::LIST[$key][0] ?? $key,
        };
    }

    /** What the tool does, for its own page, in the panel's language (the Italian is the one in Tools::LIST). */
    public static function description(string $key): string
    {
        return match ($key) {
            'duplicate' => PanelText::t('Un pulsante "Duplica" nell\'elenco delle pagine e nell\'editor: crea una copia in bozza, con contenuto, stile, codice e SEO. Anche Claude può duplicare una pagina via MCP.'),
            'maintenance' => PanelText::t('I visitatori vedono una pagina "torniamo presto" (risposta 503, che i motori di ricerca capiscono come temporanea); chi è entrato nel pannello vede il sito normale.'),
            'contact' => PanelText::t('Pulsanti fissi in un angolo per scrivere su WhatsApp, telefonare o mandare un\'email, con gli orari in cui mostrarli. Nessuno script esterno, nessun consenso necessario.'),
            'notice' => PanelText::t('Un avviso in cima alle pagine o in una finestra (es. "chiusi per ferie", una promozione), con date di inizio e fine; il visitatore può chiuderlo.'),
            'toc' => PanelText::t('Con il tag <!--strumento:indice--> nella pagina compare l\'indice cliccabile dei suoi titoli (H2, e volendo H3).'),
            'gallery' => PanelText::t('Le immagini dentro un contenitore con data-aktora-galleria diventano una griglia; un clic le apre a schermo intero, con frecce, tastiera e scorrimento col dito.'),
            'slider' => PanelText::t('Gli elementi dentro un contenitore con data-aktora-slider scorrono uno alla volta, con frecce, punti e scorrimento automatico facoltativo.'),
            'embeds' => PanelText::t('I video di YouTube e Vimeo e le mappe di Google Maps incorporati nelle pagine si caricano solo dopo un clic (o il consenso al marketing): prima nessuna richiesta a quei servizi.'),
            'search' => PanelText::t('Con il tag <!--strumento:ricerca--> compare un campo di ricerca: mentre si scrive mostra i primi risultati, con Invio apre la pagina /cerca con tutti i risultati.'),
            'protected' => PanelText::t('Una password per pagina, da dare a chi deve leggerla: chi la inserisce vede la pagina per 30 giorni. Le pagine protette non finiscono in cache, sitemap, ricerca, elenchi e feed.'),
            'links' => PanelText::t('Controlla i link di pagine e frammenti (verso il sito e verso altri siti) quando vuoi e da solo ogni settimana; ti scrive se trova link rotti nuovi.'),
            'reviews' => PanelText::t('Con il tag <!--strumento:recensioni--> mostra il voto e le recensioni Google della tua attività (carosello, griglia, elenco o badge), aggiornati ogni giorno dal sito.'),
            'languages' => PanelText::t('Lingue del sito con la loro home, selettore di lingua (<!--strumento:lingue-->), frammenti e moduli per lingua, testi per il visitatore tradotti e modificabili.'),
            'stats' => PanelText::t('Visite, visitatori, pagine più viste, provenienza, dispositivi e durata delle visite, senza cookie e senza salvare indirizzi IP: non serve il banner per il consenso.'),
            default => Tools::LIST[$key][1] ?? '',
        };
    }

    /** A group's name in the panel's language (the Italian of GROUPS stays the key, e.g. in data-group). */
    public static function group(string $group): string
    {
        return match ($group) {
            'Contenuti' => PanelText::t('Contenuti'),
            'Contatto' => PanelText::t('Contatto'),
            'Media' => PanelText::t('Media'),
            'Gestione' => PanelText::t('Gestione'),
            default => $group,
        };
    }

    /**
     * Every tool, grouped and with the ones that are on first in each group.
     * @return list<array{name: string, label: string, tools: list<array{key: string, name: string, short: string, icon: string, on: bool, status: string, tone: string}>}>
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
                [$status, $tone] = $on ? $this->status($key) : [PanelText::t('Spento'), 'off'];
                $list[] = ['key' => $key, 'name' => self::name($key), 'short' => self::short($key), 'icon' => self::ICONS[$key], 'on' => $on, 'status' => $status, 'tone' => $tone];
            }
            usort($list, static fn(array $a, array $b): int => (int)$b['on'] <=> (int)$a['on']);
            $out[] = ['name' => $group, 'label' => self::group($group), 'tools' => $list];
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
                return $tools->maintenanceActive() ? [PanelText::t('Sito chiuso ai visitatori'), 'warn'] : [PanelText::t('Fine passata: sito visibile'), 'ok'];
            case 'contact':
                $channels = array_keys(array_filter(['WhatsApp' => $c['whatsapp'] ?? '', PanelText::t('telefono') => $c['phone'] ?? '', PanelText::t('email') => $c['email'] ?? ''], static fn($v): bool => $v !== ''));
                return $channels === [] ? [PanelText::t('Manca un numero o un\'email'), 'warn'] : [ucfirst(implode(', ', $channels)), 'ok'];
            case 'notice':
                return ($c['text'] ?? '') === '' ? [PanelText::t('Manca il testo dell\'avviso'), 'warn'] : [($c['mode'] ?? '') === 'popup' ? PanelText::t('Popup attivo') : PanelText::t('Barra attiva'), 'ok'];
            case 'reviews':
                if (!$tools->ready('reviews')) {
                    return [PanelText::t('Mancano la chiave o l\'attività'), 'warn'];
                }
                $data = $this->app->reviews()->data($this->app->languages()->main());
                return $data === null ? [PanelText::t('In attesa dei dati da Google'), 'warn']
                    : [PanelText::t('{rating} su 5 · {n} recensioni', ['rating' => PanelText::number((float)$data['rating'], 1), 'n' => PanelText::number((int)$data['count'])]), 'ok'];
            case 'embeds':
                $names = [];
                foreach (Tools::PROVIDERS as $p => [$label]) {
                    if (!empty($c[$p])) {
                        $names[] = $label;
                    }
                }
                return $names === [] ? [PanelText::t('Nessun servizio scelto'), 'warn'] : [implode(', ', $names), 'ok'];
            case 'protected':
                $n = count($this->app->pageAccess()->protectedSlugs());
                return [$n === 0 ? PanelText::t('Nessuna pagina protetta') : ($n === 1 ? PanelText::t('1 pagina protetta') : PanelText::t('{n} pagine protette', ['n' => $n])), 'ok'];
            case 'links':
                $broken = $this->app->linkChecker()->counts()['broken'];
                if ($this->app->linkChecker()->state()['finished_at'] === null) {
                    return [PanelText::t('Nessun controllo ancora'), 'ok'];
                }
                return $broken === 0 ? [PanelText::t('Nessun link rotto'), 'ok'] : [($broken === 1 ? PanelText::t('1 link rotto') : PanelText::t('{n} link rotti', ['n' => $broken])), 'warn'];
            case 'stats':
                $views = (int)$this->app->db()->value('SELECT COALESCE(SUM(visits), 0) FROM {stats_days} WHERE day >= ?', [$this->app->stats()->daysAgo(6)]);
                return [$views === 1 ? PanelText::t('1 visita negli ultimi 7 giorni') : PanelText::t('{n} visite negli ultimi 7 giorni', ['n' => $views]), 'ok'];
            case 'duplicate':
                return [PanelText::t('Pulsante "Duplica" nelle pagine'), 'ok'];
        }
        if ($key === 'languages') {
            $names = $this->app->languages()->names();
            if (count($names) < 2) {
                return [PanelText::t('Solo la lingua principale'), 'warn'];
            }
        }
        if (isset(self::MARKERS[$key])) {
            return $this->usage(self::MARKERS[$key], $key);
        }
        return [PanelText::t('Acceso'), 'ok'];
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
            return [$key === 'languages' ? PanelText::t('Selettore non ancora nel sito') : PanelText::t('Non ancora usato nelle pagine'), 'warn'];
        }
        $parts = [];
        if ($snippets !== []) {
            $names = implode(', ', array_map(static fn(array $r): string => (string)$r['name'], $snippets));
            $parts[] = count($snippets) === 1 ? PanelText::t('Nel frammento {name}', ['name' => $names]) : PanelText::t('Nei frammenti {names}', ['names' => $names]);
        }
        if ($pages > 0) {
            $parts[] = $pages === 1 ? PanelText::t('1 pagina') : PanelText::t('{n} pagine', ['n' => $pages]);
        }
        return [implode(' · ', $parts), 'ok'];
    }
}
