<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Import;

use Aktora\I18n\PanelText;

/**
 * Reads a WordPress export (WXR: RSS 2.0 with the wp: namespace) one <item> at a time, so a file of hundreds of
 * megabytes never sits in memory whole. A document type declaration is refused outright: WXR files never have
 * one, and without it there are no entities to expand (no XXE, no "billion laughs").
 */
final class WxrReader
{
    public const MAX_ITEMS = 20000;
    private const NS_WP = 'http://wordpress.org/export/';
    private const NS_CONTENT = 'http://purl.org/rss/1.0/modules/content/';

    /**
     * @param callable(array<string,mixed>): void $onItem called for every <item>, in file order
     * @return array{title: string, base_url: string, language: string, items: int}
     * @throws \RuntimeException with a message for the user when the file cannot be read as a WordPress export
     */
    public function read(string $file, callable $onItem): array
    {
        $reader = new \XMLReader();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$reader->open($file, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
                throw new \RuntimeException(PanelText::t('Il file non è leggibile come XML.'));
            }
            $reader->setParserProperty(\XMLReader::LOADDTD, false);
            $reader->setParserProperty(\XMLReader::SUBST_ENTITIES, false);
            $channel = ['title' => '', 'base_url' => '', 'blog_url' => '', 'language' => ''];
            $items = 0;
            $sawRss = false;
            // After an <item> the reader is moved to its next sibling with next(), which may already be the next
            // <item> (no whitespace between them): that node is examined without another read().
            $advance = true;
            while (true) {
                if ($advance && !@$reader->read()) {
                    break;
                }
                $advance = true;
                if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                    throw new \RuntimeException(PanelText::t('Il file contiene una dichiarazione di tipo documento (DOCTYPE): non è un\'esportazione di WordPress valida.'));
                }
                if ($reader->nodeType !== \XMLReader::ELEMENT) {
                    continue;
                }
                if ($reader->depth === 0) {
                    if ($reader->localName !== 'rss') {
                        throw new \RuntimeException(PanelText::t('Il file non è un\'esportazione di WordPress (manca l\'elemento rss).'));
                    }
                    $sawRss = true;
                    continue;
                }
                if ($reader->depth !== 2) {
                    continue;
                }
                $ns = $reader->namespaceURI;
                $name = $reader->localName;
                if ($name === 'item' && $ns === '') {
                    if (++$items > self::MAX_ITEMS) {
                        throw new \RuntimeException(PanelText::t('Il file contiene troppi elementi (al massimo {n}).', ['n' => self::MAX_ITEMS]));
                    }
                    $node = @$reader->expand();
                    if (!$node instanceof \DOMElement) {
                        throw new \RuntimeException(PanelText::t('Elemento {n} del file non leggibile.', ['n' => $items]));
                    }
                    $onItem(self::item($node));
                    if (!@$reader->next()) {
                        break;
                    }
                    $advance = false;
                    continue;
                }
                if ($ns === '' && $name === 'title') {
                    $channel['title'] = trim($reader->readString());
                } elseif ($ns === '' && $name === 'language') {
                    $channel['language'] = trim($reader->readString());
                } elseif (str_starts_with($ns, self::NS_WP) && $name === 'base_site_url') {
                    $channel['base_url'] = trim($reader->readString());
                } elseif (str_starts_with($ns, self::NS_WP) && $name === 'base_blog_url') {
                    $channel['blog_url'] = trim($reader->readString());
                }
            }
            $error = libxml_get_last_error();
            if ($error !== false && $error->level >= LIBXML_ERR_ERROR) {
                throw new \RuntimeException(PanelText::t('Il file XML non è valido (riga {line}: {error}).', ['line' => $error->line, 'error' => trim($error->message)]));
            }
            if (!$sawRss || ($channel['base_url'] === '' && $channel['blog_url'] === '')) {
                throw new \RuntimeException(PanelText::t('Il file non sembra un\'esportazione di WordPress (manca l\'indirizzo del sito d\'origine).'));
            }
            return [
                'title' => $channel['title'],
                'base_url' => $channel['blog_url'] !== '' ? $channel['blog_url'] : $channel['base_url'],
                'language' => $channel['language'],
                'items' => $items,
            ];
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return array<string,mixed> */
    private static function item(\DOMElement $item): array
    {
        $out = ['title' => '', 'link' => '', 'content' => '', 'excerpt' => '', 'meta' => []];
        foreach ($item->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $ns = (string)$child->namespaceURI;
            $name = $child->localName;
            if ($ns === '') {
                if ($name === 'title' || $name === 'link') {
                    $out[$name] = trim($child->textContent);
                }
            } elseif ($ns === self::NS_CONTENT && $name === 'encoded') {
                $out['content'] = $child->textContent;
            } elseif (str_starts_with($ns, self::NS_WP) && str_ends_with($ns, '/excerpt/') && $name === 'encoded') {
                $out['excerpt'] = $child->textContent;
            } elseif (str_starts_with($ns, self::NS_WP)) {
                if ($name === 'postmeta') {
                    $key = '';
                    $value = '';
                    foreach ($child->childNodes as $m) {
                        if ($m instanceof \DOMElement && $m->localName === 'meta_key') {
                            $key = trim($m->textContent);
                        } elseif ($m instanceof \DOMElement && $m->localName === 'meta_value') {
                            $value = $m->textContent;
                        }
                    }
                    if ($key !== '' && strlen($value) <= 10000) {
                        $out['meta'][$key] = $value;
                    }
                } elseif (in_array($name, ['post_id', 'post_name', 'post_type', 'status', 'post_date', 'post_date_gmt', 'post_parent', 'attachment_url'], true)) {
                    $out[$name] = trim($child->textContent);
                }
            }
        }
        return $out;
    }
}
