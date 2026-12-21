<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

// Differential fuzzing of the author code check (ActiveContent) against a real browser, part 1: generates mutated HTML
// (a page, and sometimes a fragment it calls), records what Aktora decides (allowed = an Author may save it) and writes
// the page as PageRenderer renders it. Part 2 (run.mjs) opens the pages in Chrome and records which ones run code.
//   php tools/fuzz-active-content/gen.php <out dir> <cases> [seed] [port] [full]
// "full": rendered as a public page is (Composer::render: Tools::enhance and MediaMarkup after PageRenderer), on a
// throwaway SQLite site in <out dir>/site with search, index, reviews, languages and embeds on and one public image.
// A case "runs code" when its payload calls http://127.0.0.1:<port>/js/<n> or the page navigates by itself.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Aktora\Pages\ActiveContent;
use Aktora\Pages\PageRenderer;

[$out, $count, $seed, $port, $full] = [$argv[1] ?? '', (int)($argv[2] ?? 20000), (int)($argv[3] ?? 1), (int)($argv[4] ?? 9470), ($argv[5] ?? '') === 'full'];
if ($out === '' || $count < 1) {
    fwrite(STDERR, "uso: gen.php <cartella> <casi> [seme] [porta]\n");
    exit(1);
}
@mkdir($out . '/c', 0700, true);
mt_srand($seed);
$pick = static fn(array $a): mixed => $a[mt_rand(0, count($a) - 1)];

// Active pieces; § is the payload.
$vectors = [
    '<script>§</script>', '<img src=x onerror=§>', '<svg onload=§>', '<iframe srcdoc="<script>§</script>">',
    '<a href=javascript:§>x</a>', '<meta http-equiv=refresh content="0;url=javascript:§">', '<details open ontoggle=§>',
    '<svg><animate onbegin=§ attributeName=x dur=1s>', '<input autofocus onfocus=§>', '<body onload=§>',
    '<object data="javascript:§">', '<iframe src="javascript:§">', '<form><button formaction=javascript:§>x</button></form>',
    '<svg><a href=javascript:§><text y=20>x</text></a></svg>', '<svg><a xlink:href=javascript:§><text y=20>x</text></a></svg>',
    '<math><maction actiontype=statusline xlink:href=javascript:§>x</maction></math>', '<iframe src="data:text/html,<script>§</script>">',
    '<svg><a><set attributeName=href to="javascript:§"/><text y=20>x</text></a></svg>', '<video><source onerror=§></video>',
    '<style onload=§></style>', '<marquee onstart=§>x</marquee>', '<x contenteditable autofocus onfocus=§>x</x>',
    '<meta http-equiv=refresh content="0;url=/nav">', '<embed src="javascript:§">', '<svg><script>§</script></svg>',
    '<svg><script href="data:,§"/></svg>', '<frameset onload=§>', '<img srcset=x onerror=§>', '<iframe srcdoc="&lt;script&gt;§&lt;/script&gt;">',
    '<math><a href=javascript:§>x</a></math>', '<svg><image href=x onerror=§></svg>', '<audio src=x onerror=§>',
    '<object data="data:text/html,<script>§</script>">', '<svg><foreignObject><img src=x onerror=§></foreignObject></svg>',
    '<form action=javascript:§><input type=submit></form>', '<isindex action=javascript:§ type=submit>', '<a href="java&#x09;script:§">x</a>',
    '<a href="&#106;avascript:§">x</a>', '<a href="&#00000106avascript:§">x</a>', '<a href="javascri&#x00000070t:§">x</a>',
    '<!--strumento:ricerca--><img src=x onerror=§>', '<!--strumento:indice--><img src=x onerror=§>', '<!--strumento:recensioni--><img src=x onerror=§>',
    '<!--strumento:lingue--><img src=x onerror=§>', '<!--strumento:ricerca-->"><img src=x onerror=§>', "<!--strumento:indice-->'><img src=x onerror=§>",
    '<img src=/media/MID/foto.jpg style=x:url(/media/MID/foto.jpg)"onload=§//>', '<img src=/media/MID/foto.jpg srcset=/media/MID/foto.jpg"onload=§//>',
    '<img src=/media/MID/foto.jpg#"onload=§//>', '<img src=/media/MID/foto.jpg?w=320&v=1"onload=§//>', "<p style=background:url(/media/MID/foto.jpg)'onmouseover=§//>x</p>",
    "<img src='/media/MID/foto.jpg' style='x:url(\"/media/MID/foto.jpg\")\"onload=§'>", '<svg style=x:url(/media/MID/foto.jpg)"onload=§//></svg>',
    '<img src="/media/MID/foto.jpg" alt=x/>', '<iframe src="https://www.youtube.com/embed/abcdefgh" title="§"></iframe>', '<iframe src=https://www.youtube.com/embed/abcdefgh"onload=§//></iframe>', '<a href="jav&Tab;ascript&colon;§">x</a>', '<img src=x onerror="§">', "<img src=x onerror='§'>",
];
// Where the piece is put: [before, after].
$contexts = [
    ['', ''], ['<svg>', '</svg>'], ['<math>', '</math>'], ['<math><mtext>', '</mtext></math>'], ['<math><mi>', '</mi></math>'],
    ['<math><annotation-xml encoding="text/html">', '</annotation-xml></math>'], ['<svg><foreignObject>', '</foreignObject></svg>'],
    ['<svg><desc>', '</desc></svg>'], ['<table>', '</table>'], ['<table><tr>', '</tr></table>'], ['<select>', '</select>'],
    ['<select><option>', '</option></select>'], ['<template>', '</template>'], ['<noscript>', '</noscript>'], ['<textarea>', '</textarea>'],
    ['<title>', '</title>'], ['<style>', '</style>'], ['<xmp>', '</xmp>'], ['<noembed>', '</noembed>'], ['<noframes>', '</noframes>'],
    ['<iframe>', '</iframe>'], ['<plaintext>', ''], ['<!--', '-->'], ['<!-->', ''], ['<!--->', ''], ['<![CDATA[', ']]>'],
    ['<svg><![CDATA[', ']]></svg>'], ['<p title="', '">'], ["<p title='", "'>"], ['<a href=', '>'], ['<object>', '</object>'],
    ['<frameset>', '</frameset>'], ['<form>', '</form>'], ['<button>', '</button>'], ['<noscript><p title="', '"></noscript>'],
    ['<svg><style>', '</style></svg>'], ['<math><mtext><table><mglyph><style>', '</style></mglyph></table></mtext></math>'],
    ['<svg><title>', '</title></svg>'], ['<math><style>', '</style></math>'], ['<svg><noscript>', '</noscript></svg>'],
    ['<form><math><mtext></form><form><mglyph><style></math>', ''], ['<svg></p><style>', '</style></svg>'], ['<math><mi><mglyph><svg><mtext><textarea><path id="</textarea>', '"></path></textarea></mtext></svg></mglyph></mi></math>'],
    ['<div', ''], ['</', ''], ['<!', ''], ['<?', ''], ['<svg><desc><table><svg><style>', '</style></svg></table></desc></svg>'],
    ['<template><svg><style>', '</style></svg></template>'], ['<select><template><style>', '</style></template></select>'],
];
// Text put before the piece inside its context, to break out of what HtmlScan thinks it is in.
$breakers = ['', '', '', '</style>', '</noscript>', '</title>', '</textarea>', '</xmp>', '</iframe>', '-->', '--!>', ']]>', '"', "'", '>',
    '</svg>', '</math>', '</select>', '</template>', '</p>', '<!--', '<![CDATA[ > ', '</script>', '<br/>', '</table>', '<table>', '<p>'];
$seps = [' ', '/', "\t", "\n", "\f", "\r", ' /', "\n\n", "\x0c"];

$mutate = static function (string $v) use ($pick, $seps): string {
    $r = mt_rand(0, 9);
    if ($r < 3) {
        // Random case of tag and attribute names.
        $v = (string)preg_replace_callback('/(?<=<|<\/| )[a-z:-]+/', static fn($m) => implode('', array_map(static fn($c) => mt_rand(0, 1) ? strtoupper($c) : $c, str_split($m[0]))), $v);
    } elseif ($r < 5) {
        $v = str_replace(' ', $pick($seps), $v);
    } elseif ($r === 5) {
        $v = str_replace('javascript:', $pick(['&#106;avascript:', 'java&#x0a;script:', 'javascript&colon;', 'JaVaScRiPt:', "java\0script:", ' javascript:', '&#x6A&#x61vascript:', 'javascript&#58;']), $v);
    } elseif ($r === 6) {
        $v = (string)preg_replace('/ on([a-z]+)=/', $pick([' on$1 = ', ' on$1=x on$1=', ' /on$1=', ' on$1=""on$1=', ' x=y on$1=', "\non$1\n=\n", ' o&#110;$1=']), $v, 1);
    } elseif ($r === 7) {
        $v = (string)preg_replace('#</([a-z]+)>#', $pick(['</$1 >', '</$1/>', "</$1\n>", '</$1 x="">', '</ $1>', '</$1']), $v);
    } elseif ($r === 8) {
        $v = $pick(['<', '<<', '<!---->', '<!-- -- -->', "\u{FEFF}", "\0", '<!--x-->']) . $v;
    }
    return $v;
};

$wrap = static function (string $inner) use ($pick, $contexts, $breakers): string {
    $c = $pick($contexts);
    $s = $c[0] . $pick($breakers) . $inner . $c[1];
    if (mt_rand(0, 3) === 0) {
        $c2 = $pick($contexts);
        $s = $c2[0] . $s . $c2[1];
    }
    return $s;
};

$renderer = new PageRenderer();
$app = null;
$mid = 1;
if ($full) {
    $root = dirname(__DIR__, 2);
    $site = $out . '/site';
    foreach (['storage/media', 'storage/cache/pages', 'storage/logs', 'storage/sessions'] as $d) {
        @mkdir($site . '/' . $d, 0750, true);
    }
    $app = new \Aktora\Core\App(['app_key' => \Aktora\Security\Crypto::generateKey(), 'debug' => false, 'storage_dir' => $site . '/storage',
        'db' => ['driver' => 'sqlite', 'sqlite_path' => $site . '/storage/fuzz.sqlite'],
        'session' => ['name' => 'aktora_fuzz', 'idle_timeout' => 1800, 'absolute_timeout' => 43200],
        'security' => ['require_2fa_roles' => [], 'require_passkey_roles' => [], 'trusted_proxies' => [], 'trusted_proxy_header' => null, 'public_csp' => '']], $root);
    $app->useTestSession();
    $app->migrator()->migrate();
    foreach (['search', 'toc', 'reviews', 'languages', 'embeds'] as $tool) {
        $app->tools()->save($tool, true, $app->tools()->config($tool));
    }
    $img = $site . '/foto.jpg';
    imagejpeg(imagecreatetruecolor(900, 600), $img, 90);
    $mid = (int)$app->media()->store(['name' => 'foto.jpg', 'type' => '', 'tmp_name' => $img, 'error' => 0, 'size' => filesize($img)], null, 'public')['id'];
    $app->snippets()->create(['name' => 'K', 'snippet_key' => 'k', 'html' => '<p>k</p>', 'css' => '', 'js' => ''], null);
}
$index = fopen($out . '/cases.jsonl', 'w');
$allowed = 0;
for ($n = 1; $n <= $count; $n++) {
    $payload = 'fetch(`http://127.0.0.1:' . $port . '/js/' . $n . '`)';
    $piece = str_replace(['§', 'MID'], [$payload, (string)$mid], $mutate($pick($vectors)));
    $snippet = null;
    if (mt_rand(0, 3) === 0) {
        // The page calls a fragment from some context; the fragment holds the piece (each saved on its own).
        $snippet = $pick($breakers) . $piece;
        $page = $wrap('<!--snippet:k-->');
    } else {
        $page = $wrap($piece);
    }
    if (mt_rand(0, 9) === 0) {
        $page = "<!DOCTYPE html>\n<html><head><title>t</title></head><body>" . $page . '</body></html>';
    }
    $ok = ActiveContent::items($page) === [] && ($snippet === null || ActiveContent::items($snippet) === []);
    $allowed += $ok ? 1 : 0;
    if ($app !== null) {
        $app->db()->run('UPDATE {snippets} SET html = ? WHERE snippet_key = ?', [$snippet ?? '<p>k</p>', 'k']);
        $html = $app->composer()->render(['id' => $n, 'slug' => 'c' . $n, 'html' => $page, 'title' => 'c' . $n, 'lang' => 'it', 'css' => '', 'js' => '', 'head' => '']);
    } else {
        $html = $renderer->render(['html' => $page, 'title' => 'c' . $n, 'lang' => 'it'], '', [], $snippet === null ? [] : ['k' => ['html' => $snippet, 'css' => '', 'js' => '']]);
    }
    file_put_contents($out . '/c/' . $n . '.html', $html);
    fwrite($index, json_encode(['n' => $n, 'allowed' => $ok, 'page' => $page, 'snippet' => $snippet], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
}
fclose($index);
echo "casi: $count, ammessi da Aktora: $allowed\n";
