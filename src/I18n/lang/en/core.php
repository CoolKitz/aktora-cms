<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

// English of the panel: Italian text => English. One file per area of the panel; see Aktora\I18n\PanelText.
return [
    // Menu and frame of the panel (templates/admin/layout.php)
    'Dashboard' => 'Dashboard',
    'dashboard' => 'dashboard',
    'Contenuti' => 'Content',
    'Pagine' => 'Pages',
    'Media' => 'Media',
    'Moduli' => 'Forms',
    'Frammenti' => 'Fragments',
    'Aspetto e funzioni' => 'Look and features',
    'Stile del sito' => 'Site style',
    'Strumenti' => 'Tools',
    'Plugin' => 'Plugins',
    'Visibilità' => 'Visibility',
    'Statistiche' => 'Statistics',
    'Link rotti' => 'Broken links',
    'SEO e condivisione' => 'SEO and sharing',
    'Redirect' => 'Redirects',
    'Monitoraggio e pixel' => 'Tracking and pixels',
    'Crawler e AI' => 'Crawlers and AI',
    'Persone e sicurezza' => 'People and security',
    'Utenti' => 'Users',
    'Accesso AI' => 'AI access',
    'Privacy' => 'Privacy',
    'Sicurezza del sito' => 'Site security',
    'Audit log' => 'Audit log',
    'Sistema' => 'System',
    'Impostazioni' => 'Settings',
    'Cache' => 'Cache',
    'Backup' => 'Backups',
    'Aggiornamenti' => 'Updates',
    'Siti collegati' => 'Connected sites',
    'C\'è un aggiornamento da fare' => 'There is an update to install',
    'Menu' => 'Menu',
    'Menu del pannello' => 'Panel menu',
    'Altre voci del menu' => 'More menu items',
    'Esci' => 'Sign out',
    'Vedi sito' => 'View site',
    'Il sito risponde da {to}, ma il suo indirizzo è {from}. Se lo hai spostato, {a}avvia il cambio di dominio{/a}.' => 'The site answers at {to}, but its address is {from}. If you moved it, {a}start the domain change{/a}.',

    // Roles (Aktora\Users\Roles)
    'Amministratore' => 'Administrator',
    'Editor' => 'Editor',
    'Autore' => 'Author',
    'Visualizzatore' => 'Viewer',

    // Dates (Aktora\Core\SiteTime)
    'oggi {time}' => 'today {time}',
    'ieri {time}' => 'yesterday {time}',

    // Look of the panel (Aktora\Core\PanelTheme)
    'Vetro' => 'Glass',
    'Lavanda' => 'Lavender',
    'Automatico' => 'Automatic',
    'Chiaro' => 'Light',
    'Scuro' => 'Dark',

    // Language of the panel (profile, settings)
    'Lingua del pannello' => 'Panel language',
    'Lingua' => 'Language',
    'Come il sito ({lang})' => 'Same as the site ({lang})',
    'Vale solo per te: pannello, email e PDF che ricevi. Il sito pubblico non cambia.' => 'Only for you: the panel, and the emails and PDFs you receive. The public site does not change.',
    'Per chi non ha scelto una lingua nel proprio profilo, per le pagine di accesso e per le email agli indirizzi che non sono utenti. Il sito pubblico non cambia: le sue lingue sono in Strumenti → Multilingua.' => 'For those who have not chosen a language in their profile, for the sign-in pages and for emails to addresses that are not users. The public site does not change: its languages are in Tools → Multilingual.',
    'Lingua del pannello salvata.' => 'Panel language saved.',
    'Accesso richiesto.' => 'Sign-in required.',
    'Scelta non valida.' => 'Invalid choice.',
    'Salva' => 'Save',

    // Names of downloaded files (StatsController, ImportController)
    'statistiche-{from}-{to}' => 'statistics-{from}-{to}',
    'rapporto-migrazione-{host}' => 'migration-report-{host}',

    // Live preview notices (Aktora\Http\LivePreview)
    'Il campo {field} è troppo grande per l\'anteprima (come per il salvataggio, al massimo 2 MB).' => 'The field {field} is too large for the preview (as for saving, at most 2 MB).',
    'Troppe anteprime in un minuto: aspetta qualche secondo e premi "Aggiorna".' => 'Too many previews in a minute: wait a few seconds and press "Update".',
    // 0.63: skip link
    'Vai al contenuto' => 'Skip to content',
];
