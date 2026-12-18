<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Seo;

use Aktora\Core\App;
use Aktora\Core\Request;
use Aktora\Core\Response;

/**
 * Known crawlers: which AI bots robots.txt turns away, an optional 403 for those that ignore it, and a log of
 * the visits of known bots (recognized by user agent, which anyone can forge: the log is indicative).
 */
final class Crawlers
{
    public const PURPOSES = [
        'training' => 'Addestramento dei modelli',
        'search' => 'Ricerca con AI',
        'user' => 'Richieste degli utenti',
        'search_engine' => 'Motori di ricerca',
    ];

    /** A purpose in the language of the panel (PURPOSES stays the list of the purposes). */
    public static function purposeLabel(string $purpose): string
    {
        return match ($purpose) {
            'training' => \Aktora\I18n\PanelText::t('Addestramento dei modelli'),
            'search' => \Aktora\I18n\PanelText::t('Ricerca con AI'),
            'user' => \Aktora\I18n\PanelText::t('Richieste degli utenti'),
            'search_engine' => \Aktora\I18n\PanelText::t('Motori di ricerca'),
            default => $purpose,
        };
    }

    /**
     * id => [robots.txt token, owner, purpose, user-agent token or null when the token only exists in robots.txt].
     * Order matters for recognition: the first user-agent token found wins.
     */
    public const BOTS = [
        'gptbot' => ['GPTBot', 'OpenAI', 'training', 'GPTBot'],
        'claudebot' => ['ClaudeBot', 'Anthropic', 'training', 'ClaudeBot'],
        'anthropic-ai' => ['anthropic-ai', 'Anthropic', 'training', 'anthropic-ai'],
        'google-extended' => ['Google-Extended', 'Google', 'training', null],
        'applebot-extended' => ['Applebot-Extended', 'Apple', 'training', null],
        'ccbot' => ['CCBot', 'Common Crawl', 'training', 'CCBot'],
        'meta-externalagent' => ['Meta-ExternalAgent', 'Meta', 'training', 'meta-externalagent'],
        'bytespider' => ['Bytespider', 'ByteDance', 'training', 'Bytespider'],
        'amazonbot' => ['Amazonbot', 'Amazon', 'training', 'Amazonbot'],
        'cohere-ai' => ['cohere-ai', 'Cohere', 'training', 'cohere-ai'],
        'oai-searchbot' => ['OAI-SearchBot', 'OpenAI', 'search', 'OAI-SearchBot'],
        'claude-searchbot' => ['Claude-SearchBot', 'Anthropic', 'search', 'Claude-SearchBot'],
        'perplexitybot' => ['PerplexityBot', 'Perplexity', 'search', 'PerplexityBot'],
        'duckassistbot' => ['DuckAssistBot', 'DuckDuckGo', 'search', 'DuckAssistBot'],
        'chatgpt-user' => ['ChatGPT-User', 'OpenAI', 'user', 'ChatGPT-User'],
        'claude-user' => ['Claude-User', 'Anthropic', 'user', 'Claude-User'],
        'perplexity-user' => ['Perplexity-User', 'Perplexity', 'user', 'Perplexity-User'],
        'mistralai-user' => ['MistralAI-User', 'Mistral', 'user', 'MistralAI-User'],
        'googlebot' => ['Googlebot', 'Google', 'search_engine', 'Googlebot'],
        'bingbot' => ['bingbot', 'Microsoft', 'search_engine', 'bingbot'],
        'applebot' => ['Applebot', 'Apple', 'search_engine', 'Applebot'],
        'duckduckbot' => ['DuckDuckBot', 'DuckDuckGo', 'search_engine', 'DuckDuckBot'],
        'yandexbot' => ['YandexBot', 'Yandex', 'search_engine', 'YandexBot'],
        'baiduspider' => ['Baiduspider', 'Baidu', 'search_engine', 'Baiduspider'],
    ];

    /** Crawlers cache robots.txt for up to a day (RFC 9309): visits within this window after a block are expected. */
    public const GRACE_SECONDS = 86400;
    public const KEEP_DAYS = 90;
    public const ROBOTS_EXTRA_MAX = 10000;
    /** Paths that are not the public site: never screened nor logged. */
    private const PRIVATE_PREFIXES = ['/admin', '/install', '/oauth', '/mcp', '/.well-known', '/forms', '/wp-ajax', '/assets', '/aktora'];

    public function __construct(private App $app)
    {
    }

    /** @return array<string, array{0:string,1:string,2:string,3:?string}> the bots robots.txt can turn away */
    public static function blockable(): array
    {
        return array_filter(self::BOTS, static fn(array $b): bool => $b[2] !== 'search_engine');
    }

    public static function identify(string $userAgent): ?string
    {
        if ($userAgent === '') {
            return null;
        }
        foreach (self::BOTS as $id => $bot) {
            if ($bot[3] !== null && stripos($userAgent, $bot[3]) !== false) {
                return $id;
            }
        }
        return null;
    }

    public static function isPublicPath(string $path): bool
    {
        foreach (self::PRIVATE_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Blocked bots with the time each was blocked (setting "ai_bots_blocked", JSON {id: unix time}); unknown ids
     * and search engines are dropped.
     * @return array<string,int>
     */
    public function blocked(): array
    {
        $raw = json_decode($this->app->settings()->get('ai_bots_blocked', ''), true);
        $out = [];
        if (is_array($raw)) {
            foreach (self::blockable() as $id => $_) {
                if (isset($raw[$id]) && is_int($raw[$id])) {
                    $out[$id] = $raw[$id];
                }
            }
        }
        return $out;
    }

    public function enforcing(): bool
    {
        return $this->app->settings()->get('ai_bots_enforce', '0') === '1';
    }

    public function logging(): bool
    {
        return $this->app->settings()->get('crawler_log_enabled', '1') === '1';
    }

    /**
     * Called for every public GET/HEAD: logs known bots and, when enforcement is on, answers 403 to blocked ones.
     * robots.txt itself is always served, so a bot can learn it is not welcome.
     */
    public function screen(Request $request): ?Response
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true) || !self::isPublicPath($request->path)) {
            return null;
        }
        $bot = self::identify($request->userAgent());
        if ($bot === null) {
            return null;
        }
        $isRobots = $request->path === '/robots.txt';
        $refuse = !$isRobots && $this->enforcing() && isset($this->blocked()[$bot]);
        if ($this->logging()) {
            $this->record($bot, $request->path, $isRobots, $refuse);
        }
        if (!$refuse) {
            return null;
        }
        return Response::text("Accesso non consentito a " . self::BOTS[$bot][0] . ": vedi /robots.txt.\n", 403)
            ->withHeader('Cache-Control', 'no-store');
    }

    private function record(string $bot, string $path, bool $isRobots, bool $refused): void
    {
        if (strlen($path) > 191 || !mb_check_encoding($path, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            $path = '(indirizzo troppo lungo o non valido)';
        }
        $db = $this->app->db();
        $now = $db->now();
        $day = gmdate('Y-m-d');
        $hits = $isRobots ? 0 : 1;
        $reads = $isRobots ? 1 : 0;
        $ref = $refused ? 1 : 0;
        try {
            $sql = $isRobots
                ? 'UPDATE {crawler_hits} SET robots_reads = robots_reads + 1 WHERE bot = ? AND day = ?'
                : 'UPDATE {crawler_hits} SET hits = hits + 1, refused = refused + ?, last_path = ?, last_seen = ? WHERE bot = ? AND day = ?';
            $params = $isRobots ? [$bot, $day] : [$ref, $path, $now, $bot, $day];
            if ($db->run($sql, $params)->rowCount() > 0) {
                return;
            }
            $db->insert('crawler_hits', [
                'bot' => $bot, 'day' => $day, 'hits' => $hits, 'robots_reads' => $reads, 'refused' => $ref,
                'last_path' => $isRobots ? null : $path, 'last_seen' => $isRobots ? null : $now,
            ]);
        } catch (\Throwable) {
            // A concurrent first visit of the same bot on the same day, or a full disk: the request goes on.
        }
    }

    /**
     * Per bot over the last $days days, most active first; only bots that came at all.
     * @return list<array{id:string, hits:int, robots_reads:int, refused:int, last_seen:?string, last_path:?string, ignores_block:bool}>
     */
    public function report(int $days = 30): array
    {
        $since = gmdate('Y-m-d', time() - ($days - 1) * 86400);
        $rows = $this->app->db()->fetchAll(
            'SELECT bot, SUM(hits) AS hits, SUM(robots_reads) AS robots_reads, SUM(refused) AS refused, MAX(last_seen) AS last_seen
             FROM {crawler_hits} WHERE day >= ? GROUP BY bot',
            [$since]
        );
        $blocked = $this->blocked();
        $out = [];
        foreach ($rows as $r) {
            $id = (string)$r['bot'];
            if (!isset(self::BOTS[$id])) {
                continue;
            }
            $lastSeen = $r['last_seen'] !== null ? (string)$r['last_seen'] : null;
            $lastPath = $lastSeen !== null
                ? $this->app->db()->value('SELECT last_path FROM {crawler_hits} WHERE bot = ? AND last_seen = ? LIMIT 1', [$id, $lastSeen])
                : null;
            $seenAt = $lastSeen !== null ? strtotime($lastSeen . ' UTC') : false;
            $out[] = [
                'id' => $id,
                'hits' => (int)$r['hits'],
                'robots_reads' => (int)$r['robots_reads'],
                'refused' => (int)$r['refused'],
                'last_seen' => $lastSeen,
                'last_path' => $lastPath !== null && $lastPath !== false ? (string)$lastPath : null,
                // Came back for pages well after robots.txt told it not to (allowing a day for its robots.txt cache).
                'ignores_block' => isset($blocked[$id]) && $seenAt !== false && $seenAt > $blocked[$id] + self::GRACE_SECONDS,
            ];
        }
        usort($out, static fn(array $a, array $b): int => [$b['hits'], $b['robots_reads']] <=> [$a['hits'], $a['robots_reads']]);
        return $out;
    }

    public function clearLog(): void
    {
        $this->app->db()->run('DELETE FROM {crawler_hits}');
    }

    public function prune(int $days = self::KEEP_DAYS): int
    {
        return $this->app->db()->run('DELETE FROM {crawler_hits} WHERE day < ?', [gmdate('Y-m-d', time() - $days * 86400)])->rowCount();
    }

    /** The full robots.txt: fixed rules, blocked AI bots, the editor's own lines, the sitemap. */
    public function robotsTxt(string $sitemapUrl): string
    {
        $txt = "User-agent: *\nDisallow: /admin\nDisallow: /forms/\nDisallow: /wp-ajax\n";
        $blocked = array_keys($this->blocked());
        if ($blocked !== []) {
            $txt .= "\n# Bot AI bloccati (pannello: Crawler e AI)\n";
            foreach ($blocked as $id) {
                $txt .= 'User-agent: ' . self::BOTS[$id][0] . "\n";
            }
            $txt .= "Disallow: /\n";
        }
        $extra = self::cleanRobotsExtra($this->app->settings()->get('robots_extra', ''));
        if ($extra !== null && $extra !== '') {
            $txt .= "\n" . self::withOwnGroup($extra) . "\n";
        }
        return $txt . "\nSitemap: " . $sitemapUrl . "\n";
    }

    /**
     * A blank line does not end a group (RFC 9309): rules written before any "User-agent:" line would join the
     * group above, the blocked AI bots ("Allow: /" would unblock them, "Disallow: /x" would apply to them
     * only). Such lines get a group of their own, for every crawler.
     */
    private static function withOwnGroup(string $extra): string
    {
        foreach (explode("\n", $extra) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            return preg_match('/^user-agent\s*:/i', $line) === 1 ? $extra : "User-agent: *\n" . $extra;
        }
        return $extra;
    }

    /**
     * The editor's extra robots.txt lines, normalized: Unix line ends, no trailing spaces, at most one blank line
     * in a row. null when not acceptable (too long, not UTF-8, control characters).
     */
    public static function cleanRobotsExtra(string $text): ?string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (strlen($text) > self::ROBOTS_EXTRA_MAX || !mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $text) === 1) {
            return null;
        }
        $lines = array_map('rtrim', explode("\n", $text));
        $text = (string)preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines));
        return trim($text, "\n");
    }
}
