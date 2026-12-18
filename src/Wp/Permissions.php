<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

use Aktora\I18n\PanelText;

/**
 * What a sandboxed plugin may do beyond running its own code. The scan finds what the plugin asks for, an
 * administrator approves the list (and the network hosts) before activation, and the runtime refuses the rest.
 */
final class Permissions
{
    public const NETWORK = 'network';
    public const MAIL = 'mail';
    public const DATABASE = 'database';
    public const FILES = 'files';
    public const PUBLIC = 'public';
    public const VISITORS = 'visitors';
    public const ADMIN = 'admin';
    public const USERS = 'users';
    public const HEADERS = 'headers';
    public const ROUTES = 'routes';

    /** @var array<string, array{label:string, help:string}> */
    public const ALL = [
        self::PUBLIC => ['label' => 'Codice nelle pagine pubbliche', 'help' => 'Aggiunge HTML, script e stili alle pagine del sito (intestazione, piè di pagina, contenuto, shortcode).'],
        self::ROUTES => ['label' => 'Pagine su indirizzi propri', 'help' => ('Risponde con pagine tutte sue su indirizzi del sito che non sono pagine di ' . \Aktora\Core\Brand::NAME . ' (per esempio /converto/).')],
        self::VISITORS => ['label' => 'Richieste dai visitatori', 'help' => 'Risponde a richieste inviate da chiunque, anche senza accesso (admin-ajax e admin-post per i visitatori).'],
        self::ADMIN => ['label' => 'Pagine e azioni nel pannello', 'help' => 'Aggiunge pagine e impostazioni al pannello e risponde alle richieste degli utenti che hanno fatto l\'accesso.'],
        self::NETWORK => ['label' => 'Rete esterna', 'help' => 'Fa richieste ad altri siti, solo verso i domini approvati qui sotto.'],
        self::MAIL => ['label' => 'Invio di email', 'help' => 'Manda email con le impostazioni SMTP del sito.'],
        self::DATABASE => ['label' => 'Database', 'help' => ('Legge e scrive le tabelle dei plugin, con un prefisso tutto loro, $wpdb->prefix (comprese le opzioni di tutti i plugin), mai quelle di ' . \Aktora\Core\Brand::NAME . ' o di altre applicazioni.')],
        self::FILES => ['label' => 'File propri', 'help' => 'Crea, modifica ed elimina file nella sua cartella dati.'],
        self::USERS => ['label' => 'Dati degli utenti', 'help' => 'Legge nome ed email degli utenti del pannello.'],
        self::HEADERS => ['label' => 'Intestazioni e reindirizzamenti', 'help' => 'Cambia le intestazioni HTTP delle risposte e reindirizza verso altri siti.'],
    ];

    /**
     * ALL in the language of the panel (the constant keeps the keys and the Italian).
     * @return array<string, array{label:string, help:string}>
     */
    public static function catalog(): array
    {
        $brand = ['brand' => \Aktora\Core\Brand::NAME];
        return [
            self::PUBLIC => ['label' => PanelText::t('Codice nelle pagine pubbliche'), 'help' => PanelText::t('Aggiunge HTML, script e stili alle pagine del sito (intestazione, piè di pagina, contenuto, shortcode).')],
            self::ROUTES => ['label' => PanelText::t('Pagine su indirizzi propri'), 'help' => PanelText::t('Risponde con pagine tutte sue su indirizzi del sito che non sono pagine di {brand} (per esempio /converto/).', $brand)],
            self::VISITORS => ['label' => PanelText::t('Richieste dai visitatori'), 'help' => PanelText::t('Risponde a richieste inviate da chiunque, anche senza accesso (admin-ajax e admin-post per i visitatori).')],
            self::ADMIN => ['label' => PanelText::t('Pagine e azioni nel pannello'), 'help' => PanelText::t('Aggiunge pagine e impostazioni al pannello e risponde alle richieste degli utenti che hanno fatto l\'accesso.')],
            self::NETWORK => ['label' => PanelText::t('Rete esterna'), 'help' => PanelText::t('Fa richieste ad altri siti, solo verso i domini approvati qui sotto.')],
            self::MAIL => ['label' => PanelText::t('Invio di email'), 'help' => PanelText::t('Manda email con le impostazioni SMTP del sito.')],
            self::DATABASE => ['label' => PanelText::t('Database'), 'help' => PanelText::t('Legge e scrive le tabelle dei plugin, con un prefisso tutto loro, $wpdb->prefix (comprese le opzioni di tutti i plugin), mai quelle di {brand} o di altre applicazioni.', $brand)],
            self::FILES => ['label' => PanelText::t('File propri'), 'help' => PanelText::t('Crea, modifica ed elimina file nella sua cartella dati.')],
            self::USERS => ['label' => PanelText::t('Dati degli utenti'), 'help' => PanelText::t('Legge nome ed email degli utenti del pannello.')],
            self::HEADERS => ['label' => PanelText::t('Intestazioni e reindirizzamenti'), 'help' => PanelText::t('Cambia le intestazioni HTTP delle risposte e reindirizza verso altri siti.')],
        ];
    }

    /** Functions whose call means the plugin needs a permission. */
    public const FUNCTIONS = [
        'wp_remote_request' => self::NETWORK, 'wp_remote_get' => self::NETWORK, 'wp_remote_post' => self::NETWORK,
        'wp_remote_head' => self::NETWORK, 'wp_safe_remote_get' => self::NETWORK, 'wp_safe_remote_post' => self::NETWORK,
        'wp_safe_remote_request' => self::NETWORK, 'download_url' => self::NETWORK,
        'wp_mail' => self::MAIL, 'mail' => self::MAIL,
        'dbdelta' => self::DATABASE,
        'file_put_contents' => self::FILES, 'mkdir' => self::FILES, 'unlink' => self::FILES, 'wp_upload_dir' => self::FILES,
        'wp_mkdir_p' => self::FILES, 'wp_handle_upload' => self::FILES,
        'add_shortcode' => self::PUBLIC,
        'add_rewrite_rule' => self::ROUTES,
        'add_menu_page' => self::ADMIN, 'add_submenu_page' => self::ADMIN, 'add_options_page' => self::ADMIN,
        'add_management_page' => self::ADMIN, 'add_theme_page' => self::ADMIN, 'add_plugins_page' => self::ADMIN,
        'add_users_page' => self::ADMIN, 'add_dashboard_page' => self::ADMIN, 'register_setting' => self::ADMIN,
        'get_userdata' => self::USERS, 'wp_get_current_user' => self::USERS, 'get_user_by' => self::USERS,
        'get_users' => self::USERS, 'get_user_meta' => self::USERS,
        'header' => self::HEADERS, 'setcookie' => self::HEADERS,
    ];

    /** Hooks that put plugin output on public pages. */
    public const PUBLIC_HOOKS = [
        'wp', 'wp_head', 'wp_footer', 'wp_body_open', 'wp_enqueue_scripts', 'the_content', 'the_title', 'the_excerpt',
        'body_class', 'template_redirect', 'wp_print_scripts', 'wp_print_styles', 'wp_print_footer_scripts',
        'script_loader_tag', 'style_loader_tag', 'document_title_parts', 'pre_get_document_title', 'wp_title', 'widget_text',
    ];

    /** Hosts that appear in plugin code but are never contacted (XML namespaces). */
    private const IGNORED_HOSTS = ['www.w3.org', 'w3.org'];

    public const MAX_HOSTS = 50;

    /** The permission needed for callbacks on a hook (null: none). */
    public static function forHook(string $tag): ?string
    {
        if (str_starts_with($tag, 'wp_ajax_nopriv_') || str_starts_with($tag, 'admin_post_nopriv_')) {
            return self::VISITORS;
        }
        if (str_starts_with($tag, 'wp_ajax_') || str_starts_with($tag, 'admin_post_')) {
            return self::ADMIN;
        }
        return in_array($tag, self::PUBLIC_HOOKS, true) ? self::PUBLIC : null;
    }

    /**
     * @param list<string> $perms
     * @return list<string> known permissions, in display order
     */
    public static function normalize(array $perms): array
    {
        return array_values(array_filter(array_keys(self::ALL), fn($p) => in_array($p, $perms, true)));
    }

    /**
     * A host name as approved by an administrator: lower case, optional "*." for subdomains, no scheme/port/path.
     */
    public static function cleanHost(string $host): ?string
    {
        $host = strtolower(trim($host));
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#', $host) === 1) {
            $host = (string)parse_url($host, PHP_URL_HOST);
        }
        $host = rtrim($host, '.');
        $wild = str_starts_with($host, '*.');
        $bare = $wild ? substr($host, 2) : $host;
        if (strlen($bare) > 253 || preg_match('/^(?=.*[a-z])[a-z0-9](?:[a-z0-9\-]{0,62}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,62}[a-z0-9])?)+$/', $bare) !== 1) {
            return null;
        }
        if (preg_match('/\.[0-9]+$/', $bare) === 1 || $bare === 'localhost' || str_ends_with($bare, '.localhost')) {
            return null;
        }
        return ($wild ? '*.' : '') . $bare;
    }

    /** @param list<string> $approved */
    public static function hostAllowed(string $host, array $approved): bool
    {
        $host = rtrim(strtolower($host), '.');
        foreach ($approved as $a) {
            if ($a === $host || (str_starts_with($a, '*.') && str_ends_with($host, substr($a, 1)))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Finds the permissions a PHP file asks for and the hosts written in its strings.
     * @return array{permissions:list<string>, hosts:list<string>}
     */
    public static function analyze(string $code): array
    {
        try {
            $tokens = \PhpToken::tokenize($code);
        } catch (\Throwable) {
            return ['permissions' => [], 'hosts' => []];
        }
        $perms = [];
        $hosts = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if ($t->is(T_VARIABLE) && strtolower($t->text) === '$wpdb') {
                $perms[self::DATABASE] = true;
                continue;
            }
            if ($t->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                $text = $t->is(T_CONSTANT_ENCAPSED_STRING) ? substr($t->text, 1, -1) : $t->text;
                if (strtolower($text) === 'wpdb') {
                    $perms[self::DATABASE] = true;
                }
                if (preg_match_all('#https?://([A-Za-z0-9.\-]+)#i', $text, $m) > 0) {
                    foreach ($m[1] as $h) {
                        $clean = self::cleanHost($h);
                        if ($clean !== null && !in_array($clean, self::IGNORED_HOSTS, true)) {
                            $hosts[$clean] = true;
                        }
                    }
                }
                continue;
            }
            if (!$t->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $open = self::next($tokens, $i);
            if ($open === null || $tokens[$open]->text !== '(') {
                continue;
            }
            $before = self::prev($tokens, $i);
            $prev = $before === null ? null : $tokens[$before];
            if ($prev !== null && ($prev->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST]))) {
                continue;
            }
            $name = strtolower(ltrim($t->text, '\\'));
            if (isset(self::FUNCTIONS[$name])) {
                $perms[self::FUNCTIONS[$name]] = true;
            }
            if ($name === 'add_action' || $name === 'add_filter') {
                $arg = self::next($tokens, $open);
                $hook = null;
                if ($arg !== null && $tokens[$arg]->is(T_CONSTANT_ENCAPSED_STRING)) {
                    $hook = substr($tokens[$arg]->text, 1, -1);
                } elseif ($arg !== null && $tokens[$arg]->text === '"' && isset($tokens[$arg + 1]) && $tokens[$arg + 1]->is(T_ENCAPSED_AND_WHITESPACE)) {
                    $hook = $tokens[$arg + 1]->text; // "wp_ajax_nopriv_{$action}"
                }
                if ($hook !== null) {
                    $perm = self::forHook($hook);
                    if ($perm !== null) {
                        $perms[$perm] = true;
                    }
                }
            }
        }
        $hostList = array_slice(array_keys($hosts), 0, self::MAX_HOSTS);
        sort($hostList);
        return ['permissions' => self::normalize(array_keys($perms)), 'hosts' => $hostList];
    }

    /** @param list<\PhpToken> $tokens */
    private static function next(array $tokens, int $i): ?int
    {
        for ($j = $i + 1, $n = count($tokens); $j < $n; $j++) {
            if (!$tokens[$j]->isIgnorable()) {
                return $j;
            }
        }
        return null;
    }

    /** @param list<\PhpToken> $tokens */
    private static function prev(array $tokens, int $i): ?int
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if (!$tokens[$j]->isIgnorable()) {
                return $j;
            }
        }
        return null;
    }
}
