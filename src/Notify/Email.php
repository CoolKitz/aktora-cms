<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Notify;

use Aktora\I18n\PanelText;

/**
 * One email in the "status card" layout: a coloured label with the outcome, a title, then paragraphs, facts,
 * rows, a list, a quote, a button and small notes. The same content gives the HTML part (light and dark,
 * phone friendly, tables and inline styles for the mail clients that ignore <style>) and the plain-text part,
 * so the two never say different things. Every value is text: it is escaped in the HTML.
 */
final class Email
{
    public const TONES = ['info', 'ok', 'warn', 'err'];

    private const LIGHT = [
        'bg' => '#F5F2FE', 'card' => '#FFFFFF', 'line' => '#E7E0FB', 'text' => '#1A1440', 'muted' => '#625B8C',
        'title' => '#3A1CA8', 'btn' => '#6C3DF0', 'well' => '#F8F6FF',
    ];
    /** label background, label text: light then dark */
    private const TONE_COLORS = [
        'info' => ['#ECE6FD', '#4A26C9', '#2A2256', '#C9B8FF'],
        'ok' => ['#E6F6EF', '#0B7A53', '#123A2C', '#7FD9B3'],
        'warn' => ['#FFF3DE', '#955700', '#3B2A0C', '#F2C46B'],
        'err' => ['#FDEDED', '#B42E2E', '#3D1717', '#F3A3A3'],
    ];
    private const FONT = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";

    private string $tone = 'info';
    private string $label = '';
    /** @var list<array{0:string, 1:mixed}> */
    private array $blocks = [];
    private string $footer = '';
    /** The panel language when the email was written (PanelText::inLanguage for someone else): its fixed texts follow it. */
    private string $lang;

    public function __construct(private string $kind, private string $title)
    {
        $this->lang = PanelText::lang();
    }

    /** The coloured label at the top: what happened, in two or three words. */
    public function status(string $tone, string $label): self
    {
        $this->tone = in_array($tone, self::TONES, true) ? $tone : 'info';
        $this->label = $label;
        return $this;
    }

    /**
     * A paragraph. Web addresses in it become links, unless $links is false: text that carries someone else's
     * words (a visitor, a page title, a site name) never turns into a link inside a sentence written by the site.
     */
    public function para(string $text, bool $links = true): self
    {
        return $this->add('para', [$text, $links]);
    }

    /**
     * Short label/value pairs shown as tiles (two per row, one on a phone).
     * @param list<array{0:string,1:string}> $facts
     */
    public function facts(array $facts): self
    {
        return $facts === [] ? $this : $this->add('facts', $facts);
    }

    /**
     * Label/value lines for longer values (fields of a form, details).
     * @param list<array{0:string,1:string}> $rows
     */
    public function rows(array $rows): self
    {
        return $rows === [] ? $this : $this->add('rows', $rows);
    }

    /** @param list<string> $items */
    public function items(array $items, string $heading = '', bool $links = true): self
    {
        return $items === [] ? $this : $this->add('items', [$heading, $items, $links]);
    }

    public function quote(string $text, string $label = ''): self
    {
        return $this->add('quote', [$label, $text]);
    }

    /**
     * The main action, with an optional second link (beside it on a computer, under it on a phone) and, for
     * links that must work even when the button does not (one-time links), the address written out.
     */
    public function button(string $label, string $url, string $altLabel = '', string $altUrl = '', bool $showUrl = false): self
    {
        $safe = static fn(string $u): bool => preg_match('#^(https?://|mailto:)#i', $u) === 1;
        if (!$safe($url)) {
            return $this;
        }
        return $this->add('button', [$label, $url, $safe($altUrl) ? $altLabel : '', $safe($altUrl) ? $altUrl : '', $showUrl]);
    }

    public function note(string $text, bool $links = true): self
    {
        return $text === '' ? $this : $this->add('note', [$text, $links]);
    }

    public function footer(string $text): self
    {
        $this->footer = $text;
        return $this;
    }

    /**
     * A plain-text notice turned into the layout: blank lines split paragraphs, addresses become links.
     * For the short account and system notices, whose wording stays as it is.
     */
    public static function notice(string $kind, string $title, string $tone, string $label, string $body, string $footer = ''): self
    {
        $email = (new self($kind, $title))->status($tone, $label)->footer($footer);
        foreach (preg_split('/\n\s*\n/', trim($body)) ?: [] as $p) {
            if (trim($p) !== '') {
                $email->para(trim($p));
            }
        }
        return $email;
    }

    public function text(): string
    {
        // Every line after the first of a value is indented: what someone else wrote cannot pass for a block of the
        // email (a second "IP:", a "Rispondi:" with an address, the "--" of the footer).
        $in = static fn(string $v): string => str_replace("\n", "\n  ", str_replace(["\r\n", "\r"], "\n", $v));
        $out = [$this->title];
        foreach ($this->blocks as [$type, $v]) {
            $out[] = match ($type) {
                'para', 'note' => (string)$v[0],
                'facts', 'rows' => implode("\n", array_map(static fn(array $r): string => $r[0] . ': ' . $in($r[1]), (array)$v)),
                'items' => ($v[0] !== '' ? $v[0] . ":\n" : '') . implode("\n", array_map(static fn(string $i): string => '- ' . $in($i), $v[1])),
                'quote' => ($v[0] !== '' ? $v[0] . ":\n  " : '  ') . $in($v[1]),
                'button' => $v[0] . ":\n" . $v[1] . ($v[2] !== '' && $v[3] !== '' ? "\n\n" . $v[2] . ":\n" . $v[3] : ''),
                default => '',
            };
        }
        if ($this->footer !== '') {
            $out[] = "--\n" . $this->footer;
        }
        return self::clean(implode("\n\n", array_filter($out, static fn(string $s): bool => $s !== ''))) . "\n";
    }

    /** $site names the sender in the header; $logoUrl (https, may be empty) is the small Aktora mark beside it. */
    public function html(string $site, string $logoUrl = ''): string
    {
        // Rendered when sent (maybe after the response, in another language): in the language it was written in.
        return PanelText::inLanguage($this->lang, fn(): string => $this->render($site, $logoUrl));
    }

    private function render(string $site, string $logoUrl): string
    {
        $c = self::LIGHT;
        [$toneBg, $toneFg] = self::TONE_COLORS[$this->tone];
        $f = self::FONT;
        $body = '';
        foreach ($this->blocks as [$type, $v]) {
            $body .= match ($type) {
                'para' => '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:' . $c['text'] . '" class="ae-text">' . self::rich($v[0], $c['btn'], $v[1]) . '</p>',
                'note' => '<p style="margin:0 0 12px;font-size:13px;line-height:1.55;color:' . $c['muted'] . '" class="ae-muted">' . self::rich($v[0], $c['btn'], $v[1]) . '</p>',
                'facts' => $this->factsHtml((array)$v),
                'rows' => $this->rowsHtml((array)$v),
                'items' => $this->itemsHtml($v[0], $v[1], $v[2]),
                'quote' => ($v[0] !== '' ? '<p style="margin:0 0 6px;font-size:13px;color:' . $c['muted'] . '" class="ae-muted">' . self::e($v[0]) . '</p>' : '')
                    . '<div style="background:' . $c['well'] . ';border-radius:10px;padding:14px 16px;margin:0 0 18px;font-size:15px;line-height:1.6;color:' . $c['text'] . '" class="ae-well ae-text">' . nl2br(self::e($v[1])) . '</div>',
                'button' => $this->buttonHtml($v[0], $v[1], $v[2], $v[3], $v[4]),
                default => '',
            };
        }
        $logo = $logoUrl !== '' && preg_match('#^https?://#i', $logoUrl) === 1
            ? '<img src="' . self::e($logoUrl) . '" width="26" height="22" alt="" style="display:inline-block;vertical-align:middle;border:0;margin-right:8px">'
            : '';
        $preheader = '';
        foreach ($this->blocks as [$type, $v]) {
            if ($type === 'para') {
                $preheader = mb_substr($v[0], 0, 140);
                break;
            }
        }
        $label = $this->label !== ''
            ? '<span class="ae-tone" style="display:inline-block;background:' . $toneBg . ';color:' . $toneFg . ';font-size:12.5px;font-weight:600;line-height:1;padding:6px 11px;border-radius:99px;margin:0 0 14px">&#9679;&nbsp; ' . self::e($this->label) . '</span>'
            : '';
        $footer = ($this->footer !== '' ? self::rich($this->footer, $c['btn']) . '<br>' : '') . self::e(PanelText::t('Inviato da {site}', ['site' => $site]));

        return '<!DOCTYPE html><html lang="' . $this->lang . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark"><title>' . self::e($this->title) . '</title>'
            . '<style>' . $this->css() . '</style></head>'
            . '<body class="ae-bg" style="margin:0;padding:0;background:' . $c['bg'] . ';font-family:' . $f . '">'
            . '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . self::e($preheader) . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="ae-bg" style="background:' . $c['bg'] . '"><tr><td align="center" style="padding:26px 12px">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px">'
            . '<tr><td class="ae-card" style="background:' . $c['card'] . ';border:1px solid ' . $c['line'] . ';border-radius:12px;padding:24px 26px;font-family:' . $f . '">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 18px"><tr>'
            . '<td style="font-size:14px;font-weight:600;color:' . $c['text'] . '" class="ae-text">' . $logo . '<span style="vertical-align:middle">' . self::e($site) . '</span></td>'
            . '<td align="right" style="font-size:13px;color:' . $c['muted'] . '" class="ae-muted">' . self::e($this->kind) . '</td></tr></table>'
            . $label
            . '<h1 class="ae-title" style="margin:0 0 12px;font-size:22px;line-height:1.3;font-weight:600;color:' . $c['title'] . ';font-family:' . $f . '">' . self::e($this->title) . '</h1>'
            . $body
            . '</td></tr>'
            . '<tr><td class="ae-muted" style="padding:16px 6px 0;font-size:12.5px;line-height:1.5;color:' . $c['muted'] . ';font-family:' . $f . '">' . $footer . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    private function add(string $type, mixed $value): self
    {
        $this->blocks[] = [$type, $value];
        return $this;
    }

    /** @param list<array{0:string,1:string}> $facts */
    private function factsHtml(array $facts): string
    {
        $c = self::LIGHT;
        $cell = static fn(array $f, string $pad): string => '<td class="ae-fact" width="50%" valign="top" style="padding:' . $pad . '">'
            . '<div class="ae-well" style="background:' . $c['well'] . ';border-radius:8px;padding:10px 12px">'
            . '<div class="ae-muted" style="font-size:13px;color:' . $c['muted'] . '">' . self::e($f[0]) . '</div>'
            . '<div class="ae-text" style="font-size:14.5px;font-weight:600;color:' . $c['text'] . ';word-break:break-word">' . self::e($f[1]) . '</div></div></td>';
        $rows = '';
        foreach (array_chunk($facts, 2) as $pair) {
            $rows .= '<tr>' . $cell($pair[0], '0 5px 10px 0') . (isset($pair[1]) ? $cell($pair[1], '0 0 10px 5px') : '<td class="ae-fact ae-empty" width="50%"></td>') . '</tr>';
        }
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:2px 0 8px">' . $rows . '</table>';
    }

    /** @param list<array{0:string,1:string}> $rows */
    private function rowsHtml(array $rows): string
    {
        $c = self::LIGHT;
        $out = '';
        foreach ($rows as $r) {
            $out .= '<tr><td class="ae-muted ae-line ae-k" valign="top" style="padding:9px 12px 9px 0;border-top:1px solid ' . $c['line'] . ';color:' . $c['muted'] . ';width:34%;font-size:14px">' . self::e($r[0]) . '</td>'
                . '<td class="ae-text ae-line" valign="top" style="padding:9px 0;border-top:1px solid ' . $c['line'] . ';color:' . $c['text'] . ';font-size:14px;line-height:1.55;word-break:break-word">' . nl2br(self::e($r[1])) . '</td></tr>';
        }
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:4px 0 18px">' . $out . '</table>';
    }

    /** @param list<string> $items */
    private function itemsHtml(string $heading, array $items, bool $links): string
    {
        $c = self::LIGHT;
        $li = '';
        foreach ($items as $i) {
            $li .= '<li style="margin:0 0 6px">' . self::rich($i, $c['btn'], $links) . '</li>';
        }
        return ($heading !== '' ? '<p class="ae-text" style="margin:0 0 8px;font-size:15px;font-weight:600;color:' . $c['text'] . '">' . self::e($heading) . '</p>' : '')
            . '<ul class="ae-text" style="margin:0 0 16px;padding-left:20px;font-size:14.5px;line-height:1.55;color:' . $c['text'] . '">' . $li . '</ul>';
    }

    private function buttonHtml(string $label, string $url, string $altLabel, string $altUrl, bool $showUrl): string
    {
        $c = self::LIGHT;
        // Two floating blocks: side by side on a computer, the link under the button on a phone.
        $alt = $altLabel !== '' && $altUrl !== ''
            ? '<table role="presentation" align="left" cellpadding="0" cellspacing="0" border="0" class="ae-alt" style="margin:6px 0 12px"><tr>'
                . '<td style="padding:12px 0;font-size:14.5px"><a href="' . self::e($altUrl) . '" class="ae-link" style="color:' . $c['btn'] . ';font-weight:600;text-decoration:none">' . self::e($altLabel) . '</a></td></tr></table>'
            : '';
        $out = '<table role="presentation" align="left" cellpadding="0" cellspacing="0" border="0" class="ae-main" style="margin:6px 18px 12px 0"><tr>'
            . '<td class="ae-btn" style="border-radius:10px;background:' . $c['btn'] . '"><a href="' . self::e($url) . '" style="display:inline-block;padding:12px 22px;font-size:15px;font-weight:600;color:#FFFFFF;text-decoration:none;border-radius:10px;font-family:' . self::FONT . '">' . self::e($label) . '</a></td>'
            . '</tr></table>' . $alt . '<div style="clear:both;height:6px;line-height:6px;font-size:1px">&nbsp;</div>';
        if ($showUrl) {
            $out .= '<p class="ae-muted" style="margin:0 0 14px;font-size:13px;line-height:1.55;color:' . $c['muted'] . '">' . self::e(PanelText::t('Se il pulsante non funziona, copia questo indirizzo nel browser:')) . '<br>'
                . '<a href="' . self::e($url) . '" class="ae-link" style="color:' . $c['btn'] . ';word-break:break-all">' . self::e($url) . '</a></p>';
        }
        return $out;
    }

    private function css(): string
    {
        $tones = '';
        foreach (self::TONE_COLORS as $tone => [, , $bg, $fg]) {
            if ($tone === $this->tone) {
                $tones .= '.ae-tone{background:' . $bg . '!important;color:' . $fg . '!important}';
            }
        }
        return 'body{margin:0}a{color:#6C3DF0}'
            . '@media (max-width:520px){.ae-card{padding:20px 18px!important}.ae-fact{display:block!important;width:100%!important;box-sizing:border-box;padding:0 0 10px!important}.ae-empty{display:none!important}'
            . '.ae-main,.ae-alt{float:none!important;clear:both!important}.ae-main{margin:6px 0 4px!important}.ae-alt{margin:0 0 8px!important}.ae-k{width:38%!important}}'
            . '@media (prefers-color-scheme:dark){.ae-bg{background:#0F0B20!important}.ae-card{background:#1A1534!important;border-color:#2E2754!important}'
            . '.ae-text{color:#ECE9FF!important}.ae-muted{color:#A79FD0!important}.ae-title{color:#D3C5FF!important}.ae-well{background:#221C44!important}'
            . '.ae-line{border-color:#2E2754!important}.ae-btn{background:#8B6BFF!important}.ae-link,a{color:#B9A4FF!important}.ae-btn a{color:#FFFFFF!important}' . $tones . '}';
    }

    /**
     * Escaped text with its web addresses turned into links (nothing else of the text becomes markup). Addresses
     * are found in the raw text, so quotes and angle brackets around them stay outside the link, and the link
     * always shows the address it opens.
     */
    private static function rich(string $text, string $color, bool $links = true): string
    {
        $text = self::clean($text);
        if (!$links || preg_match_all('#https?://[^\s"\'<>]+#i', $text, $m, PREG_OFFSET_CAPTURE) === 0) {
            return nl2br(self::e($text));
        }
        $html = '';
        $at = 0;
        foreach ($m[0] as [$found, $offset]) {
            $url = $found;
            // Punctuation that ends a sentence is not part of the address; a closing bracket only when unmatched.
            while ($url !== '' && (strpbrk(substr($url, -1), '.,;:!?]') !== false || (str_ends_with($url, ')') && substr_count($url, '(') < substr_count($url, ')')))) {
                $url = substr($url, 0, -1);
            }
            if (preg_match('#^https?://[^/?\#]+#i', $url) !== 1) {
                continue;
            }
            $html .= nl2br(self::e(substr($text, $at, $offset - $at)))
                . '<a href="' . self::e($url) . '" class="ae-link" style="color:' . $color . ';word-break:break-all">' . self::e($url) . '</a>';
            $at = $offset + strlen($url);
        }
        return $html . nl2br(self::e(substr($text, $at)));
    }

    private static function e(string $v): string
    {
        return htmlspecialchars(self::clean($v), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Without the characters that reverse the direction of text, which could make a link read as another one. */
    private static function clean(string $v): string
    {
        // Invalid UTF-8 makes the pattern fail: the text is kept and escaped with U+FFFD later.
        return preg_replace('/[\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $v) ?? $v;
    }
}
