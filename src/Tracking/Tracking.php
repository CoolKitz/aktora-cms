<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tracking;

use Aktora\I18n\PanelText;

use Aktora\Core\App;
use Aktora\Pages\HtmlScan;

/**
 * "Monitoraggio e pixel": analytics and advertising tags for the whole site, each with a consent category.
 * Statistics and marketing code leaves the server blocked (it cannot run) and starts only after the visitor
 * consents to its category: through iubenda's prior blocking when the iubenda Cookie Solution code is set,
 * otherwise through Aktora's own light banner (choice kept in the browser's localStorage, no cookie, no record
 * on the server).
 */
final class Tracking
{
    public const CATEGORIES = ['necessario' => 'Necessario', 'statistiche' => 'Statistiche', 'marketing' => 'Marketing'];
    /** iubenda's purpose ids: 4 = Measurement, 5 = Marketing. */
    private const IUB_PURPOSES = ['statistiche' => 4, 'marketing' => 5];
    public const POSITIONS = ['head' => 'Nel <head>', 'body_start' => "All'inizio del <body>", 'body_end' => 'Alla fine del <body>'];
    /** key => [label, help, ID pattern, default category, example] */
    public const SERVICES = [
        'ga4' => ['Google Analytics 4', 'ID di misurazione', '/^G-[A-Z0-9]{4,15}$/D', 'statistiche', 'G-ABC123XYZ9'],
        'gtm' => ['Google Tag Manager', 'ID del contenitore', '/^GTM-[A-Z0-9]{4,12}$/D', 'marketing', 'GTM-AB12CD3'],
        'meta' => ['Meta Pixel (Facebook, Instagram)', 'ID del pixel', '/^\d{6,20}$/D', 'marketing', '123456789012345'],
        'linkedin' => ['LinkedIn Insight Tag', 'ID partner', '/^\d{3,12}$/D', 'marketing', '1234567'],
        'clarity' => ['Microsoft Clarity', 'ID del progetto', '/^[a-z0-9]{6,16}$/D', 'statistiche', 'abcd1234ef'],
    ];
    /** What each service needs in a public Content-Security-Policy, by directive. */
    private const CSP_NEEDS = [
        // With Google Signals / Ads linked, GA4 also talks to doubleclick and google.com (Google's CSP guide).
        'ga4' => ['script-src' => ['https://www.googletagmanager.com'], 'connect-src' => ['https://*.google-analytics.com', 'https://*.analytics.google.com', 'https://www.googletagmanager.com', 'https://*.g.doubleclick.net', 'https://*.google.com'], 'img-src' => ['https://*.google-analytics.com', 'https://www.googletagmanager.com']],
        'gtm' => ['script-src' => ['https://www.googletagmanager.com'], 'connect-src' => ['https://www.googletagmanager.com'], 'img-src' => ['https://www.googletagmanager.com']],
        'meta' => ['script-src' => ['https://connect.facebook.net'], 'connect-src' => ['https://www.facebook.com'], 'img-src' => ['https://www.facebook.com']],
        'linkedin' => ['script-src' => ['https://snap.licdn.com'], 'connect-src' => ['https://px.ads.linkedin.com'], 'img-src' => ['https://px.ads.linkedin.com']],
        'clarity' => ['script-src' => ['https://www.clarity.ms', 'https://*.clarity.ms'], 'connect-src' => ['https://*.clarity.ms'], 'img-src' => ['https://*.clarity.ms']],
        'iubenda' => ['script-src' => ['https://cdn.iubenda.com', 'https://*.iubenda.com'], 'connect-src' => ['https://*.iubenda.com'], 'img-src' => ['https://*.iubenda.com']],
    ];
    public const CODE_MAX = 100_000;
    public const CUSTOM_MAX = 20;
    public const BANNER_TEXT = 'Usiamo strumenti di statistica e di marketing solo con il tuo consenso. Puoi accettarli, rifiutarli o scegliere per categoria, e cambiare idea quando vuoi da "Preferenze cookie".';
    /** Links with this address (e.g. in the footer) open the consent choices again. */
    public const PREFERENCES_LINK = '#preferenze-cookie';

    /** The name of a consent category in the language of the panel. */
    public static function categoryLabel(string $category): string
    {
        return match ($category) {
            'necessario' => \Aktora\I18n\PanelText::t('Necessario'),
            'statistiche' => \Aktora\I18n\PanelText::t('Statistiche'),
            'marketing' => \Aktora\I18n\PanelText::t('Marketing'),
            default => $category,
        };
    }

    /** Where a custom code goes, in the language of the panel. */
    public static function positionLabel(string $position): string
    {
        return match ($position) {
            'head' => \Aktora\I18n\PanelText::t('Nel <head>'),
            'body_start' => \Aktora\I18n\PanelText::t('All\'inizio del <body>'),
            'body_end' => \Aktora\I18n\PanelText::t('Alla fine del <body>'),
            default => $position,
        };
    }

    /** What the ID of a service is called, in the language of the panel. */
    public static function idLabel(string $service): string
    {
        return match ($service) {
            'ga4' => \Aktora\I18n\PanelText::t('ID di misurazione'),
            'gtm' => \Aktora\I18n\PanelText::t('ID del contenitore'),
            'meta' => \Aktora\I18n\PanelText::t('ID del pixel'),
            'linkedin' => \Aktora\I18n\PanelText::t('ID partner'),
            'clarity' => \Aktora\I18n\PanelText::t('ID del progetto'),
            default => self::SERVICES[$service][1] ?? $service,
        };
    }

    /** @var array<string,mixed>|null */
    private ?array $current = null;

    public function __construct(private App $app)
    {
    }

    /** @return array{iubenda: string, services: array<string, array{id:string, category:string}>, custom: list<array{name:string, position:string, category:string, code:string}>, excluded: list<int>, banner_text: string, privacy_url: string, button: bool} */
    public static function empty(): array
    {
        $services = [];
        foreach (self::SERVICES as $key => $s) {
            $services[$key] = ['id' => '', 'category' => $s[3]];
        }
        return ['iubenda' => '', 'services' => $services, 'custom' => [], 'excluded' => [], 'banner_text' => '', 'privacy_url' => '', 'button' => true];
    }

    /** @return array{iubenda: string, services: array<string, array{id:string, category:string}>, custom: list<array{name:string, position:string, category:string, code:string}>, excluded: list<int>, banner_text: string, privacy_url: string, button: bool} */
    public function current(): array
    {
        if ($this->current === null) {
            $decoded = json_decode($this->app->settings()->get('tracking', ''), true);
            $this->current = is_array($decoded) ? self::normalize($decoded)[0] : self::empty();
        }
        /** @var array{iubenda: string, services: array<string, array{id:string, category:string}>, custom: list<array{name:string, position:string, category:string, code:string}>, excluded: list<int>, banner_text: string, privacy_url: string, button: bool} */
        return $this->current;
    }

    /**
     * Input from the panel (or the stored JSON) checked and reduced to known keys and safe values.
     * @param array<mixed> $in
     * @return array{0: array{iubenda: string, services: array<string, array{id:string, category:string}>, custom: list<array{name:string, position:string, category:string, code:string}>, excluded: list<int>, banner_text: string, privacy_url: string, button: bool}, 1: list<string>}
     */
    public static function normalize(array $in): array
    {
        $out = self::empty();
        $errors = [];
        $services = is_array($in['services'] ?? null) ? $in['services'] : [];
        foreach (self::SERVICES as $key => [$label, , $pattern]) {
            $s = is_array($services[$key] ?? null) ? $services[$key] : [];
            $raw = is_string($s['id'] ?? null) ? trim($s['id']) : '';
            if ($key !== 'clarity') {
                $raw = strtoupper($raw);
            }
            $id = self::serviceId($raw, $pattern);
            if ($raw !== '' && $id === '') {
                $errors[] = PanelText::t('{service}: ID non valido (es. {example}).', ['service' => $label, 'example' => self::SERVICES[$key][4]]);
            }
            $out['services'][$key] = ['id' => $id, 'category' => self::category($s['category'] ?? null, self::SERVICES[$key][3])];
        }
        $iub = is_string($in['iubenda'] ?? null) ? trim(str_replace("\r\n", "\n", $in['iubenda'])) : '';
        if ($iub !== '' && (strlen($iub) > self::CODE_MAX || stripos($iub, 'iubenda.com') === false)) {
            $errors[] = PanelText::t('Il codice di iubenda non sembra quello della Cookie Solution (deve caricare uno script da iubenda.com).');
            $iub = '';
        }
        $out['iubenda'] = self::adminCode($iub);
        $custom = is_array($in['custom'] ?? null) ? $in['custom'] : [];
        foreach ($custom as $c) {
            if (!is_array($c)) {
                continue;
            }
            $code = is_string($c['code'] ?? null) ? trim(str_replace("\r\n", "\n", $c['code'])) : '';
            $name = is_string($c['name'] ?? null) ? mb_substr(trim($c['name']), 0, 80) : '';
            $shownName = $name !== '' ? $name : PanelText::t('senza nome');
            if ($code === '') {
                continue; // an empty block is removed
            }
            if (count($out['custom']) >= self::CUSTOM_MAX) {
                $errors[] = PanelText::t('Al massimo {n} codici personalizzati.', ['n' => self::CUSTOM_MAX]);
                break;
            }
            if (strlen($code) > self::CODE_MAX) {
                $errors[] = PanelText::t('Codice "{name}" troppo lungo (al massimo {n} KB).', ['name' => $shownName, 'n' => intdiv(self::CODE_MAX, 1000)]);
                continue;
            }
            $position = 'head';
            foreach (array_keys(self::POSITIONS) as $p) {
                if (($c['position'] ?? null) === $p) {
                    $position = $p; // the list's own string
                }
            }
            $category = self::category($c['category'] ?? null, 'statistiche');
            if ($position === 'head') {
                foreach (self::headProblems($code) as $problem) {
                    $errors[] = PanelText::t('Codice "{name}": {problem}', ['name' => $shownName, 'problem' => $problem]);
                }
            }
            if ($iub !== '' && $category !== 'necessario') {
                foreach (self::iubendaCheck($code, self::IUB_PURPOSES[$category] ?? 5)[1] as $problem) {
                    $errors[] = PanelText::t('Codice "{name}": {problem}', ['name' => $shownName, 'problem' => $problem]);
                }
            }
            $out['custom'][] = ['name' => $name, 'position' => $position, 'category' => $category, 'code' => self::adminCode($code)];
        }
        $excluded = [];
        foreach (is_array($in['excluded'] ?? null) ? $in['excluded'] : [] as $id) {
            if (is_scalar($id) && ctype_digit((string)$id) && (int)$id > 0) {
                $excluded[(int)$id] = (int)$id;
            }
        }
        $out['excluded'] = array_values($excluded);
        $text = is_string($in['banner_text'] ?? null) ? trim((string)preg_replace('/\s+/u', ' ', $in['banner_text'])) : '';
        $out['banner_text'] = mb_substr($text, 0, 600);
        $rawUrl = is_string($in['privacy_url'] ?? null) ? trim($in['privacy_url']) : '';
        $out['privacy_url'] = self::privacyUrl($rawUrl);
        if ($rawUrl !== '' && $out['privacy_url'] === '') {
            $errors[] = PanelText::t('Indirizzo dell\'informativa non valido: usa un percorso del sito (es. /privacy) o un indirizzo https://.');
        }
        $out['button'] = in_array($in['button'] ?? false, [true, '1', 1], true);
        return [$out, $errors];
    }

    /**
     * An ID matching the service's pattern (letters, digits and a hyphen only), or ''.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function serviceId(string $value, string $pattern): string
    {
        return preg_match($pattern, $value) === 1 && preg_match('/^[A-Za-z0-9\-]+$/D', $value) === 1 ? $value : '';
    }

    /** A category from the fixed list (the list's own key), or $default. */
    private static function category(mixed $value, string $default): string
    {
        foreach (array_keys(self::CATEGORIES) as $c) {
            if ($value === $c) {
                return $c;
            }
        }
        return $default;
    }

    /**
     * A path of the site or an https address, without quotes or markup, or ''.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function privacyUrl(string $value): string
    {
        return preg_match('#^(/(?!/)[A-Za-z0-9._~\-/]*|https://[A-Za-z0-9.\-]+(:\d+)?(/[A-Za-z0-9._~\-/%]*)?)(\#[A-Za-z0-9_\-]*)?$#D', $value) === 1 ? $value : '';
    }

    /**
     * Tracking code and the iubenda snippet are code the administrator writes for the whole site on purpose, like
     * the global JS of the site style: saved only with manage_settings and a fresh password, and output only on
     * public pages, never in the panel.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function adminCode(string $code): string
    {
        return $code;
    }

    /** @param array<string,mixed> $data already normalized */
    public function save(array $data): void
    {
        $this->app->settings()->set('tracking', (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->current = null;
        $this->app->pageCache()->clear();
    }

    /**
     * The sites the configured services, iubenda and the custom codes need in the public Content-Security-Policy
     * built by Aktora ("Sicurezza del sito"): what each service is known to load, plus the https origins the custom
     * codes load scripts and frames from (set by an administrator, so trusted like the codes themselves).
     * @return array<string, list<string>> directive => sources
     */
    public function cspSources(): array
    {
        $t = $this->current();
        $needs = [];
        foreach ($t['services'] as $key => $s) {
            if ($s['id'] !== '') {
                $needs[] = self::CSP_NEEDS[$key];
            }
        }
        if (self::mode($t) === 'iubenda') {
            $needs[] = self::CSP_NEEDS['iubenda'];
            $needs[] = ['frame-src' => ['https://*.iubenda.com']];
        }
        // Sites the custom codes load from (also "//host/…"), at most 20 in all: the header must stay short.
        $origins = 0;
        foreach ($t['custom'] as $c) {
            foreach (\Aktora\Security\ScriptScan::walk((string)$c['code']) as $tok) {
                $directive = $tok['type'] === 'tag' ? (['script' => 'script-src', 'iframe' => 'frame-src'][$tok['name']] ?? null) : null;
                if ($directive === null || $origins >= 20) {
                    continue;
                }
                $src = \Aktora\Security\ScriptScan::attributeValues($tok['attrs'])['src'] ?? '';
                if (!str_starts_with($src, 'https://') && !str_starts_with($src, '//')) {
                    continue;
                }
                $origin = \Aktora\Security\PublicCsp::origin($src);
                if ($origin !== null) {
                    $needs[] = [$directive => [$origin]] + ($directive === 'script-src' ? ['connect-src' => [$origin]] : []);
                    $origins++;
                }
            }
        }
        $out = [];
        foreach ($needs as $need) {
            foreach ($need as $directive => $sources) {
                foreach ($sources as $src) {
                    if (!in_array($src, $out[$directive] ?? [], true)) {
                        $out[$directive][] = $src;
                    }
                }
            }
        }
        return $out;
    }

    /** @param array<string,mixed>|null $t */
    public static function mode(?array $t): string
    {
        return $t !== null && $t['iubenda'] !== '' ? 'iubenda' : 'aktora';
    }

    /**
     * Every code to place: the services' official snippets and the custom blocks.
     * @param array<string,mixed> $t
     * @return list<array{position:string, category:string, html:string}>
     */
    private static function codes(array $t): array
    {
        $out = [];
        foreach ($t['services'] as $key => $s) {
            if ($s['id'] !== '') {
                $out[] = ['position' => 'head', 'category' => $s['category'], 'html' => self::serviceCode($key, $s['id'])];
            }
        }
        foreach ($t['custom'] as $c) {
            $out[] = ['position' => $c['position'], 'category' => $c['category'], 'html' => $c['code']];
        }
        return $out;
    }

    /**
     * The services' official snippets, with the validated ID. Google Tag Manager's <noscript> iframe is left out:
     * without JavaScript there is no way to ask for consent.
     */
    private static function serviceCode(string $key, string $id): string
    {
        return match ($key) {
            'ga4' => '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $id . '"></script>' . "\n"
                . "<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','" . $id . "');</script>",
            'gtm' => "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','" . $id . "');</script>",
            'meta' => "<script>!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','" . $id . "');fbq('track','PageView');</script>",
            'linkedin' => '<script>_linkedin_partner_id="' . $id . '";window._linkedin_data_partner_ids=window._linkedin_data_partner_ids||[];window._linkedin_data_partner_ids.push(_linkedin_partner_id);</script>' . "\n"
                . '<script>(function(l){if(!l){window.lintrk=function(a,b){window.lintrk.q.push([a,b])};window.lintrk.q=[]}var s=document.getElementsByTagName("script")[0];var b=document.createElement("script");b.type="text/javascript";b.async=true;b.src="https://snap.licdn.com/li.lms-analytics/insight.min.js";s.parentNode.insertBefore(b,s);})(window.lintrk);</script>',
            'clarity' => '<script>(function(c,l,a,r,i,t,y){c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);})(window,document,"clarity","script","' . $id . '");</script>',
            default => '',
        };
    }

    /** @param array<string,mixed> $t */
    private static function needsConsent(array $t): bool
    {
        foreach (self::codes($t) as $c) {
            if ($c['category'] !== 'necessario') {
                return true;
            }
        }
        return false;
    }

    /**
     * What a public page gets, by position. An excluded page gets no tracking code, but keeps the consent manager
     * (iubenda's code, or Aktora's banner without opening it by itself), so a privacy policy can still offer
     * "Preferenze cookie".
     * @param array<string,mixed>|null $tracking a configuration to use instead of the saved one
     * @return array{head:string, body_start:string, body_end:string}
     */
    public function forPage(int $pageId, ?array $tracking = null): array
    {
        $t = $tracking ?? $this->current();
        $out = ['head' => [], 'body_start' => [], 'body_end' => []];
        $excluded = in_array($pageId, $t['excluded'], true);
        $iubenda = self::mode($t) === 'iubenda';
        if ($iubenda) {
            $out['head'][] = $t['iubenda'];
        }
        if (!$excluded) {
            foreach (self::codes($t) as $c) {
                $category = $c['category'];
                $out[$c['position']][] = match (true) {
                    $category === 'necessario' => $c['html'],
                    // Fail closed: code iubenda could not hold back (saved before iubenda was set) is left out.
                    $iubenda => ($checked = self::iubendaCheck($c['html'], self::IUB_PURPOSES[$category] ?? 5))[1] === [] ? self::adminCode($checked[0]) : '<!-- codice escluso: non bloccabile con iubenda -->',
                    default => self::consentPlaceholder($category, $c['html']),
                };
            }
        }
        if ($iubenda) {
            $out['body_end'][] = self::IUBENDA_LINKS;
        } elseif (self::needsConsent($t)) {
            $out['body_end'][] = $this->banner($t, !$excluded);
        }
        return array_map(static fn(array $parts): string => implode("\n", $parts), $out);
    }

    /** With iubenda, links to "#preferenze-cookie" open iubenda's preferences. */
    private const IUBENDA_LINKS = '<script>document.addEventListener("click",function(e){var a=e.target&&e.target.closest?e.target.closest(\'a[href="' . self::PREFERENCES_LINK . '"]\'):null;if(a&&window._iub&&_iub.cs&&_iub.cs.api){e.preventDefault();_iub.cs.api.openPreferences();}});</script>';

    /**
     * In Aktora's own mode blocked code waits as a JSON string in a script that never runs; the banner parses it in
     * a detached <template> after consent. Nothing in it is markup for the page, so unbalanced or tricky code
     * cannot leak out of its place or swallow the rest of the page. JSON_HEX_TAG leaves no "<" in the text.
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     */
    private static function consentPlaceholder(string $category, string $html): string
    {
        $category = isset(self::CATEGORIES[$category]) ? $category : 'marketing';
        return '<script type="application/json" data-aktora-consent="' . $category . '">'
            . json_encode($html, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
            . '</script>';
    }

    /** Tags that may appear in code placed in <head>: anything else ends the head early, as the browser reads it. */
    private const HEAD_TAGS = ['script', 'noscript', 'style', 'link', 'meta', 'title', 'base', 'template'];

    /** @return list<string> why code cannot stay in <head> (empty when fine) */
    private static function headProblems(string $code): array
    {
        $cursor = 0;
        $bad = [];
        $text = '';
        foreach (HtmlScan::tokens($code) as $t) {
            $text .= substr($code, $cursor, $t['offset'] - $cursor);
            $cursor = $t['offset'] + $t['length'];
            if (in_array($t['type'], ['open', 'close', 'raw'], true) && !in_array($t['name'], self::HEAD_TAGS, true)) {
                $bad[$t['name']] = '<' . $t['name'] . '>';
            }
        }
        $text .= substr($code, $cursor);
        if ($bad === [] && trim($text) === '') {
            return [];
        }
        return [$bad !== []
            ? PanelText::t('nel <head> vanno solo script, link, meta, style e noscript (trovato {tags}): scegli "All\'inizio del <body>".', ['tags' => implode(', ', $bad)])
            : PanelText::t('nel <head> vanno solo script, link, meta, style e noscript (c\'è del testo fuori dai tag): scegli "All\'inizio del <body>".')];
    }

    /** Tags allowed in code blocked through iubenda besides script, img and iframe: they load nothing. */
    private const IUB_PLAIN_TAGS = ['div', 'span', 'p', 'a', 'br', 'strong', 'em', 'b', 'i', 'small'];
    /** Attributes iubenda's prior blocking does not hold back: they would load or run before consent. */
    private const IUB_FORBIDDEN_ATTRS = ['style', 'background', 'srcset', 'srcdoc', 'poster', 'formaction', 'lowsrc', 'dynsrc', 'action', 'data'];

    public static function iubendaBlocked(string $html, int $purpose): string
    {
        return self::iubendaCheck($html, $purpose)[0];
    }

    /**
     * Marks code the way iubenda's prior blocking expects (manual tagging): scripts become type="text/plain" with
     * class _iub_cs_activate-inline (inline) or _iub_cs_activate + data-suppressedsrc (external); images and iframes
     * keep their address in suppressedsrc and load about:blank; data-iub-purposes names the category. <noscript>
     * parts are dropped: they would load without asking. Anything this cannot hold back (other tags, event
     * handlers, srcset, styles, unknown script types, markup it cannot read) is reported: the panel refuses it.
     * @return array{0:string, 1:list<string>} the marked code, the problems
     */
    public static function iubendaCheck(string $html, int $purpose): array
    {
        $problems = [];
        $out = '';
        $cursor = 0;
        $stray = static function (string $text) use (&$problems): void {
            if (preg_match('~<[A-Za-z/!?]~', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
                $problems['stray'] = PanelText::t('markup non leggibile vicino a "{text}" (virgolette non chiuse?).', ['text' => mb_substr(substr($text, $m[0][1], 40), 0, 40)]);
            }
        };
        foreach (HtmlScan::tokens($html) as $t) {
            $text = substr($html, $cursor, $t['offset'] - $cursor);
            $stray($text);
            $out .= $text;
            $cursor = $t['offset'] + $t['length'];
            $whole = substr($html, $t['offset'], $t['length']);
            $name = $t['name'];
            if ($t['type'] === 'comment' || $t['type'] === 'other') {
                $out .= $whole;
                continue;
            }
            if ($t['type'] === 'close') {
                if (!in_array($name, self::IUB_PLAIN_TAGS, true) && !in_array($name, ['img', 'script', 'iframe', 'noscript'], true)) {
                    $problems['tag-' . $name] = PanelText::t('<{tag}> non si può bloccare con iubenda.', ['tag' => $name]);
                }
                $out .= $whole;
                continue;
            }
            if ($name === 'noscript') {
                continue;
            }
            $dup = [];
            $badNames = [];
            $attrs = HtmlScan::attributes($t['attrs'], $dup, $badNames);
            foreach ($dup as $d) {
                $problems['dup-' . $d] = PanelText::t('attributo "{attr}" ripetuto in <{tag}>.', ['attr' => $d, 'tag' => $name]);
            }
            foreach ($badNames as $b) {
                $problems['name-' . $b] = PanelText::t('nome di attributo non valido in <{tag}>.', ['tag' => $name]);
            }
            foreach (array_keys($attrs) as $a) {
                $a = (string)$a; // an attribute named "1" is an int key
                if (str_starts_with($a, 'on') || in_array($a, self::IUB_FORBIDDEN_ATTRS, true)) {
                    $problems['attr-' . $a] = PanelText::t('l\'attributo "{attr}" in <{tag}> partirebbe prima del consenso.', ['attr' => $a, 'tag' => $name]);
                }
            }
            if ($t['type'] === 'raw' && $name === 'script') {
                $type = strtolower(trim(html_entity_decode((string)($attrs['type'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if (in_array($type, ['application/ld+json', 'application/json'], true)) {
                    $out .= $whole; // data blocks never run
                    continue;
                }
                if (!in_array($type, ['', 'text/javascript', 'application/javascript'], true)) {
                    $problems['type-' . $type] = PanelText::t('script di tipo "{type}": con iubenda si possono bloccare solo i JavaScript normali.', ['type' => mb_substr($type, 0, 40)]);
                    continue;
                }
                if (array_key_exists('src', $attrs)) {
                    $attrs['data-suppressedsrc'] = $attrs['src'];
                    unset($attrs['src']);
                    $class = '_iub_cs_activate';
                } else {
                    $class = '_iub_cs_activate-inline';
                }
                $attrs['type'] = 'text/plain';
                $out .= self::tag('script', $attrs, $class, $purpose) . $t['content'] . '</script>';
                continue;
            }
            if (($t['type'] === 'raw' && $name === 'iframe') || ($t['type'] === 'open' && $name === 'img')) {
                if (array_key_exists('src', $attrs)) {
                    $attrs['suppressedsrc'] = $attrs['src'];
                    $attrs['src'] = 'about:blank';
                }
                $out .= self::tag($name, $attrs, '_iub_cs_activate', $purpose) . ($name === 'iframe' ? $t['content'] . '</iframe>' : '');
                continue;
            }
            if ($t['type'] === 'open' && in_array($name, self::IUB_PLAIN_TAGS, true)) {
                $out .= $whole;
                continue;
            }
            $problems['tag-' . $name] = PanelText::t('<{tag}> non si può bloccare con iubenda (solo script, immagini e iframe).', ['tag' => $name]);
        }
        $tail = substr($html, $cursor);
        $stray($tail);
        $out .= $tail;
        return [$out, array_values($problems)];
    }

    /** @param array<string, string|null> $attrs */
    private static function tag(string $name, array $attrs, string $class, int $purpose): string
    {
        $attrs['class'] = trim(($attrs['class'] ?? '') . ' ' . $class);
        $attrs['data-iub-purposes'] = (string)$purpose;
        $out = '<' . $name;
        foreach ($attrs as $n => $value) {
            $out .= ' ' . $n . ($value === null ? '' : '="' . str_replace('"', '&quot;', $value) . '"');
        }
        return $out . '>';
    }

    /**
     * Aktora's own banner: Accetta / Rifiuta / Personalizza, the choice kept in localStorage. Blocked code waits in
     * <script type="application/json" data-aktora-consent="…"> (consentPlaceholder) and is put in the page, its
     * scripts recreated so they run, after consent.
     * Withdrawing a consent reloads the page, so what had started stops.
     * @param array<string,mixed> $t
     */
    private function banner(array $t, bool $autoOpen): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $categories = [];
        foreach (self::codes($t) as $c) {
            if ($c['category'] !== 'necessario') {
                $categories[$c['category']] = true;
            }
        }
        $cats = array_values(array_filter(['statistiche', 'marketing'], static fn(string $c): bool => isset($categories[$c])));
        // Visitors read the banner in the page's language; a text written in the panel is in the main language.
        $tx = $this->app->text();
        $text = $t['banner_text'] !== '' && $tx->lang() === $this->app->languages()->main() ? $t['banner_text'] : $tx->t('consent.text');
        $privacy = $t['privacy_url'] !== '' ? $this->privacyHref($t['privacy_url']) : '';
        $helps = ['statistiche' => $tx->t('consent.stats_help'), 'marketing' => $tx->t('consent.marketing_help')];
        $labels = ['statistiche' => $tx->t('consent.stats'), 'marketing' => $tx->t('consent.marketing')];
        $choices = '';
        foreach ($cats as $c) {
            $choices .= '<label><input type="checkbox" data-cat="' . $c . '"> <strong>' . $e($labels[$c]) . '</strong> <span>' . $e($helps[$c]) . '</span></label>';
        }
        $config = (string)json_encode(['cats' => $cats, 'auto' => $autoOpen, 'link' => self::PREFERENCES_LINK], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return '<div id="aktora-consent" role="dialog" aria-label="' . $e($tx->t('consent.label')) . '" hidden><p>' . $e($text)
            . ($privacy !== '' ? ' <a href="' . $e($privacy) . '">' . $e($tx->t('consent.policy')) . '</a>' : '') . '</p>'
            . '<div class="ac-choices" hidden>' . $choices . '</div>'
            . '<div class="ac-buttons"><button type="button" data-ac="accept">' . $e($tx->t('consent.accept')) . '</button><button type="button" data-ac="reject">' . $e($tx->t('consent.reject')) . '</button>'
            . '<button type="button" data-ac="custom">' . $e($tx->t('consent.custom')) . '</button><button type="button" data-ac="save" hidden>' . $e($tx->t('consent.save')) . '</button></div></div>'
            . ($t['button'] ? '<button type="button" id="aktora-consent-open" hidden>' . $e($tx->t('consent.label')) . '</button>' : '')
            . "\n<style>" . self::BANNER_CSS . "</style>\n<script>(function(C){" . self::BANNER_JS . '})(' . $config . ");</script>";
    }

    private function privacyHref(string $url): string
    {
        return str_starts_with($url, '/') ? $this->app->url($url) : $url;
    }

    private const BANNER_CSS = '#aktora-consent{position:fixed;z-index:2147483000;left:1rem;right:1rem;bottom:1rem;max-width:40rem;margin:0 auto;padding:1.1rem 1.25rem;background:#fff;color:#1d1d1f;border-radius:12px;box-shadow:0 8px 32px rgba(0,0,0,.22);font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}'
        . '#aktora-consent p{margin:0 0 .8rem}#aktora-consent a{color:inherit;text-decoration:underline}'
        . '#aktora-consent .ac-choices{display:grid;gap:.5rem;margin:0 0 .9rem}#aktora-consent .ac-choices label{display:block;cursor:pointer}#aktora-consent .ac-choices span{color:#555}'
        . '#aktora-consent .ac-buttons{display:flex;flex-wrap:wrap;gap:.5rem}#aktora-consent button{flex:1 1 8rem;padding:.6rem 1rem;border:2px solid #1d1d1f;border-radius:8px;background:#1d1d1f;color:#fff;font:inherit;font-weight:600;cursor:pointer}'
        . '#aktora-consent button[data-ac=custom]{background:#fff;color:#1d1d1f}#aktora-consent button:focus-visible,#aktora-consent-open:focus-visible{outline:3px solid #2563eb;outline-offset:2px}'
        . '#aktora-consent-open{position:fixed;z-index:2147482999;left:1rem;bottom:1rem;padding:.4rem .75rem;border:1px solid #ccc;border-radius:999px;background:#fff;color:#1d1d1f;font:13px system-ui,sans-serif;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.12)}'
        . '#aktora-consent[hidden],#aktora-consent [hidden],#aktora-consent-open[hidden]{display:none!important}';

    private const BANNER_JS = 'var K="aktora-consent",d=document,box=d.getElementById("aktora-consent"),btn=d.getElementById("aktora-consent-open"),done={};'
        . 'function own(c,k){return !!c&&Object.prototype.hasOwnProperty.call(c,k)&&c[k]===true}'
        . 'function read(){try{var v=JSON.parse(localStorage.getItem(K)||"null");return v&&v.v===1&&v.c&&typeof v.c==="object"?v.c:null}catch(e){return null}}'
        . 'function complete(c){return !!c&&C.cats.every(function(k){return Object.prototype.hasOwnProperty.call(c,k)&&typeof c[k]==="boolean"})}'
        . 'function run(c){d.querySelectorAll("script[data-aktora-consent]").forEach(function(p){var k=p.getAttribute("data-aktora-consent"),h;if(!own(c,k))return;try{h=JSON.parse(p.textContent)}catch(e){return}'
        . 'if(typeof h!=="string")return;var t=d.createElement("template");t.innerHTML=h;var f=t.content;'
        . 'f.querySelectorAll("script").forEach(function(o){var s=d.createElement("script");for(var i=0;i<o.attributes.length;i++)s.setAttribute(o.attributes[i].name,o.attributes[i].value);s.text=o.text;o.replaceWith(s)});'
        . 'p.replaceWith(f);done[k]=1})}'
        . 'function show(f){var c=read()||{};box.querySelectorAll("[data-cat]").forEach(function(i){i.checked=own(c,i.getAttribute("data-cat"))});box.hidden=false;if(btn)btn.hidden=true;if(f!==false){var b=box.querySelector("button");if(b)b.focus()}}'
        . 'function choose(c){var old=read()||{};try{localStorage.setItem(K,JSON.stringify({v:1,c:c,t:new Date().toISOString()}))}catch(e){}box.hidden=true;box.querySelector(".ac-choices").hidden=true;'
        . 'box.querySelector("[data-ac=save]").hidden=true;box.querySelector("[data-ac=custom]").hidden=false;if(btn)btn.hidden=false;'
        . 'if(Object.keys(done).some(function(k){return !own(c,k)})){location.reload();return}run(c)}'
        . 'function all(v){var c={};C.cats.forEach(function(k){c[k]=v});return c}'
        . 'box.addEventListener("click",function(e){var a=e.target.getAttribute&&e.target.getAttribute("data-ac");if(!a)return;'
        . 'if(a==="accept")choose(all(true));else if(a==="reject")choose(all(false));'
        . 'else if(a==="custom"){box.querySelector(".ac-choices").hidden=false;e.target.hidden=true;box.querySelector("[data-ac=save]").hidden=false}'
        . 'else if(a==="save"){var c={};box.querySelectorAll("[data-cat]").forEach(function(i){c[i.getAttribute("data-cat")]=i.checked});choose(c)}});'
        . 'd.addEventListener("click",function(e){var l=e.target&&e.target.closest?e.target.closest(\'a[href="\'+C.link+\'"]\'):null;if(l){e.preventDefault();show()}});'
        . 'if(btn)btn.addEventListener("click",function(){show()});'
        . 'window.aktoraConsent={open:show,get:read};'
        . 'var c=read();if(complete(c)){run(c);if(btn)btn.hidden=false}else if(C.auto){show(false)}else if(btn){btn.hidden=false}';

    /**
     * With a public Content-Security-Policy set in Impostazioni: the addresses each enabled service needs that the
     * policy does not seem to allow, by directive (a hint, not a full CSP parser).
     * @param array<string,mixed>|null $tracking
     * @return array<string, list<string>>
     */
    public function cspGaps(string $csp, ?array $tracking = null): array
    {
        $csp = trim($csp);
        if ($csp === '') {
            return [];
        }
        $t = $tracking ?? $this->current();
        $directives = [];
        foreach (explode(';', $csp) as $part) {
            $tokens = array_map('strtolower', preg_split('/\s+/', trim($part)) ?: []);
            $name = (string)array_shift($tokens);
            if ($name !== '' && !isset($directives[$name])) {
                $directives[$name] = $tokens; // as in browsers, the first of a repeated directive wins
            }
        }
        $needs = [];
        foreach ($t['services'] as $key => $s) {
            if ($s['id'] !== '') {
                $needs[] = self::CSP_NEEDS[$key];
            }
        }
        if (self::mode($t) === 'iubenda') {
            $needs[] = self::CSP_NEEDS['iubenda'];
        }
        if ($needs !== [] || $t['custom'] !== []) {
            $needs[] = ['script-src' => ["'unsafe-inline'"]];
        }
        $gaps = [];
        foreach ($needs as $need) {
            foreach ($need as $directive => $sources) {
                $allowed = ($directive === 'script-src' ? $directives['script-src-elem'] ?? null : null)
                    ?? $directives[$directive] ?? $directives['default-src'] ?? null;
                if ($allowed === null) {
                    continue; // directive not restricted
                }
                $shown = $directive === 'script-src' && isset($directives['script-src-elem']) ? 'script-src-elem' : $directive;
                foreach ($sources as $src) {
                    if ($src === "'unsafe-inline'" && in_array($src, $allowed, true) && self::inlineNeutralised($allowed)) {
                        $gaps[$shown][$src] = PanelText::t('\'unsafe-inline\' (oggi il browser lo ignora: la policy usa nonce, hash o \'strict-dynamic\')');
                    } elseif (!self::allows($allowed, $src)) {
                        $gaps[$shown][$src] = $src;
                    }
                }
            }
        }
        return array_map('array_values', $gaps);
    }

    /** @param list<string> $allowed */
    private static function inlineNeutralised(array $allowed): bool
    {
        foreach ($allowed as $a) {
            if (str_starts_with($a, "'nonce-") || preg_match("/^'sha(256|384|512)-/", $a) === 1 || $a === "'strict-dynamic'") {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $allowed lowercase */
    private static function allows(array $allowed, string $src): bool
    {
        $src = strtolower($src);
        if (in_array($src, $allowed, true)) {
            return true;
        }
        if (str_starts_with($src, "'")) {
            return false;
        }
        $host = (string)preg_replace('#^https://#', '', $src);
        foreach ($allowed as $a) {
            if ($a === '*' || $a === 'https:' || $a === $host) {
                return true;
            }
            $a = (string)preg_replace('#^https://#', '', $a);
            if (str_starts_with($a, '*.') && (str_ends_with($host, substr($a, 1)) || ltrim($host, '*') === substr($a, 1))) {
                return true;
            }
        }
        return false;
    }

    /**
     * What Claude needs to know when writing a footer (MCP site_info).
     * @return array<string,mixed>
     */
    public function forAssistant(): array
    {
        $t = $this->current();
        $manager = self::mode($t) === 'iubenda' ? 'iubenda' : (self::needsConsent($t) ? 'aktora' : 'none');
        return [
            'consent_manager' => $manager,
            'preferences_link' => $manager === 'none' ? null : self::PREFERENCES_LINK,
            'note' => $manager === 'none'
                ? PanelText::t('Nessuno strumento di statistica o marketing che richieda il consenso.')
                : PanelText::t('Nel footer metti un link <a href="{link}">Preferenze cookie</a>: riapre la scelta del consenso. Pixel e statistiche si configurano solo dal pannello (Monitoraggio e pixel), mai nel codice delle pagine.', ['link' => self::PREFERENCES_LINK]),
        ];
    }
}
