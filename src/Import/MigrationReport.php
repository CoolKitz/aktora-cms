<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Import;

use Aktora\Core\App;
use Aktora\I18n\PanelText;
use Aktora\Pages\HtmlScan;
use Aktora\Security\PublicCsp;

/**
 * What a WordPress site does beyond its pages, for the migration report: the plugins and what replaces them in
 * Aktora, code from snippet plugins (read as text, never run), and what the public pages show of the theme's and
 * plugins' PHP (verification tags, tracking, structured data, custom CSS and scripts). Everything here is data from
 * another site: the panel only ever prints it escaped.
 */
final class MigrationReport
{
    public const SAMPLE_PAGES = 6;
    public const MAX_SCRIPTS = 20;
    public const MAX_CODE = 100_000;
    private const MAX_LIST = 50;

    /**
     * Plugin folder => [what it does, what to use in Aktora, panel page (null: nothing to open)].
     * @var array<string, array{0: string, 1: string, 2: ?string}>
     */
    private const PLUGINS = [
        'wordpress-seo' => ['SEO', ('SEO e condivisione, controllo delle pagine e sitemap sono già in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/seo'],
        'seo-by-rank-math' => ['SEO', ('SEO e condivisione, controllo delle pagine e sitemap sono già in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/seo'],
        'all-in-one-seo-pack' => ['SEO', ('SEO e condivisione, controllo delle pagine e sitemap sono già in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/seo'],
        'autodescription' => ['SEO', ('SEO e condivisione, controllo delle pagine e sitemap sono già in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/seo'],
        'wp-seopress' => ['SEO', ('SEO e condivisione, controllo delle pagine e sitemap sono già in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/seo'],
        'contact-form-7' => ['Moduli', 'Ricrea i moduli in Moduli (con Turnstile contro lo spam).', '/admin/forms'],
        'wpforms-lite' => ['Moduli', 'Ricrea i moduli in Moduli (con Turnstile contro lo spam).', '/admin/forms'],
        'wpforms' => ['Moduli', 'Ricrea i moduli in Moduli (con Turnstile contro lo spam).', '/admin/forms'],
        'ninja-forms' => ['Moduli', 'Ricrea i moduli in Moduli (con Turnstile contro lo spam).', '/admin/forms'],
        'gravityforms' => ['Moduli', 'Ricrea i moduli in Moduli (con Turnstile contro lo spam).', '/admin/forms'],
        'formidable' => ['Moduli', 'Ricrea i moduli in Moduli (con Turnstile contro lo spam).', '/admin/forms'],
        'fluentform' => ['Moduli', 'Ricrea i moduli in Moduli (con Turnstile contro lo spam).', '/admin/forms'],
        'google-site-kit' => ['Statistiche e tag di Google', 'Inserisci gli ID in Monitoraggio e pixel.', '/admin/tracking'],
        'google-analytics-for-wordpress' => ['Google Analytics', 'Inserisci l\'ID in Monitoraggio e pixel.', '/admin/tracking'],
        'ga-google-analytics' => ['Google Analytics', 'Inserisci l\'ID in Monitoraggio e pixel.', '/admin/tracking'],
        'duracelltomi-google-tag-manager' => ['Google Tag Manager', 'Inserisci l\'ID in Monitoraggio e pixel.', '/admin/tracking'],
        'pixelyoursite' => ['Pixel di marketing', 'Inserisci gli ID in Monitoraggio e pixel.', '/admin/tracking'],
        'official-facebook-pixel' => ['Meta Pixel', 'Inserisci l\'ID in Monitoraggio e pixel.', '/admin/tracking'],
        'insert-headers-and-footers' => ['Codice nell\'intestazione e nel footer (WPCode)', 'Il codice che aggiunge alle pagine è nell\'analisi qui sotto: va in Monitoraggio e pixel o in un frammento.', '/admin/tracking'],
        'header-footer-code-manager' => ['Codice nell\'intestazione e nel footer', 'Il codice che aggiunge alle pagine è nell\'analisi qui sotto: va in Monitoraggio e pixel o in un frammento.', '/admin/tracking'],
        'complianz-gdpr' => ['Banner dei cookie', (\Aktora\Core\Brand::NAME . ' ha il suo banner del consenso (o iubenda) in Monitoraggio e pixel.'), '/admin/tracking'],
        'cookie-law-info' => ['Banner dei cookie', (\Aktora\Core\Brand::NAME . ' ha il suo banner del consenso (o iubenda) in Monitoraggio e pixel.'), '/admin/tracking'],
        'iubenda-cookie-law-solution' => ['iubenda', 'Collega iubenda in Monitoraggio e pixel.', '/admin/tracking'],
        'cookie-notice' => ['Banner dei cookie', (\Aktora\Core\Brand::NAME . ' ha il suo banner del consenso (o iubenda) in Monitoraggio e pixel.'), '/admin/tracking'],
        'gdpr-cookie-compliance' => ['Banner dei cookie', (\Aktora\Core\Brand::NAME . ' ha il suo banner del consenso (o iubenda) in Monitoraggio e pixel.'), '/admin/tracking'],
        'cookiebot' => ['Banner dei cookie', (\Aktora\Core\Brand::NAME . ' ha il suo banner del consenso (o iubenda) in Monitoraggio e pixel.'), '/admin/tracking'],
        'wp-rocket' => ['Cache', ('Non serve: la cache delle pagine è in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/cache'],
        'w3-total-cache' => ['Cache', ('Non serve: la cache delle pagine è in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/cache'],
        'wp-super-cache' => ['Cache', ('Non serve: la cache delle pagine è in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/cache'],
        'litespeed-cache' => ['Cache', ('Non serve: la cache delle pagine è in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/cache'],
        'wp-fastest-cache' => ['Cache', ('Non serve: la cache delle pagine è in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/cache'],
        'autoptimize' => ['Ottimizzazione', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' non carica file in più e mette in cache le pagine.'), '/admin/cache'],
        'sg-cachepress' => ['Cache', ('Non serve: la cache delle pagine è in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/cache'],
        'wp-optimize' => ['Cache e pulizia', ('Non serve: cache e pulizia del database sono in ' . \Aktora\Core\Brand::NAME . '.'), '/admin/cache'],
        'wordfence' => ['Sicurezza', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' ha passkey e due fattori, limiti ai tentativi di accesso e la CSP del sito.'), '/admin/security'],
        'better-wp-security' => ['Sicurezza', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' ha passkey e due fattori, limiti ai tentativi di accesso e la CSP del sito.'), '/admin/security'],
        'all-in-one-wp-security-and-firewall' => ['Sicurezza', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' ha passkey e due fattori, limiti ai tentativi di accesso e la CSP del sito.'), '/admin/security'],
        'sucuri-scanner' => ['Sicurezza', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' ha passkey e due fattori, limiti ai tentativi di accesso e la CSP del sito.'), '/admin/security'],
        'limit-login-attempts-reloaded' => ['Limite ai tentativi di accesso', ('Non serve: è già in ' . \Aktora\Core\Brand::NAME . '.'), null],
        'wp-2fa' => ['Accesso in due passaggi', ('Non serve: passkey e codice a due fattori sono già in ' . \Aktora\Core\Brand::NAME . '.'), null],
        'two-factor' => ['Accesso in due passaggi', ('Non serve: passkey e codice a due fattori sono già in ' . \Aktora\Core\Brand::NAME . '.'), null],
        'really-simple-ssl' => ['https', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' lavora in https.'), null],
        'updraftplus' => ['Backup', ('Usa i backup di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/backups'],
        'backwpup' => ['Backup', ('Usa i backup di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/backups'],
        'duplicator' => ['Backup e migrazione', ('Usa i backup di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/backups'],
        'all-in-one-wp-migration' => ['Backup e migrazione', ('Usa i backup di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/backups'],
        'redirection' => ['Redirect', 'I suoi redirect sono qui sotto, da importare in Redirect.', '/admin/redirects'],
        'safe-redirect-manager' => ['Redirect', 'Ricrea i redirect in Redirect (anche da file CSV).', '/admin/redirects'],
        '301-redirects' => ['Redirect', 'Ricrea i redirect in Redirect (anche da file CSV).', '/admin/redirects'],
        'wp-smushit' => ['Ottimizzazione delle immagini', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' ottimizza le immagini a ogni caricamento.'), '/admin/media'],
        'ewww-image-optimizer' => ['Ottimizzazione delle immagini', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' ottimizza le immagini a ogni caricamento.'), '/admin/media'],
        'shortpixel-image-optimiser' => ['Ottimizzazione delle immagini', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' ottimizza le immagini a ogni caricamento.'), '/admin/media'],
        'imagify' => ['Ottimizzazione delle immagini', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' ottimizza le immagini a ogni caricamento.'), '/admin/media'],
        'webp-converter-for-media' => ['Immagini WebP', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' crea da solo le copie ridotte delle immagini.'), '/admin/media'],
        'regenerate-thumbnails' => ['Miniature', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' crea da solo le copie ridotte delle immagini.'), null],
        'sitepress-multilingual-cms' => ['Multilingua (WPML)', 'Usa lo strumento Lingue: le traduzioni vanno ricreate come pagine collegate.', '/admin/tools/languages'],
        'polylang' => ['Multilingua', 'Usa lo strumento Lingue: le traduzioni vanno ricreate come pagine collegate.', '/admin/tools/languages'],
        'translatepress-multilingual' => ['Multilingua', 'Usa lo strumento Lingue: le traduzioni vanno ricreate come pagine collegate.', '/admin/tools/languages'],
        'broken-link-checker' => ['Controllo dei link', 'Attiva lo strumento Controllo dei link.', '/admin/tools/links'],
        'wp-maintenance-mode' => ['Manutenzione', 'Usa lo strumento Manutenzione.', '/admin/tools/maintenance'],
        'coming-soon' => ['Manutenzione', 'Usa lo strumento Manutenzione.', '/admin/tools/maintenance'],
        'maintenance' => ['Manutenzione', 'Usa lo strumento Manutenzione.', '/admin/tools/maintenance'],
        'easy-table-of-contents' => ['Indice dei contenuti', 'Usa lo strumento Indice.', '/admin/tools/toc'],
        'table-of-contents-plus' => ['Indice dei contenuti', 'Usa lo strumento Indice.', '/admin/tools/toc'],
        'luckywp-table-of-contents' => ['Indice dei contenuti', 'Usa lo strumento Indice.', '/admin/tools/toc'],
        'password-protected' => ['Pagine protette', 'Usa lo strumento Pagine protette.', '/admin/tools/protected'],
        'duplicate-post' => ['Duplica pagine', 'Usa lo strumento Duplica.', '/admin/tools/duplicate'],
        'duplicate-page' => ['Duplica pagine', 'Usa lo strumento Duplica.', '/admin/tools/duplicate'],
        'widget-google-reviews' => ['Recensioni Google', 'Usa lo strumento Recensioni Google.', '/admin/tools/reviews'],
        'wp-reviews-plugin-for-google' => ['Recensioni Google', 'Usa lo strumento Recensioni Google.', '/admin/tools/reviews'],
        'embedpress' => ['Video e mappe incorporati', 'Usa lo strumento Video e mappe.', '/admin/tools/embeds'],
        'wp-google-maps' => ['Mappe', 'Usa lo strumento Video e mappe.', '/admin/tools/embeds'],
        'wp-statistics' => ['Statistiche', ('Usa le statistiche senza cookie di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/stats'],
        'koko-analytics' => ['Statistiche', ('Usa le statistiche senza cookie di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/stats'],
        'independent-analytics' => ['Statistiche', ('Usa le statistiche senza cookie di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/stats'],
        'wp-mail-smtp' => ['Invio delle email', ('Imposta l\'SMTP nelle Impostazioni di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/settings'],
        'post-smtp' => ['Invio delle email', ('Imposta l\'SMTP nelle Impostazioni di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/settings'],
        'easy-wp-smtp' => ['Invio delle email', ('Imposta l\'SMTP nelle Impostazioni di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/settings'],
        'simple-custom-css' => ['CSS personalizzato', 'Porta il CSS in Stile del sito o in un frammento.', '/admin/style'],
        'custom-css-js' => ['CSS e JS personalizzati', 'Porta il codice in Stile del sito o in un frammento.', '/admin/style'],
        'code-snippets' => ['Snippet di codice', 'Gli snippet letti sono nella sezione "Codice personalizzato", qui sotto.', null],
        'insert-php-code-snippet' => ['Snippet di codice', ('Il PHP non gira in ' . \Aktora\Core\Brand::NAME . ': guarda cosa aggiunge alle pagine nell\'analisi qui sotto.'), null],
        'akismet' => ['Antispam dei commenti', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' non ha commenti e protegge i moduli con Turnstile.'), null],
        'antispam-bee' => ['Antispam dei commenti', ('Non serve: ' . \Aktora\Core\Brand::NAME . ' non ha commenti e protegge i moduli con Turnstile.'), null],
        'classic-editor' => ['Editor classico', 'Non serve.', null],
        'gutenberg' => ['Editor a blocchi', ('Non serve: in ' . \Aktora\Core\Brand::NAME . ' le pagine sono HTML.'), null],
        'elementor' => ['Costruttore di pagine', ('Nessun equivalente (scelta di ' . \Aktora\Core\Brand::NAME . '): le pagine arrivano come HTML, con lo stile da rivedere.'), null],
        'elementor-pro' => ['Costruttore di pagine', ('Nessun equivalente (scelta di ' . \Aktora\Core\Brand::NAME . '): le pagine arrivano come HTML, con lo stile da rivedere.'), null],
        'beaver-builder-lite-version' => ['Costruttore di pagine', ('Nessun equivalente (scelta di ' . \Aktora\Core\Brand::NAME . '): le pagine arrivano come HTML, con lo stile da rivedere.'), null],
        'js_composer' => ['Costruttore di pagine (WPBakery)', 'Nessun equivalente: gli shortcode di WPBakery restano come testo e vanno rifatti in HTML.', null],
        'siteorigin-panels' => ['Costruttore di pagine', ('Nessun equivalente (scelta di ' . \Aktora\Core\Brand::NAME . '): le pagine arrivano come HTML, con lo stile da rivedere.'), null],
        'brizy' => ['Costruttore di pagine', ('Nessun equivalente (scelta di ' . \Aktora\Core\Brand::NAME . '): le pagine arrivano come HTML, con lo stile da rivedere.'), null],
        'woocommerce' => ['Negozio', ('Nessun equivalente: ' . \Aktora\Core\Brand::NAME . ' non fa commercio elettronico.'), null],
        'easy-digital-downloads' => ['Negozio', ('Nessun equivalente: ' . \Aktora\Core\Brand::NAME . ' non fa commercio elettronico.'), null],
        'advanced-custom-fields' => ['Campi personalizzati', ('Nessun equivalente (scelta di ' . \Aktora\Core\Brand::NAME . '): i contenuti vanno nell\'HTML delle pagine.'), null],
        'custom-post-type-ui' => ['Tipi di contenuto personalizzati', ('Nessun equivalente (scelta di ' . \Aktora\Core\Brand::NAME . '): i contenuti diventano pagine.'), null],
        'mailchimp-for-wp' => ['Iscrizione alla newsletter', ('Nessun equivalente diretto: usa un modulo di ' . \Aktora\Core\Brand::NAME . ' o il codice di iscrizione di Mailchimp in un frammento.'), '/admin/forms'],
        'instagram-feed' => ['Feed di Instagram', 'Nessun equivalente.', null],
        'backup-backup' => ['Backup e migrazione', ('Usa i backup di ' . \Aktora\Core\Brand::NAME . '.'), '/admin/backups'],
        'copy-delete-posts' => ['Duplica pagine', 'Usa lo strumento Duplica.', '/admin/tools/duplicate'],
        'pop-up-pop-up' => ['Finestre a comparsa', 'Usa lo strumento Avviso (in cima alla pagina o in una finestra).', '/admin/tools/notice'],
        'popup-maker' => ['Finestre a comparsa', 'Usa lo strumento Avviso (in cima alla pagina o in una finestra).', '/admin/tools/notice'],
        'redirect-redirection' => ['Redirect', 'Ricrea i redirect in Redirect (anche da file CSV).', '/admin/redirects'],
        'wp-whatsapp-chat' => ['Pulsante WhatsApp', 'Usa lo strumento Contatti rapidi.', '/admin/tools/contact'],
        'click-to-chat-for-whatsapp' => ['Pulsante WhatsApp', 'Usa lo strumento Contatti rapidi.', '/admin/tools/contact'],
        'jetpack' => ['Jetpack (statistiche, immagini, sicurezza…)', ('Statistiche, ottimizzazione delle immagini e sicurezza sono già in ' . \Aktora\Core\Brand::NAME . '; le altre funzioni vanno valutate.'), null],
    ];

    /** Tags that prove a site to a search engine or a social network. */
    private const VERIFICATION = [
        'google-site-verification' => 'Google Search Console', 'msvalidate.01' => 'Bing Webmaster Tools', 'yandex-verification' => 'Yandex',
        'p:domain_verify' => 'Pinterest', 'facebook-domain-verification' => 'Meta (Facebook)', 'ahrefs-site-verification' => 'Ahrefs',
        'norton-safeweb-site-verification' => 'Norton Safe Web', 'baidu-site-verification' => 'Baidu',
    ];

    /** service => [label, pattern with the id in group 1, what to do in Aktora] */
    private const TRACKERS = [
        'ga4' => ['Google Analytics 4', '/\b(G-[A-Z0-9]{4,15})\b/', 'aktora'],
        'gtm' => ['Google Tag Manager', '/\b(GTM-[A-Z0-9]{4,12})\b/', 'aktora'],
        'ua' => ['Universal Analytics', '/\b(UA-\d{4,10}-\d{1,4})\b/', 'Universal Analytics non raccoglie più dati dal 2023: non serve riportarlo.'],
        'meta' => ['Meta Pixel', '/fbq\(\s*[\'"]init[\'"]\s*,\s*[\'"](\d{6,20})[\'"]/', 'aktora'],
        'linkedin' => ['LinkedIn Insight Tag', '/_linkedin_partner_id\s*=\s*[\'"]?(\d{3,12})/', 'aktora'],
        'clarity' => ['Microsoft Clarity', '/clarity(?:\.ms\/tag\/|[\'"]\s*,\s*[\'"]script[\'"]\s*,\s*[\'"])([a-z0-9]{6,16})/', 'aktora'],
        'hotjar' => ['Hotjar', '/hjid\s*:\s*(\d{4,12})/', 'Nessun servizio già pronto: incolla il suo codice come codice personalizzato in Monitoraggio e pixel.'],
        'tiktok' => ['TikTok Pixel', '/ttq\.load\(\s*[\'"]([A-Z0-9]{10,30})[\'"]/', 'Nessun servizio già pronto: incolla il suo codice come codice personalizzato in Monitoraggio e pixel.'],
        'adsense' => ['Google AdSense', '/\b(ca-pub-\d{10,20})\b/', 'Incolla il suo codice come codice personalizzato in Monitoraggio e pixel.'],
    ];

    /** Inline scripts WordPress and its usual plugins print by themselves: never somebody's own code. */
    private const KNOWN_SCRIPT = '/_wpemojiSettings|wp\.i18n\.setLocaleData|wpApiSettings|document\.documentElement\.className|wp-includes|gtag\(|fbq\(|_linkedin_partner_id|clarity|hjid|ttq\.|dataLayer|googletagmanager|elementorFrontendConfig|var\s+wpcf7\s*=|_iub\b|Cookiebot|complianz|cmplz|wc_add_to_cart|wp\.apiFetch|lazySizes|\/\*\s*<!\[CDATA\[\s*\*\/\s*var\s+[A-Za-z_$][\w$]*\s*=\s*\{/';

    /** Effects of PHP code that can be recognized from its text: pattern => what it means for the migration. */
    private const PHP_HINTS = [
        '/[\'"](wp_head|wp_footer|wp_body_open)[\'"]/' => ('Aggiunge codice alle pagine (intestazione o footer): l\'effetto, se si vede, è nell\'analisi delle pagine. In ' . \Aktora\Core\Brand::NAME . ' va nel campo head di una pagina, in un frammento o in Monitoraggio e pixel.'),
        '/[\'"](the_content|the_title|the_excerpt|widget_text)[\'"]/' => ('Cambia il testo delle pagine mentre vengono mostrate: in ' . \Aktora\Core\Brand::NAME . ' il contenuto è HTML fisso, la modifica va fatta a mano nelle pagine.'),
        '/\b(wp_redirect|wp_safe_redirect)\s*\(|[\'"]template_redirect[\'"]/' => 'Fa dei redirect: ricreali in Redirect.',
        '/\badd_shortcode\s*\(/' => ('Crea uno shortcode: nelle pagine importate resta come testo e va sostituito con HTML, un frammento o uno strumento di ' . \Aktora\Core\Brand::NAME . '.'),
        '/\bwp_(enqueue|register)_(script|style)\s*\(/' => 'Carica file CSS o JavaScript: portali in Stile del sito o in un frammento.',
        '/[\'"](document_title_parts|document_title_separator|pre_get_document_title|wp_title)[\'"]|wpseo_|rank_math\//' => ('Cambia titoli o dati SEO: in ' . \Aktora\Core\Brand::NAME . ' si impostano per pagina e in SEO e condivisione.'),
        '/\bregister_(post_type|taxonomy)\s*\(/' => ('Crea tipi di contenuto o tassonomie: ' . \Aktora\Core\Brand::NAME . ' non li ha (scelta di progetto), i contenuti diventano pagine.'),
        '/\bwp_mail\s*\(|[\'"](phpmailer_init|wp_mail_from(_name)?)[\'"]/' => ('Cambia o invia email: in ' . \Aktora\Core\Brand::NAME . ' le email si configurano in Impostazioni (SMTP) e nei Moduli.'),
        '/[\'"](login_[a-z_]+|wp_login|authenticate|login_enqueue_scripts)[\'"]/' => ('Cambia l\'accesso a WordPress: non serve in ' . \Aktora\Core\Brand::NAME . '.'),
        '/[\'"](admin_[a-z_]+|wp_dashboard_setup|show_admin_bar)[\'"]|\bshow_admin_bar\s*\(/' => ('Agisce sul pannello di WordPress: non serve in ' . \Aktora\Core\Brand::NAME . '.'),
        '/[\'"](upload_mimes|wp_handle_upload[a-z_]*|sanitize_file_name)[\'"]/' => ('Cambia i file che si possono caricare: in ' . \Aktora\Core\Brand::NAME . ' lo decide Media.'),
        '/[\'"](rest_[a-z_]+|xmlrpc_[a-z_]+)[\'"]/' => ('Cambia l\'API di WordPress o XML-RPC: non serve in ' . \Aktora\Core\Brand::NAME . '.'),
        '/[\'"](body_class|post_class)[\'"]/' => 'Aggiunge classi CSS alle pagine: se il CSS le usa, aggiungile a mano nell\'HTML.',
        '/\bregister_nav_menus?\s*\(|[\'"]wp_nav_menu_items[\'"]/' => ('Cambia i menu: in ' . \Aktora\Core\Brand::NAME . ' il menu è un frammento.'),
        '/\bwp_schedule_(single_)?event\s*\(/' => ('Pianifica lavori automatici: nessun equivalente in ' . \Aktora\Core\Brand::NAME . '.'),
        '/\bremove_action\s*\(|\badd_theme_support\s*\(/' => ('Toglie o cambia funzioni di WordPress: in ' . \Aktora\Core\Brand::NAME . ' di solito non serve.'),
        '/woocommerce|\bwc_[a-z_]+\s*\(/' => ('Riguarda WooCommerce: ' . \Aktora\Core\Brand::NAME . ' non fa commercio elettronico.'),
    ];

    /** What the API and the sample of pages cannot show, whatever is found. */
    public const INVISIBLE = [
        'Il codice PHP del tema (functions.php, tema figlio) e dei plugin che non lo espongono: si vedono solo i suoi effetti sulle pagine analizzate.',
        'Quello che lavora senza lasciare segni nelle pagine: redirect fatti dal codice o dal file .htaccess, controlli d\'accesso, lavori pianificati, email automatiche.',
        ('Le pagine non analizzate: ' . \Aktora\Core\Brand::NAME . ' legge la home e un campione di pagine, quindi codice presente solo in altre pagine non compare qui.'),
    ];

    /** @return list<string> INVISIBLE in the language of the panel */
    public static function invisible(): array
    {
        $brand = ['brand' => \Aktora\Core\Brand::NAME];
        return [
            \Aktora\I18n\PanelText::t('Il codice PHP del tema (functions.php, tema figlio) e dei plugin che non lo espongono: si vedono solo i suoi effetti sulle pagine analizzate.'),
            \Aktora\I18n\PanelText::t('Quello che lavora senza lasciare segni nelle pagine: redirect fatti dal codice o dal file .htaccess, controlli d\'accesso, lavori pianificati, email automatiche.'),
            \Aktora\I18n\PanelText::t('Le pagine non analizzate: {brand} legge la home e un campione di pagine, quindi codice presente solo in altre pagine non compare qui.', $brand),
        ];
    }

    /** @return array{0: string, 1: string, 2: ?string} what the plugin does, what to use in Aktora, panel page */
    public static function plugin(string $folder): array
    {
        [$what, $aktora, $path] = self::PLUGINS[strtolower($folder)] ?? ['', 'Nessun equivalente noto: controlla cosa fa sul sito e se serve ancora.', null];
        return [self::say($what), self::say($aktora), $path];
    }

    /**
     * A text of the lists above (what a plugin does, what to use instead, what a piece of PHP does, what to do with
     * a tracker) in the language of the panel; the lists stay in Italian.
     */
    private static function say(string $it): string
    {
        $brand = ['brand' => \Aktora\Core\Brand::NAME];
        return match ($it) {
            'Accesso in due passaggi' => PanelText::t('Accesso in due passaggi'),
            'Antispam dei commenti' => PanelText::t('Antispam dei commenti'),
            'Backup e migrazione' => PanelText::t('Backup e migrazione'),
            'Banner dei cookie' => PanelText::t('Banner dei cookie'),
            'CSS e JS personalizzati' => PanelText::t('CSS e JS personalizzati'),
            'CSS personalizzato' => PanelText::t('CSS personalizzato'),
            'Cache e pulizia' => PanelText::t('Cache e pulizia'),
            'Campi personalizzati' => PanelText::t('Campi personalizzati'),
            'Codice nell\'intestazione e nel footer' => PanelText::t('Codice nell\'intestazione e nel footer'),
            'Codice nell\'intestazione e nel footer (WPCode)' => PanelText::t('Codice nell\'intestazione e nel footer (WPCode)'),
            'Controllo dei link' => PanelText::t('Controllo dei link'),
            'Costruttore di pagine' => PanelText::t('Costruttore di pagine'),
            'Costruttore di pagine (WPBakery)' => PanelText::t('Costruttore di pagine (WPBakery)'),
            'Duplica pagine' => PanelText::t('Duplica pagine'),
            'Editor a blocchi' => PanelText::t('Editor a blocchi'),
            'Editor classico' => PanelText::t('Editor classico'),
            'Feed di Instagram' => PanelText::t('Feed di Instagram'),
            'Finestre a comparsa' => PanelText::t('Finestre a comparsa'),
            'Immagini WebP' => PanelText::t('Immagini WebP'),
            'Indice dei contenuti' => PanelText::t('Indice dei contenuti'),
            'Invio delle email' => PanelText::t('Invio delle email'),
            'Iscrizione alla newsletter' => PanelText::t('Iscrizione alla newsletter'),
            'Jetpack (statistiche, immagini, sicurezza…)' => PanelText::t('Jetpack (statistiche, immagini, sicurezza…)'),
            'Limite ai tentativi di accesso' => PanelText::t('Limite ai tentativi di accesso'),
            'Manutenzione' => PanelText::t('Manutenzione'),
            'Mappe' => PanelText::t('Mappe'),
            'Miniature' => PanelText::t('Miniature'),
            'Moduli' => PanelText::t('Moduli'),
            'Multilingua' => PanelText::t('Multilingua'),
            'Multilingua (WPML)' => PanelText::t('Multilingua (WPML)'),
            'Negozio' => PanelText::t('Negozio'),
            'Ottimizzazione' => PanelText::t('Ottimizzazione'),
            'Ottimizzazione delle immagini' => PanelText::t('Ottimizzazione delle immagini'),
            'Pagine protette' => PanelText::t('Pagine protette'),
            'Pixel di marketing' => PanelText::t('Pixel di marketing'),
            'Pulsante WhatsApp' => PanelText::t('Pulsante WhatsApp'),
            'Recensioni Google' => PanelText::t('Recensioni Google'),
            'Redirect' => PanelText::t('Redirect'),
            'Sicurezza' => PanelText::t('Sicurezza'),
            'Snippet di codice' => PanelText::t('Snippet di codice'),
            'Statistiche' => PanelText::t('Statistiche'),
            'Statistiche e tag di Google' => PanelText::t('Statistiche e tag di Google'),
            'Tipi di contenuto personalizzati' => PanelText::t('Tipi di contenuto personalizzati'),
            'Video e mappe incorporati' => PanelText::t('Video e mappe incorporati'),
            'Backup' => PanelText::t('Backup'),
            'Attiva lo strumento Controllo dei link.' => PanelText::t('Attiva lo strumento Controllo dei link.'),
            'Collega iubenda in Monitoraggio e pixel.' => PanelText::t('Collega iubenda in Monitoraggio e pixel.'),
            'Gli snippet letti sono nella sezione "Codice personalizzato", qui sotto.' => PanelText::t('Gli snippet letti sono nella sezione "Codice personalizzato", qui sotto.'),
            'I suoi redirect sono qui sotto, da importare in Redirect.' => PanelText::t('I suoi redirect sono qui sotto, da importare in Redirect.'),
            'Il codice che aggiunge alle pagine è nell\'analisi qui sotto: va in Monitoraggio e pixel o in un frammento.' => PanelText::t('Il codice che aggiunge alle pagine è nell\'analisi qui sotto: va in Monitoraggio e pixel o in un frammento.'),
            'Inserisci gli ID in Monitoraggio e pixel.' => PanelText::t('Inserisci gli ID in Monitoraggio e pixel.'),
            'Inserisci l\'ID in Monitoraggio e pixel.' => PanelText::t('Inserisci l\'ID in Monitoraggio e pixel.'),
            'Nessun equivalente.' => PanelText::t('Nessun equivalente.'),
            'Nessun equivalente: gli shortcode di WPBakery restano come testo e vanno rifatti in HTML.' => PanelText::t('Nessun equivalente: gli shortcode di WPBakery restano come testo e vanno rifatti in HTML.'),
            'Non serve.' => PanelText::t('Non serve.'),
            'Porta il CSS in Stile del sito o in un frammento.' => PanelText::t('Porta il CSS in Stile del sito o in un frammento.'),
            'Porta il codice in Stile del sito o in un frammento.' => PanelText::t('Porta il codice in Stile del sito o in un frammento.'),
            'Ricrea i moduli in Moduli (con Turnstile contro lo spam).' => PanelText::t('Ricrea i moduli in Moduli (con Turnstile contro lo spam).'),
            'Ricrea i redirect in Redirect (anche da file CSV).' => PanelText::t('Ricrea i redirect in Redirect (anche da file CSV).'),
            'Usa lo strumento Avviso (in cima alla pagina o in una finestra).' => PanelText::t('Usa lo strumento Avviso (in cima alla pagina o in una finestra).'),
            'Usa lo strumento Contatti rapidi.' => PanelText::t('Usa lo strumento Contatti rapidi.'),
            'Usa lo strumento Duplica.' => PanelText::t('Usa lo strumento Duplica.'),
            'Usa lo strumento Indice.' => PanelText::t('Usa lo strumento Indice.'),
            'Usa lo strumento Lingue: le traduzioni vanno ricreate come pagine collegate.' => PanelText::t('Usa lo strumento Lingue: le traduzioni vanno ricreate come pagine collegate.'),
            'Usa lo strumento Manutenzione.' => PanelText::t('Usa lo strumento Manutenzione.'),
            'Usa lo strumento Pagine protette.' => PanelText::t('Usa lo strumento Pagine protette.'),
            'Usa lo strumento Recensioni Google.' => PanelText::t('Usa lo strumento Recensioni Google.'),
            'Usa lo strumento Video e mappe.' => PanelText::t('Usa lo strumento Video e mappe.'),
            ('Il PHP non gira in ' . \Aktora\Core\Brand::NAME . ': guarda cosa aggiunge alle pagine nell\'analisi qui sotto.') => PanelText::t('Il PHP non gira in {brand}: guarda cosa aggiunge alle pagine nell\'analisi qui sotto.', $brand),
            ('Imposta l\'SMTP nelle Impostazioni di ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Imposta l\'SMTP nelle Impostazioni di {brand}.', $brand),
            ('Nessun equivalente (scelta di ' . \Aktora\Core\Brand::NAME . '): i contenuti diventano pagine.') => PanelText::t('Nessun equivalente (scelta di {brand}): i contenuti diventano pagine.', $brand),
            ('Nessun equivalente (scelta di ' . \Aktora\Core\Brand::NAME . '): i contenuti vanno nell\'HTML delle pagine.') => PanelText::t('Nessun equivalente (scelta di {brand}): i contenuti vanno nell\'HTML delle pagine.', $brand),
            ('Nessun equivalente (scelta di ' . \Aktora\Core\Brand::NAME . '): le pagine arrivano come HTML, con lo stile da rivedere.') => PanelText::t('Nessun equivalente (scelta di {brand}): le pagine arrivano come HTML, con lo stile da rivedere.', $brand),
            ('Nessun equivalente diretto: usa un modulo di ' . \Aktora\Core\Brand::NAME . ' o il codice di iscrizione di Mailchimp in un frammento.') => PanelText::t('Nessun equivalente diretto: usa un modulo di {brand} o il codice di iscrizione di Mailchimp in un frammento.', $brand),
            ('Nessun equivalente: ' . \Aktora\Core\Brand::NAME . ' non fa commercio elettronico.') => PanelText::t('Nessun equivalente: {brand} non fa commercio elettronico.', $brand),
            ('Non serve: ' . \Aktora\Core\Brand::NAME . ' crea da solo le copie ridotte delle immagini.') => PanelText::t('Non serve: {brand} crea da solo le copie ridotte delle immagini.', $brand),
            ('Non serve: ' . \Aktora\Core\Brand::NAME . ' ha passkey e due fattori, limiti ai tentativi di accesso e la CSP del sito.') => PanelText::t('Non serve: {brand} ha passkey e due fattori, limiti ai tentativi di accesso e la CSP del sito.', $brand),
            ('Non serve: ' . \Aktora\Core\Brand::NAME . ' lavora in https.') => PanelText::t('Non serve: {brand} lavora in https.', $brand),
            ('Non serve: ' . \Aktora\Core\Brand::NAME . ' non carica file in più e mette in cache le pagine.') => PanelText::t('Non serve: {brand} non carica file in più e mette in cache le pagine.', $brand),
            ('Non serve: ' . \Aktora\Core\Brand::NAME . ' non ha commenti e protegge i moduli con Turnstile.') => PanelText::t('Non serve: {brand} non ha commenti e protegge i moduli con Turnstile.', $brand),
            ('Non serve: ' . \Aktora\Core\Brand::NAME . ' ottimizza le immagini a ogni caricamento.') => PanelText::t('Non serve: {brand} ottimizza le immagini a ogni caricamento.', $brand),
            ('Non serve: cache e pulizia del database sono in ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Non serve: cache e pulizia del database sono in {brand}.', $brand),
            ('Non serve: in ' . \Aktora\Core\Brand::NAME . ' le pagine sono HTML.') => PanelText::t('Non serve: in {brand} le pagine sono HTML.', $brand),
            ('Non serve: la cache delle pagine è in ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Non serve: la cache delle pagine è in {brand}.', $brand),
            ('Non serve: passkey e codice a due fattori sono già in ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Non serve: passkey e codice a due fattori sono già in {brand}.', $brand),
            ('Non serve: è già in ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Non serve: è già in {brand}.', $brand),
            ('SEO e condivisione, controllo delle pagine e sitemap sono già in ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('SEO e condivisione, controllo delle pagine e sitemap sono già in {brand}.', $brand),
            ('Statistiche, ottimizzazione delle immagini e sicurezza sono già in ' . \Aktora\Core\Brand::NAME . '; le altre funzioni vanno valutate.') => PanelText::t('Statistiche, ottimizzazione delle immagini e sicurezza sono già in {brand}; le altre funzioni vanno valutate.', $brand),
            ('Usa i backup di ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Usa i backup di {brand}.', $brand),
            ('Usa le statistiche senza cookie di ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Usa le statistiche senza cookie di {brand}.', $brand),
            (\Aktora\Core\Brand::NAME . ' ha il suo banner del consenso (o iubenda) in Monitoraggio e pixel.') => PanelText::t('{brand} ha il suo banner del consenso (o iubenda) in Monitoraggio e pixel.', $brand),
            'Nessun equivalente noto: controlla cosa fa sul sito e se serve ancora.' => PanelText::t('Nessun equivalente noto: controlla cosa fa sul sito e se serve ancora.'),
            ('Aggiunge codice alle pagine (intestazione o footer): l\'effetto, se si vede, è nell\'analisi delle pagine. In ' . \Aktora\Core\Brand::NAME . ' va nel campo head di una pagina, in un frammento o in Monitoraggio e pixel.') => PanelText::t('Aggiunge codice alle pagine (intestazione o footer): l\'effetto, se si vede, è nell\'analisi delle pagine. In {brand} va nel campo head di una pagina, in un frammento o in Monitoraggio e pixel.', $brand),
            ('Cambia il testo delle pagine mentre vengono mostrate: in ' . \Aktora\Core\Brand::NAME . ' il contenuto è HTML fisso, la modifica va fatta a mano nelle pagine.') => PanelText::t('Cambia il testo delle pagine mentre vengono mostrate: in {brand} il contenuto è HTML fisso, la modifica va fatta a mano nelle pagine.', $brand),
            'Fa dei redirect: ricreali in Redirect.' => PanelText::t('Fa dei redirect: ricreali in Redirect.'),
            ('Crea uno shortcode: nelle pagine importate resta come testo e va sostituito con HTML, un frammento o uno strumento di ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Crea uno shortcode: nelle pagine importate resta come testo e va sostituito con HTML, un frammento o uno strumento di {brand}.', $brand),
            'Carica file CSS o JavaScript: portali in Stile del sito o in un frammento.' => PanelText::t('Carica file CSS o JavaScript: portali in Stile del sito o in un frammento.'),
            ('Cambia titoli o dati SEO: in ' . \Aktora\Core\Brand::NAME . ' si impostano per pagina e in SEO e condivisione.') => PanelText::t('Cambia titoli o dati SEO: in {brand} si impostano per pagina e in SEO e condivisione.', $brand),
            ('Crea tipi di contenuto o tassonomie: ' . \Aktora\Core\Brand::NAME . ' non li ha (scelta di progetto), i contenuti diventano pagine.') => PanelText::t('Crea tipi di contenuto o tassonomie: {brand} non li ha (scelta di progetto), i contenuti diventano pagine.', $brand),
            ('Cambia o invia email: in ' . \Aktora\Core\Brand::NAME . ' le email si configurano in Impostazioni (SMTP) e nei Moduli.') => PanelText::t('Cambia o invia email: in {brand} le email si configurano in Impostazioni (SMTP) e nei Moduli.', $brand),
            ('Cambia l\'accesso a WordPress: non serve in ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Cambia l\'accesso a WordPress: non serve in {brand}.', $brand),
            ('Agisce sul pannello di WordPress: non serve in ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Agisce sul pannello di WordPress: non serve in {brand}.', $brand),
            ('Cambia i file che si possono caricare: in ' . \Aktora\Core\Brand::NAME . ' lo decide Media.') => PanelText::t('Cambia i file che si possono caricare: in {brand} lo decide Media.', $brand),
            ('Cambia l\'API di WordPress o XML-RPC: non serve in ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Cambia l\'API di WordPress o XML-RPC: non serve in {brand}.', $brand),
            'Aggiunge classi CSS alle pagine: se il CSS le usa, aggiungile a mano nell\'HTML.' => PanelText::t('Aggiunge classi CSS alle pagine: se il CSS le usa, aggiungile a mano nell\'HTML.'),
            ('Cambia i menu: in ' . \Aktora\Core\Brand::NAME . ' il menu è un frammento.') => PanelText::t('Cambia i menu: in {brand} il menu è un frammento.', $brand),
            ('Pianifica lavori automatici: nessun equivalente in ' . \Aktora\Core\Brand::NAME . '.') => PanelText::t('Pianifica lavori automatici: nessun equivalente in {brand}.', $brand),
            ('Toglie o cambia funzioni di WordPress: in ' . \Aktora\Core\Brand::NAME . ' di solito non serve.') => PanelText::t('Toglie o cambia funzioni di WordPress: in {brand} di solito non serve.', $brand),
            ('Riguarda WooCommerce: ' . \Aktora\Core\Brand::NAME . ' non fa commercio elettronico.') => PanelText::t('Riguarda WooCommerce: {brand} non fa commercio elettronico.', $brand),
            'Nessun effetto riconosciuto: leggilo per capire cosa fa.' => PanelText::t('Nessun effetto riconosciuto: leggilo per capire cosa fa.'),
            'Universal Analytics non raccoglie più dati dal 2023: non serve riportarlo.' => PanelText::t('Universal Analytics non raccoglie più dati dal 2023: non serve riportarlo.'),
            'Nessun servizio già pronto: incolla il suo codice come codice personalizzato in Monitoraggio e pixel.' => PanelText::t('Nessun servizio già pronto: incolla il suo codice come codice personalizzato in Monitoraggio e pixel.'),
            'Incolla il suo codice come codice personalizzato in Monitoraggio e pixel.' => PanelText::t('Incolla il suo codice come codice personalizzato in Monitoraggio e pixel.'),
            default => $it,
        };
    }

    /** The folder of a plugin as the API names it ("wordpress-seo/wp-seo" → "wordpress-seo"). */
    public static function pluginFolder(string $plugin): string
    {
        $folder = strtolower(explode('/', $plugin, 2)[0]);
        return preg_match('/^[a-z0-9][a-z0-9._\-]{0,99}$/D', $folder) === 1 ? $folder : '';
    }

    /** Code Snippets' scope → php, html, css or js (its own rule: "-css", "-js", "content" suffixes; the rest is PHP). */
    public static function snippetType(string $scope): string
    {
        return match (true) {
            str_ends_with($scope, '-css') => 'css',
            str_ends_with($scope, '-js') => 'js',
            str_ends_with($scope, 'content') => 'html',
            $scope === 'condition' => 'cond',
            default => 'php',
        };
    }

    /** @return list<string> what a piece of PHP seems to do */
    public static function phpHints(string $code): array
    {
        $out = [];
        foreach (self::PHP_HINTS as $pattern => $hint) {
            if (preg_match($pattern, $code) === 1) {
                $out[] = self::say($hint);
            }
        }
        return $out !== [] ? $out : [self::say('Nessun effetto riconosciuto: leggilo per capire cosa fa.')];
    }

    /**
     * What stops a piece of JS, CSS or HTML from working as it is in Aktora: jQuery, eval, inline handlers and
     * scripts from sites the site's policy does not allow.
     * @return list<string>
     */
    public static function codeWarnings(App $app, string $type, string $code): array
    {
        $out = [];
        if ($type === 'js' || $type === 'html') {
            $js = $code;
            if ($type === 'html') {
                $js = '';
                foreach (HtmlScan::walk($code) as $t) {
                    if ($t['type'] === 'raw' && $t['name'] === 'script') {
                        $js .= $t['content'] . "\n";
                    }
                }
                if (PublicCsp::countInlineHandlers($code) > 0) {
                    $out[] = PanelText::t('Ha attributi come onclick= o link javascript:, che la CSP del sito blocca: sposta quel codice nel campo JS.');
                }
            }
            if (preg_match('/\bjQuery\s*[(.]|(?<![\w$])\$\s*\(\s*(?:document|function|window|[\'"])|(?<![\w$])\$\.\w+\s*\(/', $js) === 1) {
                $out[] = PanelText::t('Usa jQuery, che {brand} non carica: va riscritto in JavaScript semplice, oppure jQuery va aggiunto al sito.', ['brand' => \Aktora\Core\Brand::NAME]);
            }
            if (preg_match('/\beval\s*\(|\bnew\s+Function\s*\(|\bset(?:Timeout|Interval)\s*\(\s*[\'"]/', $js) === 1) {
                $out[] = PanelText::t('Usa eval o codice scritto come testo, che la CSP del sito blocca.');
            }
            if (preg_match('/\bajaxurl\b|admin-ajax\.php|\bwp\.(?:ajax|apiFetch|data|hooks)\b|wpApiSettings/', $js) === 1) {
                $out[] = PanelText::t('Usa funzioni di WordPress (admin-ajax, wp.*): in {brand} non esistono.', ['brand' => \Aktora\Core\Brand::NAME]);
            }
            $origins = self::scriptOrigins($code, $type);
            if ($origins !== []) {
                $allowed = $app->publicCsp()->sources(true)['script-src'] ?? [];
                $missing = array_values(array_filter($origins, static fn(string $o): bool => !PublicCsp::allows($allowed, $o)));
                if ($missing !== []) {
                    $out[] = PanelText::t('Carica codice da {origins}, non ammesso in Sicurezza del sito: aggiungilo lì se ti fidi.', ['origins' => implode(', ', array_slice($missing, 0, 5))]);
                }
            }
        }
        if (str_contains($code, '<?php') || str_contains($code, '<?=')) {
            $out[] = PanelText::t('Contiene PHP, che in {brand} non viene eseguito.', ['brand' => \Aktora\Core\Brand::NAME]);
        }
        if ($type === 'html' && WpContent::shortcodes($code) !== []) {
            $out[] = PanelText::t('Contiene shortcode, che in {brand} restano come testo.', ['brand' => \Aktora\Core\Brand::NAME]);
        }
        return $out;
    }

    /** @return list<string> https origins a piece of code loads scripts from */
    private static function scriptOrigins(string $code, string $type): array
    {
        $found = [];
        if ($type === 'html') {
            foreach (HtmlScan::walk($code) as $t) {
                if (($t['type'] === 'raw' || $t['type'] === 'open') && $t['name'] === 'script') {
                    $src = (string)(HtmlScan::attributes($t['attrs'])['src'] ?? '');
                    if ($src !== '') {
                        $found[] = $src;
                    }
                }
            }
        }
        // Scripts added from code: an address next to .src = or a script element being created.
        if (preg_match_all('#(?:\.src\s*=\s*|createElement\(\s*[\'"]script[\'"]\s*\).{0,400}?)[\'"]((?:https:)?//[^\'"\s]{3,300})#is', $code, $m) > 0) {
            array_push($found, ...$m[1]);
        }
        $out = [];
        foreach ($found as $url) {
            $o = PublicCsp::origin($url);
            if ($o !== null && !in_array($o, $out, true)) {
                $out[] = $o;
            }
        }
        return array_slice($out, 0, 10);
    }

    // ---- the public pages ---------------------------------------------------------------------------------------

    /** @return array<string,mixed> an empty analysis */
    public static function emptyAnalysis(): array
    {
        return [
            'sampled' => [], 'failed' => [], 'lang' => null, 'verification' => [], 'tracking' => [], 'consent' => [],
            'jsonld' => ['count' => 0, 'types' => [], 'sources' => []], 'themes' => [], 'plugins_seen' => [],
            'generators' => [], 'external' => [], 'theme_files' => [],
        ];
    }

    /**
     * One public page of the old site, read as the browser reads it. Returns what it shows (merged into $acc) and
     * the scripts and custom CSS somebody wrote: hash => [kind, code].
     * @param array<string,mixed> $acc
     * @return array{0: array<string,mixed>, 1: array<string, array{0: string, 1: string}>}
     */
    public static function analyzePage(string $html, string $siteHost, array $acc): array
    {
        $bare = static fn(string $h): string => strtolower((string)preg_replace('/^www\./i', '', $h));
        $own = $bare($siteHost);
        $code = [];
        $tracked = '';
        foreach (HtmlScan::walk($html) as $t) {
            if ($t['type'] !== 'open' && $t['type'] !== 'raw') {
                continue;
            }
            $a = HtmlScan::attributes($t['attrs']);
            $name = $t['name'];
            if ($name === 'html' && $acc['lang'] === null && is_string($a['lang'] ?? null) && preg_match('/^([a-z]{2,3})(?:[-_][A-Za-z0-9]{2,8})*$/D', $a['lang'], $m) === 1) {
                $acc['lang'] = strtolower($m[1]);
            }
            if ($name === 'meta') {
                $metaName = strtolower(trim((string)($a['name'] ?? $a['property'] ?? '')));
                $content = WpContent::plain((string)($a['content'] ?? ''), 300);
                if (isset(self::VERIFICATION[$metaName]) && $content !== '') {
                    self::add($acc['verification'], ['service' => self::VERIFICATION[$metaName], 'name' => $metaName, 'content' => $content]);
                } elseif ($metaName === 'generator' && $content !== '') {
                    self::add($acc['generators'], $content);
                }
            }
            $src = (string)($a['src'] ?? ($name === 'link' ? ($a['href'] ?? '') : ''));
            if ($src !== '') {
                $tracked .= ' ' . $src;
                $p = parse_url(html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $path = is_array($p) ? ($p['path'] ?? '') : '';
                $host = is_array($p) && isset($p['host']) ? $bare($p['host']) : $own;
                if ($host === $own && preg_match('#/wp-content/plugins/([a-z0-9._\-]{1,100})/#i', $path, $m) === 1) {
                    self::add($acc['plugins_seen'], strtolower($m[1]));
                }
                if ($host === $own && preg_match('#/wp-content/themes/([a-z0-9._\-]{1,100})/(.*)$#i', $path, $m) === 1) {
                    self::add($acc['themes'], strtolower($m[1]));
                    if ($name === 'script' && !str_contains($m[2], '.min.') && !str_contains($m[2], 'vendor')) {
                        self::add($acc['theme_files'], 'https://' . $own . $path);
                    }
                }
                if ($name === 'script' && $host !== $own && str_starts_with(strtolower($src), 'http')) {
                    $o = PublicCsp::origin($src);
                    if ($o !== null && preg_match('#googletagmanager|google-analytics|connect\.facebook|snap\.licdn|clarity\.ms|hotjar|analytics\.tiktok|googlesyndication#', $o) !== 1) {
                        self::add($acc['external'], $o);
                    }
                }
            }
            if ($name === 'script' && $t['type'] === 'raw') {
                $type = strtolower(trim((string)($a['type'] ?? '')));
                $content = trim($t['content']);
                if ($type === 'application/ld+json') {
                    self::jsonLd($acc, $content, strtolower((string)($a['class'] ?? '')));
                    continue;
                }
                $tracked .= ' ' . $content;
                if ($content === '' || isset($a['src']) || ($type !== '' && !in_array($type, ['text/javascript', 'module', 'application/javascript'], true))) {
                    continue;
                }
                $id = (string)($a['id'] ?? '');
                if (preg_match('/-js-(extra|before|after|translations)$/', $id) === 1 || preg_match(self::KNOWN_SCRIPT, $content) === 1) {
                    continue;
                }
                $code[sha1($content)] = ['js', $content];
            }
            if ($name === 'style' && $t['type'] === 'raw' && ($a['id'] ?? '') === 'wp-custom-css' && trim($t['content']) !== '') {
                $code[sha1($t['content'])] = ['customizer', trim($t['content'])];
            }
        }
        foreach (self::TRACKERS as $key => [$label, $pattern, $todo]) {
            if (preg_match_all($pattern, $tracked, $m) > 0) {
                foreach (array_unique($m[1]) as $id) {
                    self::add($acc['tracking'], ['service' => $key, 'label' => $label, 'id' => $id, 'todo' => $todo === 'aktora' ? $todo : self::say($todo)]);
                }
            }
        }
        foreach (['iubenda' => '/iubenda\.com/', 'Cookiebot' => '/cookiebot/i', 'Complianz' => '/complianz|cmplz/', 'CookieYes' => '/cookieyes|cookie-law-info/', 'Cookie Notice' => '/cookie-notice/'] as $label => $pattern) {
            if (preg_match($pattern, $tracked . ' ' . implode(' ', $acc['plugins_seen'])) === 1) {
                self::add($acc['consent'], $label);
            }
        }
        return [$acc, $code];
    }

    /** @param array<string,mixed> $acc */
    private static function jsonLd(array &$acc, string $json, string $class): void
    {
        $acc['jsonld']['count']++;
        $data = json_decode($json, true, 32);
        $types = [];
        $walk = static function (mixed $node, int $depth) use (&$walk, &$types): void {
            if (!is_array($node) || $depth > 4) {
                return;
            }
            if (isset($node['@type'])) {
                foreach ((array)$node['@type'] as $t) {
                    if (is_string($t) && preg_match('/^[A-Za-z]{2,40}$/D', $t) === 1) {
                        $types[$t] = true;
                    }
                }
            }
            foreach (['@graph', 'mainEntity', 'publisher', 'author', 'itemListElement'] as $k) {
                if (isset($node[$k])) {
                    $walk($node[$k], $depth + 1);
                }
            }
            if (array_is_list($node)) {
                foreach ($node as $child) {
                    $walk($child, $depth + 1);
                }
            }
        };
        $walk($data, 0);
        foreach (array_keys($types) as $t) {
            self::add($acc['jsonld']['types'], $t);
        }
        $source = str_contains($class, 'yoast') ? 'Yoast SEO' : (str_contains($class, 'rank-math') ? 'Rank Math' : null);
        if ($source !== null) {
            self::add($acc['jsonld']['sources'], $source);
        }
    }

    /** @param list<mixed> $list */
    private static function add(array &$list, mixed $value): void
    {
        if (count($list) < self::MAX_LIST && !in_array($value, $list, true)) {
            $list[] = $value;
        }
    }
}
