<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tools;

use Aktora\Core\App;
use Aktora\I18n\PanelText;

/**
 * "Recensioni Google" (as the WP Google Reviews plugin): rating and up to five reviews of one place from the Places
 * API (New), with the site's own key (stored encrypted). Google is asked only by the site, never by the visitor's
 * browser: once a day, after a response has been sent, or from the panel ("Aggiorna ora"); pages show the saved
 * copy. Field mask fixed and minimal (each extra field may change the price). Google's attribution (logo and link
 * to the place) is always shown and texts are never changed; reviewers' photos are replaced by initials.
 */
final class Reviews
{
    public const API = 'https://places.googleapis.com/v1/';
    public const FIELD_MASK = 'id,displayName,rating,userRatingCount,reviews,googleMapsUri';
    public const LAYOUTS = ['carousel' => 'Carosello', 'grid' => 'Griglia', 'list' => 'Elenco', 'badge' => 'Badge (solo voto)'];
    /** The words of the tag: <!--strumento:recensioni:griglia--> */
    public const TAG_LAYOUTS = ['carosello' => 'carousel', 'griglia' => 'grid', 'elenco' => 'list', 'badge' => 'badge'];
    private const REFRESH_EVERY = 86400;
    /** After a failed update, the next try waits this long (an invalid key must not hammer Google). */
    private const RETRY_AFTER = 3600;
    private const TIMEOUT = 15;

    /** @var \Closure(string, string, array<string,string>, ?string): array{status:int, body:string, error:?string} */
    private \Closure $transport;

    /** @param null|\Closure(string $method, string $url, array<string,string> $headers, ?string $body): array{status:int, body:string, error:?string} $transport */
    public function __construct(private App $app, ?\Closure $transport = null)
    {
        $this->transport = $transport ?? static fn(string $method, string $url, array $headers, ?string $body): array => self::curl($method, $url, $headers, $body);
    }

    public static function validPlaceId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_\-]{10,300}$/D', $id) === 1;
    }

    public function apiKey(): string
    {
        return $this->app->decryptSetting('reviews_api_key');
    }

    public function setApiKey(string $key): void
    {
        $this->app->settings()->set('reviews_api_key', $key === '' ? '' : $this->app->crypto()->encrypt($key));
    }

    public static function validApiKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_\-]{20,100}$/D', $key) === 1;
    }

    /**
     * Each language of the site has its own copy, asked of Google in that language: the main one under
     * "reviews_cache" (as before "Multilingua"), the others under "reviews_cache_{code}".
     */
    private function cacheKey(?string $lang): string
    {
        $main = $this->app->languages()->main();
        $lang = $lang ?? $main;
        return $lang === $main || preg_match('/^[a-z]{2,3}$/D', $lang) !== 1 ? 'reviews_cache' : 'reviews_cache_' . $lang;
    }

    /**
     * What was last saved from Google in a language (the main one by default), with when and the last error.
     * @return array{fetched_at: ?int, tried_at: ?int, error: string, place_id: string, data: ?array{name:string, rating:float, count:int, url:string, reviews: list<array{author:string, author_url:string, rating:int, when:string, published:string, text:string}>}}
     */
    public function cached(?string $lang = null): array
    {
        $raw = json_decode($this->app->settings()->get($this->cacheKey($lang), ''), true);
        $raw = is_array($raw) ? $raw : [];
        $data = is_array($raw['data'] ?? null) ? $raw['data'] : null;
        /** @var array{name:string, rating:float, count:int, url:string, reviews: list<array{author:string, author_url:string, rating:int, when:string, published:string, text:string}>}|null $data */
        return [
            'fetched_at' => is_int($raw['fetched_at'] ?? null) ? $raw['fetched_at'] : null,
            'tried_at' => is_int($raw['tried_at'] ?? null) ? $raw['tried_at'] : null,
            'error' => is_string($raw['error'] ?? null) ? $raw['error'] : '',
            'place_id' => is_string($raw['place_id'] ?? null) ? $raw['place_id'] : '',
            'data' => $data,
        ];
    }

    /** @param array<string,mixed> $c */
    private function saveCache(array $c, ?string $lang): void
    {
        $this->app->settings()->set($this->cacheKey($lang), (string)json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * The saved reviews in a language (the page's by default; the main one's while that language has none yet),
     * only if they belong to the chosen place (a new place_id shows nothing until its first update).
     * @return array{name:string, rating:float, count:int, url:string, reviews: list<array{author:string, author_url:string, rating:int, when:string, published:string, text:string}>}|null
     */
    public function data(?string $lang = null): ?array
    {
        $placeId = (string)($this->app->tools()->config('reviews')['place_id'] ?? '');
        foreach (array_unique([$lang ?? $this->app->text()->lang(), $this->app->languages()->main()]) as $l) {
            $c = $this->cached($l);
            if ($c['data'] !== null && $c['place_id'] === $placeId) {
                return $c['data'];
            }
        }
        return null;
    }

    public function due(?string $lang = null): bool
    {
        $placeId = (string)($this->app->tools()->config('reviews')['place_id'] ?? '');
        if (!$this->app->tools()->enabled('reviews') || !self::validPlaceId($placeId) || $this->apiKey() === '') {
            return false;
        }
        $c = $this->cached($lang);
        if ($c['tried_at'] !== null && $c['tried_at'] > time() - self::RETRY_AFTER) {
            return false;
        }
        return $c['place_id'] !== $placeId || $c['fetched_at'] === null || $c['fetched_at'] < time() - self::REFRESH_EVERY;
    }

    /**
     * After the response, when a language is due: one update per request (the first request to claim it), so a
     * site in three languages asks Google three times a day.
     */
    public function refreshIfDue(): void
    {
        $languages = $this->app->languages()->all();
        // After a failed update (an invalid key fails in every language) the whole site waits, not each language.
        foreach ($languages as $lang) {
            $c = $this->cached($lang);
            if ($c['error'] !== '' && $c['tried_at'] !== null && $c['tried_at'] > time() - self::RETRY_AFTER) {
                return;
            }
        }
        foreach ($languages as $lang) {
            if (!$this->due($lang)) {
                continue;
            }
            $db = $this->app->db();
            $k = $db->quoteIdent('key');
            $name = $this->cacheKey($lang);
            $old = $this->app->settings()->get($name, '');
            // Claim: mark the attempt now, only if nobody changed the cache meanwhile.
            $c = $this->cached($lang);
            $c['tried_at'] = time();
            $claim = (string)json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $won = $old === ''
                ? (function () use ($db, $k, $claim, $name): bool {
                    try {
                        $db->run("INSERT INTO {settings} ($k, value) VALUES (?, ?)", [$name, $claim]);
                        return true;
                    } catch (\Throwable) {
                        return false;
                    }
                })()
                : $db->run("UPDATE {settings} SET value = ? WHERE $k = ? AND value = ?", [$claim, $name, $old])->rowCount() === 1;
            if ($won) {
                $this->app->defer(function () use ($lang): void {
                    $this->refresh($lang);
                });
            }
            return;
        }
    }

    /**
     * Asks Google now, in one language or (null) in every language of the site. Returns '' or the (first) error,
     * which is also kept for the panel; old reviews stay on error.
     */
    public function refresh(?string $lang = null): string
    {
        if ($lang === null) {
            $first = '';
            foreach ($this->app->languages()->all() as $l) {
                $error = $this->refresh($l);
                $first = $first !== '' ? $first : $error;
            }
            return $first;
        }
        $placeId = (string)($this->app->tools()->config('reviews')['place_id'] ?? '');
        $key = $this->apiKey();
        $c = $this->cached($lang);
        $c['tried_at'] = time();
        if (!self::validPlaceId($placeId) || $key === '') {
            $c['error'] = PanelText::t('Manca la chiave API o l\'attività.');
            $this->saveCache($c, $lang);
            return $c['error'];
        }
        $code = preg_match('/^[a-z]{2,3}$/D', $lang) === 1 ? $lang : 'it';
        $res = ($this->transport)('GET', self::API . 'places/' . rawurlencode($placeId) . '?languageCode=' . $code, ['X-Goog-Api-Key' => $key, 'X-Goog-FieldMask' => self::FIELD_MASK], null);
        $error = self::apiError($res);
        $json = $error === '' ? json_decode($res['body'], true) : null;
        if ($error === '' && !is_array($json)) {
            $error = PanelText::t('Risposta di Google non leggibile.');
        }
        if (!is_array($json)) {
            $c['error'] = $error;
            $this->saveCache($c, $lang);
            $this->app->logger()->warning('Google reviews not updated: ' . $error);
            return $error;
        }
        $c['data'] = self::normalize($json);
        $c['place_id'] = $placeId;
        $c['fetched_at'] = time();
        $c['error'] = '';
        $this->saveCache($c, $lang);
        // Pages show the reviews from the page cache: the new ones must replace them.
        $this->app->pageCache()->clear();
        return '';
    }

    /**
     * Places matching a name (and town), to pick the place_id in the panel: at most 5.
     * @return array{0: list<array{id:string, name:string, address:string}>, 1: string} results, error
     */
    public function searchPlaces(string $query, string $key): array
    {
        $query = trim(mb_substr($query, 0, 200));
        if ($query === '' || $key === '') {
            return [[], PanelText::t('Scrivi il nome dell\'attività (e la città) e salva prima la chiave API.')];
        }
        $res = ($this->transport)('POST', self::API . 'places:searchText', [
            'X-Goog-Api-Key' => $key, 'X-Goog-FieldMask' => 'places.id,places.displayName,places.formattedAddress', 'Content-Type' => 'application/json',
        // Businesses that serve their customers at home show no address on Maps: Google leaves them out of a text
        // search unless asked.
        ], (string)json_encode(['textQuery' => $query, 'languageCode' => 'it', 'pageSize' => 5, 'includePureServiceAreaBusinesses' => true]));
        $error = self::apiError($res);
        $json = $error === '' ? json_decode($res['body'], true) : null;
        if ($error !== '' || !is_array($json)) {
            return [[], $error !== '' ? $error : PanelText::t('Risposta di Google non leggibile.')];
        }
        $out = [];
        foreach (is_array($json['places'] ?? null) ? array_slice($json['places'], 0, 5) : [] as $p) {
            $id = is_array($p) && is_string($p['id'] ?? null) ? $p['id'] : '';
            if (self::validPlaceId($id)) {
                $out[] = ['id' => $id, 'name' => self::text($p['displayName']['text'] ?? '', 200), 'address' => self::text($p['formattedAddress'] ?? '', 300) ?: PanelText::t('Senza indirizzo pubblico (attività a domicilio)')];
            }
        }
        return [$out, $out === [] ? PanelText::t('Nessuna attività trovata con questo nome.') : ''];
    }

    /** @param array{status:int, body:string, error:?string} $res */
    private static function apiError(array $res): string
    {
        if ($res['error'] !== null) {
            return PanelText::t('Google non raggiungibile: {error}', ['error' => $res['error']]);
        }
        $msg = '';
        $json = json_decode($res['body'], true);
        if (is_array($json) && is_string($json['error']['message'] ?? null)) {
            $msg = ' (' . self::text($json['error']['message'], 200) . ')';
        }
        // Google says why in error.details (ErrorInfo): the exact cause, and the project of the key.
        $reason = '';
        $project = '';
        foreach (is_array($json) ? (array)($json['error']['details'] ?? []) : [] as $d) {
            if (is_array($d) && is_string($d['reason'] ?? null) && preg_match('/^[A-Z_]{1,60}$/', $d['reason']) === 1) {
                $reason = $d['reason'];
                $consumer = $d['metadata']['consumer'] ?? $d['metadata']['containerInfo'] ?? '';
                $project = is_string($consumer) && preg_match('#^(?:projects/)?(\d{1,20})$#', $consumer, $m) === 1 ? ' ' . $m[1] : '';
            }
        }
        $why = match ($reason) {
            'SERVICE_DISABLED' => PanelText::t('Google ha rifiutato la richiesta: la Places API (New) non è attiva nel progetto Google{project} della chiave: attivala in Google Cloud Console → API e servizi → Libreria → "Places API (New)" (è diversa dalla vecchia "Places API").', ['project' => $project]),
            'BILLING_DISABLED' => PanelText::t('Google ha rifiutato la richiesta: il progetto Google{project} della chiave non ha la fatturazione attiva: collegalo a un account di fatturazione.', ['project' => $project]),
            'API_KEY_SERVICE_BLOCKED' => PanelText::t('Google ha rifiutato la richiesta: la chiave ha restrizioni API che non comprendono la Places API (New): aggiungila tra le API consentite della chiave.'),
            'API_KEY_HTTP_REFERRER_BLOCKED' => PanelText::t('Google ha rifiutato la richiesta: la chiave è limitata a dei siti web (referrer HTTP): {brand} chiama Google dal server, quindi serve una chiave senza questa restrizione o limitata per indirizzo IP.', ['brand' => \Aktora\Core\Brand::NAME]),
            'API_KEY_IP_ADDRESS_BLOCKED' => PanelText::t('Google ha rifiutato la richiesta: la chiave è limitata ad altri indirizzi IP: aggiungi quello di questo server.'),
            'API_KEY_INVALID' => PanelText::t('Google ha rifiutato la richiesta: la chiave non è valida: ricopiala da Google Cloud Console → API e servizi → Credenziali.'),
            default => '',
        };
        if ($why !== '') {
            return $why;
        }
        return match (true) {
            $res['status'] === 200 => '',
            in_array($res['status'], [400, 401, 403], true) => PanelText::t('Google ha rifiutato la richiesta: controlla la chiave API, che la Places API (New) sia attiva e la fatturazione abilitata{details}.', ['details' => $msg]),
            $res['status'] === 404 => PanelText::t('Attività non trovata: scegline un\'altra.'),
            $res['status'] === 429 => PanelText::t('Quota della Places API superata: si riprova più tardi.'),
            default => PanelText::t('Errore di Google ({status}){details}.', ['status' => $res['status'], 'details' => $msg]),
        };
    }

    /**
     * Only what is shown, cleaned: plain text, limited lengths, Google addresses only.
     * @param array<mixed> $json
     * @return array{name:string, rating:float, count:int, url:string, reviews: list<array{author:string, author_url:string, rating:int, when:string, published:string, text:string}>}
     */
    public static function normalize(array $json): array
    {
        $reviews = [];
        foreach (is_array($json['reviews'] ?? null) ? array_slice($json['reviews'], 0, 5) : [] as $r) {
            if (!is_array($r)) {
                continue;
            }
            $reviews[] = [
                'author' => self::text($r['authorAttribution']['displayName'] ?? '', 100),
                'author_url' => self::googleUrl($r['authorAttribution']['uri'] ?? ''),
                'rating' => max(1, min(5, (int)($r['rating'] ?? 0))),
                'when' => self::text($r['relativePublishTimeDescription'] ?? '', 60),
                'published' => is_string($r['publishTime'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}T/', $r['publishTime']) === 1 ? substr($r['publishTime'], 0, 10) : '',
                'text' => self::text($r['text']['text'] ?? ($r['originalText']['text'] ?? ''), 5000, true),
            ];
        }
        return [
            'name' => self::text($json['displayName']['text'] ?? '', 200),
            'rating' => is_numeric($json['rating'] ?? null) ? max(0.0, min(5.0, round((float)$json['rating'], 1))) : 0.0,
            'count' => is_numeric($json['userRatingCount'] ?? null) ? max(0, (int)$json['userRatingCount']) : 0,
            'url' => self::googleUrl($json['googleMapsUri'] ?? ''),
            'reviews' => $reviews,
        ];
    }

    private static function text(mixed $v, int $max, bool $multiline = false): string
    {
        if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) {
            return '';
        }
        $v = (string)preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]+/u', $multiline ? '' : ' ', $v);
        return trim(mb_substr($v, 0, $max));
    }

    /** Links to Google only (the place on Maps, the reviewer's profile). */
    private static function googleUrl(mixed $v): string
    {
        if (!is_string($v) || strlen($v) > 1000 || preg_match('#^https://(www\.|maps\.)?google\.[a-z.]{2,6}/|^https://maps\.app\.goo\.gl/#i', $v) !== 1 || preg_match('/[\x00-\x20"<>\x7F]/', $v) === 1) {
            return '';
        }
        return $v;
    }

    // ---- what pages show -------------------------------------------------------------------------------------

    /** The block for one tag, or '' (nothing saved yet: the tag simply disappears). */
    public function render(string $layout, int $n): string
    {
        $d = $this->data();
        if ($d === null) {
            return '';
        }
        $c = $this->app->tools()->config('reviews');
        $wanted = isset(self::LAYOUTS[$layout]) ? $layout : (string)($c['layout'] ?? 'carousel');
        // A name from the list, never the stored text: it ends up in a class attribute.
        $layout = 'carousel';
        foreach (array_keys(self::LAYOUTS) as $name) {
            if ($name === $wanted) {
                $layout = $name;
            }
        }
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $t = $this->app->text();
        $dec = $t->lang() === 'en' ? '.' : ',';
        $stars = fn(float $r): string => $this->stars($r, $dec);
        // Links checked again here, not only when saved: whatever ends up in the saved copy, only Google addresses.
        $d['url'] = self::googleUrl($d['url']);
        $summary = '<div class="ar-summary"><span class="ar-name">' . $e($d['name']) . '</span>'
            . '<span class="ar-score"><b>' . $e(number_format($d['rating'], 1, $dec, '')) . '</b>' . $stars($d['rating']) . '</span>'
            . '<span class="ar-count">' . $e($d['count'] === 1 ? $t->t('reviews.count_1') : $t->t('reviews.count_n', ['n' => number_format($d['count'], 0, $dec, $dec === ',' ? '.' : ',')])) . '</span></div>';
        $attribution = '<p class="ar-attribution">' . ($d['url'] !== '' ? '<a href="' . $e($d['url']) . '" target="_blank" rel="noopener noreferrer">' : '<span>')
            . self::GOOGLE_LOGO . '<span>' . $e($t->t('reviews.google')) . '</span>' . ($d['url'] !== '' ? '</a>' : '</span>') . '</p>';
        if ($layout === 'badge') {
            return '<div class="aktora-reviews ar-badge">' . $summary . $attribution . '</div>';
        }
        $min = max(1, min(5, (int)($c['min_rating'] ?? 1)));
        $limit = max(1, min(5, (int)($c['limit'] ?? 5)));
        $cards = '';
        $count = 0;
        foreach ($d['reviews'] as $r) {
            if ($r['rating'] < $min || $count >= $limit) {
                continue;
            }
            $count++;
            $initial = mb_strtoupper(mb_substr($r['author'] !== '' ? $r['author'] : '?', 0, 1));
            $hue = (int)hexdec(substr(hash('crc32b', $r['author']), 0, 4)) % 360;
            $r['author_url'] = self::googleUrl($r['author_url']);
            $name = $r['author_url'] !== '' ? '<a href="' . $e($r['author_url']) . '" target="_blank" rel="noopener noreferrer nofollow">' . $e($r['author']) . '</a>' : $e($r['author']);
            // Plain divs: a site's own CSS for <header> or <article> must not reach into the cards.
            $cards .= '<div class="ar-card"><div class="ar-head"><span class="ar-avatar" aria-hidden="true" style="background:hsl(' . $hue . ' 45% 42%)">' . $e($initial) . '</span>'
                . '<span class="ar-who"><span class="ar-author">' . $name . '</span><span class="ar-when">' . $e($r['when']) . '</span></span></div>'
                . $stars((float)$r['rating']) . ($r['text'] !== '' ? '<p class="ar-text">' . nl2br($e($r['text']), false) . '</p>' : '') . '</div>';
        }
        $id = 'aktora-reviews-' . $n;
        $track = '<div class="ar-cards" id="' . $id . '-cards"' . ($layout === 'carousel' ? ' tabindex="0" aria-label="' . $e($t->t('reviews.label')) . '"' : '') . '>' . $cards . '</div>';
        $nav = $layout === 'carousel' && $count > 1
            ? '<div class="ar-nav"><button type="button" class="ar-prev" aria-controls="' . $id . '-cards" aria-label="' . $e($t->t('reviews.prev')) . '">‹</button><button type="button" class="ar-next" aria-controls="' . $id . '-cards" aria-label="' . $e($t->t('reviews.next')) . '">›</button></div>'
            : '';
        return '<div class="aktora-reviews ar-' . $layout . '" id="' . $id . '" role="region" aria-label="' . $e($t->t('reviews.google')) . '">' . $summary . ($count > 0 ? $track . $nav : '') . $attribution . '</div>';
    }

    /** Five stars, filled as far as the rating goes (the number is written next to them or in the card's label). */
    private function stars(float $rating, string $dec): string
    {
        $pct = (int)round(max(0.0, min(5.0, $rating)) / 5.0 * 100.0);
        $label = htmlspecialchars($this->app->text()->t('reviews.of5', ['r' => number_format(max(0.0, min(5.0, $rating)), 1, $dec, '')]), ENT_QUOTES, 'UTF-8');
        return '<span class="ar-stars" role="img" aria-label="' . $label . '"><span class="ar-stars-on" style="width:' . $pct . '%">★★★★★</span>★★★★★</span>';
    }

    private const GOOGLE_LOGO = '<svg class="ar-google" viewBox="0 0 18 18" width="18" height="18" aria-hidden="true" focusable="false">'
        . '<path fill="#4285F4" d="M17.64 9.2c0-.64-.06-1.25-.16-1.84H9v3.48h4.84c-.21 1.13-.84 2.09-1.8 2.73v2.27h2.91c1.7-1.57 2.69-3.88 2.69-6.64z"/>'
        . '<path fill="#34A853" d="M9 18c2.43 0 4.47-.8 5.96-2.17l-2.91-2.27c-.81.54-1.84.86-3.05.86-2.34 0-4.33-1.58-5.04-3.71H.96v2.34C2.44 15.98 5.48 18 9 18z"/>'
        . '<path fill="#FBBC05" d="M3.96 10.71c-.18-.54-.28-1.11-.28-1.71s.1-1.17.28-1.71V4.95H.96A8.996 8.996 0 000 9c0 1.45.35 2.83.96 4.05l3-2.34z"/>'
        . '<path fill="#EA4335" d="M9 3.58c1.32 0 2.51.45 3.44 1.35l2.58-2.58C13.46.89 11.43 0 9 0 5.48 0 2.44 2.02.96 4.95l3 2.34C4.67 5.16 6.66 3.58 9 3.58z"/></svg>';

    public const CSS = '.aktora-reviews{margin:1.5rem 0;font:inherit;color:inherit}'
        . '.aktora-reviews .ar-summary{display:flex;flex-wrap:wrap;align-items:center;gap:.4rem 1rem;margin-bottom:1rem}'
        . '.aktora-reviews .ar-name{font-weight:700}.aktora-reviews .ar-score{display:inline-flex;align-items:center;gap:.4rem}.aktora-reviews .ar-score b{font-size:1.4rem}'
        . '.aktora-reviews .ar-count{opacity:.75}'
        . '.aktora-reviews .ar-stars{position:relative;display:inline-block;color:rgba(127,127,127,.35);letter-spacing:.1em;line-height:1;white-space:nowrap}'
        . '.aktora-reviews .ar-stars-on{position:absolute;inset:0 auto 0 0;overflow:hidden;color:#fbbc04}'
        . '.aktora-reviews .ar-cards{display:grid;gap:1rem}.aktora-reviews.ar-grid .ar-cards{grid-template-columns:repeat(auto-fill,minmax(16rem,1fr))}'
        . '.aktora-reviews .ar-card{padding:1.1rem 1.2rem;border:1px solid rgba(127,127,127,.25);border-radius:12px;background:rgba(127,127,127,.04)}'
        . '.aktora-reviews .ar-head{display:flex;align-items:center;gap:.7rem;margin-bottom:.5rem}'
        . '.aktora-reviews .ar-avatar{flex:none;display:grid;place-items:center;width:2.4rem;height:2.4rem;border-radius:50%;color:#fff;font-weight:700}'
        . '.aktora-reviews .ar-who{display:flex;flex-direction:column;line-height:1.3}.aktora-reviews .ar-author{font-weight:600}.aktora-reviews .ar-author a{color:inherit}'
        . '.aktora-reviews .ar-when{font-size:.85em;opacity:.7}.aktora-reviews .ar-text{margin:.6rem 0 0;line-height:1.55}'
        . '.aktora-reviews.ar-carousel .ar-cards{grid-auto-flow:column;grid-auto-columns:min(100%,22rem);overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:thin;padding-bottom:.4rem}'
        . '.aktora-reviews.ar-carousel .ar-card{scroll-snap-align:start}'
        . '.aktora-reviews .ar-nav{display:flex;gap:.5rem;justify-content:flex-end;margin-top:.5rem}'
        . '.aktora-reviews .ar-nav button{width:2.5rem;height:2.5rem;border:1px solid rgba(127,127,127,.4);border-radius:50%;background:transparent;color:inherit;font-size:1.3rem;line-height:1;cursor:pointer}'
        . '.aktora-reviews button:focus-visible,.aktora-reviews .ar-cards:focus-visible,.aktora-reviews a:focus-visible{outline:3px solid #2563eb;outline-offset:2px}'
        . '.aktora-reviews .ar-attribution{margin:.8rem 0 0;font-size:.85rem}.aktora-reviews .ar-attribution a,.aktora-reviews .ar-attribution>span{display:inline-flex;align-items:center;gap:.4rem;color:inherit}'
        . '.aktora-reviews.ar-badge{display:inline-block;padding:1rem 1.25rem;border:1px solid rgba(127,127,127,.25);border-radius:12px}.aktora-reviews.ar-badge .ar-summary{margin:0}'
        . '@media (prefers-reduced-motion:no-preference){.aktora-reviews .ar-cards{scroll-behavior:smooth}}';

    /** The carousel's arrows scroll by one card. */
    public const JS = '(function(){document.querySelectorAll(".aktora-reviews.ar-carousel").forEach(function(s){var t=s.querySelector(".ar-cards");if(!t)return;'
        . 'function go(d){var c=t.querySelector(".ar-card");var w=c?c.getBoundingClientRect().width+16:t.clientWidth;t.scrollBy({left:d*w})}'
        . 'var p=s.querySelector(".ar-prev"),n=s.querySelector(".ar-next");if(p)p.addEventListener("click",function(){go(-1)});if(n)n.addEventListener("click",function(){go(1)})})})();';

    /**
     * @param array<string,string> $headers
     * @return array{status:int, body:string, error:?string}
     */
    private static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        // Only Google's Places API, whatever the caller passes.
        if (!str_starts_with($url, self::API)) {
            return ['status' => 0, 'body' => '', 'error' => 'indirizzo non consentito'];
        }
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'estensione cURL non disponibile sul server'];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'richiesta non avviata'];
        }
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . str_replace(["\r", "\n"], '', $v);
        }
        $received = '';
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => (\Aktora\Core\Brand::NAME . ' CMS'),
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$received): int {
                if (strlen($received) + strlen($chunk) > 1_000_000) {
                    return 0;
                }
                $received .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        unset($ch);
        if ($ok === false) {
            return ['status' => 0, 'body' => '', 'error' => $error !== '' ? $error : 'nessuna risposta'];
        }
        return ['status' => $status, 'body' => $received, 'error' => null];
    }
}
