<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Seo;

use Aktora\Core\App;
use Aktora\Core\SiteTime;
use Aktora\Media\MediaService;

/**
 * Sharing tags (canonical, Open Graph, Twitter/X) and structured data (JSON-LD) for public pages.
 *
 * @phpstan-type Tag array{key:string, html:string}
 */
final class Seo
{
    public const TYPES = ['website' => 'Pagina', 'article' => 'Articolo'];
    public const SITEMAP_CHANGEFREQ = ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'];
    public const SITEMAP_PRIORITIES = ['1.0', '0.9', '0.8', '0.7', '0.6', '0.5', '0.4', '0.3', '0.2', '0.1'];
    public const ORG_TYPES = ['' => 'Nessuno', 'Organization' => 'Organizzazione', 'LocalBusiness' => 'Attività locale', 'Person' => 'Persona'];
    /** schema.org LocalBusiness subtypes offered in the panel. */
    public const BUSINESS_TYPES = [
        'LocalBusiness' => 'Attività locale (generica)',
        'ProfessionalService' => 'Studio professionale',
        'Store' => 'Negozio',
        'Restaurant' => 'Ristorante',
        'CafeOrCoffeeShop' => 'Bar / caffetteria',
        'LodgingBusiness' => 'Struttura ricettiva',
        'HealthAndBeautyBusiness' => 'Salute e bellezza',
        'MedicalBusiness' => 'Studio medico',
        'Dentist' => 'Dentista',
        'LegalService' => 'Studio legale',
        'AccountingService' => 'Commercialista',
        'RealEstateAgent' => 'Agenzia immobiliare',
        'AutoRepair' => 'Officina',
        'HomeAndConstructionBusiness' => 'Casa ed edilizia',
        'SportsActivityLocation' => 'Palestra / sport',
        'EducationalOrganization' => 'Scuola / formazione',
    ];
    public const DAYS = ['Monday' => 'Lunedì', 'Tuesday' => 'Martedì', 'Wednesday' => 'Mercoledì', 'Thursday' => 'Giovedì', 'Friday' => 'Venerdì', 'Saturday' => 'Sabato', 'Sunday' => 'Domenica'];
    public const MAX_JSONLD = 100_000;
    public const SOCIAL_IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    private const LOCALES = ['it' => 'it_IT', 'en' => 'en_US', 'de' => 'de_DE', 'fr' => 'fr_FR', 'es' => 'es_ES', 'pt' => 'pt_PT', 'nl' => 'nl_NL'];

    public function __construct(private App $app)
    {
    }

    /** @return array<string,string> ORG_TYPES in the language of the panel */
    public static function orgTypeLabels(): array
    {
        return ['' => \Aktora\I18n\PanelText::t('Nessuno'), 'Organization' => \Aktora\I18n\PanelText::t('Organizzazione'), 'LocalBusiness' => \Aktora\I18n\PanelText::t('Attività locale'), 'Person' => \Aktora\I18n\PanelText::t('Persona')];
    }

    /** @return array<string,string> BUSINESS_TYPES in the language of the panel */
    public static function businessTypeLabels(): array
    {
        return [
            'LocalBusiness' => \Aktora\I18n\PanelText::t('Attività locale (generica)'),
            'ProfessionalService' => \Aktora\I18n\PanelText::t('Studio professionale'),
            'Store' => \Aktora\I18n\PanelText::t('Negozio'),
            'Restaurant' => \Aktora\I18n\PanelText::t('Ristorante'),
            'CafeOrCoffeeShop' => \Aktora\I18n\PanelText::t('Bar / caffetteria'),
            'LodgingBusiness' => \Aktora\I18n\PanelText::t('Struttura ricettiva'),
            'HealthAndBeautyBusiness' => \Aktora\I18n\PanelText::t('Salute e bellezza'),
            'MedicalBusiness' => \Aktora\I18n\PanelText::t('Studio medico'),
            'Dentist' => \Aktora\I18n\PanelText::t('Dentista'),
            'LegalService' => \Aktora\I18n\PanelText::t('Studio legale'),
            'AccountingService' => \Aktora\I18n\PanelText::t('Commercialista'),
            'RealEstateAgent' => \Aktora\I18n\PanelText::t('Agenzia immobiliare'),
            'AutoRepair' => \Aktora\I18n\PanelText::t('Officina'),
            'HomeAndConstructionBusiness' => \Aktora\I18n\PanelText::t('Casa ed edilizia'),
            'SportsActivityLocation' => \Aktora\I18n\PanelText::t('Palestra / sport'),
            'EducationalOrganization' => \Aktora\I18n\PanelText::t('Scuola / formazione'),
        ];
    }

    /** @return array<string,string> DAYS in the language of the panel */
    public static function dayLabels(): array
    {
        return ['Monday' => \Aktora\I18n\PanelText::t('Lunedì'), 'Tuesday' => \Aktora\I18n\PanelText::t('Martedì'), 'Wednesday' => \Aktora\I18n\PanelText::t('Mercoledì'), 'Thursday' => \Aktora\I18n\PanelText::t('Giovedì'), 'Friday' => \Aktora\I18n\PanelText::t('Venerdì'), 'Saturday' => \Aktora\I18n\PanelText::t('Sabato'), 'Sunday' => \Aktora\I18n\PanelText::t('Domenica')];
    }

    /**
     * Checks JSON-LD typed in the panel or sent by an assistant and returns it re-encoded (pretty, canonical).
     * @return array{0: ?string, 1: ?string} normalized JSON (null = empty), error
     */
    public static function normalizeJsonLd(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [null, null];
        }
        if (strlen($raw) > self::MAX_JSONLD) {
            return [null, \Aktora\I18n\PanelText::t('Il JSON-LD è troppo lungo (massimo 100 KB).')];
        }
        try {
            // Decoded as objects: {} and {"0": …} must stay objects, not turn into lists.
            $data = json_decode($raw, false, 65, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [null, \Aktora\I18n\PanelText::t('Il JSON-LD non è JSON valido (al massimo 64 livelli): {error}.', ['error' => $e->getMessage()])];
        }
        if (!($data instanceof \stdClass && get_object_vars($data) !== []) && !(is_array($data) && $data !== [])) {
            return [null, \Aktora\I18n\PanelText::t('Il JSON-LD deve essere un oggetto (o un elenco di oggetti) schema.org.')];
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return [null, \Aktora\I18n\PanelText::t('Il JSON-LD contiene valori non rappresentabili (per esempio numeri troppo grandi).')];
        }
        return [$json, null];
    }

    /**
     * The JSON is decoded and encoded again with "<" escaped, so nothing in it can close the script element.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    public static function scriptTag(string $json): string
    {
        $data = json_decode($json, false, 65);
        if (!$data instanceof \stdClass && !is_array($data)) {
            return '';
        }
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
        return $encoded === false ? '' : '<script type="application/ld+json">' . $encoded . '</script>';
    }

    /**
     * Tags for the <head> of a public page. Each has a key so that a page written as a full document can keep
     * the ones its author already wrote (JSON-LD has an empty key: several may coexist).
     * @param array<string,mixed> $page
     * @return list<Tag>
     */
    public function tags(array $page, string $pageUrl, string $baseUrl, bool $isHome): array
    {
        $s = $this->app->settings();
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $meta = static fn(string $attr, string $key, string $value): array => ['key' => $key, 'html' => '<meta ' . $attr . '="' . $key . '" content="' . $e($value) . '">'];
        $siteName = $s->get('site_name', '');
        $title = self::first($page['og_title'] ?? null, $page['meta_title'] ?? null, $page['title'] ?? null);
        $description = self::first($page['og_description'] ?? null, $page['meta_description'] ?? null);
        $type = ($page['og_type'] ?? 'website') === 'article' ? 'article' : 'website';
        $image = $this->image(self::intOrNull($page['og_image_id'] ?? null), $baseUrl) ?? $this->image(self::intOrNull($s->get('seo_default_image', '')), $baseUrl);

        $tags = [['key' => 'canonical', 'html' => '<link rel="canonical" href="' . $e($pageUrl) . '">']];
        if ((int)($page['no_index'] ?? 0) === 1) {
            // follow: the page is still reachable through its own links, just not meant to show up in results
            // (a test page, a thank-you page…); it is a lighter signal than removing it from the sitemap.
            $tags[] = $meta('name', 'robots', 'noindex, follow');
        }
        $tags[] = $meta('property', 'og:type', $type);
        $tags[] = $meta('property', 'og:url', $pageUrl);
        $tags[] = $meta('property', 'og:title', $title);
        if ($description !== '') {
            $tags[] = $meta('property', 'og:description', $description);
        }
        if ($siteName !== '') {
            $tags[] = $meta('property', 'og:site_name', $siteName);
        }
        $locale = self::locale((string)($page['lang'] ?? 'it'));
        if ($locale !== null) {
            $tags[] = $meta('property', 'og:locale', $locale);
        }
        if ($image !== null) {
            $tags[] = $meta('property', 'og:image', $image['url']);
            if ($image['width'] > 0 && $image['height'] > 0) {
                $tags[] = $meta('property', 'og:image:width', (string)$image['width']);
                $tags[] = $meta('property', 'og:image:height', (string)$image['height']);
            }
            $tags[] = $meta('property', 'og:image:alt', $title);
        }
        if ($type === 'article') {
            $time = new SiteTime('UTC');
            $published = $time->iso(self::stringOrNull($page['published_at'] ?? null) ?? self::stringOrNull($page['created_at'] ?? null));
            $modified = $time->iso(self::stringOrNull($page['updated_at'] ?? null));
            if ($published !== null) {
                $tags[] = $meta('property', 'article:published_time', $published);
            }
            if ($modified !== null) {
                $tags[] = $meta('property', 'article:modified_time', $modified);
            }
        }
        $tags[] = $meta('name', 'twitter:card', $image !== null ? 'summary_large_image' : 'summary');
        $handle = $s->get('seo_twitter', '');
        if ($handle !== '') {
            $tags[] = $meta('name', 'twitter:site', $handle);
        }

        if ($isHome) {
            $site = $this->siteJsonLd($baseUrl);
            if ($site !== null) {
                $tags[] = ['key' => '', 'html' => self::scriptTag($site)];
            }
        }
        $own = self::stringOrNull($page['jsonld'] ?? null);
        if ($own !== null) {
            $tag = self::scriptTag($own);
            if ($tag !== '') {
                $tags[] = ['key' => '', 'html' => $tag];
            }
        }
        return array_merge($tags, $this->app->siteIcon()->tags());
    }

    /** JSON-LD describing the site and who runs it (home page only), from the settings; null if nothing to say. */
    public function siteJsonLd(string $baseUrl): ?string
    {
        $s = $this->app->settings();
        $home = rtrim($baseUrl, '/') . '/';
        $graph = [];
        $siteName = $s->get('site_name', '');
        if ($siteName !== '') {
            $graph[] = ['@type' => 'WebSite', '@id' => $home . '#website', 'name' => $siteName, 'url' => $home];
        }
        $orgType = $s->get('org_type', '');
        $name = $s->get('org_name', '') !== '' ? $s->get('org_name', '') : $siteName;
        if (array_key_exists($orgType, self::ORG_TYPES) && $orgType !== '' && $name !== '') {
            $type = $orgType;
            if ($orgType === 'LocalBusiness') {
                $sub = $s->get('org_business_type', 'LocalBusiness');
                $type = array_key_exists($sub, self::BUSINESS_TYPES) ? $sub : 'LocalBusiness';
            }
            $org = ['@type' => $type, '@id' => $home . '#' . ($orgType === 'Person' ? 'person' : 'organization'), 'name' => $name, 'url' => $home];
            $logo = $this->image(self::intOrNull($s->get('org_logo', '')), $baseUrl);
            if ($logo !== null) {
                $org[$orgType === 'Person' ? 'image' : 'logo'] = $logo['url'];
                if ($orgType === 'LocalBusiness') {
                    $org['image'] = $logo['url'];
                }
            }
            $sameAs = self::lines($s->get('org_same_as', ''));
            if ($sameAs !== []) {
                $org['sameAs'] = $sameAs;
            }
            foreach (['email' => 'org_email', 'telephone' => 'org_phone'] as $prop => $key) {
                if ($s->get($key, '') !== '') {
                    $org[$prop] = $s->get($key, '');
                }
            }
            if ($orgType === 'LocalBusiness') {
                $address = array_filter([
                    'streetAddress' => $s->get('org_street', ''),
                    'postalCode' => $s->get('org_postal', ''),
                    'addressLocality' => $s->get('org_city', ''),
                    'addressRegion' => $s->get('org_region', ''),
                    'addressCountry' => $s->get('org_country', ''),
                ], static fn(string $v): bool => $v !== '');
                if ($address !== []) {
                    $org['address'] = ['@type' => 'PostalAddress'] + $address;
                }
                $hours = self::openingHours(self::parseHours($s->get('org_hours', '')));
                if ($hours !== []) {
                    $org['openingHoursSpecification'] = $hours;
                }
                $area = self::lines($s->get('org_area', ''), true);
                if ($area !== []) {
                    $org['areaServed'] = count($area) === 1 ? $area[0] : $area;
                }
            }
            if ($graph !== []) {
                $graph[0]['publisher'] = ['@id' => $org['@id']];
            }
            $graph[] = $org;
        }
        if ($graph === []) {
            return null;
        }
        return (string)json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Opening hours as stored in the settings: day => up to two [open, close] intervals ("HH:MM").
     * @return array<string, list<array{0:string, 1:string}>>
     */
    public static function parseHours(string $json): array
    {
        $data = json_decode($json, true);
        $out = [];
        if (!is_array($data)) {
            return $out;
        }
        foreach (array_keys(self::DAYS) as $day) {
            $intervals = $data[$day] ?? [];
            if (!is_array($intervals)) {
                continue;
            }
            foreach (array_slice($intervals, 0, 2) as $i) {
                if (is_array($i) && self::isTime($i[0] ?? null) && self::isTime($i[1] ?? null) && $i[0] < $i[1]) {
                    $out[$day][] = [(string)$i[0], (string)$i[1]];
                }
            }
        }
        return $out;
    }

    public static function isTime(mixed $v): bool
    {
        return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) === 1;
    }

    /**
     * Groups days with the same hours, as schema.org recommends.
     * @param array<string, list<array{0:string, 1:string}>> $hours
     * @return list<array<string,mixed>>
     */
    private static function openingHours(array $hours): array
    {
        $groups = [];
        foreach ($hours as $day => $intervals) {
            foreach ($intervals as [$open, $close]) {
                $groups[$open . '-' . $close][] = $day;
            }
        }
        $out = [];
        foreach ($groups as $range => $days) {
            [$open, $close] = explode('-', $range);
            $out[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $days, 'opens' => $open, 'closes' => $close];
        }
        return $out;
    }

    /**
     * A public image from the media library, with its absolute URL.
     * @return array{url:string, width:int, height:int}|null
     */
    public function image(?int $mediaId, string $baseUrl): ?array
    {
        if ($mediaId === null) {
            return null;
        }
        $m = $this->app->mediaRepo()->find($mediaId);
        if ($m === null || $m['visibility'] !== 'public' || !in_array((string)$m['mime'], self::SOCIAL_IMAGE_MIMES, true)) {
            return null;
        }
        return [
            'url' => rtrim($baseUrl, '/') . '/media/' . (int)$m['id'] . '/' . MediaService::publicFilename((string)$m['original_name']),
            'width' => (int)($m['width'] ?? 0),
            'height' => (int)($m['height'] ?? 0),
        ];
    }

    /**
     * Images that can be used for sharing (public, in a format social networks read).
     * @return list<array<string,mixed>>
     */
    public function shareableImages(): array
    {
        return array_values(array_filter(
            $this->app->mediaRepo()->all(500),
            static fn(array $m): bool => $m['visibility'] === 'public' && in_array((string)$m['mime'], self::SOCIAL_IMAGE_MIMES, true)
        ));
    }

    /**
     * Images grouped by their media folder for a drop-down: label ("" when the site has no folders, otherwise
     * "Senza cartella" first, then the folders in tree order) => images.
     * @param list<array<string,mixed>> $images
     * @return array<string, list<array<string,mixed>>>
     */
    public function byFolder(array $images): array
    {
        $paths = $this->app->mediaFolders()->paths();
        if ($paths === []) {
            return $images === [] ? [] : ['' => $images];
        }
        $unfiled = \Aktora\I18n\PanelText::t('Senza cartella');
        $groups = [$unfiled => []];
        foreach ($paths as $path) {
            $groups[$path] = [];
        }
        foreach ($images as $m) {
            $groups[$paths[(int)($m['folder_id'] ?? 0)] ?? $unfiled][] = $m;
        }
        return array_filter($groups, static fn(array $g): bool => $g !== []);
    }

    public static function isShareableImage(App $app, int $mediaId): bool
    {
        $m = $app->mediaRepo()->find($mediaId);
        return $m !== null && $m['visibility'] === 'public' && in_array((string)$m['mime'], self::SOCIAL_IMAGE_MIMES, true);
    }

    public static function locale(string $lang): ?string
    {
        if (preg_match('/^([a-z]{2})-([A-Z]{2})$/', $lang, $m) === 1) {
            return $m[1] . '_' . $m[2];
        }
        return self::LOCALES[$lang] ?? null;
    }

    /**
     * A value checked against a short fixed list of known-safe options (a <select>, in effect): null if it is
     * not one of them. Returns the matching entry from $allowlist itself, not $value, so the result carries
     * no taint from the request even when $allowlist holds untainted literals (e.g. a class constant) — unlike
     * "in_array($value, $allowlist, true) ? $value : null", which still returns the tainted input.
     * @param list<string> $allowlist
     */
    public static function fromAllowlist(string $value, array $allowlist): ?string
    {
        $i = array_search($value, $allowlist, true);
        return $i === false ? null : $allowlist[$i];
    }

    /**
     * Non-empty lines (or, with $commas, comma-separated items too), trimmed, at most 30.
     * @return list<string>
     */
    public static function lines(string $raw, bool $commas = false): array
    {
        $parts = preg_split($commas ? '/[\r\n,;]+/' : '/[\r\n]+/', $raw) ?: [];
        return array_slice(array_values(array_filter(array_map('trim', $parts), static fn(string $v): bool => $v !== '')), 0, 30);
    }

    private static function first(mixed ...$values): string
    {
        foreach ($values as $v) {
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }
        return '';
    }

    private static function intOrNull(mixed $v): ?int
    {
        if (is_int($v)) {
            return $v > 0 ? $v : null;
        }
        return is_string($v) && ctype_digit($v) && (int)$v > 0 ? (int)$v : null;
    }

    private static function stringOrNull(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
