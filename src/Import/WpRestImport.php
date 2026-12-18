<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Import;

use Aktora\Core\App;
use Aktora\I18n\PanelText;
use Aktora\Pages\PageValidator;

/**
 * A WordPress import read from the site itself, through its REST API, instead of an export file. The reading
 * runs in steps like the import (one request to the old site per round, never two at once): pages, posts,
 * reusable blocks, featured images, then what the migration report needs (plugins, snippet plugins, Redirection,
 * a sample of public pages), then the same summary as a file import. The application password is never stored
 * here: the caller passes it to each step (it lives encrypted in the session of who started the import).
 */
final class WpRestImport
{
    public const READ_PHASES = [
        'pages' => 'Lettura delle pagine', 'posts' => 'Lettura degli articoli', 'blocks' => 'Lettura dei blocchi riutilizzabili',
        'thumbs' => 'Lettura delle immagini in evidenza', 'plugins' => 'Lettura dei plugin', 'snippets' => 'Lettura degli snippet di codice',
        'redirection' => 'Lettura dei redirect', 'sample' => 'Analisi delle pagine pubbliche', 'prepare' => 'Preparazione del riepilogo',
    ];
    public const SOURCE_LABEL = 'Collegamento al sito (API REST)';

    /** The name of a reading phase in the language of the panel (READ_PHASES stays the list of the phases). */
    public static function phaseLabel(string $phase): string
    {
        return match ($phase) {
            'pages' => \Aktora\I18n\PanelText::t('Lettura delle pagine'),
            'posts' => \Aktora\I18n\PanelText::t('Lettura degli articoli'),
            'blocks' => \Aktora\I18n\PanelText::t('Lettura dei blocchi riutilizzabili'),
            'thumbs' => \Aktora\I18n\PanelText::t('Lettura delle immagini in evidenza'),
            'plugins' => \Aktora\I18n\PanelText::t('Lettura dei plugin'),
            'snippets' => \Aktora\I18n\PanelText::t('Lettura degli snippet di codice'),
            'redirection' => \Aktora\I18n\PanelText::t('Lettura dei redirect'),
            'sample' => \Aktora\I18n\PanelText::t('Analisi delle pagine pubbliche'),
            'prepare' => \Aktora\I18n\PanelText::t('Preparazione del riepilogo'),
            default => \Aktora\I18n\PanelText::t('In corso'),
        };
    }
    /** Exception code of an error worth trying again (the site did not answer in time). */
    public const RETRY = 1;
    private const PER_PAGE = 50;
    private const RULES_PER_PAGE = 100;
    private const MAX_PAGE_BYTES = 5 * 1024 * 1024;
    private const STATUSES = 'publish,future,draft,pending,private';
    /** What one import may store from the site, all together: the same as the largest export file. */
    public const MAX_TOTAL_BYTES = WordPressImport::MAX_FILE_BYTES;
    public const MAX_BLOCKS = 1000;

    /** @param \Closure(string $host, int $maxBytes): SafeFetcher $fetcherFor */
    public function __construct(private App $app, private WordPressImport $import, private \Closure $fetcherFor)
    {
    }

    /**
     * Finds the API, checks the application password if there is one, and creates the import in its reading state.
     * @return array{0: ?int, 1: ?string} the import, or an error for the user
     */
    public function create(string $address, string $user, string $password, ?int $userId): array
    {
        $site = WpRest::siteUrl($address);
        if ($site === null) {
            return [null, PanelText::t('Indirizzo del sito non valido: scrivi l\'indirizzo del sito WordPress, per esempio https://www.esempio.it.')];
        }
        $user = trim($user);
        $password = trim($password);
        if (($user === '') !== ($password === '')) {
            return [null, PanelText::t('Per leggere anche bozze, plugin e snippet servono sia il nome utente sia la password per le applicazioni; per i soli contenuti pubblicati lasciali vuoti entrambi.')];
        }
        if (str_contains($user, ':') || strlen($user) > 100 || strlen($password) > 200 || preg_match('/[\x00-\x1F\x7F]/', $user . $password) === 1) {
            return [null, PanelText::t('Nome utente o password per le applicazioni non validi.')];
        }
        $auth = $user !== '' ? $user . ':' . $password : null;
        $deadline = microtime(true) + 25.0;
        [$api, $index, $error] = WpRest::discover($site, $auth, $this->fetcherFor, $deadline);
        if ($api === null) {
            return [null, $error];
        }
        $wpUser = null;
        if ($auth !== null) {
            [$wpUser, $error] = $api->me($deadline);
            if ($wpUser === null) {
                return [null, $error];
            }
            if (!$wpUser['caps']['edit_posts'] && !$wpUser['caps']['edit_pages']) {
                return [null, PanelText::t('L\'utente WordPress "{user}" non può modificare pagine né articoli, quindi non vede le bozze: usa un utente editor o amministratore, oppure lascia vuoti i campi per importare i soli contenuti pubblicati.', ['user' => (string)$wpUser['name']])];
            }
        }
        $base = self::baseUrl((string)($index['home'] ?? ''), $site);
        $namespaces = array_values(array_intersect(['code-snippets/v1', 'redirection/v1'], array_map('strval', (array)($index['namespaces'] ?? []))));
        $db = $this->app->db();
        $now = $db->now();
        $id = $db->insert('imports', [
            'user_id' => $userId, 'original_name' => self::SOURCE_LABEL,
            'site_title' => mb_substr(WpContent::plain((string)($index['name'] ?? ''), 255), 0, 255), 'base_url' => $base,
            'status' => 'reading', 'phase' => 'pages',
            'options' => (string)json_encode([
                'source' => 'rest', 'api_root' => $api->root(), 'pretty' => $api->pretty(), 'auth' => $auth !== null,
                'wp_user' => $wpUser['name'] ?? null, 'caps' => $wpUser['caps'] ?? [], 'namespaces' => $namespaces,
                'read_page' => 1, 'language' => 'it', 'ignored' => [], 'notes' => [],
            ]),
            'report' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->insert('import_items', self::item($id, 'report', ['content' => (string)json_encode(MigrationReport::emptyAnalysis())]));
        return [$id, null];
    }

    /** The site's home as the API gives it, if it is on the same site; otherwise the address typed. */
    private static function baseUrl(string $home, string $site): string
    {
        $bare = static fn(string $h): string => strtolower((string)preg_replace('/^www\./i', '', $h));
        $clean = WpRest::siteUrl($home);
        if ($clean !== null && $bare((string)parse_url($clean, PHP_URL_HOST)) === $bare((string)parse_url($site, PHP_URL_HOST))) {
            return $clean;
        }
        return $site;
    }

    /**
     * One request to the old site, and what it brings saved. Returns the next phase, or null when the summary is
     * ready. Throws RuntimeException with a message for the user when the reading cannot go on.
     * @param array<string,mixed> $job
     * @param array<string,mixed> $options updated in place
     */
    public function step(int $id, array $job, array &$options, ?string $auth, float $until): ?string
    {
        if (!($options['auth'] ?? false)) {
            $auth = null; // an import started without a password never sends one, whatever the session holds
        } elseif ($auth === null) {
            throw new \RuntimeException(PanelText::t('La password per le applicazioni non è più disponibile (la sessione in cui è stata scritta è finita): elimina questa importazione e ricollegati al sito.'));
        }
        $phase = (string)$job['phase'];
        $page = max(1, (int)($options['read_page'] ?? 1));
        $more = match ($phase) {
            'pages', 'posts' => $this->readContent($id, $phase, $page, $options, $auth, $until),
            'blocks' => $this->readBlocks($id, $page, $options, $auth, $until),
            'thumbs' => $this->readThumbs($id, $page, $options, $auth, $until),
            'plugins' => $this->readPlugins($id, $options, $auth, $until),
            'snippets' => $this->readSnippets($id, $page, $options, $auth, $until),
            'redirection' => $this->readRules($id, $page, $options, $auth, $until),
            'sample' => $this->readSample($id, $job, $page, $options, $until),
            default => $this->finishReading($id, $job, $options, $until),
        };
        if ($phase === 'prepare') {
            return $more ? 'prepare' : null;
        }
        if ($more) {
            $options['read_page'] = $page + 1;
            return $phase;
        }
        $options['read_page'] = 1;
        $phases = array_keys(self::READ_PHASES);
        return $phases[(int)array_search($phase, $phases, true) + 1] ?? 'prepare';
    }

    /** @param array<string,mixed> $options */
    private function api(array $options, ?string $auth): WpRest
    {
        $host = (string)parse_url((string)$options['api_root'], PHP_URL_HOST);
        return WpRest::resume((string)$options['api_root'], (bool)$options['pretty'], $auth, ($this->fetcherFor)($host, WpRest::MAX_BYTES));
    }

    /**
     * Counts what is stored from the site; past the budget the reading stops (a site that answers forever, or
     * with huge pages, cannot fill the database).
     * @param array<string,mixed> $options
     */
    private function spend(array &$options, int $bytes): void
    {
        $options['bytes'] = (int)($options['bytes'] ?? 0) + $bytes;
        if ($options['bytes'] > self::MAX_TOTAL_BYTES) {
            throw new \RuntimeException(PanelText::t('Il sito è troppo grande per un\'importazione sola (più di {n} MB di contenuti): usa il file di esportazione per una parte dei contenuti alla volta.', ['n' => intdiv(self::MAX_TOTAL_BYTES, 1048576)]));
        }
    }

    /** @param array<string,mixed> $options */
    private function note(array &$options, string $note): void
    {
        if (count((array)$options['notes']) < 20) {
            $options['notes'][] = $note;
        }
    }

    /**
     * Pages or posts, 50 at a time: the original text with the password (context=edit), the page as visitors get it
     * without (shortcodes and blocks already turned into HTML).
     * @param array<string,mixed> $options
     */
    private function readContent(int $id, string $kind, int $page, array &$options, ?string $auth, float $until): bool
    {
        $type = $kind === 'pages' ? 'page' : 'post';
        $edit = $auth !== null && ($options['caps'][$type === 'page' ? 'edit_pages' : 'edit_posts'] ?? false);
        $query = [
            'per_page' => self::PER_PAGE, 'page' => $page, 'orderby' => 'id', 'order' => 'asc', 'context' => $edit ? 'edit' : 'view',
            '_fields' => 'id,parent,status,slug,link,title,content,excerpt,date_gmt,featured_media,yoast_head_json',
        ];
        if ($edit) {
            $query['status'] = self::STATUSES;
        }
        [$status, $data, $error] = $this->api($options, $edit ? $auth : null)->get('/wp/v2/' . $kind, $query, $until);
        if ($status === 400 && is_array($data) && ($data['code'] ?? '') === 'rest_post_invalid_page_number') {
            return false;
        }
        if ($error !== null || !is_array($data) || !array_is_list($data)) {
            if ($page === 1 && $type === 'page' && in_array($status, [401, 403, 404], true)) {
                throw new \RuntimeException(PanelText::t('Il sito non lascia leggere le pagine dall\'API REST ({error}). Usa il file di esportazione.', ['error' => ($error ?? PanelText::t('risposta inattesa'))]));
            }
            if ($page === 1 && $type === 'post' && in_array($status, [401, 403, 404], true)) {
                $this->note($options, PanelText::t('Articoli non letti: {error}.', ['error' => ($error ?? PanelText::t('risposta inattesa'))]));
                return false;
            }
            $vars = ['error' => ($error ?? PanelText::t('risposta inattesa'))];
            throw new \RuntimeException($type === 'page'
                ? PanelText::t('Lettura delle pagine interrotta: {error}. Riprova più tardi, oppure usa il file di esportazione.', $vars)
                : PanelText::t('Lettura degli articoli interrotta: {error}. Riprova più tardi, oppure usa il file di esportazione.', $vars), $status === 0 || $status >= 500 ? self::RETRY : 0);
        }
        $db = $this->app->db();
        $count = (int)$db->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post')", [$id]);
        foreach ($data as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (++$count > WordPressImport::MAX_CONTENT) {
                throw new \RuntimeException(PanelText::t('Troppe pagine e articoli (al massimo {n}).', ['n' => WordPressImport::MAX_CONTENT]));
            }
            $status = is_string($row['status'] ?? null) ? $row['status'] : 'publish';
            $content = self::field($row['content'] ?? '', $edit);
            $this->spend($options, strlen($content) + 2000);
            $date = is_string($row['date_gmt'] ?? null) ? str_replace('T', ' ', substr($row['date_gmt'], 0, 19)) : '';
            $yoast = is_array($row['yoast_head_json'] ?? null) ? $row['yoast_head_json'] : [];
            $db->insert('import_items', self::item($id, $type, [
                'wp_id' => self::wpId($row['id'] ?? 0), 'parent_wp_id' => self::wpId($row['parent'] ?? 0), 'wp_status' => mb_substr($status, 0, 20),
                'title' => WpContent::plain(self::field($row['title'] ?? '', $edit), 255),
                'slug' => mb_substr(is_string($row['slug'] ?? null) ? $row['slug'] : '', 0, 191),
                'link' => mb_substr(is_string($row['link'] ?? null) ? $row['link'] : '', 0, 1000),
                'date_gmt' => preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $date) === 1 && !str_starts_with($date, '0000') && $date <= gmdate('Y-m-d H:i:s') && $status !== 'future' ? $date : null,
                'content' => strlen($content) > PageValidator::MAX_FIELD ? '' : $content,
                'meta' => (string)json_encode([
                    'excerpt' => WpContent::plain(self::field($row['excerpt'] ?? '', $edit), 500),
                    'desc' => WpContent::plain(is_string($yoast['description'] ?? null) ? $yoast['description'] : '', 500),
                    'seo_title' => WpContent::plain(is_string($yoast['title'] ?? null) ? $yoast['title'] : '', 255),
                    'thumb' => self::wpId($row['featured_media'] ?? 0),
                    'too_big' => strlen($content) > PageValidator::MAX_FIELD,
                    'rendered' => !$edit,
                ], JSON_INVALID_UTF8_SUBSTITUTE),
                'selected' => $status === 'publish' ? 1 : 0, 'done' => 0,
            ]));
        }
        return count($data) >= self::PER_PAGE;
    }

    /** @param array<string,mixed> $options */
    private function readBlocks(int $id, int $page, array &$options, ?string $auth, float $until): bool
    {
        if ($auth === null || !($options['caps']['edit_posts'] ?? false)) {
            return false; // without the password, the content already has its reusable blocks put in
        }
        [$status, $data, $error] = $this->api($options, $auth)->get('/wp/v2/blocks', ['per_page' => self::PER_PAGE, 'page' => $page, 'context' => 'edit', 'status' => 'publish', '_fields' => 'id,title,content'], $until);
        if ($status === 400 || !is_array($data) || !array_is_list($data)) {
            if ($error !== null && $status !== 400) {
                $this->note($options, PanelText::t('Blocchi riutilizzabili non letti ({error}): dove le pagine li usano resteranno vuoti.', ['error' => $error]));
            }
            return false;
        }
        $count = (int)$this->app->db()->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = 'block'", [$id]);
        foreach ($data as $row) {
            if ($count >= self::MAX_BLOCKS) {
                $this->note($options, PanelText::t('Blocchi riutilizzabili: letti i primi {n}.', ['n' => self::MAX_BLOCKS]));
                return false;
            }
            if (is_array($row)) {
                $count++;
                $this->spend($options, strlen(self::field($row['content'] ?? '', true)));
                $this->app->db()->insert('import_items', self::item($id, 'block', [
                    'wp_id' => self::wpId($row['id'] ?? 0), 'wp_status' => 'publish', 'title' => WpContent::plain(self::field($row['title'] ?? '', true), 255),
                    'content' => mb_substr(self::field($row['content'] ?? '', true), 0, PageValidator::MAX_FIELD), 'done' => 1,
                ]));
            }
        }
        return count($data) >= self::PER_PAGE;
    }

    /**
     * The featured images the pages and posts name, 50 per request (only those: the media library may be huge).
     * @param array<string,mixed> $options
     */
    private function readThumbs(int $id, int $page, array &$options, ?string $auth, float $until): bool
    {
        $db = $this->app->db();
        $ids = [];
        foreach ($db->fetchAll("SELECT meta FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post')", [$id]) as $r) {
            $thumb = (int)(json_decode((string)$r['meta'], true)['thumb'] ?? 0);
            if ($thumb > 0) {
                $ids[$thumb] = true;
            }
        }
        $chunks = array_chunk(array_slice(array_keys($ids), 0, WordPressImport::MAX_MEDIA), self::PER_PAGE);
        $chunk = $chunks[$page - 1] ?? [];
        if ($chunk === []) {
            return false;
        }
        [, $data, $error] = $this->api($options, $auth)->get('/wp/v2/media', ['include' => implode(',', $chunk), 'per_page' => self::PER_PAGE, '_fields' => 'id,source_url'], $until);
        if ($error !== null || !is_array($data) || !array_is_list($data)) {
            $this->note($options, PanelText::t('Alcune immagini in evidenza non sono state trovate ({error}).', ['error' => ($error ?? PanelText::t('risposta inattesa'))]));
        } else {
            foreach ($data as $row) {
                $url = is_array($row) && is_string($row['source_url'] ?? null) ? $row['source_url'] : '';
                if ($url !== '' && strlen($url) <= 1000 && preg_match('#^https?://#i', $url) === 1) {
                    $db->insert('import_items', self::item($id, 'media', [
                        'wp_id' => self::wpId($row['id'] ?? 0), 'title' => mb_substr(rawurldecode(basename((string)parse_url($url, PHP_URL_PATH))), 0, 255), 'link' => $url, 'done' => 0,
                    ]));
                }
            }
        }
        return $page < count($chunks);
    }

    /** @param array<string,mixed> $options */
    private function readPlugins(int $id, array &$options, ?string $auth, float $until): bool
    {
        if ($auth === null || !($options['caps']['activate_plugins'] ?? false)) {
            return false;
        }
        [, $data, $error] = $this->api($options, $auth)->get('/wp/v2/plugins', ['context' => 'view', '_fields' => 'plugin,status,name,version'], $until);
        if ($error !== null || !is_array($data) || !array_is_list($data)) {
            $this->note($options, PanelText::t('Elenco dei plugin non letto ({error}): i plugin del rapporto sono dedotti dai file che le pagine caricano.', ['error' => ($error ?? PanelText::t('risposta inattesa'))]));
            return false;
        }
        foreach (array_slice($data, 0, 300) as $row) {
            $folder = is_array($row) ? MigrationReport::pluginFolder(is_string($row['plugin'] ?? null) ? $row['plugin'] : '') : '';
            if ($folder === '') {
                continue;
            }
            $this->app->db()->insert('import_items', self::item($id, 'plugin', [
                'wp_status' => is_string($row['status'] ?? null) ? mb_substr($row['status'], 0, 20) : null,
                'title' => WpContent::plain(is_string($row['name'] ?? null) ? $row['name'] : $folder, 255), 'slug' => $folder,
                'meta' => (string)json_encode(['version' => WpContent::plain(is_string($row['version'] ?? null) ? $row['version'] : '', 30)]), 'done' => 1,
            ]));
        }
        $this->readTheme($id, $options, $auth, $until);
        return false;
    }

    /**
     * The active theme (and its parent, for a child theme) and the CSS added in the Site Editor: a block theme
     * prints that CSS inside its global styles, where the public pages cannot tell it apart.
     * @param array<string,mixed> $options
     */
    private function readTheme(int $id, array &$options, string $auth, float $until): void
    {
        $api = $this->api($options, $auth);
        [, $data] = $api->get('/wp/v2/themes', ['status' => 'active', '_fields' => 'stylesheet,template,name,_links'], $until);
        $theme = is_array($data) && array_is_list($data) && is_array($data[0] ?? null) ? $data[0] : null;
        if ($theme === null) {
            return;
        }
        $db = $this->app->db();
        $row = $db->fetch("SELECT id, content FROM {import_items} WHERE import_id = ? AND kind = 'report'", [$id]);
        $analysis = (array)json_decode((string)($row['content'] ?? ''), true) + MigrationReport::emptyAnalysis();
        foreach ([$theme['template'] ?? null, $theme['stylesheet'] ?? null] as $folder) {
            $folder = is_string($folder) ? MigrationReport::pluginFolder($folder) : '';
            if ($folder !== '' && !in_array($folder, $analysis['themes'], true) && count($analysis['themes']) < 10) {
                $analysis['themes'][] = $folder;
            }
        }
        if ($row !== null) {
            $db->update('import_items', ['content' => (string)json_encode($analysis, JSON_INVALID_UTF8_SUBSTITUTE)], ['id' => (int)$row['id']]);
        }
        $href = $theme['_links']['wp:user-global-styles'][0]['href'] ?? null;
        $gsId = is_string($href) && preg_match('#/(\d{1,10})/?$#', $href, $m) === 1 ? $m[1] : null;
        if ($gsId === null) {
            return;
        }
        [, $styles] = $api->get('/wp/v2/global-styles/' . $gsId, ['context' => 'edit', '_fields' => 'styles'], $until);
        $css = is_array($styles) && is_string($styles['styles']['css'] ?? null) ? trim($styles['styles']['css']) : '';
        if ($css === '') {
            return;
        }
        $hash = 'h:' . sha1($css);
        if ((int)$db->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = 'snippet' AND slug = ?", [$id, $hash]) === 0) {
            $this->spend($options, strlen($css));
            $this->saveCode($id, 'css', $css, ['title' => PanelText::t('CSS aggiuntivo dell\'editor del sito'), 'slug' => $hash, 'wp_status' => 'active'], ['source' => 'site-editor']);
        }
    }

    /**
     * Snippets of the Code Snippets plugin: their code is kept as text for the report (PHP never runs anywhere).
     * @param array<string,mixed> $options
     */
    private function readSnippets(int $id, int $page, array &$options, ?string $auth, float $until): bool
    {
        if ($auth === null || !in_array('code-snippets/v1', (array)$options['namespaces'], true)) {
            return false;
        }
        [, $data, $error] = $this->api($options, $auth)->get('/code-snippets/v1/snippets', ['per_page' => self::PER_PAGE, 'page' => $page], $until);
        if ($error !== null || !is_array($data) || !array_is_list($data)) {
            $this->note($options, PanelText::t('Snippet di Code Snippets non letti ({error}): serve un utente amministratore.', ['error' => ($error ?? PanelText::t('risposta inattesa'))]));
            return false;
        }
        $db = $this->app->db();
        foreach ($data as $row) {
            if (!is_array($row) || ($row['trashed'] ?? false) === true) {
                continue;
            }
            $count = (int)$db->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = 'snippet'", [$id]);
            if ($count >= 200) {
                return false;
            }
            $scope = is_string($row['scope'] ?? null) ? $row['scope'] : 'global';
            $this->spend($options, min(MigrationReport::MAX_CODE, strlen(is_string($row['code'] ?? null) ? $row['code'] : '')));
            $this->saveCode($id, MigrationReport::snippetType($scope), is_string($row['code'] ?? null) ? $row['code'] : '', [
                'title' => WpContent::plain(is_string($row['name'] ?? null) ? $row['name'] : 'Snippet ' . self::wpId($row['id'] ?? 0), 255),
                'wp_id' => self::wpId($row['id'] ?? 0), 'wp_status' => ($row['active'] ?? false) === true ? 'active' : 'inactive',
            ], ['source' => 'code-snippets', 'scope' => mb_substr($scope, 0, 30), 'desc' => WpContent::plain(is_string($row['desc'] ?? null) ? $row['desc'] : '', 500)]);
        }
        return count($data) >= self::PER_PAGE;
    }

    /**
     * A piece of code for the report: PHP with what it seems to do, JS/CSS/HTML with what would stop it in Aktora.
     * @param array<string,mixed> $columns
     * @param array<string,mixed> $meta
     */
    private function saveCode(int $id, string $type, string $code, array $columns, array $meta): void
    {
        $cut = strlen($code) > MigrationReport::MAX_CODE;
        $code = $cut ? mb_strcut($code, 0, MigrationReport::MAX_CODE) : $code;
        $importable = in_array($type, ['js', 'css', 'html'], true) && !$cut && trim($code) !== '';
        $meta += [
            'type' => $type, 'cut' => $cut, 'importable' => $importable,
            'hints' => $type === 'php' ? MigrationReport::phpHints($code) : [],
            'warnings' => $type === 'php' || $type === 'cond' ? [] : MigrationReport::codeWarnings($this->app, $type, $code),
        ];
        $this->app->db()->insert('import_items', self::item($id, 'snippet', $columns + ['content' => $code, 'meta' => (string)json_encode($meta, JSON_INVALID_UTF8_SUBSTITUTE), 'done' => 0]));
    }

    /**
     * Redirects of the Redirection plugin. Aktora takes exact addresses to a page, a path or an https site, and 410;
     * regular expressions and conditions (login, browser, referrer…) are listed as not importable.
     * @param array<string,mixed> $options
     */
    private function readRules(int $id, int $page, array &$options, ?string $auth, float $until): bool
    {
        if ($auth === null || !in_array('redirection/v1', (array)$options['namespaces'], true)) {
            return false;
        }
        [, $data, $error] = $this->api($options, $auth)->get('/redirection/v1/redirect', ['per_page' => self::RULES_PER_PAGE, 'page' => $page - 1, 'orderby' => 'id', 'direction' => 'asc'], $until);
        $items = is_array($data) ? ($data['items'] ?? null) : null;
        if ($error !== null || !is_array($items) || !array_is_list($items)) {
            $this->note($options, PanelText::t('Redirect di Redirection non letti ({error}): serve un utente amministratore.', ['error' => ($error ?? PanelText::t('risposta inattesa'))]));
            return false;
        }
        $db = $this->app->db();
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ((int)$db->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = 'redirect'", [$id]) >= \Aktora\Redirects\Redirects::IMPORT_MAX_ROWS) {
                $this->note($options, PanelText::t('Redirect di Redirection: letti i primi {n}.', ['n' => \Aktora\Redirects\Redirects::IMPORT_MAX_ROWS]));
                return false;
            }
            $source = is_string($row['url'] ?? null) ? $row['url'] : '';
            $action = is_string($row['action_type'] ?? null) ? $row['action_type'] : '';
            $code = (int)($row['action_code'] ?? 301);
            $target = is_array($row['action_data'] ?? null) && is_string($row['action_data']['url'] ?? null) ? $row['action_data']['url'] : '';
            $path = (string)(parse_url($source, PHP_URL_PATH) ?? '');
            $reason = match (true) {
                $path === '' || $path === '/' => PanelText::t('la home: in {brand} la home è una pagina, non si reindirizza', ['brand' => \Aktora\Core\Brand::NAME]),
                ($row['regex'] ?? false) === true => PanelText::t('espressione regolare: in {brand} ci sono solo redirect esatti e per prefisso', ['brand' => \Aktora\Core\Brand::NAME]),
                ($row['match_type'] ?? 'url') !== 'url' => PanelText::t('dipende da una condizione (accesso, browser, provenienza…), che {brand} non ha', ['brand' => \Aktora\Core\Brand::NAME]),
                $action === 'error' && $code !== 410 => PanelText::t('risposta di errore {code}: in {brand} basta non avere la pagina', ['code' => $code, 'brand' => \Aktora\Core\Brand::NAME]),
                $action !== 'url' && $action !== 'error' => PanelText::t('azione "{action}" non riproducibile', ['action' => WpContent::plain($action, 20)]),
                $action === 'url' && $target === '' => PanelText::t('senza destinazione'),
                default => null,
            };
            $enabled = ($row['enabled'] ?? true) === true;
            $db->insert('import_items', self::item($id, 'redirect', [
                'wp_id' => self::wpId($row['id'] ?? 0), 'wp_status' => $enabled ? 'enabled' : 'disabled',
                'title' => WpContent::plain(is_string($row['title'] ?? null) ? $row['title'] : '', 255),
                'link' => mb_substr($source, 0, 1000), 'content' => mb_substr($target, 0, 1000),
                'meta' => (string)json_encode(['code' => $action === 'error' ? 410 : $code, 'reason' => $reason], JSON_INVALID_UTF8_SUBSTITUTE),
                // A rule to another site is offered, never ticked: the admin chooses it knowingly.
                'selected' => $reason === null && $enabled && !self::external($target, (string)parse_url((string)$options['api_root'], PHP_URL_HOST)) ? 1 : 0, 'done' => 0,
            ]));
        }
        $total = (int)($data['total'] ?? 0);
        return count($items) >= self::RULES_PER_PAGE && $page * self::RULES_PER_PAGE < $total;
    }

    /**
     * The home and a few published pages as visitors get them: what the theme's and plugins' PHP adds shows there.
     * @param array<string,mixed> $job
     * @param array<string,mixed> $options
     */
    private function readSample(int $id, array $job, int $page, array &$options, float $until): bool
    {
        $db = $this->app->db();
        if ($page === 1) {
            $urls = [rtrim((string)$job['base_url'], '/') . '/'];
            foreach ($db->fetchAll("SELECT link FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post') AND wp_status = 'publish' AND link IS NOT NULL ORDER BY kind, id LIMIT 40", [$id]) as $r) {
                $url = (string)$r['link'];
                if (count($urls) < MigrationReport::SAMPLE_PAGES && !in_array($url, $urls, true) && str_starts_with(strtolower($url), 'http')) {
                    $urls[] = $url;
                }
            }
            $options['sample_urls'] = $urls;
        }
        $urls = (array)($options['sample_urls'] ?? []);
        $url = (string)($urls[$page - 1] ?? '');
        if ($url === '') {
            return false;
        }
        $row = $db->fetch("SELECT id, content FROM {import_items} WHERE import_id = ? AND kind = 'report'", [$id]);
        $analysis = (array)json_decode((string)($row['content'] ?? ''), true) + MigrationReport::emptyAnalysis();
        $host = (string)parse_url((string)$job['base_url'], PHP_URL_HOST);
        [$html, $error] = ($this->fetcherFor)($host, self::MAX_PAGE_BYTES)->fetch((string)preg_replace('#^http://#i', 'https://', $url), $until);
        if ($html === null) {
            $analysis['failed'][] = ['url' => mb_substr($url, 0, 300), 'error' => (string)$error];
        } else {
            $analysis['sampled'][] = mb_substr($url, 0, 300);
            [$analysis, $code] = MigrationReport::analyzePage($html, $host, $analysis);
            $title = $page === 1 ? '' : (string)$db->value("SELECT title FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post') AND link = ?", [$id, $url]);
            foreach ($code as $hash => [$kind, $text]) {
                $seen = (int)$db->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = 'snippet' AND slug = ?", [$id, 'h:' . $hash]);
                $found = (int)$db->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind = 'snippet' AND wp_id = 0", [$id]);
                if ($seen > 0 || $found >= MigrationReport::MAX_SCRIPTS) {
                    continue;
                }
                $isCss = $kind === 'customizer';
                $this->saveCode($id, $isCss ? 'css' : 'js', $text, [
                    'title' => $isCss ? PanelText::t('CSS aggiuntivo del tema') : mb_substr($page === 1 ? PanelText::t('Script nella home') : ($title !== '' ? PanelText::t('Script nella pagina "{title}"', ['title' => $title]) : PanelText::t('Script nella pagina {url}', ['url' => $url])), 0, 255),
                    'slug' => 'h:' . $hash, 'wp_status' => 'active', 'link' => mb_substr($url, 0, 1000),
                ], ['source' => $isCss ? 'customizer' : 'page']);
            }
        }
        $db->update('import_items', ['content' => (string)json_encode($analysis, JSON_INVALID_UTF8_SUBSTITUTE)], ['id' => (int)$row['id']]);
        return $page < count($urls);
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $options
     */
    /**
     * The summary, prepared a few pages at a time (a large site would not fit in one request). Returns whether
     * there is more to prepare.
     * @param array<string,mixed> $job
     * @param array<string,mixed> $options
     */
    private function finishReading(int $id, array $job, array &$options, float $until): bool
    {
        $db = $this->app->db();
        if (!isset($options['preparing'])) {
            if ((int)$db->value("SELECT COUNT(*) FROM {import_items} WHERE import_id = ? AND kind IN ('page', 'post')", [$id]) === 0) {
                throw new \RuntimeException(($options['auth'] ?? false) ? PanelText::t('Il sito non ha pagine né articoli da importare.') : PanelText::t('Il sito non ha pagine né articoli da importare tra quelli pubblicati (per le bozze serve la password per le applicazioni).'));
            }
            $analysis = (array)json_decode((string)$db->value("SELECT content FROM {import_items} WHERE import_id = ? AND kind = 'report'", [$id]), true);
            $options['language'] = is_string($analysis['lang'] ?? null) ? $analysis['lang'] : 'it';
            $options['preparing'] = true;
            unset($options['sample_urls'], $options['read_page']);
        }
        $db->update('imports', ['options' => (string)json_encode($options)], ['id' => $id]);
        $lang = (string)$options['language'];
        $done = $db->transaction(fn(): bool => $this->import->prepare($id, (string)$job['base_url'], $lang, min($until, microtime(true) + 8.0)));
        // prepare() added the other domains the content uses.
        foreach ((array)($this->import->find($id)['options'] ?? []) as $k => $v) {
            $options[(string)$k] = $v;
        }
        if ($done) {
            unset($options['preparing']);
        }
        return !$done;
    }

    /** Whether a Redirection target leaves the old site. */
    private static function external(string $target, string $host): bool
    {
        $h = parse_url(str_starts_with($target, '//') ? 'https:' . $target : $target, PHP_URL_HOST);
        $bare = static fn(string $x): string => strtolower((string)preg_replace('/^www\./i', '', $x));
        return is_string($h) && $bare($h) !== $bare($host);
    }

    /** Reading content: the raw field with context=edit, what visitors get otherwise. */
    private static function field(mixed $value, bool $raw): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value)) {
            return '';
        }
        $v = $raw ? ($value['raw'] ?? $value['rendered'] ?? '') : ($value['rendered'] ?? '');
        return is_string($v) ? $v : '';
    }

    private static function wpId(mixed $value): int
    {
        $s = is_scalar($value) ? trim((string)$value) : '';
        return ctype_digit($s) && strlen($s) <= 10 && (int)$s <= 2147483647 ? (int)$s : 0;
    }

    /**
     * @param array<string,mixed> $columns
     * @return array<string,mixed>
     */
    private static function item(int $id, string $kind, array $columns): array
    {
        return $columns + [
            'import_id' => $id, 'kind' => $kind, 'wp_id' => 0, 'parent_wp_id' => 0, 'wp_status' => null, 'title' => null, 'slug' => null,
            'link' => null, 'date_gmt' => null, 'content' => null, 'meta' => null, 'selected' => 0, 'done' => 1, 'result_id' => null, 'note' => null,
        ];
    }
}
