<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Pages;

use Aktora\Core\Database;
use Aktora\Seo\Seo;

/**
 * Page input rules shared by the admin panel and the MCP endpoint.
 */
final class PageValidator
{
    public const MAX_FIELD = 2_000_000;
    public const CODE_FIELDS = ['head', 'html', 'css', 'js'];

    public function __construct(private PageRepository $pages, private Database $db, private ?\Closure $isShareableImage = null)
    {
    }

    /**
     * Non-string values are treated as missing, like Request::postString().
     * @param array<array-key,mixed> $in
     * @return array{0: array<string,mixed>, 1: list<string>}
     */
    public function validate(array $in, ?int $exceptId): array
    {
        $str = static function (string $key, string $default = '') use ($in): string {
            $v = $in[$key] ?? $default;
            return is_string($v) || is_int($v) ? (string)$v : $default;
        };
        $errors = [];
        $title = mb_substr(trim($str('title')), 0, 255);
        $slug = PageRepository::normalizeSlug($str('slug') ?: $title);
        if ($title === '') {
            $errors[] = \Aktora\I18n\PanelText::t('Inserisci un titolo.');
        }
        if (!PageRepository::isValidSlug($slug)) {
            $errors[] = \Aktora\I18n\PanelText::t('Slug non valido (usa lettere minuscole, numeri, trattini; "{reserved}" sono riservati).', ['reserved' => implode('", "', PageRepository::RESERVED_SLUGS)]);
        } elseif ($this->pages->slugExists($slug, $exceptId)) {
            $errors[] = \Aktora\I18n\PanelText::t('Esiste già una pagina con questo slug.');
        }
        $status = $str('status') === 'published' ? 'published' : 'draft';
        $fields = [];
        foreach (self::CODE_FIELDS as $f) {
            $val = $str($f);
            if (strlen($val) > self::MAX_FIELD) {
                $errors[] = \Aktora\I18n\PanelText::t('Il campo {field} supera la dimensione massima.', ['field' => $f]);
            }
            $fields[$f] = str_replace("\r\n", "\n", $val);
        }
        $errors = array_merge($errors, Markers::errors($fields['html']));
        $lang = trim($str('lang', 'it'));
        if (!PageRepository::isValidLang($lang)) {
            $errors[] = \Aktora\I18n\PanelText::t('Codice lingua non valido (es. it, en, de, en-GB).');
        }
        $group = null;
        $translationOf = (int)$str('translation_of', '0');
        if ($translationOf > 0 && $translationOf !== $exceptId) {
            $other = $this->pages->find($translationOf);
            if ($other === null) {
                $errors[] = \Aktora\I18n\PanelText::t('Pagina di riferimento per la traduzione non trovata.');
            } else {
                $group = (string)($other['translation_group'] ?? '');
                $newGroup = $group === '';
                if ($newGroup) {
                    $group = bin2hex(random_bytes(8));
                    if ((string)$other['lang'] === $lang) {
                        $errors[] = \Aktora\I18n\PanelText::t('Esiste già una traduzione in "{lang}" collegata a quella pagina.', ['lang' => $lang]);
                    }
                }
                foreach ($this->pages->translations($group) as $t) {
                    if ($t['lang'] === $lang && $t['slug'] !== $slug) {
                        $errors[] = \Aktora\I18n\PanelText::t('Esiste già una traduzione in "{lang}" collegata a quella pagina.', ['lang' => $lang]);
                    }
                }
                // Only now, with the input known to be valid, does the other page join the new group.
                if ($newGroup && !$errors) {
                    $this->db->update('pages', ['translation_group' => $group], ['id' => $translationOf]);
                }
            }
        }
        // Sharing and structured data.
        $ogImage = (int)$str('og_image_id', '0');
        // An image that stopped being shareable (made private, deleted) does not block saving the rest of the page:
        // only a newly chosen one is checked. The renderer skips it anyway.
        $currentImage = $exceptId !== null ? (int)($this->pages->find($exceptId)['og_image_id'] ?? 0) : 0;
        if ($ogImage > 0 && $ogImage !== $currentImage && $this->isShareableImage !== null && !($this->isShareableImage)($ogImage)) {
            $errors[] = \Aktora\I18n\PanelText::t('Immagine di condivisione non valida: scegli un\'immagine pubblica JPG, PNG, WebP o GIF dai media.');
            $ogImage = 0;
        }
        [$jsonld, $jsonError] = Seo::normalizeJsonLd($str('jsonld'));
        if ($jsonError !== null) {
            $errors[] = $jsonError;
            $jsonld = $str('jsonld'); // shown again as typed, next to the error
        }
        $data = [
            'og_title' => mb_substr(trim($str('og_title')), 0, 255),
            'og_description' => mb_substr(trim($str('og_description')), 0, 500),
            'og_image_id' => $ogImage > 0 ? $ogImage : null,
            'og_type' => $str('og_type') === 'article' ? 'article' : 'website',
            'jsonld' => $jsonld,
            // Checked checkbox or MCP "true" both arrive as the string "1" (panel: HTML forms; MCP: Tools::pageInput).
            'no_index' => $str('no_index') === '1' ? 1 : 0,
            'title' => $title,
            'slug' => $slug,
            'status' => $status,
            'lang' => $lang,
            'translation_group' => $group,
            'meta_title' => mb_substr(trim($str('meta_title')), 0, 255),
            'meta_description' => mb_substr(trim($str('meta_description')), 0, 500),
        ] + $fields;
        return [$data, $errors];
    }

    /**
     * Another page of the same translation group, so that an edit keeps the page in its group.
     * @param array<string,mixed> $page
     */
    public function translationAnchor(array $page): int
    {
        $group = (string)($page['translation_group'] ?? '');
        if ($group === '') {
            return 0;
        }
        return (int)$this->db->value('SELECT id FROM {pages} WHERE translation_group = ? AND id <> ? ORDER BY id LIMIT 1', [$group, (int)$page['id']]);
    }
}
